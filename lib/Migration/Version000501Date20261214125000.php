<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;

final class Version000501Date20261214125000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('library_shared_preferences')) return null;
        $table = $schema->createTable('library_shared_preferences');
        $table->addColumn('user_id', 'string', ['length' => 64, 'notnull' => true]);
        $table->addColumn('item_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
        $table->addColumn('starred', 'boolean', ['notnull' => true, 'default' => false]);
        $table->addColumn('workflow_status', 'string', ['length' => 32, 'notnull' => true, 'default' => '']);
        $table->addColumn('last_opened_at', 'bigint', ['notnull' => true, 'default' => 0]);
        $table->setPrimaryKey(['user_id', 'item_id'], 'library_share_prefs_pk');
        $table->addIndex(['item_id'], 'library_share_prefs_item_idx');
        return $schema;
    }
}
