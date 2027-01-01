<?php

declare(strict_types=1);

namespace OCA\Library\Service;

final class ItemMetadata {
    public const PUBLICATION_FIELDS = [
        'publicationType',
        'title',
        'subtitle',
        'creators',
        'publication',
        'series',
        'seriesNumber',
        'genre',
        'publicationDate',
        'language',
        'publisher',
        'description',
        'subjects',
        'classifications',
    ];

    public const PERIODICAL_TYPES = ['magazine', 'journal'];

    public const PUBLICATION_TYPES = [
        'book',
        'comic',
        ...self::PERIODICAL_TYPES,
        'manual',
        'catalogue',
        'other',
    ];

    public const WORKFLOW_STATUSES = [
        '',
        'to-read',
        'reading',
        'finished',
        'reference',
        'paused',
        'abandoned',
        'needs-action',
    ];

    /**
     * @return array<int, string>
     */
    public static function normalizeMultiValueField(mixed $value): array {
        if (is_string($value)) {
            $decoded = null;
            if (str_starts_with(trim($value), '[')) {
                try {
                    $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $decoded = null;
                }
            }
            $parts = is_array($decoded) ? $decoded : (preg_split('/[;\n]+/u', $value) ?: []);
        } elseif (is_array($value)) {
            $parts = $value;
        } else {
            $parts = [];
        }
        $normalized = [];
        foreach ($parts as $part) {
            $entry = trim((string)$part);
            if ($entry !== '') {
                $normalized[mb_strtolower($entry)] = $entry;
            }
        }
        ksort($normalized, SORT_NATURAL | SORT_FLAG_CASE);
        return array_values($normalized);
    }

    public static function jsonEncodeList(array $values): string {
        return json_encode(array_values(self::normalizeMultiValueField($values)), JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<int, string>
     */
    public static function decodeJsonList(mixed $json): array {
        if (!is_string($json) || trim($json) === '') {
            return [];
        }
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return self::normalizeMultiValueField(is_array($decoded) ? $decoded : []);
    }

    /** The source of a scanner candidate can differ from the accepted value's source. */
    public static function scannerFieldSource(string $field, array $sources, array $values, string $fallback = 'scanner'): string {
        $source = (string)($sources[$field] ?? $fallback);
        return $field === 'creators' || str_starts_with($source, 'provider:')
            ? (string)($values['authorsSource'] ?? 'scanner')
            : $source;
    }

    /**
     * @return array<string, string>
     */
    public static function decodeJsonMap(mixed $json): array {
        if (!is_string($json) || trim($json) === '') {
            return [];
        }
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($decoded)) {
            return [];
        }
        $map = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value) || is_bool($value))) {
                $map[$key] = (string)$value;
            }
        }
        return $map;
    }

    public static function normalizePublicationType(string $publicationType): string {
        return in_array($publicationType, self::PUBLICATION_TYPES, true) ? $publicationType : 'other';
    }

    public static function normalizeWorkflowStatus(string $workflowStatus): string {
        $normalized = trim($workflowStatus);
        return in_array($normalized, self::WORKFLOW_STATUSES, true) ? $normalized : '';
    }
}
