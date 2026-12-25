<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Exception\ListConflictException;
use OCP\IDBConnection;

/** Paged series directory and revision-checked preferred metadata. */
final class SeriesDirectoryService {
    public function __construct(private IDBConnection $db, private SeriesStorageService $storage) {}
    private function rows(string $sql, array $params = []): array {
        $r = $this->db->executeQuery($sql, $params);
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    }
    public function directory(string $uid, string $search = '', int $page = 1, string $sort = 'name', bool $previews = false, bool $unused = false, bool $linkedOnly = false): array {
        if ($page < 1 || $page > 100000 || mb_strlen($search) > 255) throw new \InvalidArgumentException('search_or_page');
        $order = match ($sort) { 'name' => 's.display_name,s.id', 'name_desc' => 's.display_name DESC,s.id DESC', default => throw new \InvalidArgumentException('sort') };
        $where = 's.user_id=? AND s.merged_into IS NULL'; $params = [$uid];
        if (trim($search) !== '') {
            $where .= " AND LOWER(s.display_name) LIKE ? ESCAPE '!'";
            $params[] = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($search))) . '%';
        }
        $links = ' FROM *PREFIX*library_item_series l WHERE l.user_id=s.user_id AND l.series_id=s.id';
        $visible = " FROM *PREFIX*library_item_series l
            INNER JOIN *PREFIX*library_items i ON i.id=l.item_id AND i.user_id=l.user_id AND i.marked_for_deletion_at IS NULL
            INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id AND f.scan_status<>'missing'
            WHERE l.user_id=s.user_id AND l.series_id=s.id";
        if ($unused) {
            $where .= " AND NOT EXISTS (SELECT 1 $visible)";
        } elseif ($linkedOnly) {
            $where .= " AND EXISTS (SELECT 1 $visible)";
        }
        $count = $unused ? '0' : "(SELECT COUNT(*) $visible)";
        $linkedCount = $unused ? ", (SELECT COUNT(DISTINCT l.item_id) $links) AS linked_book_count" : '';
        $list = $this->rows("SELECT s.id,s.display_name,s.revision,$count AS book_count$linkedCount FROM *PREFIX*library_series s WHERE "
            . $where . ' ORDER BY ' . $order . ' LIMIT 51 OFFSET ' . (($page - 1) * 50), $params);
        $entries = array_slice($list, 0, 50);
        if ($unused) {
            $candidates = array_filter($entries, static fn(array $entry): bool => (int)$entry['linked_book_count'] === 0);
            $protected = $candidates === [] ? [] : $this->protectedSeriesIds($uid, array_map('intval', array_column($candidates, 'id')));
            foreach ($entries as &$entry) {
                $entry['canRemove'] = (int)$entry['linked_book_count'] === 0 && !isset($protected[(int)$entry['id']]);
            }
            unset($entry);
        } elseif ($previews) {
            $books = (new DirectoryPreviewService($this->db))->books($uid, array_column($entries, 'id'), 'series');
            foreach ($entries as &$entry) $entry['books'] = $books[(int)$entry['id']] ?? [];
            unset($entry);
        }
        return ['series' => $entries, 'page' => $page, 'hasNext' => count($list) > 50, 'migration' => $this->storage->status($uid)];
    }
    /** Protect redirect targets and both identity snapshots used by an active Undo. */
    private function protectedSeriesIds(string $uid, array $ids): array {
        $parameters = implode(',', array_fill(0, count($ids), '?'));
        $targets = $this->rows("SELECT DISTINCT merged_into FROM *PREFIX*library_series WHERE user_id=? AND merged_into IN ($parameters)", [$uid, ...$ids]);
        $protected = array_fill_keys(array_map('intval', array_column($targets, 'merged_into')), true);
        $candidates = array_fill_keys($ids, true);
        $result = $this->db->executeQuery('SELECT payload FROM *PREFIX*library_series_operations WHERE user_id=? AND undone=0', [$uid]);
        try {
            while (count($protected) < count($candidates) && ($row = $result->fetch()) !== false) {
                try { $before = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR)['before'] ?? null; }
                catch (\JsonException) { return $candidates; }
                if (!is_array($before) || !isset($before['target']['id']) || !array_key_exists('source', $before)
                    || ($before['source'] !== null && !isset($before['source']['id']))) return $candidates;
                foreach ([(int)($before['source']['id'] ?? 0), (int)$before['target']['id']] as $id) {
                    if (isset($candidates[$id])) $protected[$id] = true;
                }
            }
        } finally {
            $result->closeCursor();
        }
        return $protected;
    }

    public function removeUnused(string $uid, int $id, int $revision): void {
        if ($id < 1 || $revision < 1) throw new \InvalidArgumentException('series');
        $this->db->beginTransaction();
        try {
            // Serialize with imports, assignment edits, merges and undo for this account.
            $this->db->insertIfNotExist('*PREFIX*library_series_state', ['user_id' => $uid, 'updated_at' => 0], ['user_id']);
            $this->db->executeStatement('UPDATE *PREFIX*library_series_state SET updated_at=? WHERE user_id=?', [time(), $uid]);
            $series = $this->rows('SELECT revision,merged_into FROM *PREFIX*library_series WHERE user_id=? AND id=?', [$uid, $id])[0] ?? null;
            if ($series === null) throw new \OutOfBoundsException('series');
            if ((int)$series['revision'] !== $revision || $series['merged_into'] !== null) throw new ListConflictException('series_changed');
            if ($this->rows('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND series_sync_status IN (?,?) LIMIT 1',
                [$uid, SeriesStorageService::PENDING, SeriesStorageService::FAILED])
                || $this->rows('SELECT item_id FROM *PREFIX*library_item_series WHERE user_id=? AND series_id=? LIMIT 1', [$uid, $id])
                || $this->protectedSeriesIds($uid, [$id])) throw new ListConflictException('series_in_use');
            $affected = $this->db->executeStatement('DELETE FROM *PREFIX*library_series WHERE user_id=? AND id=? AND revision=? AND merged_into IS NULL',
                [$uid, $id, $revision]);
            if ($affected !== 1) throw new ListConflictException('series_changed');
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private static function partOrder(): string {
        // Numeric parts (including decimals) sort naturally; arbitrary imported labels stay text.
        // Bound and validate before casting, including on PostgreSQL where invalid casts throw.
        $remaining = 'l.part_number';
        foreach (str_split('0123456789') as $digit) $remaining = "REPLACE($remaining,'$digit','')";
        $numeric = "(LENGTH(l.part_number) BETWEEN 1 AND 12 AND ($remaining='' OR $remaining='.') AND l.part_number<>'.')";
        return "CASE WHEN l.part_number IS NULL THEN 2 WHEN $numeric THEN 0 ELSE 1 END,CASE WHEN $numeric THEN CAST(l.part_number AS DECIMAL(20,6)) ELSE NULL END,l.part_number,i.title,i.id";
    }

    /** Read candidates in the same part order as the series directory. */
    public function nextComicCandidates(string $uid, int $itemId): array {
        $current = $this->rows('SELECT l.series_id FROM *PREFIX*library_item_series l
            INNER JOIN *PREFIX*library_series s ON s.id=l.series_id AND s.user_id=l.user_id
            WHERE l.user_id=? AND l.item_id=? AND l.slot=0 AND s.merged_into IS NULL', [$uid, $itemId])[0] ?? null;
        if ($current === null) return [];
        $ordered = 'SELECT i.id, ROW_NUMBER() OVER (ORDER BY ' . self::partOrder() . ') AS sequence_no
            FROM *PREFIX*library_item_series l
            INNER JOIN *PREFIX*library_items i ON i.id=l.item_id AND i.user_id=l.user_id
            INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
            WHERE l.user_id=? AND l.series_id=? AND l.slot=0 AND i.marked_for_deletion_at IS NULL
                AND f.scan_status<>? AND (i.id=? OR LOWER(f.extension) IN (?, ?, ?))';
        return $this->rows('WITH ordered AS (' . $ordered . ')
            SELECT id FROM ordered WHERE sequence_no>(SELECT sequence_no FROM ordered WHERE id=?)
            ORDER BY sequence_no LIMIT 12', [$uid, $current['series_id'], 'missing', $itemId, 'cbz', 'cbr', 'cb7', $itemId]);
    }

    /** Infer internal gaps only between distinct, positive, whole-volume labels. */
    private static function volumeGaps(array $parts): array {
        $volumes = [];
        foreach ($parts as $part) {
            if (preg_match('/^([0-9]{1,12})(?:\.0+)?$/D', trim((string)$part), $match) === 1 && (int)$match[1] > 0) {
                $volumes[(int)$match[1]] = true;
            }
        }
        ksort($volumes, SORT_NUMERIC);
        $gaps = [];
        $previous = null;
        foreach (array_keys($volumes) as $volume) {
            if ($previous !== null && $volume > $previous + 1) {
                $gaps[] = ['first' => $previous + 1, 'last' => $volume - 1];
            }
            $previous = $volume;
        }
        return $gaps;
    }

    public function show(string $uid, int $id, int $page = 1, string $search = '', string $sort = 'part'): array {
        if ($page < 1 || $page > 100000 || mb_strlen($search) > 255 || !mb_check_encoding($search, 'UTF-8')) throw new \InvalidArgumentException('search_or_page');
        $order = match ($sort) {
            'part' => self::partOrder(),
            'title' => 'i.title,i.id',
            'newest' => 'CASE WHEN i.publication_date IS NULL THEN 1 ELSE 0 END,i.publication_date DESC,i.title,i.id',
            default => throw new \InvalidArgumentException('sort'),
        };
        $series = $this->rows('SELECT id,display_name,description,revision,merged_into FROM *PREFIX*library_series WHERE user_id=? AND id=?', [$uid, $id])[0] ?? null;
        if ($series === null) throw new \OutOfBoundsException('series');
        $from = ' FROM *PREFIX*library_item_series l INNER JOIN *PREFIX*library_items i ON i.id=l.item_id AND i.user_id=l.user_id INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE l.user_id=? AND l.series_id=? AND i.marked_for_deletion_at IS NULL AND f.scan_status <> ?';
        $params = [$uid, $id, 'missing'];
        $count = $this->rows('SELECT COUNT(*) AS n' . $from, $params)[0];
        $parts = $this->rows('SELECT DISTINCT l.part_number' . $from . ' AND l.part_number IS NOT NULL', $params);
        $volumeGaps = self::volumeGaps(array_column($parts, 'part_number'));
        if (trim($search) !== '') {
            $from .= " AND LOWER(i.title) LIKE ? ESCAPE '!'";
            $params[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($search))) . '%';
        }
        $matching = trim($search) === '' ? (int)$count['n'] : (int)$this->rows('SELECT COUNT(*) AS n' . $from, $params)[0]['n'];
        $books = $this->rows('SELECT i.id,i.title,i.starred,i.creators,i.publication_date,l.part_number,l.source_name,i.cover_revision,f.etag,f.extension,f.scan_status' . $from . ' ORDER BY ' . $order . ' LIMIT 51 OFFSET ' . (($page - 1) * 50), $params);
        return ['series' => $series, 'volumeGaps' => $volumeGaps, 'books' => array_slice($books, 0, 50), 'bookCount' => (int)$count['n'], 'matchingCount' => $matching, 'page' => $page, 'hasNext' => count($books) > 50];
    }
    public function update(string $uid, int $id, int $revision, string $name, string $description): ?array {
        if ($revision < 1 || mb_strlen($name) > 255 || mb_strlen($description) > 10000 || !mb_check_encoding($name . $description, 'UTF-8') || preg_match('/[\p{Cc}]/u', $name)) throw new \InvalidArgumentException('series');
        $name = trim($name);
        if ($name === '') throw new \InvalidArgumentException('series');
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('UPDATE *PREFIX*library_series_state SET updated_at=? WHERE user_id=?', [time(), $uid]);
            $before = $this->rows('SELECT display_name FROM *PREFIX*library_series WHERE user_id=? AND id=?', [$uid, $id])[0] ?? null;
            $affected = $this->db->executeStatement('UPDATE *PREFIX*library_series SET display_name=?,description=?,revision=revision+1 WHERE user_id=? AND id=? AND revision=? AND merged_into IS NULL', [$name, trim($description) === '' ? null : trim($description), $uid, $id, $revision]);
            if ($affected !== 1) {
                $exists = $this->rows('SELECT id FROM *PREFIX*library_series WHERE user_id=? AND id=?', [$uid, $id]);
                if (!$exists) throw new \OutOfBoundsException('series');
                throw new ListConflictException('series_revision');
            }
            $ids = [];
            if ($before['display_name'] !== $name) {
                $ids = array_map('intval', array_column($this->rows('SELECT item_id FROM *PREFIX*library_item_series WHERE user_id=? AND series_id=? AND slot=0 ORDER BY item_id', [$uid, $id]), 'item_id'));
            }
            $this->db->commit();
            return $ids ? ['ids'=>$ids] : null;
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }
}
