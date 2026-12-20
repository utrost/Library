<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000604Date20261220220000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('library_editions')) {
            $table = $schema->createTable('library_editions');
            $table->addColumn('id', 'string', ['length' => 32]);
            $table->addColumn('user_id', 'string', ['length' => 64]);
            $table->addColumn('title', 'string', ['length' => 255, 'notnull' => false]);
            $table->addColumn('publisher', 'string', ['length' => 255, 'notnull' => false]);
            $table->setPrimaryKey(['id'], 'lib_edition_pk');
            $table->addIndex(['user_id', 'id'], 'lib_editions_owner');
        }
        $items = $schema->getTable('library_items');
        if (!$items->hasColumn('edition_id')) $items->addColumn('edition_id', 'string', ['length' => 32, 'notnull' => false]);
        if (!$items->hasIndex('lib_items_edition')) $items->addIndex(['user_id', 'edition_id', 'id'], 'lib_items_edition');
        return $schema;
    }
}
