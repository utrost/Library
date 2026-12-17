<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/** MariaDB and MySQL retain token positions in the native full-text index. */
final class CataloguePhraseIndex {
    private const FIELDS = [
        'title', 'subtitle', 'creators', 'publication', 'publisher', 'description',
        'subjects_json', 'classifications_json', 'printed_issue', 'cover_date_label', 'cached_path',
    ];

    public function __construct(private IDBConnection $db, private IConfig $config, private ILockingProvider $locks) {}

    private static function encode(string $text): string {
        return implode(' ', array_map(
            // Fixed-length tokens also index short words and ordinary stopwords.
            static fn(string $word): string => 't' . substr(hash('sha256', $word), 0, 10),
            CatalogueSearch::words($text),
        ));
    }

    private function document(array $row): string {
        $fields = [];
        foreach (self::FIELDS as $field) $fields[] = self::encode((string)($row[$field] ?? ''));
        return implode(' libraryfieldbreak ', $fields);
    }

    public function replace(string $userId, int $itemId, array $row): void {
        if ($this->db->getDatabaseProvider() !== 'mysql') return;
        $this->db->executeStatement(
            'INSERT INTO *PREFIX*library_phrase_docs (item_id,user_id,tokens) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),tokens=VALUES(tokens)',
            [$itemId, $userId, $this->document($row)],
        );
    }

    public function candidates(IQueryBuilder $qb, string $userId, string $phrase, bool $adjacent = true): ?string {
        if ($this->db->getDatabaseProvider() !== 'mysql' || $this->config->getAppValue('library', 'phrase_index_ready', '0') !== '1') return null;
        $encoded = self::encode($phrase);
        if ($encoded === '') return null;
        $user = $qb->createNamedParameter($userId);
        $terms = $qb->createNamedParameter($adjacent ? '"' . $encoded . '"' : '+' . str_replace(' ', ' +', $encoded));
        return "SELECT item_id FROM *PREFIX*library_phrase_docs
                WHERE user_id=$user AND MATCH(tokens) AGAINST ($terms IN BOOLEAN MODE)";
    }

    /** Match all terms regardless of their positions, for unquoted searches. */
    public function wordMatchPredicate(IQueryBuilder $qb, string $userId, string $query): ?string {
        $lookup = $this->db->getQueryBuilder();
        $match = $this->candidates($lookup, $userId, $query, false);
        if ($match === null) return null;
        $limit = 4000;
        $result = $this->db->executeQuery($match . ' LIMIT ' . ($limit + 1), $lookup->getParameters(), $lookup->getParameterTypes());
        try { $ids = array_map('intval', $result->fetchFirstColumn()); }
        finally { $result->closeCursor(); }
        if ($ids === []) return '1=0';
        if (count($ids) <= $limit) {
            return 'i.id IN (' . $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY) . ')';
        }
        // Keep the full-text lookup independent when names are an alternative match.
        $all = $this->candidates($qb, $userId, $query, false);
        return "i.id IN (SELECT item_id FROM ($all GROUP BY item_id) phrase_matches)";
    }

    /** Backfill without reading files. Concurrent writers always replace the document. */
    public function backfill(int $limit = 250): int {
        if ($this->db->getDatabaseProvider() !== 'mysql' || $this->config->getAppValue('library', 'phrase_index_ready', '0') === '1') return 0;
        $lock = 'library:phrase-index';
        try { $this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE); }
        catch (LockedException) { return 0; }
        try {
            $cursor = (int)$this->config->getAppValue('library', 'phrase_index_cursor', '0');
            $result = $this->db->executeQuery(
                'SELECT i.id,i.user_id,i.title,i.subtitle,i.creators,i.publication,i.publisher,i.description,
                        i.subjects_json,i.classifications_json,i.printed_issue,i.cover_date_label,f.cached_path
                   FROM *PREFIX*library_items i
                   LEFT JOIN *PREFIX*library_files f ON f.id=i.library_file_id
                  WHERE i.id>? ORDER BY i.id LIMIT ' . max(1, min(500, $limit)), [$cursor],
            );
            try { $rows = $result->fetchAllAssociative(); }
            finally { $result->closeCursor(); }
            if ($rows === []) {
                $this->config->setAppValue('library', 'phrase_index_ready', '1');
                return 0;
            }
            // Small writes keep rows containing long descriptions below max_allowed_packet.
            foreach (array_chunk($rows, 25) as $chunk) {
                $values = $params = [];
                foreach ($chunk as $row) {
                    $values[] = 'SELECT ? AS item_id, ? AS tokens';
                    array_push($params, (int)$row['id'], $this->document($row));
                }
                $this->db->executeStatement(
                    'INSERT INTO *PREFIX*library_phrase_docs (item_id,user_id,tokens)
                     SELECT i.id,i.user_id,d.tokens FROM (' . implode(' UNION ALL ', $values) . ') d
                     INNER JOIN *PREFIX*library_items i ON i.id=d.item_id
                     ON DUPLICATE KEY UPDATE item_id=VALUES(item_id)', $params,
                );
            }
            $this->config->setAppValue('library', 'phrase_index_cursor', (string)$rows[array_key_last($rows)]['id']);
            return count($rows);
        } finally {
            $this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }
}
