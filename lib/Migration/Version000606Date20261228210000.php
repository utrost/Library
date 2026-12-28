<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000606Date20261228210000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $shelf = $schema->getTable('library_shelf_sync');
        if ($shelf->hasColumn('filing_job')) return null;
        $shelf->addColumn('filing_job', 'string', ['length'=>32, 'notnull'=>false]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after = 0;
        do {
            $rows = $this->db->executeQuery("SELECT item_id,filing_run,evidence FROM *PREFIX*library_shelf_sync
                WHERE item_id>? AND filing_run IS NOT NULL AND filing_state='pending'
                    AND filing_job IS NULL AND evidence LIKE ? ORDER BY item_id LIMIT 128", [$after,'%"job":%']
            )->fetchAllAssociative();
            $this->db->beginTransaction();
            try {
                foreach ($rows as $row) {
                    $after = (int)$row['item_id'];
                    $job = json_decode($row['evidence'], true)['job'] ?? null;
                    if (!is_string($job) || !preg_match('/^[a-f0-9]{32}$/D', $job)) continue;
                    $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET filing_job=?
                        WHERE item_id=? AND filing_run=? AND filing_state='pending' AND filing_job IS NULL AND evidence=?",
                        [$job,$after,$row['filing_run'],$row['evidence']]);
                }
                $this->db->commit();
            } catch (\Throwable $error) {
                $this->db->rollBack();
                throw $error;
            }
        } while (count($rows) === 128);
    }
}
