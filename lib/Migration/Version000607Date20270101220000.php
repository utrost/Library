<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCA\Library\Service\ShelfFieldMerge;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, SimpleMigrationStep};

/** Recheck parked genre reviews using current metadata and the normal worker. */
final class Version000607Date20270101220000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after = 0;
        $parked = "status='attention' AND attention_group='decision' AND due_at=-1";
        do {
            $rows = $this->db->executeQuery("SELECT item_id,epoch,generation,evidence FROM *PREFIX*library_shelf_sync
                WHERE item_id>? AND $parked ORDER BY item_id LIMIT 128", [$after])->fetchAllAssociative();
            foreach ($rows as $row) {
                $after = (int)$row['item_id'];
                $evidence = json_decode($row['evidence'] ?? '{}', true);
                $issue = $evidence['issues']['genres'] ?? [];
                if (isset($evidence['intent']) || isset($evidence['decisions']['genres'])
                    || ($issue['state'] ?? '') !== 'initial'
                    || !is_array($issue['file'] ?? null) || !is_array($issue['catalogue'] ?? null)
                    || !ShelfFieldMerge::sameValues('genres', $issue['file'], $issue['catalogue'])) continue;

                $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET due_at=1
                    WHERE item_id=? AND epoch=? AND generation=? AND evidence=? AND $parked",
                    [$after, $row['epoch'], $row['generation'], $row['evidence']]);
            }
        } while (count($rows) === 128);
    }
}
