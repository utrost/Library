<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

final class ChapterText {
    // Keep virtual separators in sync with chapterMap in reader/epub-tools.mjs.
    public const BLOCKS = 'article section div p h1 h2 h3 h4 h5 h6 ul ol li dl dt dd blockquote pre figure figcaption tr td th br hr';

    public static function fromMarkup(string $markup): string {
        return self::parts($markup,false)[0];
    }

    public static function illustrations(string $markup): array {
        return self::parts($markup,true)[1];
    }

    private static function parts(string $markup,bool $includeImages): array {
        $doc = new \DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new \UnexpectedValueException();
        }
        $root = $doc->getElementsByTagName('article')->item(0);
        if (!$root) throw new \UnexpectedValueException();
        $parts = [];
        $images=[];
        $offset=0;
        $blocks = array_flip(explode(' ', self::BLOCKS));
        $walk = static function (\DOMNode $node) use (&$walk, &$parts, &$images, &$offset, $includeImages, $blocks): void {
            if ($node instanceof \DOMText) {
                $parts[] = $node->nodeValue;
                if ($includeImages) $offset+=intdiv(strlen(mb_convert_encoding($node->nodeValue,'UTF-16LE','UTF-8')),2);
                return;
            }
            if ($includeImages && $node instanceof \DOMElement && $node->nodeName==='img') {
                $images[]=['at'=>$offset,'src'=>$node->getAttribute('src'),'alt'=>$node->getAttribute('alt')];
            }
            $block = isset($blocks[$node->nodeName]);
            if ($block) { $parts[]="\n"; $offset++; }
            foreach ($node->childNodes as $child) $walk($child);
            if ($block) { $parts[]="\n"; $offset++; }
        };
        $walk($root);
        return [implode('', $parts),$images];
    }
}
