<?php

declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000600Date20261216220100 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $facets = $schema->getTable('library_item_facets');
        $columns = ['user_id', 'facet_type', 'normalized_value', 'facet_value', 'item_id'];
        if ($facets->hasIndex('library_facets_lookup')) {
            if ($facets->getIndex('library_facets_lookup')->getColumns() === $columns) return null;
            $facets->dropIndex('library_facets_lookup');
        }
        // Keep the existing suggestion ordering and cover subject membership IDs.
        $facets->addIndex($columns, 'library_facets_lookup');
        return $schema;
    }
}
