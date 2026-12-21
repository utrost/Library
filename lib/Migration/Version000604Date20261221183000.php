<?php

declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCA\Library\Service\ShelfFieldMerge;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000604Date20261221183000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after = 0;
        do {
            $rows = $this->db->executeQuery(
                "SELECT s.item_id, s.status, s.evidence, s.generation, r.sync_mode
                    FROM *PREFIX*library_shelf_sync s
                    JOIN *PREFIX*library_roots r ON r.id = s.root_id AND r.user_id = s.user_id AND r.sync_epoch = s.epoch
                    WHERE s.item_id > ? AND s.status IN ('attention', 'pending') AND r.enabled = TRUE
                        AND r.sync_mode IN ('import', 'two-way') AND s.evidence LIKE ?
                    ORDER BY s.item_id LIMIT 128",
                [$after, '%"state":"initial"%'],
            )->fetchAllAssociative();
            foreach ($rows as $row) {
                $after = (int)$row['item_id'];
                $evidence = json_decode($row['evidence'], true);
                if (isset($evidence['intent'])) continue;

                $issues = $evidence['issues'] ?? [];
                $automatic = 0;
                foreach ($issues as $field => $issue) {
                    if (($issue['state'] ?? null) !== 'initial' || isset($evidence['decisions'][$field])
                        || !is_array($issue['catalogue'] ?? null) || !is_array($issue['file'] ?? null)
                        || ($issue['catalogue'] !== [] && $issue['file'] !== [])) continue;
                    $action = ShelfFieldMerge::decide(
                        $field, $evidence['base'][$field] ?? null, $issue['catalogue'], $issue['file'], $row['sync_mode'], null,
                    );
                    if (in_array($action, ['import', 'write', 'keep'], true)) ++$automatic;
                }
                if ($automatic === 0) continue;

                // The worker verifies the source again before making any change.
                $status = $automatic === count($issues) && empty($evidence['error']) ? 'pending' : $row['status'];
                $this->db->executeStatement(
                    'UPDATE *PREFIX*library_shelf_sync SET status = ?, due_at = 0, generation = generation + 1
                        WHERE item_id = ? AND generation = ? AND status = ? AND evidence = ?',
                    [$status, $after, $row['generation'], $row['status'], $row['evidence']],
                );
            }
        } while (count($rows) === 128);
    }
}
