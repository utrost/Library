<?php

declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCA\Library\Service\ShelfFieldMerge;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000604Date20261221173000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after = 0;
        do {
            $rows = $this->db->executeQuery(
                "SELECT item_id, generation, status, evidence FROM *PREFIX*library_shelf_sync
                    WHERE item_id > ? AND status IN ('attention', 'pending') AND evidence LIKE ?
                    ORDER BY item_id LIMIT 128",
                [$after, '%"publicationDate":{%'],
            )->fetchAllAssociative();
            foreach ($rows as $row) {
                $after = (int)$row['item_id'];
                $evidence = json_decode($row['evidence'], true);
                $issue = $evidence['issues']['publicationDate'] ?? null;
                if (isset($evidence['intent']) || !in_array($issue['state'] ?? null, ['initial', 'conflict'], true)
                    || empty($issue['catalogue']) || empty($issue['file'])
                    || !ShelfFieldMerge::sameValues('publicationDate', $issue['catalogue'], $issue['file'])) {
                    continue;
                }

                // Reconcile the saved observations without reading, writing or moving any book.
                $evidence['base']['publicationDate'] = [
                    'catalogue' => $issue['catalogue'],
                    'file' => $issue['file'],
                    'state' => 'agree',
                ];
                unset($evidence['issues']['publicationDate'], $evidence['decisions']['publicationDate']);
                $status = $row['status'];
                if ($status === 'attention' && empty($evidence['issues']) && empty($evidence['error'])) {
                    $status = empty($evidence['job']) && empty($evidence['waitingWrite']) ? 'synced' : 'pending';
                }
                $this->db->executeStatement(
                    'UPDATE *PREFIX*library_shelf_sync SET status = ?, evidence = ?
                        WHERE item_id = ? AND generation = ? AND status = ? AND evidence = ?',
                    [$status, json_encode($evidence, JSON_THROW_ON_ERROR), $after, $row['generation'], $row['status'], $row['evidence']],
                );
            }
        } while (count($rows) === 128);
    }
}
