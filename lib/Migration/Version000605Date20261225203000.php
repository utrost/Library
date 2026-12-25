<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCA\Library\Service\ShelfFieldMerge;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, SimpleMigrationStep};

/** Have the normal worker verify retained formatting-only reviews against the live files. */
final class Version000605Date20261225203000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after = 0;
        do {
            $rows = $this->db->executeQuery("SELECT item_id,generation,evidence FROM *PREFIX*library_shelf_sync
                WHERE item_id>? AND status='attention' ORDER BY item_id LIMIT 128", [$after])->fetchAllAssociative();
            foreach ($rows as $row) {
                $after = (int)$row['item_id'];
                $evidence = json_decode($row['evidence'] ?? '{}', true);
                if (isset($evidence['intent'])) continue;
                foreach (['identifiers','description'] as $field) {
                    $issue = $evidence['issues'][$field] ?? [];
                    if (!in_array($issue['state'] ?? '', ['initial','conflict','unrepresentable_field'], true)
                        || !isset($issue['catalogue'], $issue['file'])
                        || !ShelfFieldMerge::sameValues($field, $issue['catalogue'], $issue['file'])) continue;
                    // Newly discovered work has due_at=0. Check these old observations first.
                    $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET due_at=-1
                        WHERE item_id=? AND generation=? AND status='attention' AND evidence=?",
                        [$after,$row['generation'],$row['evidence']]);
                    break;
                }
            }
        } while (count($rows) === 128);
    }
}
