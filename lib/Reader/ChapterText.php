<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

final class ChapterText {
    // Keep virtual separators in sync with chapterMap in reader/epub-tools.mjs.
    public const BLOCKS = 'article section div p h1 h2 h3 h4 h5 h6 ul ol li dl dt dd blockquote pre figure figcaption tr td th br hr';

    public static function fromMarkup(string $markup): string {
        $doc = new \DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new \UnexpectedValueException();
        }
        $root = $doc->getElementsByTagName('article')->item(0);
        if (!$root) throw new \UnexpectedValueException();
        $parts = [];
        $blocks = array_flip(explode(' ', self::BLOCKS));
        $walk = static function (\DOMNode $node) use (&$walk, &$parts, $blocks): void {
            if ($node instanceof \DOMText) {
                $parts[] = $node->nodeValue;
                return;
            }
            $block = isset($blocks[$node->nodeName]);
            if ($block) $parts[] = "\n";
            foreach ($node->childNodes as $child) $walk($child);
            if ($block) $parts[] = "\n";
        };
        $walk($root);
        return implode('', $parts);
    }
}
