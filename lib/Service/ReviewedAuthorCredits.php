<?php
declare(strict_types=1);
namespace OCA\Library\Service;

final class ReviewedAuthorCredits {
    public function __construct(private \OCP\IDBConnection $db) {}

    /** Return account-owned matches in a single query, keeping homonyms distinct. */
    public function matches(string $uid, array $names): array {
        $keys = [];
        foreach ($names as $name) {
            try { $keys[$name] = AuthorIdentity::name($name)['comparison_key']; }
            catch (\InvalidArgumentException) { continue; }
        }
        if (!$keys) return [];
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $rows = $this->db->executeQuery("SELECT id,display_name,sort_name,comparison_key FROM *PREFIX*library_authors
            WHERE user_id=? AND merged_into IS NULL AND comparison_key IN ($marks) ORDER BY id", [$uid, ...array_values($keys)])->fetchAll();
        $byKey = [];
        foreach ($rows as $row) $byKey[$row['comparison_key']][] = ['id'=>(int)$row['id'], 'name'=>$row['display_name'], 'sort'=>$row['sort_name']];
        return array_map(static fn($key) => $byKey[$key] ?? [], $keys);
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
