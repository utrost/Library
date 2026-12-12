<?php
declare(strict_types=1);
namespace OCA\Library\Migration;
use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000500Date20261211190000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        if (!$schema->hasTable('library_file_sync')) {
            $t=$schema->createTable('library_file_sync');
            foreach (['id'=>32,'user_id'=>64,'phase'=>16] as $k=>$len) $t->addColumn($k,'string',['length'=>$len]);
            $t->addColumn('created_at','bigint');
            $t->addColumn('paused','smallint',['default'=>0]);
            $t->addColumn('reason','string',['length'=>64,'default'=>'']);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['user_id','created_at'],'lib_fsync_owner');
            $t->addIndex(['paused','phase','created_at'],'lib_fsync_work');
        }
        if (!$schema->hasTable('library_file_sync_rows')) {
            $t=$schema->createTable('library_file_sync_rows');
            $t->addColumn('run_id','string',['length'=>32]);
            $t->addColumn('item_id','bigint');
            $t->addColumn('status','string',['length'=>24]);
            $t->addColumn('payload','text');
            $t->setPrimaryKey(['run_id','item_id']);
            $t->addIndex(['run_id','status','item_id'],'lib_fsync_rows');
        }
        $jobs=$schema->getTable('library_writeback_jobs');
        if (!$jobs->hasColumn('retained_bytes')) $jobs->addColumn('retained_bytes','bigint',['notnull'=>false]);
        $rows=$schema->getTable('library_file_sync_rows');
        foreach (['backup_bytes','stage_bytes'] as $name) {
            if (!$rows->hasColumn($name)) $rows->addColumn($name,'bigint',['default'=>0]);
        }
        if (!$jobs->hasColumn('sync_run_id')) $jobs->addColumn('sync_run_id','string',['length'=>32,'notnull'=>false]);
        return $schema;
    }
}
