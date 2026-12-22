<?php

declare(strict_types=1);

namespace OCA\Library\Service;

final class ValuePresence {
    public const TEXT_COLUMNS = [
        'type' => 'i.publication_type',
        'publisher' => 'i.publisher',
        'publication' => 'i.publication',
        'publicationDate' => 'i.publication_date',
        'language' => 'i.language',
        'description' => 'i.description',
        'format' => 'f.extension',
        'status' => 'f.scan_status',
        'shelf' => 'r.path',
    ];

    public const FLAGS = [
        'manuallyEdited' => 'i.user_edited',
        'needsMetadata' => 'i.needs_metadata',
        'coverReview' => 'i.cover_review',
        'titleFromFilename' => 'i.title_from_filename',
        'weakMetadata' => 'i.weak_metadata',
        'unreviewedImports' => 'i.unreviewed_import',
    ];

    public const PERSONAL_FIELDS = ['workflowStatus', 'starred', 'recentlyOpened'];

    public static function decode(mixed $value): array {
        if (!is_string($value) || $value === '' || strlen($value) > 2048) return [];
        $decoded = json_decode($value, true, 3);
        if (!is_array($decoded)) return [];
        $fields = [...array_keys(self::TEXT_COLUMNS), ...array_keys(self::FLAGS), ...self::PERSONAL_FIELDS,
            'year', 'creator', 'seriesId', 'genreId', 'subject', 'classification', 'tag', 'folder',
            'ocrQuality', 'ocrDispatch', 'scannerConflicts', 'unsupportedContainer', 'markedForDeletion'];
        $modes = array_filter(array_intersect_key($decoded, array_flip($fields)),
            static fn (mixed $mode): bool => in_array($mode, ['missing', 'present'], true));
        ksort($modes);
        return $modes;
    }

    public static function normalize(mixed $value): string {
        $modes = self::decode($value);
        return $modes === [] ? '' : json_encode($modes, JSON_THROW_ON_ERROR);
    }

    public static function scannerMode(array $filters): string {
        if (trim((string)($filters['scannerConflicts'] ?? '')) === '1') return 'present';
        return self::decode($filters['presence'] ?? '')['scannerConflicts'] ?? '';
    }
}
