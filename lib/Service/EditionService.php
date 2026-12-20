<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;

final class EditionService {
    public function __construct(private IDBConnection $db, private BookAccessService $access, private ItemService $items) {}

    /** Caller holds the same account root lock as membership changes. */
    public static function removeEmpty(IDBConnection $db, string $uid, ?string $edition = null): void {
        $sql = 'DELETE FROM *PREFIX*library_editions WHERE user_id=? AND NOT EXISTS
            (SELECT 1 FROM *PREFIX*library_items i WHERE i.user_id=? AND i.edition_id=*PREFIX*library_editions.id)';
        $params = [$uid, $uid];
        if ($edition !== null) {
            $sql .= ' AND id=?';
            $params[] = $edition;
        }
        $db->executeStatement($sql, $params);
    }

    private function editionId(string $uid, int $item): ?string {
        $id = $this->db->executeQuery('SELECT edition_id FROM *PREFIX*library_items WHERE user_id=? AND id=?', [$uid, $item])->fetchOne();
        if ($id === false) throw new \OutOfBoundsException('item_not_found');
        return $id;
    }

    public function details(string $uid, int $item, bool $lock = false): array {
        $this->access->require($uid, $item);
        $edition = $this->editionId($uid, $item);
        $ids = $edition === null ? [$item] : $this->db->executeQuery(
            'SELECT id FROM *PREFIX*library_items WHERE user_id=? AND edition_id=? ORDER BY id', [$uid, $edition]
        )->fetchFirstColumn();
        $members = [];
        $versions = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($lock) ItemWriteLock::lock($this->db, $uid, $id);
            $book = $this->access->find($uid, $id);
            $versions[$id] = $book === null ? null : [$book['metadataRevision'], $book['fileId'], $book['liveEtag']];
            $members[$id] = $book === null ? null : array_intersect_key($book, array_flip(['id','title','publisher','cachedPath','extension','metadataRevision']));
        }
        $last = $edition === null ? [] : $this->db->executeQuery(
            'SELECT title,publisher FROM *PREFIX*library_editions WHERE user_id=? AND id=?', [$uid, $edition]
        )->fetchAssociative();
        return ['edition'=>$edition, 'members'=>$members, 'last'=>$last,
            'version'=>hash('sha256', json_encode([$edition,$versions,$last], JSON_THROW_ON_ERROR))];
    }

    public function candidates(string $uid, int $item, string $query): array {
        if (trim($query) === '') return [];
        $pattern = '%' . strtr(mb_strtolower(trim($query)), ['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
        $ids = $this->db->executeQuery("SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f
            ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND i.id<>? AND i.edition_id IS NULL
            AND i.marked_for_deletion_at IS NULL AND f.scan_status<>'missing'
            AND (LOWER(i.title) LIKE ? ESCAPE '!' OR LOWER(f.cached_path) LIKE ? ESCAPE '!') ORDER BY i.title,i.id LIMIT 40",
            [$uid,$item,$pattern,$pattern])->fetchFirstColumn();
        $books = [];
        foreach ($ids as $id) {
            $book = $this->access->find($uid, (int)$id);
            if ($book !== null) $books[] = array_intersect_key($book, array_flip(['id','title','cachedPath','metadataRevision']));
        }
        return $books;
    }

    public function change(string $uid, int $item, string $version, string $action, int $other = 0,
        string $candidateRevision = '', string $field = '', string $value = ''): void {
        $this->db->beginTransaction();
        try {
            RootLifetimeGuard::lockFirst($this->db, $uid);
            $view = $this->details($uid, $item, true);
            if (!hash_equals($view['version'], $version)) throw new \DomainException('edition_changed');
            $edition = $view['edition'];
            if ($action === 'link') {
                if ($other === $item || $other < 1) throw new \InvalidArgumentException('invalid_format');
                ItemWriteLock::lock($this->db, $uid, $other);
                $candidate = $this->access->require($uid, $other);
                if ($this->editionId($uid, $other) !== null || !hash_equals($candidate['metadataRevision'], $candidateRevision)) throw new \DomainException('edition_changed');
                if ($edition === null) {
                    $edition = bin2hex(random_bytes(16));
                    $this->db->executeStatement('INSERT INTO *PREFIX*library_editions (id,user_id) VALUES (?,?)', [$edition,$uid]);
                    $this->db->executeStatement('UPDATE *PREFIX*library_items SET edition_id=? WHERE user_id=? AND id=?', [$edition,$uid,$item]);
                }
                $this->db->executeStatement('UPDATE *PREFIX*library_items SET edition_id=? WHERE user_id=? AND id=?', [$edition,$uid,$other]);
            } elseif ($action === 'unlink' && $edition !== null && array_key_exists($other, $view['members'])) {
                $this->db->executeStatement('UPDATE *PREFIX*library_items SET edition_id=NULL WHERE user_id=? AND id=?', [$uid,$other]);
                self::removeEmpty($this->db, $uid, $edition);
            } elseif ($action === 'correct' && $edition !== null) {
                $value = trim($value);
                if (!in_array($field, ['title','publisher'], true) || mb_strlen($value) > 255 || ($field === 'title' && $value === '')) throw new \InvalidArgumentException('invalid_correction');
                foreach ($view['members'] as $member) {
                    if ($member === null) throw new \DomainException('unavailable_format');
                    $this->items->updateItem($uid, $member['id'], [$field=>$value], $member['metadataRevision']);
                }
                $this->db->executeStatement("UPDATE *PREFIX*library_editions SET $field=? WHERE user_id=? AND id=?", [$value,$uid,$edition]);
            } else {
                throw new \InvalidArgumentException('invalid_action');
            }
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }
}
