<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000603Date20261220120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        if (!$schema->hasTable('library_filing_rules')) {
            $table=$schema->createTable('library_filing_rules');
            $table->addColumn('id','integer',['autoincrement'=>true]);
            $table->addColumn('name','string',['length'=>120]);
            $table->addColumn('revision','integer',['default'=>1]);
            $table->addColumn('definition','text');
            $table->setPrimaryKey(['id']);
        }
        $roots=$schema->getTable('library_roots');
        foreach (['filing_rule'=>'integer','filing_generation'=>'integer','filing_cutoff'=>'bigint','filing_discover'=>'integer'] as $field=>$type) {
            if (!$roots->hasColumn($field)) $roots->addColumn($field,$type,['default'=>0]);
        }
        if (!$roots->hasIndex('lib_root_filing_rule')) $roots->addIndex(['filing_rule'],'lib_root_filing_rule');
        if (!$roots->hasColumn('filing_batch')) $roots->addColumn('filing_batch','text',['notnull'=>false]);
        $books=$schema->getTable('library_shelf_sync');
        if (!$books->hasColumn('filing_dirty')) $books->addColumn('filing_dirty','integer',['default'=>0]);
        foreach (['filing_run'=>32,'filing_state'=>16] as $name=>$length) {
            if (!$books->hasColumn($name)) $books->addColumn($name,'string',['length'=>$length,'notnull'=>false]);
        }
        if (!$books->hasIndex('lib_filing_batch')) $books->addIndex(['root_id','filing_run','filing_state'],'lib_filing_batch');
        return $schema;
    }
}
