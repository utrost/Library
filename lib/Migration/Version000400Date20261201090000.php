<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000400Date20261201090000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('library_filing_jobs')) {
            $jobs = $schema->createTable('library_filing_jobs');
            $jobs->addColumn('id', 'string', ['length'=>32]);
            $jobs->addColumn('user_id', 'string', ['length'=>64]);
            $jobs->addColumn('created_at', 'bigint');
            $jobs->addColumn('status', 'string', ['length'=>16]);
            $jobs->addColumn('destination', 'text');
            $jobs->setPrimaryKey(['id']);
            $jobs->addIndex(['status','created_at'], 'lib_filing_work');
            $jobs->addIndex(['user_id','created_at'], 'lib_filing_owner');
        }
        if (!$schema->hasTable('library_filing_rows')) {
            $rows = $schema->createTable('library_filing_rows');
            $rows->addColumn('job_id','string',['length'=>32]);
            $rows->addColumn('item_id','bigint');
            $rows->addColumn('status','string',['length'=>16]);
            $rows->addColumn('target_key','string',['length'=>64,'default'=>'']);
            $rows->addColumn('stem_key','string',['length'=>64,'default'=>'']);
            $rows->addColumn('has_opf','smallint',['default'=>0]);
            $rows->addColumn('payload','text');
            $rows->setPrimaryKey(['job_id','item_id']);
            $rows->addIndex(['job_id','status','item_id'],'lib_filing_next');
            $rows->addIndex(['job_id','target_key'],'lib_filing_names');
        }
        if (!$schema->hasTable('library_filing_paths')) {
            $paths = $schema->createTable('library_filing_paths');
            $paths->addColumn('user_id','string',['length'=>64]);
            $paths->addColumn('path_hash','string',['length'=>64]);
            $paths->addColumn('job_id','string',['length'=>32]);
            $paths->addColumn('item_id','bigint');
            $paths->addColumn('library_file_id','bigint');
            $paths->setPrimaryKey(['user_id','path_hash']);
            $paths->addIndex(['job_id','item_id'],'lib_filing_paths');
        }
        return $schema;
    }
}
