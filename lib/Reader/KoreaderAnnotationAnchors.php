<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Exception\ProtectedEpubException;
use OCA\Library\Service\EpubBook;

/** Identify an exact occurrence in one EPUB member and convert offsets to UTF-16. */
final class KoreaderAnnotationAnchors {
    public const MAX_MATCHES = 256;
    private const MAX_QUOTE = 4000;

    private int $section = -1;
    private ?array $chapter = null;

    public function __construct(private EpubBook $book) {}

    private function chapter(int $section): ?array {
        if ($section !== $this->section) {
            $this->section = $section;
            try { $this->chapter = $this->book->annotationText($section); }
            catch (\LengthException|\UnexpectedValueException|ProtectedEpubException) { $this->chapter = null; }
        }
        return $this->chapter;
    }

    private static function normal(string $text): string {
        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? '');
    }

    /** Retain byte offsets from the original chapter for each whole quote match. */
    private static function matches(string $text, string $quote): array {
        $parts = explode(' ', $quote);
        $literal = implode('[\s\p{Z}]+', array_map(static fn ($word) => preg_quote($word, '~'), $parts));
        $pattern = '~' . $literal . '~u';
        $offset = 0;
        $matches = [];
        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$value, $at] = $match[0];
            $end = $at + strlen($value);
            $matches[] = [$at, $end];
            if (count($matches) > self::MAX_MATCHES) return [];
            $offset = $end;
        }
        return $matches;
    }

    public function export(array $entry): ?array {
        $chapter = $this->chapter($entry['section']);
        if (!$chapter) return null;
        $text = $chapter['text'];
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $start = $entry['start'] * 2;
        $end = $entry['end'] * 2;
        if ($start >= strlen($utf16) || $end > strlen($utf16)) return null;
        $selection = mb_convert_encoding(substr($utf16, $start, $end - $start), 'UTF-8', 'UTF-16LE');
        if ($start === $end) {
            // A point note uses a short visible phrase at its position on KOReader.
            $tail = mb_convert_encoding(substr($utf16, $start, 480), 'UTF-8', 'UTF-16LE');
            if (!preg_match('/\A\s*(\S[^\r\n]{0,95})/u', $tail, $parts, PREG_OFFSET_CAPTURE)) return null;
            $selection = $parts[1][0];
            $prefixBytes = $parts[1][1];
        } else {
            preg_match('/\A[\s\p{Z}]*/u', $selection, $leading);
            $prefixBytes = strlen($leading[0] ?? '');
        }
        $quote = self::normal($selection);
        if ($quote === '' || mb_strlen($quote) > self::MAX_QUOTE) return null;
        $byteStart = strlen(mb_convert_encoding(substr($utf16, 0, $start), 'UTF-8', 'UTF-16LE')) + $prefixBytes;
        $matches = self::matches($text, $quote);
        foreach ($matches as $index => [$at]) {
            if ($at === $byteStart) return ['resource'=>$chapter['resource'],'quote'=>$quote,'occurrence'=>$index,'total'=>count($matches)];
        }
        return null;
    }

    public function import(array $anchor): ?array {
        $section = $this->book->annotationSection($anchor['resource']);
        if ($section === null || !($chapter = $this->chapter($section))) return null;
        $quote = self::normal($anchor['quote']);
        if ($quote !== $anchor['quote']) return null;
        $matches = self::matches($chapter['text'], $quote);
        if (count($matches) !== $anchor['total'] || !isset($matches[$anchor['occurrence']])) return null;
        [$start, $end] = $matches[$anchor['occurrence']];
        $utf16 = static fn (int $offset): int => intdiv(strlen(mb_convert_encoding(substr($chapter['text'], 0, $offset), 'UTF-16LE', 'UTF-8')), 2);
        return ['section'=>$section, 'start'=>$utf16($start), 'end'=>$utf16($end), 'quote'=>$quote];
    }
}
