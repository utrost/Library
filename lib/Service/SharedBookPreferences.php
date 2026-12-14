<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;

final class SharedBookPreferences {
    public function __construct(private IDBConnection $db) {}

    /** @param list<int> $items */
    public function forItems(string $recipient, array $items): array {
        if ($items === []) return [];
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('item_id', 'starred', 'workflow_status', 'last_opened_at')
            ->from('library_shared_preferences')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($recipient)))
            ->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($items, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
            ->executeQuery();
        try { return array_column($result->fetchAllAssociative(), null, 'item_id'); }
        finally { $result->closeCursor(); }
    }

    /** Caller holds a valid grant for this exact publication. Update only the requested field. */
    public function save(string $recipient, int $item, string $field, bool|int|string $value): void {
        if (!in_array($field, ['starred', 'workflow_status', 'last_opened_at'], true)) {
            throw new \InvalidArgumentException('invalid_preference');
        }
        $this->db->insertIgnoreConflict('library_shared_preferences', ['user_id' => $recipient, 'item_id' => $item]);
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_shared_preferences')->set($field, $qb->createNamedParameter($field === 'starred' ? (bool)$value : $value, match ($field) {
            'workflow_status' => \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR,
            'starred' => \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL,
            default => \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT,
        }))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($recipient)))
            ->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($item)))
            ->executeStatement();
    }
}
