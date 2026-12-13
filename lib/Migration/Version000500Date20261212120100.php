<?php

declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000500Date20261212120100 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $roots = $schema->getTable('library_roots');
        $roots->getColumn('path_hash')->setNotnull(true);
        if (!$roots->hasIndex('library_roots_usr_path_hash')) {
            $roots->addUniqueIndex(['user_id', 'path_hash'], 'library_roots_usr_path_hash');
        }
        if ($roots->hasIndex('library_roots_user_path_unique')) {
            $roots->dropIndex('library_roots_user_path_unique');
        }
        return $schema;
    }
}
