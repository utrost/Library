<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\{IAppConfig,IDBConnection};

final class LccIndex {
    public function __construct(private IAppConfig $config, private IDBConnection $db) {}

    /** A completed edition stays readable while a replacement builds or fails validation. */
    public function ready(): array {
        return array_filter(LccOutline::installed(), fn(LccOutline $edition) => $this->cursor($edition) === -1);
    }

    public function active(): ?LccOutline {
        $ready = $this->ready();
        $pin = $this->config->getValueString('library', 'lcc_edition', '');
        return $pin === '' ? (reset($ready) ?: null) : ($ready[$pin] ?? null);
    }

    public function pending(): bool {
        return count($this->ready()) < count(LccOutline::installed());
    }

    private function cursor(LccOutline $edition): int {
        return $this->config->getValueInt('library', $edition->facet . '_cursor', 0);
    }

    public function backfill(int $limit = 250): int {
        foreach (LccOutline::installed() as $edition) {
            $after = $this->cursor($edition);
            if ($after === -1) continue;
            $limit = max(1, min(500, $limit));
            $result = $this->db->executeQuery('SELECT id,user_id,classifications_json FROM *PREFIX*library_items WHERE id>? ORDER BY id LIMIT ' . $limit, [$after]);
            try { $rows = $result->fetchAll(); } finally { $result->closeCursor(); }
            $this->db->beginTransaction();
            try {
                foreach ($rows as $row) {
                    if (!ItemMetadata::decodeJsonList($row['classifications_json'])) continue;
                    $id = (int)$row['id'];
                    if ($this->db->getDatabaseProvider() === 'sqlite') {
                        try { ItemWriteLock::lock($this->db, $row['user_id'], $id); }
                        catch (\OutOfBoundsException) { continue; }
                    }
                    // Read current metadata under the same row lock as edits and rescans.
                    $read = $this->db->getQueryBuilder();
                    $read->select('classifications_json')->from('library_items')->where($read->expr()->eq('id', $read->createNamedParameter($id)));
                    if ($this->db->getDatabaseProvider() !== 'sqlite') $read->forUpdate();
                    $result = $read->executeQuery();
                    try { $raw = $result->fetchOne(); } finally { $result->closeCursor(); }
                    if ($raw === false) continue;
                    $this->db->executeStatement('DELETE FROM *PREFIX*library_item_facets WHERE item_id=? AND facet_type=?', [$id, $edition->facet]);
                    foreach ($edition->memberships(ItemMetadata::decodeJsonList($raw)) as $key) {
                        $this->db->executeStatement('INSERT INTO *PREFIX*library_item_facets (user_id,item_id,facet_type,facet_value,normalized_value) VALUES (?,?,?,?,?)',
                            [$row['user_id'], $id, $edition->facet, $key, strtolower($key)]);
                    }
                }
                $next = count($rows) < $limit ? -1 : (int)end($rows)['id'];
                $this->config->setValueInt('library', $edition->facet . '_cursor', $next);
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
            return count($rows);
        }
        return 0;
    }
}
