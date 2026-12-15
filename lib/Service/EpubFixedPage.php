<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OCA\Library\Exception\FixedLayoutEpubException;

/** Reconstruct fixed pages from bounded, local resources and allowlisted geometry. */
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

        if ($wrapper instanceof DOMElement) {
            $drawing = $xml->query('.//*[local-name()!="title" and local-name()!="desc" and local-name()!="image"]', $wrapper);
            $images = $xml->query('.//*[local-name()="image"]', $wrapper);
            if ($drawing->length || $images->length > 1 || ($images->length === 1 && self::positioned($images->item(0)))) {
                foreach ($body->childNodes as $child) {
                    if ($child !== $wrapper && trim($child->textContent) !== '') throw new FixedLayoutEpubException();
                    if ($child instanceof DOMElement && $child !== $wrapper) throw new FixedLayoutEpubException();
                }
                return $dimensions + ['svg'=>$wrapper];
            }
        }
        if ($wrapper === null && $xml->query('./*[@style]', $body)->length > 0) {
            $layout = self::positionedHtml($body);
            if ($layout !== []) return $dimensions + ['positioned'=>$layout];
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

    private static function positionedHtml(DOMElement $body): array {
        $items = [];
        foreach ($body->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                if (trim($child->textContent) !== '') return [];
                continue;
            }
            $tag = $child->localName;
            if (count($items)>=128 || !in_array($tag, ['img','div','span','p','h1','h2','h3','h4','h5','h6'], true)) return [];
            $style = $child->getAttribute('style');
            if (strlen($style)>512 || !preg_match('/(?:^|;)\s*position\s*:\s*absolute\s*(?:;|$)/iD', $style)) return [];
            $rules = ['position:absolute'];
            $coordinates = [];
            foreach (explode(';', $style) as $rule) {
                [$name,$value] = array_pad(explode(':', $rule, 2), 2, '');
                $name = strtolower(trim($name));
                $value = strtolower(trim($value));
                if (in_array($name, ['left','top','width','height','font-size'], true)
                    && preg_match('/^(?:0|\d{1,4}(?:\.\d{1,3})?(?:px|%))$/D', $value)) {
                    $rules[] = $name . ':' . $value;
                    $coordinates[$name] = $value;
                } elseif (in_array($name, ['color','background-color'], true) && preg_match('/^(#[0-9a-f]{3,8}|[a-z]{1,24})$/D', $value)) {
                    $rules[] = $name . ':' . $value;
                } elseif ($name === 'text-align' && in_array($value, ['left','right','center','start','end'], true)) {
                    $rules[] = $name . ':' . $value;
                }
            }
            if (!isset($coordinates['left'], $coordinates['top']) || ($tag === 'img' && !isset($coordinates['width'], $coordinates['height']))) return [];
            foreach ($child->childNodes as $content) {
                if ($content instanceof DOMElement) return [];
            }
            $items[] = ['tag'=>$tag,'style'=>implode(';', $rules),'text'=>mb_substr($child->textContent, 0, 2048),
                'src'=>$child->getAttribute('src'),'alt'=>mb_substr($child->getAttribute('alt'), 0, 512)];
        }
        return $items;
    }

    private static function positioned(DOMElement $image): bool {
        return $image->hasAttribute('transform') || (float)$image->getAttribute('x') !== 0.0 || (float)$image->getAttribute('y') !== 0.0;
    }

    /** Rebuild a bounded SVG drawing. File references go through the EPUB image endpoint. */
    public static function svg(DOMDocument $doc, DOMElement $source, array $page, callable $imageUrl): DOMElement {
        $count = 0;
        $safe = self::svgElement($doc, $source, $imageUrl, $count);
        $label = trim($source->getAttribute('aria-label'));
        if ($label !== '') $safe->setAttribute('aria-label', mb_substr($label, 0, 512));
        if ($source->getAttribute('aria-hidden') === 'true') $safe->setAttribute('aria-hidden', 'true');
        $safe->setAttribute('viewBox', '0 0 ' . $page['width'] . ' ' . $page['height']);
        if (!$safe->hasChildNodes()) throw new FixedLayoutEpubException();
        return $safe;
    }

    private static function svgElement(DOMDocument $doc, DOMElement $source, callable $imageUrl, int &$count): DOMElement {
        $tag = $source->localName;
        $attrs = match ($tag) {
            'svg', 'g', 'title', 'desc' => [],
            'image', 'rect' => ['x','y','width','height','rx','ry'],
            'circle' => ['cx','cy','r'],
            'ellipse' => ['cx','cy','rx','ry'],
            'line' => ['x1','y1','x2','y2'],
            'path' => ['d'],
            'polygon', 'polyline' => ['points'],
            'text', 'tspan' => ['x','y','dx','dy','font-size','text-anchor'],
            default => throw new FixedLayoutEpubException(),
        };
        if ($source->namespaceURI !== self::SVG || ++$count > 512 || ($tag === 'svg' && $count !== 1)) {
            throw new FixedLayoutEpubException();
        }
        $node = $doc->createElementNS(self::SVG, $tag);
        foreach (array_merge($attrs, ['fill','stroke','stroke-width','opacity','transform']) as $name) {
            $value = trim($source->getAttribute($name));
            if ($value === '') continue;
            $pattern = match ($name) {
                'd' => '/^[MmLlHhVvCcSsQqTtAaZz0-9+.,eE\s-]+$/D',
                'points', 'x', 'y', 'dx', 'dy' => '/^[0-9+.,\s-]+$/D',
                'text-anchor' => '/^(start|middle|end)$/D',
                'fill', 'stroke' => '/^(#[a-fA-F0-9]{3,8}|[a-zA-Z]{1,24})$/D',
                'transform' => '/^(?:(?:matrix|translate|scale|rotate|skewX|skewY)\([0-9+.,\s-]+\)\s*)+$/D',
                default => '/^-?\d{1,5}(?:\.\d{1,5})?$/D',
            };
            if (strlen($value) > ($name === 'd' || $name === 'points' ? 4096 : 256) || !preg_match($pattern, $value)) {
                throw new FixedLayoutEpubException();
            }
            $node->setAttribute($name, $value);
        }
        if ($source->hasAttribute('style') || $source->hasAttribute('clip-path') || $source->hasAttribute('mask')) {
            throw new FixedLayoutEpubException();
        }
        if ($tag === 'image') {
            $href = $source->getAttribute('href') ?: $source->getAttributeNS('http://www.w3.org/1999/xlink', 'href');
            $node->setAttribute('href', $imageUrl($href));
        }
        foreach ($source->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if (in_array($tag, ['title','desc','image'], true)) throw new FixedLayoutEpubException();
                $node->appendChild(self::svgElement($doc, $child, $imageUrl, $count));
            } elseif ($child instanceof \DOMText && trim($child->nodeValue) !== '') {
                if (!in_array($tag, ['text','tspan','title','desc'], true)) throw new FixedLayoutEpubException();
                $node->appendChild($doc->createTextNode(mb_substr($child->nodeValue, 0, 2048)));
            }
        }
        return $node;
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
