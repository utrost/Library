<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000500Date20261209234000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $devices = $schema->getTable('library_read_devices');
        if ($devices->hasColumn('last_sync')) return null;
        $devices->addColumn('last_sync', 'bigint', ['notnull'=>false]);
        return $schema;
    }
}
