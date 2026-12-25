<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

/** Resolve the saved assignment, including books that have left the source profile. */
final class DirectoryChangeBooks {
    public function __construct(private IDBConnection $db) {}

    /** @return array<int,int> Book ID to the revision of its first affected link. */
    public function revisions(string $uid, string $field, string $operation): array {
        return $this->snapshot($uid, $field, $operation)['revisions'];
    }

    /** Return the verified per-book links for later revalidation by the filing worker. */
    public function snapshot(string $uid, string $field, string $operation): array {
        if (!preg_match('/^[a-f0-9]{32}$/D', $operation)) throw new \InvalidArgumentException('operation');
        [$table, $links, $order] = match ($field) {
            'authors' => ['library_author_operations', 'library_item_authors', 'position'],
            'series' => ['library_series_operations', 'library_item_series', 'slot'],
            default => throw new \InvalidArgumentException('field'),
        };
        $raw = $this->db->executeQuery("SELECT payload FROM *PREFIX*$table WHERE user_id=? AND id=? AND undone=0", [$uid, $operation])->fetchOne();
        if ($raw === false) throw new \OutOfBoundsException('operation');
        $saved = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        $after = $saved['after'];
        if (($saved['kind'] ?? '') === 'single_item') $after = [(int)$after['item_id'] => $after];
        $revisions = [];
        $linksByBook = [];
        foreach (array_chunk($after, 400, true) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $primary = $field === 'series' ? ' AND slot=0' : '';
            $rows = $this->db->executeQuery("SELECT * FROM *PREFIX*$links WHERE user_id=? AND item_id IN ($marks)$primary ORDER BY item_id,$order", [$uid, ...array_keys($chunk)])->fetchAllAssociative();
            $current = [];
            foreach ($rows as $row) $current[(int)$row['item_id']][] = $row;
            foreach ($chunk as $item => $snapshot) {
                $expected = $field === 'series' ? [$snapshot] : $snapshot;
                if (($current[$item] ?? []) !== $expected) throw new \DomainException('assignment_changed');
                $linksByBook[(int)$item] = $expected;
                $revisions[(int)$item] = (int)$expected[0]['revision'];
            }
        }
        return ['revisions'=>$revisions, 'links'=>$linksByBook, 'source'=>$saved['before']['source'] ?? []];
    }
}
