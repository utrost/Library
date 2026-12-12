<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IAppConfig;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000400Date20261202090000 extends SimpleMigrationStep {
    public function __construct(private IAppConfig $config) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('library_provider_days')) {
            $days = $schema->createTable('library_provider_days');
            $days->addColumn('provider', 'string', ['length'=>16]);
            $days->addColumn('window_start', 'bigint');
            $days->addColumn('calls', 'integer', ['default'=>0]);
            $days->setPrimaryKey(['provider','window_start']);
        }
        if (!$schema->hasTable('library_provider_calls')) {
            $calls = $schema->createTable('library_provider_calls');
            $calls->addColumn('id', 'string', ['length'=>32]);
            $calls->addColumn('provider', 'string', ['length'=>16]);
            $calls->addColumn('operation', 'string', ['length'=>16]);
            $calls->addColumn('started', 'bigint');
            $calls->addColumn('outcome', 'string', ['length'=>24]);
            $calls->setPrimaryKey(['id']);
            $calls->addIndex(['provider','started'], 'lib_provider_call_time');
        }
        if (!$schema->hasTable('library_provider_runs')) {
            $runs = $schema->createTable('library_provider_runs');
            $runs->addColumn('id', 'string', ['length'=>32]);
            $runs->addColumn('user_id', 'string', ['length'=>64]);
            $runs->addColumn('item_id', 'bigint');
            $runs->addColumn('provider', 'string', ['length'=>16]);
            $runs->addColumn('fingerprint', 'string', ['length'=>64]);
            $runs->addColumn('adapter_version','integer',['default'=>1]);
            $runs->addColumn('lookup_id','string',['length'=>32,'default'=>'']);
            $runs->addColumn('started', 'bigint');
            $runs->addColumn('outcome', 'string', ['length'=>32]);
            $runs->addColumn('cached', 'smallint');
            $runs->addColumn('record_id', 'string', ['length'=>128, 'default'=>'']);
            $runs->setPrimaryKey(['id']);
            $runs->addIndex(['user_id','item_id','provider','started'], 'lib_provider_run_item');
        }
        if (!$schema->hasTable('library_provider_files')) {
            $files = $schema->createTable('library_provider_files');
            $files->addColumn('id','string',['length'=>32]);
            $files->addColumn('user_id','string',['length'=>64]);
            $files->addColumn('item_id','bigint');
            $files->addColumn('provider','string',['length'=>16]);
            $files->addColumn('status','string',['length'=>24]);
            $files->addColumn('reason','string',['length'=>32,'default'=>'']);
            $files->addColumn('wake_at','bigint');
            $files->addColumn('created_at','bigint');
            $files->addColumn('payload','text');
            $files->setPrimaryKey(['id']);
            $files->addIndex(['status','wake_at'],'lib_provider_file_work');
            $files->addIndex(['user_id','item_id'],'lib_provider_file_item');
        }
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        if ($this->config->getValueString('library','google_books_api_key','') !== '') {
            $this->config->updateSensitive('library','google_books_api_key',true);
        }
    }
}
