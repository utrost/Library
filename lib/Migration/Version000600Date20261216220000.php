<?php

declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000600Date20261216220000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $indexes = [
            'library_files' => ['lib_catalogue_count_files' => ['user_id', 'id', 'scan_status', 'root_id', 'extension']],
            'library_items' => [
                'lib_catalogue_count_items' => ['user_id', 'marked_for_deletion_at', 'library_file_id'],
                'lib_catalogue_topic_page' => ['id', 'user_id', 'marked_for_deletion_at', 'title', 'library_file_id'],
            ],
            'library_authors' => [
                'lib_author_search_names' => ['user_id', 'merged_into', 'display_name', 'sort_name'],
            ],
        ];
        foreach ($indexes as $name => $definitions) {
            $table = $schema->getTable($name);
            foreach ($definitions as $index => $columns) {
                if (!$table->hasIndex($index)) $table->addIndex($columns, $index);
            }
        }
        return $schema;
    }
}
