<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCA\Library\Service\ScannerQualityFinding;
use OCP\IDBConnection;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput,SimpleMigrationStep};

final class Version000604Date20261223190000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}
    public function changeSchema(IOutput $output,Closure $schemaClosure,array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        $items=$schema->getTable('library_items');
        if (!$items->hasColumn('quality_scanner')) $items->addColumn('quality_scanner','boolean',['default'=>false]);
        if ($schema->hasTable('library_quality_filing')) return $schema;
        $table=$schema->createTable('library_quality_filing');
        $table->addColumn('item_id','bigint');
        $table->addColumn('user_id','string',['length'=>64]);
        $table->addColumn('root_id','bigint');
        $table->addColumn('file_id','bigint');
        $table->addColumn('rule_generation','bigint');
        $table->addColumn('source_path','text');
        $table->addColumn('target_path','text');
        $table->addColumn('context','text');
        $table->setPrimaryKey(['item_id']);
        $table->addIndex(['user_id','root_id'],'lib_quality_filing_root');
        return $schema;
    }

    public function postSchemaChange(IOutput $output,Closure $schemaClosure,array $options): void {
        $columns=implode(',',ScannerQualityFinding::COLUMNS);
        $after=0;
        do {
            $rows=$this->db->executeQuery("SELECT id,$columns FROM *PREFIX*library_items WHERE id>? AND user_edited=TRUE AND field_values IS NOT NULL AND field_values NOT IN ('','[]','{}') ORDER BY id LIMIT 256",[$after])->fetchAllAssociative();
            $matches=[];
            foreach ($rows as $row) {
                $after=(int)$row['id'];
                if (ScannerQualityFinding::matches($row)) $matches[]=$after;
            }
            if ($matches) $this->db->executeStatement('UPDATE *PREFIX*library_items SET quality_scanner=TRUE WHERE id IN ('.implode(',',$matches).')');
        } while (count($rows)===256);
    }
}
