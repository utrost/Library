<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;

final class CatalogueSearch {
    private const PHRASE_COLUMNS = [
        'i.title', 'i.subtitle', 'i.creators', 'i.publication', 'i.publisher',
        'i.description', 'i.subjects_json', 'i.classifications_json', 'i.printed_issue',
        'i.cover_date_label', 'f.cached_path',
    ];

    public static function quotedPhrase(string $query): ?string {
        if (!preg_match('/^(?:"([^"]+)"|“([^”]+)”)$/usD', trim($query), $matches)) return null;
        $phrase = trim($matches[2] ?? $matches[1]);
        return $phrase === '' ? null : $phrase;
    }

    public const SCOPES = ['title', 'author', 'title_description'];

    /** @return list<string> */
    public static function words(string $text): array {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $matches);
        return $matches[0] ?? [];
    }

    public static function requireTitle(IQueryBuilder $qb, string $text, string $provider, bool $quoted): void {
        $terms = $quoted ? [$text] : array_unique(self::words($text));
        if ($terms === []) {
            $qb->andWhere('1 = 0');
            return;
        }
        $fields = [];
        foreach (['i.title', 'i.subtitle'] as $column) {
            $matches = [];
            foreach ($terms as $term) $matches[] = $qb->createFunction(self::wordBoundaryMatch($qb, $column, $term, $provider));
            $fields[] = $qb->expr()->andX(...$matches);
        }
        $qb->andWhere($qb->expr()->orX(...$fields));
    }

    public static function authorContains(IQueryBuilder $qb, string $text): string {
        $pattern = $qb->createNamedParameter(self::likePattern($text));
        return "LOWER(i.creators) LIKE $pattern ESCAPE '!'";
    }

    private static function likePattern(string $query): string {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query)) . '%';
    }

    public static function titleContains(IQueryBuilder $qb, string $query): string {
        $pattern = $qb->createNamedParameter(self::likePattern(self::quotedPhrase($query) ?? $query));
        return "LOWER(i.title) LIKE $pattern ESCAPE '!'";
    }

    public static function requirePhrase(IQueryBuilder $qb, string $phrase, bool $titleDescription, ?string $wholeWordsOn): void {
        $columns = $titleDescription ? ['i.title', 'i.description'] : self::PHRASE_COLUMNS;
        $matches = [];
        foreach ($columns as $column) {
            $pattern = $qb->createNamedParameter(self::likePattern($phrase));
            $literal = $qb->createFunction("LOWER($column) LIKE $pattern ESCAPE '!'");
            $matches[] = $wholeWordsOn === null ? $literal : $qb->expr()->andX(
                $literal, $qb->createFunction(self::wordBoundaryMatch($qb, $column, $phrase, $wholeWordsOn)),
            );
        }
        $qb->andWhere($qb->expr()->orX(...$matches));
    }

    private static function wordBoundaryMatch(IQueryBuilder $qb, string $column, string $phrase, string $provider): string {
        $lower = mb_strtolower($phrase);
        if ($provider === 'sqlite') {
            $literal = strtr($lower, ['[' => '[[]', ']' => '[]]', '*' => '[*]', '?' => '[?]']);
            // SQLite GLOB has no Unicode character classes. Enumerate the word separators
            // while leaving letters in other alphabets inside words.
            $boundary = "] !\"#$%&'()*+,./:;<=>?@[_\\^`{|}~–—‘’“”…、。！？：；（）";
            $boundary = '[' . $boundary . "\t\n\r-]";
            $pattern = $qb->createNamedParameter('*' . $boundary . $literal . $boundary . '*');
            return "(' ' || LOWER($column) || ' ') GLOB $pattern";
        }
        // POSIX character classes also keep accented letters inside words.
        $literal = preg_quote($lower);
        $pattern = $qb->createNamedParameter('(^|[^[:alnum:]])' . $literal . '($|[^[:alnum:]])');
        $operator = $provider === 'postgres' ? '~' : 'REGEXP';
        return "LOWER($column) $operator $pattern";
    }

    public static function titleRank(IQueryBuilder $qb, string $query): string {
        $text = self::quotedPhrase($query) ?? $query;
        $exact = $qb->createNamedParameter(mb_strtolower($text));
        $contains = self::titleContains($qb, $query);
        return "CASE WHEN LOWER(i.title) = $exact THEN 0 WHEN $contains THEN 1 ELSE 2 END";
    }

    public static function matchField(array $item, string $query, bool $titleDescription): string {
        $phrase = self::quotedPhrase($query);
        $text = $phrase ?? $query;
        $fields = ['title' => [$item['title']], 'description' => [$item['description'] ?? '']];
        if (!$titleDescription) {
            $path = (string)($item['cachedPath'] ?? '');
            $fields = [
                'title' => $fields['title'],
                'subtitle' => [$item['subtitle'] ?? ''],
                'author' => [$item['displayCreators'] ?? '', $item['creators'] ?? ''],
                'description' => $fields['description'],
                'subject' => $item['subjects'] ?? [],
                'classification' => $item['classifications'] ?? [],
                'publisher' => [$item['publisher'] ?? ''],
                'series' => [$item['publication'] ?? ''],
                'filename' => [$path === '' ? '' : basename($path)],
                'folder' => [$path === '' ? '' : dirname($path)],
            ];
        }
        $pattern = $phrase === null ? null : '/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/iu';
        foreach ($fields as $field => $values) {
            foreach ($values as $value) {
                $matches = $pattern === null ? mb_stripos($value, $text) !== false : preg_match($pattern, $value) === 1;
                if ($matches) return $field === 'title' ? '' : $field;
            }
        }
        if ($phrase === null && !$titleDescription) {
            $grams = ItemSearchGrams::forText($query);
            if ($grams !== []) {
                foreach ($fields as $field => $values) {
                    foreach ($values as $value) {
                        if (array_diff($grams, ItemSearchGrams::forText($value)) === []) return $field === 'title' ? '' : $field;
                    }
                }
            }
        }
        return 'metadata';
    }
}
