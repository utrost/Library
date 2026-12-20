<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000603Date20261220080000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $roots = $schema->getTable('library_roots');
        if (!$roots->hasColumn('sync_mode')) {
            $roots->addColumn('sync_mode', 'string', ['length'=>16, 'default'=>'legacy']);
            $roots->addColumn('sync_layout', 'string', ['length'=>20, 'default'=>'keep']);
            $roots->addColumn('sync_epoch', 'integer', ['default'=>0]);
            $roots->addColumn('sync_cursor', 'bigint', ['default'=>0]);
        }
        if (!$roots->hasColumn('sync_plan')) $roots->addColumn('sync_plan','text',['notnull'=>false]);
        $files=$schema->getTable('library_files');
        if (!$files->hasIndex('lib_shelf_sync_cursor')) $files->addIndex(['root_id','id'],'lib_shelf_sync_cursor');
        if (!$schema->hasTable('library_shelf_sync')) {
            $t = $schema->createTable('library_shelf_sync');
            foreach (['item_id','root_id'] as $name) $t->addColumn($name, 'bigint');
            $t->addColumn('user_id', 'string', ['length'=>64]);
            foreach (['epoch','due_at','generation','last_ok','attempts','imports','writes','moves'] as $name) $t->addColumn($name, 'integer', ['default'=>0]);
            $t->addColumn('status', 'string', ['length'=>16, 'default'=>'pending']);
            $t->addColumn('local_only', 'text', ['notnull'=>false]);
            $t->addColumn('evidence', 'text', ['notnull'=>false]);
            $t->setPrimaryKey(['item_id']);
            $t->addIndex(['due_at','item_id'], 'lib_shelf_sync_work');
            $t->addIndex(['root_id','epoch','status','item_id'], 'lib_shelf_sync_view');
        }
        return $schema;
    }
}
