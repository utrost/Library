<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;

final class Version000501Date20261214172000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $files = $schema->getTable('library_files');
        if (!$files->hasColumn('local_identity')) {
            $files->addColumn('local_identity', 'string', ['length' => 64, 'notnull' => false]);
            $files->addColumn('local_revision', 'string', ['length' => 64, 'notnull' => false]);
            $files->addColumn('local_sample', 'string', ['length' => 64, 'notnull' => false]);
            $files->addIndex(['user_id', 'root_id', 'local_identity'], 'library_local_id_idx');
        }
        return $schema;
    }
}
