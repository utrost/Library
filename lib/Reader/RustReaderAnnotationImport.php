<?php

declare(strict_types=1);

namespace OCA\Library\Reader;

/** Import RustReader's per-book mark files without interpreting native offsets as Library offsets. */
final class RustReaderAnnotationImport {
    public const MAX_RECORDS = 32;
    public const MAX_BYTES = 48000;

    public static function entries(array $records, string $revision): array {
        if (!array_is_list($records) || count($records) > self::MAX_RECORDS
            || strlen(json_encode($records, JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
            throw new \LengthException();
        }

        $out = [];
        foreach ($records as $record) {
            $name = $record['file'] ?? null;
            $mark = $record['mark'] ?? null;
            if (!is_string($name) || !preg_match('/^mark-[A-Za-z0-9_-]{1,80}\.json$/D', $name) || !is_array($mark)) {
                throw new \InvalidArgumentException();
            }
            $anchor = self::anchor($mark['place'] ?? null);
            $label = self::text($mark['name'] ?? null, 512);
            $location = self::text($mark['reference'] ?? '', 512);
            $quote = self::text($mark['quote'] ?? '', 4000);
            $note = self::text($mark['note'] ?? '', 2000);
            $id = substr(hash('sha256', "rustreader\0" . $name), 0, 32);
            if (isset($out[$id])) {
                throw new \InvalidArgumentException();
            }
            $digest = hash('sha256', json_encode([$anchor, $label, $location, $quote, $note], JSON_THROW_ON_ERROR));
            $out[$id] = [
                'id' => $id,
                'kind' => $quote !== '' ? 'highlight' : ($note !== '' ? 'note' : 'bookmark'),
                'section' => $anchor['page'] ?? 0,
                'start' => 0,
                'end' => 0,
                'revision' => $revision,
                'quote' => $quote,
                'note' => $note,
                'external' => ['reader' => 'rustreader', 'label' => $label, 'location' => $location, 'anchor' => $anchor, 'digest' => $digest],
            ];
        }
        return ReaderAnnotations::validate(array_values($out));
    }

    private static function text(mixed $value, int $limit): string {
        if (!is_string($value) || mb_strlen($value) > $limit || str_contains($value, "\0")) {
            throw new \InvalidArgumentException();
        }
        return str_replace(["\r\n", "\r"], "\n", $value);
    }

    private static function number(mixed $value, int $limit): int {
        if (!is_int($value) || $value < 0 || $value > $limit) {
            throw new \InvalidArgumentException();
        }
        return $value;
    }

    private static function anchor(mixed $place): array {
        if (!is_array($place) || count($place) !== 1) {
            throw new \InvalidArgumentException();
        }
        if (array_key_exists('Page', $place)) {
            return ['page' => self::number($place['Page'], 1000000)];
        }
        $passage = $place['Passage'] ?? null;
        if (!is_array($passage)) {
            throw new \InvalidArgumentException();
        }
        $spine = self::text($passage['spine'] ?? null, 512);
        if ($spine === '') {
            throw new \InvalidArgumentException();
        }
        return [
            'spine' => $spine,
            'offset' => self::number($passage['offset'] ?? null, 2147483647),
            'figure' => isset($passage['figure']) ? self::number($passage['figure'], 1000000) : null,
        ];
    }

    public static function validateProvenance(mixed $source): void {
        if (!is_array($source) || count($source) !== 5 || ($source['reader'] ?? null) !== 'rustreader'
            || !is_string($source['digest'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $source['digest'])
            || !is_array($source['anchor'] ?? null)) {
            throw new \InvalidArgumentException();
        }
        self::text($source['label'] ?? null, 512);
        self::text($source['location'] ?? null, 512);
        $anchor = $source['anchor'];
        if (array_key_exists('page', $anchor) && count($anchor) === 1) {
            self::anchor(['Page' => $anchor['page']]);
        } elseif (count($anchor) === 3 && array_key_exists('figure', $anchor)) {
            self::anchor(['Passage' => $anchor]);
        } else {
            throw new \InvalidArgumentException();
        }
    }
}
