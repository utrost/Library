<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput,SimpleMigrationStep};

final class Version000606Date20261229160000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output,Closure $schemaClosure,array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        $sync=$schema->getTable('library_shelf_sync');
        // Earlier versions recorded neither timestamp. An unknown age must stay unknown.
        foreach (['pending_since','processed_at'] as $name) {
            if (!$sync->hasColumn($name)) $sync->addColumn($name,'bigint',['notnull'=>false]);
        }
        return $schema;
    }
}
