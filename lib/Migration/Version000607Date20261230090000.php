<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\{IConfig,IDBConnection};
use OCP\Migration\{IOutput,SimpleMigrationStep};

final class Version000607Date20261230090000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db,private IConfig $config) {}
    public function changeSchema(IOutput $output,Closure $schemaClosure,array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        $roots=$schema->getTable('library_roots');
        if ($roots->hasColumn('shelf_edit_write')) return null;
        $roots->addColumn('shelf_edit_write','integer',['notnull'=>false]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output,Closure $schemaClosure,array $options): void {
        $this->db->beginTransaction();
        try {
            $users=$this->db->executeQuery('SELECT DISTINCT user_id FROM *PREFIX*library_roots WHERE shelf_edit_write IS NULL')->fetchFirstColumn();
            foreach ($users as $uid) {
                $write=$this->config->getUserValue($uid,'library','sync_manual_edits','0')==='1';
                $schedule=$this->db->executeQuery('SELECT interval_seconds,next_run_at FROM *PREFIX*library_scan_schedule WHERE user_id=?',[$uid])->fetchAssociative();
                $interval=(int)($schedule['interval_seconds'] ?? 0);
                $due=$interval ? ((int)($schedule['next_run_at'] ?? 0) ?: time()+$interval) : 0;
                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=CASE WHEN scan_interval IS NULL AND scan_due_at=0 THEN ? ELSE scan_due_at END,
                    scan_interval=COALESCE(scan_interval,?),shelf_edit_write=? WHERE user_id=? AND shelf_edit_write IS NULL',[$due,$interval,(int)$write,$uid]);
            }
            $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET interval_seconds=0,next_run_at=0 WHERE interval_seconds<>0 OR next_run_at<>0');
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }
}
