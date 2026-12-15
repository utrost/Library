<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000502Date20261215152000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $files = $schema->getTable('library_files');
        if ($files->hasColumn('ocr_metadata_sha256')) return null;
        $files->addColumn('ocr_metadata_sha256', 'string', ['length' => 64, 'notnull' => false]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        // A return reviewed for saving a copy needs the stronger comparison before replacement.
        $this->db->executeStatement("UPDATE *PREFIX*library_ocr_tasks SET status='sent', check_after=0 WHERE status='ready'");
    }
}
