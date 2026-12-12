<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use DOMElement;
use DOMXPath;
use OCA\Library\Exception\FixedLayoutEpubException;

/** Match local, single-image fixed pages. The original XML, SVG and styles never reach the browser. */
final class EpubFixedPage {
    private const SVG = 'http://www.w3.org/2000/svg';

    public static function read(DOMXPath $xml, DOMElement $body): array {
        // A single raster spread can represent either a portrait page or an illustrated spread.
        $view = $xml->query('//*[local-name()="head"]/*[local-name()="meta" and @name="viewport"]/@content')->item(0);
        $svg = $xml->query('.//*[local-name()="svg"]', $body);
        if ($svg->length > 1) {
            throw new FixedLayoutEpubException();
        }
        $wrapper = $svg->item(0);
        if ($wrapper instanceof DOMElement && $wrapper->namespaceURI !== self::SVG) {
            throw new FixedLayoutEpubException();
        }
        $dimensions = self::viewport($view?->nodeValue ?? '') ?? self::viewBox($wrapper?->getAttribute('viewBox') ?? '');
        if ($dimensions === null) {
            throw new FixedLayoutEpubException();
        }

        $elements = $xml->query('.//*', $body);
        if ($elements->length > 512) throw new FixedLayoutEpubException();
        $image = null;
        foreach ($elements as $element) {
            $tag = $element->localName;
            if ($tag === 'img' || ($tag === 'image' && $element->namespaceURI === self::SVG)) {
                if ($image !== null) throw new FixedLayoutEpubException();
                $image = $element;
            } elseif (!in_array($tag, ['div', 'section', 'span', 'figure', 'svg', 'title', 'desc'], true)) {
                throw new FixedLayoutEpubException();
            }
        }
        if (!$image instanceof DOMElement) {
            throw new FixedLayoutEpubException();
        }
        // Overlay text, vector shapes and position-dependent content need a full fixed-layout engine.
        foreach ($xml->query('.//text()[normalize-space() != "" and not(ancestor::*[local-name()="title" or local-name()="desc"])]', $body) as $_) {
            throw new FixedLayoutEpubException();
        }
        $src = $image->getAttribute('src') ?: ($image->getAttribute('href') ?: $image->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
        $alt = $image->getAttribute('alt') ?: $image->getAttribute('aria-label');
        if ($alt === '' && $wrapper instanceof DOMElement) {
            $alt = $wrapper->getAttribute('aria-label') ?: $xml->evaluate('string(./*[local-name()="title"][1])', $wrapper);
        }
        if ($alt === '') {
            $alt = $xml->evaluate('string((//*[local-name()="head"]/*[local-name()="title"])[1])');
        }
        return $dimensions + ['src' => $src, 'alt' => mb_substr(trim($alt), 0, 512)];
    }

    private static function viewport(string $value): ?array {
        if (strlen($value) > 256) return null;
        $size = [];
        foreach (explode(',', $value) as $field) {
            if (preg_match('/^\s*(width|height)\s*=\s*(\d{1,5})\s*$/Di', $field, $match)) {
                $size[strtolower($match[1])] = (int)$match[2];
            }
        }
        return self::dimensions($size['width'] ?? 0, $size['height'] ?? 0);
    }

    private static function viewBox(string $value): ?array {
        if (!preg_match('/^\s*0[\s,]+0[\s,]+(\d{1,5})[\s,]+(\d{1,5})\s*$/D', $value, $match)) {
            return null;
        }
        return self::dimensions((int)$match[1], (int)$match[2]);
    }

    private static function dimensions(int $width, int $height): ?array {
        return $width >= 64 && $width <= 8192 && $height >= 64 && $height <= 8192
            ? ['width' => $width, 'height' => $height]
            : null;
    }
}
