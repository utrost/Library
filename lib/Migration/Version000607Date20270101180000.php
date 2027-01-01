<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000607Date20270101180000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $roots = $schema->getTable('library_roots');
        if ($roots->hasColumn('browse_mode')) return null;
        $roots->addColumn('browse_mode', 'string', ['length'=>16, 'notnull'=>true, 'default'=>'mixed']);
        return $schema;
    }
}
