<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000601Date20261217170000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('library_name_search')) return null;
        $table = $schema->createTable('library_name_search');
        $table->addColumn('item_id', 'integer', ['unsigned' => true, 'notnull' => true]);
        $table->addColumn('user_id', 'string', ['length' => 64, 'notnull' => true]);
        foreach (['title_key', 'subtitle_key', 'author_key', 'tokens'] as $field) $table->addColumn($field, 'text', ['notnull' => true]);
        $table->setPrimaryKey(['item_id']);
        $table->addIndex(['user_id'], 'library_name_search_user');
        if ($this->db->getDatabaseProvider() === 'mysql') $table->addIndex(['tokens'], 'library_name_search_tokens', ['fulltext']);
        return $schema;
    }
}
