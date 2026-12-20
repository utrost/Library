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

    public static function authorContains(IQueryBuilder $qb, string $text, string $column = 'i.creators'): string {
        $pattern = $qb->createNamedParameter(self::likePattern($text));
        return "LOWER($column) LIKE $pattern ESCAPE '!'";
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

    public static function titleRank(IQueryBuilder $qb, string $query, string $provider, ?string $names = null): string {
        $text = self::quotedPhrase($query) ?? $query;
        $exact = $qb->createNamedParameter(mb_strtolower($text));
        $contains = self::titleContains($qb, $query);
        $original = match ($provider) {
            'mysql' => 'BINARY LOWER(i.title)',
            'sqlite' => 'LOWER(i.title) COLLATE BINARY',
            default => 'LOWER(i.title)',
        };
        $normalized = $names === null ? '' : " WHEN $names THEN 2";
        return "CASE WHEN $original = $exact THEN 0 WHEN $contains THEN 1$normalized ELSE 3 END";
    }

    private static function visibleFields(array $item, bool $titleDescription): array {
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
        return $fields;
    }

    public static function matchField(array $item, string $query, bool $titleDescription): string {
        $phrase = self::quotedPhrase($query);
        $text = $phrase ?? $query;
        $fields = self::visibleFields($item, $titleDescription);
        $wholeWords = $phrase !== null || (!$titleDescription && self::usesWholeWords($query));
        $matchesTerm = static function (string $value, string $term) use ($wholeWords): bool {
            return $wholeWords
                ? preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/iu', $value) === 1
                : mb_stripos($value, $term) !== false;
        };
        if ($phrase === null && !$titleDescription && ($terms = CatalogueNameIndex::terms($query)) !== []) {
            $title = explode(' ', CatalogueNameIndex::normalize($item['title']));
            $subtitle = explode(' ', CatalogueNameIndex::normalize((string)($item['subtitle'] ?? '')));
            $authors = explode(' ', CatalogueNameIndex::normalize((string)($item['creators'] ?? '')));
            if (!array_diff($terms, $title)) return '';
            if (!array_diff($terms, $subtitle)) return 'subtitle';
            if (!array_diff($terms, $authors)) return 'author';
            $title = array_merge($title, $subtitle);
            if (!array_diff($terms, array_merge($title, $authors)) && array_intersect($terms, $title) && array_intersect($terms, $authors)) {
                return 'title_author';
            }
        }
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

    /** @return list<array{text:string,match:bool}> Visible text only, for safe Vue interpolation. */
    public static function matchExcerpt(array $item, string $query, string $field): array {
        $values = self::visibleFields($item, false)[$field] ?? [];
        if ($field === 'title' || $values === []) return [];
        $phrase = self::quotedPhrase($query);
        $terms = $phrase === null ? self::searchTerms($query) : [$phrase];
        if ($terms === []) return [];
        $escaped = implode('|', array_map(static fn(string $term): string => preg_quote($term, '/'), $terms));
        $pattern = $phrase !== null || self::usesWholeWords($query)
            ? '/((?<![\p{L}\p{N}])(?:' . $escaped . ')(?![\p{L}\p{N}]))/iu'
            : '/(' . $escaped . ')/iu';
        foreach ($values as $visible) {
            $text = $field === 'description'
                ? trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<\/?(?:p|br|div|li)(?:\s[^>]*)?\s*\/?>/iu', ' ', $visible) ?? $visible), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '')
                : $visible;
            if (!preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) continue;
            $matchAt = mb_strlen(substr($text, 0, $match[0][1]));
            $start = max(0, $matchAt - 35);
            $length = max(120, mb_strlen($match[0][0]) + 55);
            if ($length > 240) return [];
            $excerpt = ($start > 0 ? '…' : '') . mb_substr($text, $start, $length)
                . ($start + $length < mb_strlen($text) ? '…' : '');
            $parts = preg_split($pattern, $excerpt, -1, PREG_SPLIT_DELIM_CAPTURE);
            return array_values(array_filter(array_map(static fn(string $part, int $index): array =>
                ['text' => $part, 'match' => $index % 2 === 1], $parts ?: [], array_keys($parts ?: [])),
                static fn(array $part): bool => $part['text'] !== ''));
        }
        return [];
    }

    public static function correctedTitle(array $books, array $terms): string {
        foreach ($books as $book) {
            $words = explode(' ', CatalogueNameIndex::normalize((string)$book['title']));
            $missing = array_values(array_diff($terms, $words));
            if (count($missing) !== 1 || strlen($missing[0]) < 4) continue;
            foreach (array_diff($words, $terms) as $word) {
                if (self::oneTypo($missing[0], $word)) return (string)$book['title'];
            }
        }
        return '';
    }

    private static function oneTypo(string $typed, string $word): bool {
        if (!ctype_alnum($typed . $word) || abs(strlen($typed) - strlen($word)) > 1) return false;
        if (levenshtein($typed, $word) === 1) return true;
        if (strlen($typed) !== strlen($word)) return false;
        $different = [];
        for ($i = 0; $i < strlen($typed); $i++) {
            if ($typed[$i] !== $word[$i]) $different[] = $i;
        }
        if (count($different) !== 2 || $different[1] !== $different[0] + 1) return false;
        [$first, $second] = $different;
        return $typed[$first] === $word[$second] && $typed[$second] === $word[$first];
    }

}
