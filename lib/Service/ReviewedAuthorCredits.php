<?php
declare(strict_types=1);
namespace OCA\Library\Service;

final class ReviewedAuthorCredits {
    public function __construct(private \OCP\IDBConnection $db) {}

    private function comparisonKeys(array $names): array {
        $keys = [];
        foreach ($names as $name) {
            try { $keys[$name] = AuthorIdentity::name($name)['comparison_key']; }
            catch (\InvalidArgumentException) { continue; }
        }
        return $keys;
    }

    /** Return account-owned matches in a single query, keeping homonyms distinct. */
    public function matches(string $uid, array $names): array {
        $keys = $this->comparisonKeys($names);
        if (!$keys) return [];
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $rows = $this->db->executeQuery("SELECT id,display_name,sort_name,comparison_key FROM *PREFIX*library_authors
            WHERE user_id=? AND merged_into IS NULL AND comparison_key IN ($marks) ORDER BY id", [$uid, ...array_values($keys)])->fetchAll();
        $byKey = [];
        foreach ($rows as $row) $byKey[$row['comparison_key']][] = ['id'=>(int)$row['id'], 'name'=>$row['display_name'], 'sort'=>$row['sort_name']];
        return array_map(static fn($key) => $byKey[$key] ?? [], $keys);
    }

    /** Older name-only creations stored the display credit as both names at revision one. */
    public function repairInitialSorts(string $uid, array $newlyLinkedIds, array $offered): void {
        if (!$newlyLinkedIds || !$offered) return;
        $keys = array_flip($this->comparisonKeys($offered));
        $marks = implode(',', array_fill(0, count($newlyLinkedIds), '?'));
        $rows = $this->db->executeQuery("SELECT id,display_name,sort_name,field_sources,comparison_key FROM *PREFIX*library_authors
            WHERE user_id=? AND id IN ($marks) AND merged_into IS NULL AND revision=1",
            [$uid, ...$newlyLinkedIds])->fetchAll();
        foreach ($rows as $row) {
            $name = $row['display_name'];
            if ($name !== $row['sort_name'] || !isset($keys[$row['comparison_key']])) continue;
            $sources = json_decode($row['field_sources'] ?? '{}', true);
            // Both historical creation paths accepted only a name. Profile edits increment the revision.
            $source = $sources['sort_name'] ?? null;
            if (!in_array($source, ['credit', 'manual'], true) || $source !== ($sources['display_name'] ?? null)) continue;
            $sort = AuthorIdentity::forCreation(AuthorIdentity::name($name), 'credit')['sort_name'];
            if ($sort === $name) continue;
            $sources['sort_name'] = 'inferred';
            $this->db->executeStatement('UPDATE *PREFIX*library_authors SET sort_name=?,field_sources=?,revision=revision+1
                WHERE user_id=? AND id=? AND revision=1 AND merged_into IS NULL',
                [$sort, json_encode($sources, JSON_THROW_ON_ERROR), $uid, (int)$row['id']]);
        }
    }

    public static function validate(array $links, array $offered): void {
        foreach ($links as $link) {
            if (is_int($link) || is_string($link)) continue;
            if (!is_array($link) || array_keys($link) !== ['create'] || !in_array($link['create'], $offered, true)) {
                throw new \InvalidArgumentException('lookup_approval');
            }
        }
    }
}
