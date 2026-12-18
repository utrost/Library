<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000602Date20261218170000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $rows = $schema->getTable('library_filing_rows');
        if (!$rows->hasIndex('lib_filing_item_jobs')) $rows->addIndex(['item_id', 'job_id'], 'lib_filing_item_jobs');
        return $schema;
    }
}
