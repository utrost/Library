<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;
use OCP\DB\ISchemaWrapper;

final class Version000501Date20261214153400 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('library_scan_jobs');
        if ($table->hasColumn('scope_path')) return null;
        $table->addColumn('scope_path', 'string', ['length' => 1024, 'notnull' => false]);
        return $schema;
    }
}
