<?php
declare(strict_types=1);

namespace OCA\Library\Service;

/** Complete a partial edit against the locked item and identify explicitly changed fields. */
final class PreparedItemEdit {
    private function __construct(
        public readonly array $metadata,
        public readonly string $publicationType,
        public readonly string $title,
        public readonly array $changedFields,
    ) {}

    public static function from(array $metadata, array $existing, array $issueFields, bool $explicitAuthors): self {
        // Import and API callers may submit only the fields they changed.
        $submittedFields = array_fill_keys(array_keys($metadata), true);
        foreach ([...ItemMetadata::PUBLICATION_FIELDS, ...$issueFields] as $field) {
            if (!array_key_exists($field, $metadata)) $metadata[$field] = $existing[$field] ?? null;
        }
        if (!array_key_exists('personalRating', $metadata)) $metadata['personalRating'] = $existing['personalRating'];
        $authors = array_key_exists('authors', $metadata)
            ? AuthorNames::normalize($metadata['authors'])
            : ((string)($metadata['creators'] ?? '') === ($existing['creators'] ?? '')
                ? ($existing['authors'] ?? []) : AuthorNames::fromText($metadata['creators'] ?? null, true));
        $metadata['authors'] = $authors;
        if ($explicitAuthors && ($authors !== ($existing['authors'] ?? []) || (string)($metadata['creators'] ?? '') !== ($existing['creators'] ?? ''))) $metadata['creators'] = implode('; ', $authors);
        self::validateCoverRange($metadata);
        $publicationType = ItemMetadata::normalizePublicationType((string)($metadata['publicationType'] ?? 'other'));
        $title = trim((string)($metadata['title'] ?? '')) ?: 'Untitled publication';
        $changedFields = [];
        foreach ([...ItemMetadata::PUBLICATION_FIELDS, ...$issueFields] as $field) {
            if (!isset($submittedFields[$field]) && !($field === 'creators' && $explicitAuthors)) continue;
            if ($field === 'subjects' || $field === 'classifications') {
                if (ItemMetadata::normalizeMultiValueField($metadata[$field]) !== ($existing[$field] ?? [])) $changedFields[] = $field;
                continue;
            }
            $nextValue = $field === 'publicationType' ? $publicationType : ($field === 'title' ? $title : trim((string)($metadata[$field] ?? '')));
            if ($nextValue !== trim((string)($existing[$field] ?? '')) || ($field === 'creators' && $authors !== ($existing['authors'] ?? []))) $changedFields[] = $field;
        }
        return new self($metadata, $publicationType, $title, $changedFields);
    }

    private static function validateCoverRange(array $metadata): void {
        $start = (string)($metadata['publicationDate'] ?? '');
        $end = (string)($metadata['coverDateEnd'] ?? '');
        if ($end !== '' && (!\OCA\Library\Metadata\MagazineIssue::validDate($end) || $start === '' || $end < $start)) {
            throw new \InvalidArgumentException('Invalid cover date range');
        }
    }
}
