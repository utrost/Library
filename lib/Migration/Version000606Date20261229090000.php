<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCA\Library\Service\ShelfAttention;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\{IOutput,SimpleMigrationStep};

final class Version000606Date20261229090000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        $roots=$schema->getTable('library_roots');
        $sync=$schema->getTable('library_shelf_sync');
        if (!$roots->hasColumn('conflict_policy')) $roots->addColumn('conflict_policy','string',['length'=>16,'default'=>'review','notnull'=>true]);
        if (!$sync->hasColumn('attention_group')) $sync->addColumn('attention_group','string',['length'=>16,'default'=>'blocked','notnull'=>true]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after=0;
        do {
            $rows=$this->db->executeQuery("SELECT item_id,evidence,generation FROM *PREFIX*library_shelf_sync
                WHERE item_id>? AND status='attention' ORDER BY item_id LIMIT 128",[$after])->fetchAllAssociative();
            foreach ($rows as $row) {
                $after=(int)$row['item_id'];
                $group=ShelfAttention::group(json_decode($row['evidence'] ?? '{}',true) ?: []);
                $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET attention_group=?
                    WHERE item_id=? AND status='attention' AND generation=? AND evidence=?",
                    [$group,$after,$row['generation'],$row['evidence']]);
            }
        } while (count($rows)===128);
    }
}
