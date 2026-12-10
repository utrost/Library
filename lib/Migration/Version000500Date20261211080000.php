<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000500Date20261211080000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('library_ocr_state') && $schema->hasTable('library_ocr_tasks')) return null;
        if (!$schema->hasTable('library_ocr_state')) {
            $s = $schema->createTable('library_ocr_state');
            $s->addColumn('user_id','string',['length'=>64]);
            $s->addColumn('item_id','bigint');
            $s->addColumn('file_id','bigint');
            $s->addColumn('etag','string',['length'=>128]);
            $s->addColumn('quality','string',['length'=>16]);
            $s->addColumn('manual','integer',['default'=>0]);
            $s->addColumn('evidence','text');
            $s->setPrimaryKey(['user_id','item_id']);
        }
        if ($schema->hasTable('library_ocr_tasks')) return $schema;
        $t = $schema->createTable('library_ocr_tasks');
        foreach (['id'=>32,'batch'=>32,'user_id'=>64,'action'=>12,'status'=>16] as $name=>$len) {
            $t->addColumn($name,'string',['length'=>$len]);
        }
        $t->addColumn('item_id','bigint');
        $t->addColumn('etag','string',['length'=>128,'default'=>'']);
        $t->addColumn('file_id','bigint',['default'=>0]);
        $t->addColumn('created','bigint');
        $t->addColumn('payload','text');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['status','created'],'lib_ocr_pending');
        $t->addIndex(['user_id','item_id','status'],'lib_ocr_item');
        $t->addIndex(['user_id','batch'],'lib_ocr_batch');
        return $schema;
    }
}
