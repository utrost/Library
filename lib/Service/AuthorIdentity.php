<?php
declare(strict_types=1);
namespace OCA\Library\Service;

/** Version 1 compares NFC, whitespace and case only; original credits remain untouched. */
final class AuthorIdentity {
    public const VERSION = 1;

    public static function name(string $credit, bool $inverted = false): array {
        AuthorNames::normalize([$credit]);
        // Do not produce installation-dependent comparison keys without Unicode support.
        if (!class_exists(\Normalizer::class)) throw new \RuntimeException('author_unicode_normalizer_unavailable');
        $name = \Normalizer::normalize($credit, \Normalizer::FORM_C);
        if ($name === false) throw new \InvalidArgumentException('invalid_author_unicode');
        $name = trim(preg_replace('/[\p{Z}\s]+/u', ' ', $name));
        if ($name === '') throw new \InvalidArgumentException('invalid_author_name');
        $display = $name;
        $given = $family = null;
        if ($inverted && substr_count($name, ',') === 1) {
            [$family, $given] = array_map('trim', explode(',', $name, 2));
            if ($given !== '' && $family !== '') $display = $given . ' ' . $family;
            else $given = $family = null;
        }
        return [
            'display_name' => $display, 'sort_name' => $name,
            'given_name' => $given, 'family_name' => $family,
            'comparison_key' => hash('sha256', 'author-v1:' . mb_convert_case($display, MB_CASE_FOLD, 'UTF-8')),
            'normalization_version' => self::VERSION,
        ];
    }

    /** Apply creation defaults only after identity matching. Explicit file-as data takes precedence. */
    public static function forCreation(array $identity, string $displaySource, ?string $fileAs = null): array {
        $display = $identity['display_name'];
        $sort = $fileAs ?? self::defaultSortName($display);
        $sortSource = $fileAs !== null ? 'file-as' : $displaySource;
        if ($sortSource === 'credit' && $sort !== $display) $sortSource = 'inferred';
        $identity['sort_name'] = $sort;
        $identity['field_sources'] = json_encode(['display_name' => $displaySource, 'sort_name' => $sortSource], JSON_THROW_ON_ERROR);
        return $identity;
    }

    /** A display-order credit alone supports two names or intervening initials. */
    private static function defaultSortName(string $display): string {
        $parts = explode(' ', $display);
        if (count($parts) < 2 || str_contains($display, ',')) return $display;

        static $rules;
        $rules ??= json_decode(file_get_contents(__DIR__ . '/author-name-rules.json'), true, flags: JSON_THROW_ON_ERROR);
        $word = '~' . $rules['word'] . '~uD';
        $initial = '~' . $rules['initial'] . '~uD';
        foreach ($parts as $part) {
            if (in_array(mb_strtolower(str_replace('.', '', $part), 'UTF-8'), $rules['excludedWords'], true)) return $display;
        }
        $family = array_pop($parts);
        if (!preg_match($word, $family) || preg_match('~^\p{L}$~uD', $family)) return $display;
        if (!preg_match($word, $parts[0]) && !preg_match($initial, $parts[0])) return $display;
        foreach (array_slice($parts, 1) as $middle) {
            if (!preg_match($initial, $middle)) return $display;
        }
        $sort = $family . ', ' . implode(' ', $parts);
        return mb_strlen($sort, 'UTF-8') <= 255 ? $sort : $display;
    }
}
