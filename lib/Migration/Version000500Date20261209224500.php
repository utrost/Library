<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000500Date20261209224500 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('library_read_documents')) {
            $docs = $schema->createTable('library_read_documents');
            $docs->addColumn('user_id','string',['length'=>64]);
            $docs->addColumn('digest','string',['length'=>32]);
            $docs->addColumn('binding_id','string',['length'=>32]);
            $docs->addColumn('item_id','bigint');
            $docs->addColumn('file_id','bigint');
            $docs->addColumn('grant_id','bigint');
            $docs->addColumn('revision','string',['length'=>64]);
            $docs->setPrimaryKey(['user_id','digest']);
            $docs->addIndex(['user_id','item_id'],'lib_read_bound_item');
            $changed = true;
        }
        if (!$schema->hasTable('library_read_observed')) {
            $seen = $schema->createTable('library_read_observed');
            $seen->addColumn('login','string',['length'=>36]);
            $seen->addColumn('binding_id','string',['length'=>32]);
            $seen->addColumn('generation','string',['length'=>64]);
            $seen->setPrimaryKey(['login','binding_id']);
            $seen->addIndex(['binding_id'],'lib_read_seen_binding');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
