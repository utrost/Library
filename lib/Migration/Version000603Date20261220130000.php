<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000603Date20261220130000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('library_name_search');
        if ($table->hasColumn('source_credit')) return null;
        $table->addColumn('source_credit', 'string', ['length' => 1024, 'notnull' => false]);
        return $schema;
    }
}
