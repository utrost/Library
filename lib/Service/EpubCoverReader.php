<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/** Read metadata and referenced resources from an already budget-checked archive. */
final class EpubCoverReader {
    private int $metadataLeft = ArchiveCoverService::MAX_METADATA_BYTES;

    public function __construct(
        private ArchiveCoverService $archives,
        private ZipArchive $zip,
        private int $sourceBytes,
    ) {}

    private function read(string $path, int $limit): ?string {
        if (!$this->archives->isSafeZipMemberName($path)) {
            return null;
        }
        $stat = $this->zip->statName($path);
        if (!$stat || $stat['size'] > $limit || !$this->archives->entryWithinBudget($stat['size'], $stat['comp_size'], $this->sourceBytes)) {
            return null;
        }
        return $this->archives->readZipEntryBounded($this->zip, $path, $limit);
    }

    private function xml(string $path): ?DOMXPath {
        $bytes = $this->read($path, $this->metadataLeft);
        if ($bytes === null || $bytes === '') {
            return null;
        }
        $this->metadataLeft -= strlen($bytes);
        $document = new DOMDocument();
        // Keep external resolution, DTD loading and entity substitution disabled.
        if (!@$document->loadXML($bytes, LIBXML_NONET) || $document->doctype?->entities->length > 0) {
            return null;
        }
        return new DOMXPath($document);
    }

    private function resolve(string $from, string $href): ?string {
        $path = rawurldecode(explode('#', trim($href), 2)[0]);
        if ($path === '' || $path[0] === '/' || str_contains($path, '\\') || str_contains($path, ':')) {
            return null;
        }
        $parts = explode('/', $from);
        array_pop($parts);
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if (!$parts) {
                    return null;
                }
                array_pop($parts);
            } elseif ($segment !== '.' && $segment !== '') {
                $parts[] = $segment;
            }
        }
        $resolved = implode('/', $parts);
        return $this->archives->isSafeZipMemberName($resolved) ? $resolved : null;
    }

    private function raster(?string $path, string $reason): ?array {
        $bytes = $path === null ? null : $this->read($path, ArchiveCoverService::MAX_EXTRACTED_BYTES);
        $image = $bytes === null ? null : $this->archives->validateExtractedCover($bytes);
        return $image === null ? null : $image + ['reason' => $reason];
    }

    private function page(string $path, string $reason): ?array {
        $xml = $this->xml($path);
        if ($xml === null) {
            return null;
        }
        $body = $xml->query('/*[local-name()="html"]/*[local-name()="body"] | /*[local-name()="svg"]')->item(0);
        if (!$body instanceof DOMElement) {
            return null;
        }
        // Title/description inside SVG are accessibility labels. Text in the page is reading content.
        foreach ($xml->query('.//text()[not(ancestor::*[local-name()="title" or local-name()="desc"])]', $body) as $text) {
            if (preg_match('/[^\s\p{Z}]/u', $text->nodeValue)) {
                return null;
            }
        }
        // A cover wrapper may lay out a raster, but must not draw a competing illustration.
        $wrappers = ['div', 'span', 'p', 'section', 'a', 'center', 'br', 'svg', 'g',
            'title', 'desc', 'img', 'image', 'h1', 'h2', 'main', 'article', 'header', 'figure',
            'table', 'tbody', 'thead', 'tr', 'td', 'th'];
        foreach ($body->getElementsByTagName('*') as $element) {
            if (!in_array($element->localName, $wrappers, true)) {
                return null;
            }
        }
        $images = $xml->query('.//*[local-name()="img" or local-name()="image"]', $body);
        if ($images->length !== 1) {
            return null;
        }
        $image = $images->item(0);
        $href = $image->localName === 'img' ? $image->getAttribute('src')
            : ($image->getAttribute('href') ?: $image->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
        return $this->raster($this->resolve($path, $href), $reason);
    }

    public function cover(): ?array {
        $container = $this->xml('META-INF/container.xml');
        $opf = $container?->evaluate('string((//*[local-name()="rootfile"]/@full-path)[1])');
        if (!$opf || !($xml = $this->xml($opf))) {
            return null;
        }
        $package = '/*[local-name()="package"]';
        $items = [];
        $declared = [];
        $nav = null;
        $coverId = $xml->evaluate('string((' . $package . '/*[local-name()="metadata"]//*[local-name()="meta"][@name="cover"]/@content)[1])');
        foreach ($xml->query($package . '/*[local-name()="manifest"]/*[local-name()="item"]') as $item) {
            $href = $item->getAttribute('href');
            $items[$item->getAttribute('id')] = $href;
            $properties = preg_split('/\s+/', trim($item->getAttribute('properties')));
            if ($nav === null && in_array('nav', $properties, true)) {
                $nav = $this->resolve($opf, $href);
            }
            if (!isset($declared[1]) && in_array('cover-image', $properties, true)) {
                $declared[1] = $href;
            }
        }
        if (isset($items[$coverId])) {
            $declared[0] = $items[$coverId];
        }
        ksort($declared);
        foreach (array_unique($declared) as $href) {
            $cover = $this->raster($this->resolve($opf, $href), 'epub-manifest-cover-image');
            if ($cover !== null) {
                return $cover;
            }
        }

        $guide = $xml->evaluate('string((' . $package . '/*[local-name()="guide"]/*[local-name()="reference"][@type="cover"]/@href)[1])');
        $firstId = $xml->evaluate('string((' . $package . '/*[local-name()="spine"]/*[local-name()="itemref"][not(@linear="no")]/@idref)[1])');
        $seen = [];
        foreach ($this->coverPages($opf, $guide, $nav, $items[$firstId] ?? '') as $reason => $path) {
            if ($path === null || isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $cover = preg_match('/\\.(jpe?g|png|webp)$/i', $path)
                ? $this->raster($path, $reason) : $this->page($path, $reason);
            if ($cover !== null) {
                return $cover;
            }
        }
        return null;
    }

    private function coverPages(string $opf, string $guide, ?string $nav, string $first): iterable {
        yield 'epub-guide-cover' => $this->resolve($opf, $guide);
        if ($nav !== null && ($navigation = $this->xml($nav)) !== null) {
            $navigation->registerNamespace('epub', 'http://www.idpf.org/2007/ops');
            $landmarks = '//*[local-name()="nav"][contains(concat(" ", normalize-space(@epub:type), " "), " landmarks ")]';
            $cover = $navigation->evaluate('string((' . $landmarks
                . '//*[local-name()="a"][contains(concat(" ", normalize-space(@epub:type), " "), " cover ")]/@href)[1])');
            yield 'epub-landmark-cover' => $this->resolve($nav, $cover);
        }
        yield 'epub-opening-image' => $this->resolve($opf, $first);
    }
}
