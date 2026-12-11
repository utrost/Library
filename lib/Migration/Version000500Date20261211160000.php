<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000500Date20261211160000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('library_naming_runs')) {
            $t = $schema->createTable('library_naming_runs');
            foreach (['id'=>32, 'user_id'=>64, 'status'=>16] as $name=>$length) {
                $t->addColumn($name, 'string', ['length'=>$length]);
            }
            $t->addColumn('spec', 'text');
            $t->addColumn('enabled', 'smallint', ['default'=>0]);
            $t->addColumn('created_at', 'bigint');
            $t->setPrimaryKey(['id']);
            $t->addIndex(['user_id','enabled'], 'lib_naming_owner');
            $t->addIndex(['status','created_at'], 'lib_naming_work');
        }
        if (!$schema->hasTable('library_naming_rows')) {
            $t = $schema->createTable('library_naming_rows');
            $t->addColumn('run_id', 'string', ['length'=>32]);
            $t->addColumn('item_id', 'bigint');
            $t->addColumn('status', 'string', ['length'=>16]);
            $t->addColumn('payload', 'text');
            $t->setPrimaryKey(['run_id','item_id']);
            $t->addIndex(['run_id','status','item_id'], 'lib_naming_review');
        }
        if (!$schema->hasTable('library_naming_events')) {
            $t = $schema->createTable('library_naming_events');
            $t->addColumn('run_id', 'string', ['length'=>32]);
            $t->addColumn('user_id', 'string', ['length'=>64]);
            $t->addColumn('file_id', 'bigint');
            $t->setPrimaryKey(['run_id','file_id']);
            $t->addIndex(['user_id','file_id'], 'lib_naming_event_owner');
        }
        return $schema;
    }
}
