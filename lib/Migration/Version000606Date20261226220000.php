<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000606Date20261226220000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        // Retained originals and their recovery receipts belong to the separate write-back store.
        foreach (['library_ocr_tasks', 'library_ocr_state'] as $name) {
            if ($schema->hasTable($name)) {
                $schema->dropTable($name);
            }
        }
        $files = $schema->getTable('library_files');
        if ($files->hasColumn('ocr_metadata_sha256')) {
            $files->dropColumn('ocr_metadata_sha256');
        }
        return $schema;
    }
}
