<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use OCA\Library\Exception\FixedLayoutEpubException;
use OCA\Library\Exception\ProtectedEpubException;

/** Build a reading view from one package, one spine entry and local raster resources. */
final class EpubBook extends EpubResources {
    private array $spine = [];
    private array $chapterByPath = [];
    private array $fixed = [];
    private array $images = [];
    private array $encrypted = [];
    private array $navigation = [];
    private string $language = '';
    private const XHTML = ['application/xhtml+xml', 'text/html'];
    private const ELEMENTS = ['article','section','aside','div','span','p','h1','h2','h3','h4','h5','h6',
        'ul','ol','li','dl','dt','dd','strong','b','em','i','small','sub','sup','blockquote','br','hr',
        'code','pre','figure','figcaption','table','thead','tbody','tfoot','tr','th','td','caption',
        'ruby','rt','rp','abbr','cite','q','s','u','a'];
    private const SKIP = ['script','style','iframe','object','embed','audio','video','form','input',
        'button','textarea','template','head','title','desc','foreignObject','math'];

    public function load(): void {
        if ($this->encryptedMember('META-INF/container.xml')) throw new \OCA\Library\Exception\ProtectedEpubException();
        $container = $this->xml('META-INF/container.xml');
        $opf = $container?->evaluate('string((//*[local-name()="rootfile"]/@full-path)[1])');
        if ($opf && $this->encryptedMember($opf)) throw new \OCA\Library\Exception\ProtectedEpubException();
        $package = $opf ? $this->xml($opf) : null;
        if (!$package) throw new \UnexpectedValueException();
        $root = '/*[local-name()="package"]';
        $defaultFixed = $package->evaluate('boolean(' . $root . '/*[local-name()="metadata"]/*[local-name()="meta" and @property="rendition:layout" and normalize-space(.)="pre-paginated"])');
        $encryption=$this->xml('META-INF/encryption.xml');
        if ($encryption) foreach ($encryption->query('//*[local-name()="CipherReference"]/@URI') as $reference) {
            $this->encrypted[rawurldecode($reference->nodeValue)]=true;
        }
        $this->language = $package->evaluate('string((' . $root . '/*[local-name()="metadata"]/*[local-name()="language"])[1])');
        $items = [];
        foreach ($package->query($root . '/*[local-name()="manifest"]/*[local-name()="item"]') as $node) {
            $this->checkTime();
            $id = $node->getAttribute('id');
            $path = $this->resolve($opf, $node->getAttribute('href'));
            if ($id === '' || $path === null) continue;
            $mime = strtolower($node->getAttribute('media-type'));
            $items[$id] = [$path, $mime];
            if (in_array($mime, ['image/jpeg','image/png','image/webp','image/gif'], true)) $this->images[$path] = $mime;
            if (in_array('nav', preg_split('/\s+/', trim($node->getAttribute('properties'))), true)) {
                $this->navigation['nav'] = $path;
            }
        }
        $tocId = $package->evaluate('string(' . $root . '/*[local-name()="spine"]/@toc)');
        if (isset($items[$tocId])) $this->navigation['ncx'] = $items[$tocId][0];
        foreach ($package->query($root . '/*[local-name()="spine"]/*[local-name()="itemref"]') as $ref) {
            $this->checkTime();
            $entry = $items[$ref->getAttribute('idref')] ?? null;
            if (!$entry || !in_array($entry[1], self::XHTML, true)) continue;
            $properties = preg_split('/\s+/', trim($ref->getAttribute('properties')));
            $fixed = in_array('rendition:layout-pre-paginated', $properties, true)
                || ($defaultFixed && !in_array('rendition:layout-reflowable', $properties, true));
            if ($fixed) $this->fixed[count($this->spine)] = true;
            $this->chapterByPath[$entry[0]] = count($this->spine);
            $this->spine[] = $entry[0];
        }
        if (!$this->spine) throw new \UnexpectedValueException();
    }

    private function target(string $from, string $href): ?array {
        if ($href === '') return null;
        [$file, $anchor] = array_pad(explode('#', $href, 2), 2, '');
        $path = $file === '' ? $from : $this->resolve($from, $file);
        if ($path === null || !isset($this->chapterByPath[$path])) return null;
        return [$this->chapterByPath[$path], $anchor === '' ? '' : '#ep-' . hash('sha256', rawurldecode($anchor))];
    }

    private function navigationEntries(): array {
        $contents = $printPages = $seen = [];
        foreach ($this->navigation as $kind => $path) {
            if (isset($seen[$path])) continue;
            $seen[$path] = true;
            $doc = $this->xml($path);
            if (!$doc) continue;
            $doc->registerNamespace('epub', 'http://www.idpf.org/2007/ops');
            foreach (['toc'=>'navPoint', 'page-list'=>'pageTarget'] as $type => $ncx) {
                if (($type === 'toc' ? $contents : $printPages) !== []) continue;
                $nodes = $kind === 'nav'
                    ? $doc->query('//*[local-name()="nav"][contains(concat(" ", normalize-space(@epub:type), " "), " ' . $type . ' ")]//*[local-name()="a"]')
                    : $doc->query('//*[local-name()="' . $ncx . '"]');
                $entries = [];
                foreach ($nodes as $node) {
                    $href = $kind === 'nav' ? $node->getAttribute('href') : $doc->evaluate('string(*[local-name()="content"]/@src)', $node);
                    $label = $kind === 'nav' ? $node->textContent : $doc->evaluate('string(*[local-name()="navLabel"]/*[local-name()="text"])', $node);
                    if (trim($label) === '' && $type === 'page-list') {
                        $label = $node->getAttribute($kind === 'nav' ? 'aria-label' : 'value');
                    }
                    $target = $this->target($path, $href);
                    if ($target && trim($label) !== '') $entries[] = [...$target, mb_substr(trim($label), 0, 256)];
                    if (count($entries) >= 3000) break;
                }
                if ($type === 'toc') $contents = $entries;
                else $printPages = $entries;
            }
            if ($contents && $printPages) break;
        }
        return compact('contents', 'printPages');
    }

    public function chapter(?int $requested, string $readUrl, string $imageUrl, ?string $resource = null): array {
        $index = $requested ?? 0;
        if ($resource !== null && (!isset($this->spine[$index]) || hash('sha256', $this->spine[$index]) !== $resource)) {
            $index = array_search($resource, array_map(static fn ($path) => hash('sha256', $path), $this->spine), true);
            if ($index === false) throw new \OutOfBoundsException();
        }
        if (!isset($this->spine[$index])) throw new \OutOfBoundsException();
        $path = $this->spine[$index];
        $result = ['chapter' => $index, 'total' => count($this->spine), 'resource' => hash('sha256', $path)]
            + $this->navigationEntries();
        if (isset($this->encrypted[$path]) || $this->encryptedMember($path)) return $result+['markup'=>null,'protected'=>true];
        if (isset($this->fixed[$index])) {
            try {
                return $result + $this->renderFixedPage($path, $imageUrl);
            } catch (FixedLayoutEpubException) {
                return $result + ['markup' => null, 'unsupportedFixed' => true];
            }
        }
        try {
            return $result + ['markup' => $this->renderChapter($path, $readUrl, $imageUrl)];
        } catch (\UnexpectedValueException|\LengthException $e) {
            // Keep the table of contents usable when an individual section is unreadable.
            return $result + ['markup' => null];
        }
    }

    /** Resolve KOReader's original EPUB member without trusting its fragment numbering. */
    public function annotationSection(string $resource): ?int {
        foreach ($this->spine as $section => $path) {
            if (hash('sha256', $path) !== $resource) continue;
            // A repeated member cannot distinguish the two readings of the same text.
            if ($this->chapterByPath[$path] !== $section || isset($this->fixed[$section])) return null;
            return $section;
        }
        return null;
    }

    /** Use the same sanitized text and virtual separators as the Library reader. */
    public function annotationText(int $section): ?array {
        $path = $this->spine[$section] ?? null;
        if ($path === null || isset($this->fixed[$section]) || isset($this->encrypted[$path])) return null;
        $resource = hash('sha256', $path);
        if ($this->annotationSection($resource) !== $section || $this->encryptedMember($path)) return null;
        return ['resource'=>$resource, 'text'=>\OCA\Library\Reader\ChapterText::fromMarkup($this->renderChapter($path, '', ''))];
    }

    private function renderFixedPage(string $path, string $imageUrl): array {
        try {
            [, $xml, $body] = $this->chapterDocument($path);
            $page = EpubFixedPage::read($xml, $body);
        } catch (\UnexpectedValueException|\LengthException) {
            throw new FixedLayoutEpubException();
        }
        $resolveImage = function (string $src) use ($path, $imageUrl): string {
            $image = $this->resolve($path, $src);
            if ($image === null || !isset($this->images[$image])) throw new FixedLayoutEpubException();
            if (isset($this->encrypted[$image]) || $this->encryptedMember($image)) throw new ProtectedEpubException();
            return $imageUrl . (str_contains($imageUrl, '?') ? '&' : '?') . 'resource=' . rawurlencode($image);
        };
        $doc = new DOMDocument('1.0', 'UTF-8');
        $article = $doc->appendChild($doc->createElement('article'));
        $article->setAttribute('id', 'reader-text');
        $article->setAttribute('class', 'lr-fixed-page');
        $article->setAttribute('data-page-width', (string)$page['width']);
        $article->setAttribute('data-page-height', (string)$page['height']);
        try {
            if (isset($page['svg'])) {
                $article->appendChild(EpubFixedPage::svg($doc, $page['svg'], $page, $resolveImage));
            } elseif (isset($page['positioned'])) {
                $canvas = $article->appendChild($doc->createElement('div'));
                $canvas->setAttribute('class', 'lr-fixed-canvas');
                foreach ($page['positioned'] as $item) {
                    $element = $canvas->appendChild($doc->createElement($item['tag']));
                    $element->setAttribute('style', $item['style']);
                    if ($item['tag'] === 'img') {
                        $element->setAttribute('src', $resolveImage($item['src']));
                        $element->setAttribute('alt', $item['alt']);
                    } else {
                        $element->appendChild($doc->createTextNode($item['text']));
                    }
                }
            } else {
                $picture = $article->appendChild($doc->createElement('img'));
                $picture->setAttribute('src', $resolveImage($page['src']));
                $picture->setAttribute('alt', $page['alt']);
                $picture->setAttribute('width', (string)$page['width']);
                $picture->setAttribute('height', (string)$page['height']);
            }
        } catch (ProtectedEpubException) {
            return ['markup' => null, 'protected' => true];
        }
        return ['markup' => $doc->saveHTML($article), 'fixedPage' => true];
    }

    private function chapterDocument(string $path): array {

        $bytes = $this->read($path, ArchiveCoverService::MAX_METADATA_BYTES);
        $source = new DOMDocument();
        if (!$bytes || !@$source->loadXML($bytes, LIBXML_NONET) || $source->doctype?->entities->length > 0) {
            throw new \UnexpectedValueException();
        }
        $xp = new DOMXPath($source);
        $body = $xp->query('/*[local-name()="html"]/*[local-name()="body"]')->item(0);
        if (!$body) throw new \UnexpectedValueException();
        return [$source, $xp, $body];
    }

    private function renderChapter(string $path, string $readUrl, string $imageUrl): string {
        [$source, , $body] = $this->chapterDocument($path);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $article = $doc->appendChild($doc->createElement('article'));
        $article->setAttribute('id', 'reader-text');
        $lang = $source->documentElement->getAttribute('lang') ?: $this->language;
        if ($lang !== '') $article->setAttribute('lang', mb_substr($lang, 0, 40));
        $article->setAttribute('dir', 'auto');
        $count = 0;
        foreach ($body->childNodes as $child) $this->copy($child, $article, $path, $readUrl, $imageUrl, $count);
        return $doc->saveHTML($article);
    }

    /** Rebuild inert HTML. Only reader-owned URLs and namespaced anchors enter the output. */
    private function copy(DOMNode $source, DOMElement $parent, string $path, string $readUrl, string $imageUrl, int &$count): void {
        if (($count & 255)===0) $this->checkTime();
        if (++$count > 50000) throw new \LengthException();
        $doc = $parent->ownerDocument;
        if ($source instanceof \DOMText) {
            $parent->appendChild($doc->createTextNode($source->nodeValue));
            return;
        }
        if (!$source instanceof DOMElement || in_array($source->localName, self::SKIP, true)) return;
        $tag = $source->localName;
        if ($tag === 'svg' && $source->namespaceURI === 'http://www.w3.org/2000/svg') {
            // Raster children are rebuilt as HTML images. Keep the SVG's own accessible
            // name on their group, even when the chapter contains no other content.
            $label = trim($source->getAttribute('aria-label'));
            if ($label === '') {
                foreach ($source->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->namespaceURI === $source->namespaceURI && $child->localName === 'title') {
                        $label = trim($child->textContent);
                        break;
                    }
                }
            }
            $hidden = $source->getAttribute('aria-hidden') === 'true';
            if ($hidden || $label !== '') {
                $parent = $parent->appendChild($doc->createElement('span'));
                if ($hidden) {
                    $parent->setAttribute('aria-hidden', 'true');
                } else {
                    $parent->setAttribute('role', 'img');
                    $parent->setAttribute('aria-label', mb_substr($label, 0, 512));
                }
            }
        }
        if ($tag === 'img' || $tag === 'image') {
            $href = $source->getAttribute('src') ?: ($source->getAttribute('href') ?: $source->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
            $imagePath = $this->resolve($path, $href);
            if ($imagePath === null || !isset($this->images[$imagePath])) return;
            $img = $parent->appendChild($doc->createElement('img'));
            $img->setAttribute('src', $imageUrl . (str_contains($imageUrl,'?') ? '&' : '?') . 'resource=' . rawurlencode($imagePath));
            $img->setAttribute('alt', $source->getAttribute('alt'));
            $img->setAttribute('loading', 'lazy');
            return;
        }
        if (in_array($tag, self::ELEMENTS, true)) {
            if ($tag === 'table') {
                $parent = $parent->appendChild($doc->createElement('div'));
                $parent->setAttribute('class', 'lr-table-scroll');
            }
            $parent = $parent->appendChild($doc->createElement($tag));
            $id = $source->getAttribute('id') ?: $source->getAttribute('name');
            if ($id !== '') $parent->setAttribute('id', 'ep-' . hash('sha256', $id));
            $lang = $source->getAttribute('lang') ?: $source->getAttributeNS('http://www.w3.org/XML/1998/namespace','lang');
            if ($lang !== '' && strlen($lang)<=40 && preg_match('/^[a-zA-Z0-9-]+$/D',$lang)) $parent->setAttribute('lang',$lang);
            $dir = $source->getAttribute('dir');
            if (in_array($dir, ['ltr', 'rtl', 'auto'], true)) $parent->setAttribute('dir', $dir);
            if ($tag === 'td' || $tag === 'th') {
                foreach (['colspan', 'rowspan'] as $span) {
                    $value = $source->getAttribute($span);
                    if (preg_match('/^[1-9][0-9]?$/D', $value)) $parent->setAttribute($span, $value);
                }
                $scope = $source->getAttribute('scope');
                if ($tag === 'th' && in_array($scope, ['col', 'row', 'colgroup', 'rowgroup'], true)) {
                    $parent->setAttribute('scope', $scope);
                }
            }
            $type = preg_split('/\s+/', trim($source->getAttributeNS('http://www.idpf.org/2007/ops', 'type')));
            if ($tag === 'a' && in_array('noteref', $type, true)) $parent->setAttribute('role', 'doc-noteref');
            if ($tag === 'aside' && in_array('footnote', $type, true)) $parent->setAttribute('role', 'doc-footnote');
            if ($tag === 'a' && ($target = $this->target($path, $source->getAttribute('href')))) {
                $parent->setAttribute('href', $readUrl . (str_contains($readUrl,'?') ? '&' : '?') . 'chapter=' . $target[0] . $target[1]);
            }
        }
        foreach ($source->childNodes as $child) $this->copy($child, $parent, $path, $readUrl, $imageUrl, $count);
    }

    public function image(string $path): array {
        if (!isset($this->images[$path]) || isset($this->encrypted[$path]) || $this->encryptedMember($path)) throw new \OutOfBoundsException();
        $bytes = $this->read($path, ArchiveCoverService::MAX_EXTRACTED_BYTES);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$info || $info['mime'] !== $this->images[$path] || $info[0] > ManualCoverValidator::MAX_WIDTH
            || $info[1] > ManualCoverValidator::MAX_HEIGHT || $info[0] * $info[1] > ManualCoverValidator::MAX_PIXELS) {
            throw new \UnexpectedValueException();
        }
        return [$bytes, $info['mime']];
    }
}
