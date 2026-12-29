<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;

final class ShelfWorkQueue {
    public function __construct(private IDBConnection $db) {}

    private function eligible(): string {
        return "SELECT s.user_id,s.item_id FROM *PREFIX*library_shelf_sync s
            JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.user_id AND r.sync_epoch=s.epoch
            JOIN *PREFIX*library_items i ON i.id=s.item_id AND i.user_id=s.user_id
            JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.root_id=s.root_id AND f.user_id=s.user_id
            WHERE r.enabled=TRUE AND (s.status<>'attention' OR s.attention_group<>'mount') AND (r.sync_mode NOT IN ('legacy','books-legacy') OR r.filing_rule<>0)";
    }

    public function hasImmediate(): bool {
        return $this->db->executeQuery($this->eligible().' AND s.due_at=0 LIMIT 1')->fetchOne()!==false;
    }

    /** Reserve half of a normal batch for scheduled follow-ups, lending unused slots to either queue. */
    public function due(int $limit, int $now): array {
        $limit = max(1, min(100, $limit));
        $eligible = $this->eligible();
        $scheduled = $this->db->executeQuery(
            "$eligible AND s.due_at>0 AND s.due_at<=? ORDER BY s.due_at,s.item_id LIMIT $limit", [$now]
        )->fetchAllAssociative();
        $reserved = min(count($scheduled), intdiv($limit, 2));
        $immediateLimit = $limit - $reserved;
        $immediate = $this->db->executeQuery(
            "$eligible AND s.due_at=0 ORDER BY s.item_id LIMIT $immediateLimit"
        )->fetchAllAssociative();
        // An edit between reads can move a scheduled book into the immediate queue.
        $unique = array_column(array_merge(array_slice($scheduled, 0, $reserved), $immediate, $scheduled), null, 'item_id');
        return array_slice(array_values($unique), 0, $limit);
    }
}
