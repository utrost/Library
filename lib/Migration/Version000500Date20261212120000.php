<?php

declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000500Date20261212120000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $roots = $schema->getTable('library_roots');
        if ($roots->hasColumn('path_hash')) {
            return null;
        }
        $roots->addColumn('path_hash', 'string', ['length' => 64, 'notnull' => false]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        do {
            $result = $this->db->executeQuery('SELECT id, path FROM *PREFIX*library_roots WHERE path_hash IS NULL ORDER BY id LIMIT 250');
            $rows = $result->fetchAll();
            $result->closeCursor();
            foreach ($rows as $row) {
                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET path_hash = ? WHERE id = ?', [hash('sha256', $row['path']), (int)$row['id']]);
            }
        } while ($rows !== []);
    }
}
