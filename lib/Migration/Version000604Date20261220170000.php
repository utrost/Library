<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000604Date20261220170000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $legacy = $schema->getTable('library_subject_topics');
        if (!$legacy->hasColumn('indexed')) $legacy->addColumn('indexed', 'integer', ['default'=>0]);
        if (!$schema->hasTable('library_topic_nodes')) {
            $table = $schema->createTable('library_topic_nodes');
            $table->addColumn('id', 'bigint', ['autoincrement' => true]);
            $table->addColumn('user_id', 'string', ['length' => 64]);
            $table->addColumn('label_key', 'string', ['length' => 64]);
            $table->addColumn('label', 'string', ['length' => 255]);
            $table->addColumn('caption', 'string', ['length' => 255, 'notnull' => false]);
            $table->setPrimaryKey(['id'], 'lib_topic_node_pk');
            $table->addUniqueIndex(['user_id', 'label_key'], 'lib_topic_node_key');
            $table->addIndex(['user_id', 'label'], 'lib_topic_node_label');
        }
        if (!$schema->hasTable('library_topic_links')) {
            $table = $schema->createTable('library_topic_links');
            $table->addColumn('user_id', 'string', ['length' => 64]);
            $table->addColumn('parent_id', 'bigint');
            $table->addColumn('child_id', 'bigint');
            $table->setPrimaryKey(['user_id', 'parent_id', 'child_id'], 'lib_topic_edge_pk');
            $table->addIndex(['user_id', 'child_id', 'parent_id'], 'lib_topic_parents');
        }
        if (!$schema->hasTable('library_topic_decisions')) {
            $table = $schema->createTable('library_topic_decisions');
            $table->addColumn('user_id', 'string', ['length' => 64]);
            $table->addColumn('proposal_key', 'string', ['length' => 64]);
            $table->addColumn('decision', 'string', ['length' => 12]);
            $table->addColumn('payload', 'text');
            $table->setPrimaryKey(['user_id', 'proposal_key'], 'lib_topic_dec_pk');
        }
        return $schema;
    }
}
