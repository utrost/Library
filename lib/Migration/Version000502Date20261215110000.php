<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;

final class Version000502Date20261215110000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $jobs = $schema->getTable('library_lookup_jobs');
        if (!$jobs->hasColumn('shelf_parent')) {
            $jobs->addColumn('shelf_parent', 'string', ['length'=>32, 'notnull'=>false]);
            $jobs->addIndex(['user_id','shelf_parent'], 'lib_lkup_shelf_parent');
        }
        return $schema;
    }
}
