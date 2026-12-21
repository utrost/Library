<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000604Date20261221100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $roots = $schema->getTable('library_roots');
        $roots->addColumn('scan_interval', 'integer', ['notnull'=>false]);
        $roots->addColumn('scan_due_at', 'bigint', ['default'=>0]);
        $roots->addColumn('scan_job_id', 'bigint', ['default'=>0]);
        $roots->addColumn('scan_full_at', 'bigint', ['default'=>0]);
        $roots->addColumn('scan_full_revision', 'string', ['length'=>128,'notnull'=>false]);
        $roots->addIndex(['scan_due_at','user_id'], 'lib_shelf_scan_due');
        $journal = $schema->getTable('library_scan_changes');
        $journal->addColumn('root_id', 'bigint', ['default'=>0]);
        $journal->addIndex(['user_id','root_id','path_hash'], 'lib_journal_root');
        return $schema;
    }
}
