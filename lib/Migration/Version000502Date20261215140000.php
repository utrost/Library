<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;

final class Version000502Date20261215140000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $jobs = $schema->getTable('library_ocr_tasks');
        if ($jobs->hasColumn('check_after')) return null;
        $jobs->addColumn('check_after', 'bigint', ['notnull'=>true, 'default'=>0]);
        $jobs->addColumn('review_token', 'string', ['length'=>32, 'notnull'=>false]);
        $jobs->addIndex(['status','check_after'], 'lib_ocr_due');
        return $schema;
    }
}
