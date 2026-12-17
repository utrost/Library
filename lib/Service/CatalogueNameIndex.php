<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/** Indexes normalized titles and author credits independently of descriptions. */
final class CatalogueNameIndex {
    public function __construct(private IDBConnection $db, private IConfig $config, private ILockingProvider $locks) {}

    public static function normalize(string $text): string {
        $text = mb_strtolower($text);
        $text = \Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text;
        $text = preg_replace("/(\\p{Latin})\\p{M}+|['’ʼ]/u", '$1', $text) ?? $text;
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text) ?? '');
    }

    /** @return list<string> */
    public static function terms(string $query): array {
        if (mb_strlen($query) > 255 || !preg_match('/^[\p{L}\p{M}\p{N}\s\'’ʼ\p{Pd}]+$/uD', $query)) return [];
        $key = self::normalize($query);
        return $key === '' ? [] : array_values(array_unique(explode(' ', $key)));
    }

    private static function token(string $word): string {
        return 't' . substr(hash('sha256', $word), 0, 10);
    }

    private static function fields(array $row): array {
        $names = array_map(static fn(string $field): string => self::normalize((string)($row[$field] ?? '')), ['title', 'subtitle', 'creators']);
        $words = array_unique(explode(' ', implode(' ', $names)));
        $tokens = implode(' ', array_map(self::token(...), array_filter($words, 'strlen')));
        return [...array_map(static fn(string $name): string => ' ' . $name . ' ', $names), $tokens];
    }

    public function ready(): bool {
        return $this->config->getAppValue('library', 'name_search_ready', '0') === '1';
    }

    public function replace(string $userId, int $itemId, array $row): void {
        $update = $this->db->getDatabaseProvider() === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),title_key=VALUES(title_key),subtitle_key=VALUES(subtitle_key),author_key=VALUES(author_key),tokens=VALUES(tokens)'
            : 'ON CONFLICT (item_id) DO UPDATE SET user_id=excluded.user_id,title_key=excluded.title_key,subtitle_key=excluded.subtitle_key,author_key=excluded.author_key,tokens=excluded.tokens';
        $this->db->executeStatement(
            'INSERT INTO *PREFIX*library_name_search (item_id,user_id,title_key,subtitle_key,author_key,tokens) VALUES (?,?,?,?,?,?) ' . $update,
            [$itemId, $userId, ...self::fields($row)],
        );
    }

    /** Build the same verified name match for catalogue pages, totals and ranking. */
    public function matchingIds(IQueryBuilder $qb, string $userId, string $query, string $scope = ''): ?string {
        if (!$this->ready() || ($terms = self::terms($query)) === []) return null;
        $user = $qb->createNamedParameter($userId);
        $predicates = [];
        $columns = match ($scope) {
            'title' => ['title_key', 'subtitle_key'],
            'author' => ['author_key'],
            default => ['title_key', 'subtitle_key', 'author_key'],
        };
        $byColumn = [];
        foreach ($terms as $term) {
            $parameter = $qb->createNamedParameter('% ' . $term . ' %');
            $match = [];
            foreach ($columns as $column) {
                $condition = "$column LIKE $parameter";
                $match[] = $condition;
                $byColumn[$column][] = $condition;
            }
            $predicates[] = '(' . implode(' OR ', $match) . ')';
        }
        $verified = $scope === 'title'
            ? '(' . implode(' OR ', array_map(static fn(array $parts): string => '(' . implode(' AND ', $parts) . ')', $byColumn)) . ')'
            : implode(' AND ', $predicates);
        $sql = "SELECT item_id FROM *PREFIX*library_name_search WHERE user_id=$user AND $verified";
        if ($this->db->getDatabaseProvider() === 'mysql') {
            $tokens = $qb->createNamedParameter('+' . implode(' +', array_map(self::token(...), $terms)));
            $sql .= " AND MATCH(tokens) AGAINST ($tokens IN BOOLEAN MODE)";
        }
        return $sql;
    }

    public function matchingPredicate(IQueryBuilder $qb, string $userId, string $query, string $scope): ?string {
        $lookup = $this->db->getQueryBuilder();
        $match = $this->matchingIds($lookup, $userId, $query, $scope);
        if ($match === null) return null;
        $limit = $this->db->getDatabaseProvider() === 'mysql' ? 2000 : 500;
        $result = $this->db->executeQuery($match . ' LIMIT ' . ($limit + 1), $lookup->getParameters(), $lookup->getParameterTypes());
        try { $ids = array_map('intval', $result->fetchFirstColumn()); }
        finally { $result->closeCursor(); }
        if ($ids === []) return '1=0';
        if (count($ids) <= $limit) {
            // Inline narrow matches before combining them with text predicates.
            return 'i.id IN (' . $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY) . ')';
        }
        // Grouping keeps the full-text search independent of the outer lookup.
        $all = $this->matchingIds($qb, $userId, $query, $scope);
        return "i.id IN (SELECT item_id FROM ($all GROUP BY item_id) name_matches)";
    }

    public function backfill(int $limit = 250): int {
        if ($this->ready()) return 0;
        $lock = 'library:name-search';
        try { $this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE); }
        catch (LockedException) { return 0; }
        try {
            $cursor = (int)$this->config->getAppValue('library', 'name_search_cursor', '0');
            $result = $this->db->executeQuery(
                'SELECT id,title,subtitle,creators FROM *PREFIX*library_items WHERE id>? ORDER BY id LIMIT ' . max(1, min(500, $limit)), [$cursor],
            );
            try { $rows = $result->fetchAllAssociative(); }
            finally { $result->closeCursor(); }
            if ($rows === []) {
                $this->config->setAppValue('library', 'name_search_ready', '1');
                return 0;
            }
            $ignore = $this->db->getDatabaseProvider() === 'mysql'
                ? 'ON DUPLICATE KEY UPDATE item_id=VALUES(item_id)' : 'ON CONFLICT (item_id) DO NOTHING';
            $idType = $this->db->getDatabaseProvider() === 'mysql' ? 'SIGNED' : 'INTEGER';
            foreach (array_chunk($rows, 50) as $chunk) {
                $values = $params = [];
                foreach ($chunk as $row) {
                    $values[] = "SELECT CAST(? AS $idType) AS item_id, ? AS title_key, ? AS subtitle_key, ? AS author_key, ? AS tokens";
                    array_push($params, (int)$row['id'], ...self::fields($row));
                }
                $this->db->executeStatement(
                    'INSERT INTO *PREFIX*library_name_search (item_id,user_id,title_key,subtitle_key,author_key,tokens)
                     SELECT i.id,i.user_id,d.title_key,d.subtitle_key,d.author_key,d.tokens FROM (' . implode(' UNION ALL ', $values) . ') d
                     INNER JOIN *PREFIX*library_items i ON i.id=d.item_id WHERE 1=1 ' . $ignore, $params,
                );
            }
            $this->config->setAppValue('library', 'name_search_cursor', (string)$rows[array_key_last($rows)]['id']);
            return count($rows);
        } finally {
            $this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }
}
