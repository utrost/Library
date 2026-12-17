<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;

final class CatalogueSearch {
    private const SEARCH_COLUMNS = [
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

    public static function usesWholeWords(string $query): bool {
        return preg_match('/^[\p{L}\p{N}]+(?:\s+[\p{L}\p{N}]+)+$/uD', $query) === 1;
    }

    /** Unquoted terms can match separate fields, but every term must occur in full. */
    public static function textMatches(IQueryBuilder $qb, string $query, ?string $wholeWordsOn): ICompositeExpression {
        $required = [];
        foreach (self::searchTerms($query) as $term) {
            if ($wholeWordsOn !== null) {
                $matches = array_map(static fn(string $column) =>
                    $qb->createFunction(self::wordBoundaryMatch($qb, $column, $term, $wholeWordsOn)), self::SEARCH_COLUMNS);
            } else {
                $parameter = $qb->createNamedParameter(self::likePattern($term));
                $matches = array_map(static fn(string $column) => $qb->createFunction("LOWER($column) LIKE $parameter ESCAPE '!'"), self::SEARCH_COLUMNS);
                $matches[] = $qb->createFunction("EXISTS (
                    SELECT 1 FROM *PREFIX*library_item_identifiers text_identifier
                    WHERE text_identifier.item_id=i.id AND text_identifier.user_id=i.user_id
                      AND (LOWER(text_identifier.display_value) LIKE $parameter ESCAPE '!'
                        OR LOWER(text_identifier.normalized_value) LIKE $parameter ESCAPE '!')
                )");
            }
            $required[] = $qb->expr()->orX(...$matches);
        }
        return $qb->expr()->andX(...$required);
    }

    /** @return list<string> */
    private static function searchTerms(string $query): array {
        return array_values(array_unique(preg_split('/\s+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [$query]));
    }

    public static function titleContains(IQueryBuilder $qb, string $query): string {
        $pattern = $qb->createNamedParameter(self::likePattern(self::quotedPhrase($query) ?? $query));
        return "LOWER(i.title) LIKE $pattern ESCAPE '!'";
    }

    public static function requirePhrase(IQueryBuilder $qb, string $phrase, bool $titleDescription, ?string $wholeWordsOn): void {
        $columns = $titleDescription ? ['i.title', 'i.description'] : self::SEARCH_COLUMNS;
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
        $wholeWords = $phrase !== null || (!$titleDescription && self::usesWholeWords($query));
        $matchesTerm = static function (string $value, string $term) use ($wholeWords): bool {
            return $wholeWords
                ? preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/iu', $value) === 1
                : mb_stripos($value, $term) !== false;
        };
        // Prefer an actual phrase match when several fields contain the individual words.
        foreach ($fields as $field => $values) {
            foreach ($values as $value) {
                if ($matchesTerm($value, $text)) return $field === 'title' ? '' : $field;
            }
        }
        if ($phrase === null && !$titleDescription) {
            $terms = self::searchTerms($query);
            if (count($terms) > 1) {
                foreach ($fields as $field => $values) {
                    foreach ($values as $value) {
                        $matches = array_filter($terms, static fn(string $term): bool => $matchesTerm($value, $term));
                        if (count($matches) === count($terms)) return $field === 'title' ? '' : $field;
                    }
                }
            }
        }
        return 'metadata';
    }
}
