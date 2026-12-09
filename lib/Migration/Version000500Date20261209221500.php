<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000500Date20261209221500 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('library_read_devices')) return null;
        $table = $schema->createTable('library_read_devices');
        $table->addColumn('login', 'string', ['length' => 36]);
        $table->addColumn('user_id', 'string', ['length' => 64]);
        $table->addColumn('slot', 'smallint');
        $table->addColumn('adapter', 'string', ['length' => 32]);
        $table->addColumn('label', 'string', ['length' => 80]);
        $table->addColumn('verifier', 'string', ['length' => 64]);
        $table->addColumn('created_at', 'bigint');
        $table->addColumn('last_used', 'bigint', ['default' => 0]);
        $table->setPrimaryKey(['login']);
        $table->addUniqueIndex(['user_id', 'slot'], 'lib_device_slot');
        return $schema;
    }
}
