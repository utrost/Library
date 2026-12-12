<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Sparse personal reading activity. Existing books require no backfill. */
final class Version000500Date20261209220000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('library_read_state')) return null;
        $table = $schema->createTable('library_read_state');
        $table->addColumn('user_id', 'string', ['length' => 64]);
        $table->addColumn('item_id', 'bigint');
        $table->addColumn('adapter', 'string', ['length' => 32]);
        $table->addColumn('generation', 'string', ['length' => 64]);
        $table->addColumn('updated_at', 'bigint');
        $table->addColumn('payload', 'text');
        $table->setPrimaryKey(['user_id', 'item_id', 'adapter']);
        $table->addIndex(['user_id', 'updated_at', 'item_id'], 'lib_read_recent');
        return $schema;
    }
}
