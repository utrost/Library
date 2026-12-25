<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

/** Indexed, account-owned topic identities. All relationship changes hold the account row lock. */
final class SubjectHierarchy {
    public function __construct(private IDBConnection $db) {}

    public function indexed(string $uid): bool {
        return (int)$this->db->executeQuery('SELECT indexed FROM *PREFIX*library_subject_topics WHERE user_id=?', [$uid])->fetchOne() === 1;
    }

    public function lock(string $uid): void {
        $this->db->insertIfNotExist('*PREFIX*library_subject_topics', ['user_id'=>$uid, 'links_json'=>'[]'], ['user_id']);
        $this->db->executeStatement('UPDATE *PREFIX*library_subject_topics SET indexed=indexed WHERE user_id=?', [$uid]);
    }

    public function id(string $uid, string $label, bool $create = false): ?int {
        $key = hash('sha256', mb_strtolower($label));
        if ($create) {
            $this->db->insertIfNotExist('*PREFIX*library_topic_nodes', ['user_id'=>$uid, 'label_key'=>$key, 'label'=>$label], ['user_id','label_key']);
        }
        $id = $this->db->executeQuery('SELECT id FROM *PREFIX*library_topic_nodes WHERE user_id=? AND label_key=?', [$uid,$key])->fetchOne();
        return $id === false ? null : (int)$id;
    }

    public function label(string $uid, int $id): ?string {
        $value = $this->db->executeQuery('SELECT label FROM *PREFIX*library_topic_nodes WHERE user_id=? AND id=?', [$uid,$id])->fetchOne();
        return $value === false ? null : (string)$value;
    }

    public function caption(string $uid, int $id): ?string {
        return $this->db->executeQuery('SELECT caption FROM *PREFIX*library_topic_nodes WHERE user_id=? AND id=?',[$uid,$id])->fetchOne() ?: null;
    }

    public function setCaption(string $uid, int $id, string $caption): void {
        if ($this->label($uid,$id) === null) throw new \OutOfBoundsException('unknown_topic');
        $this->db->executeStatement('UPDATE *PREFIX*library_topic_nodes SET caption=? WHERE user_id=? AND id=?',[$caption === '' ? null : $caption,$uid,$id]);
    }

    public function links(string $uid): array {
        return $this->db->executeQuery('SELECT c.label AS child,p.label AS parent FROM *PREFIX*library_topic_links e
            JOIN *PREFIX*library_topic_nodes c ON c.user_id=e.user_id AND c.id=e.child_id
            JOIN *PREFIX*library_topic_nodes p ON p.user_id=e.user_id AND p.id=e.parent_id
            WHERE e.user_id=? ORDER BY c.id,p.id', [$uid])->fetchAllAssociative();
    }

    public function hasRelationships(string $uid): bool {
        return (bool)$this->db->executeQuery('SELECT 1 FROM *PREFIX*library_topic_links WHERE user_id=? LIMIT 1', [$uid])->fetchOne();
    }

    /** Only nodes with children can extend recorded-label suggestions. */
    public function matchingParents(string $uid, string $term): array {
        $pattern = '%' . strtr(mb_strtolower($term), ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%';
        return $this->db->executeQuery("SELECT n.label FROM *PREFIX*library_topic_nodes n
            WHERE n.user_id=? AND (LOWER(n.label) LIKE ? ESCAPE '!' OR LOWER(n.caption) LIKE ? ESCAPE '!')
            AND EXISTS (SELECT 1 FROM *PREFIX*library_topic_links e WHERE e.user_id=n.user_id AND e.parent_id=n.id)
            ORDER BY CASE WHEN LOWER(n.label)=? OR LOWER(n.caption)=? THEN 0 ELSE 1 END,n.label LIMIT 40",
            [$uid,$pattern,$pattern,mb_strtolower($term),mb_strtolower($term)])->fetchFirstColumn();
    }

    public function connect(string $uid, string $parent, string $child): void {
        $this->db->insertIfNotExist('*PREFIX*library_topic_links', ['user_id'=>$uid, 'parent_id'=>$this->id($uid,$parent,true), 'child_id'=>$this->id($uid,$child,true)], ['user_id','parent_id','child_id']);
    }

    public function disconnect(string $uid, string $parent, string $child): void {
        $this->db->executeStatement('DELETE FROM *PREFIX*library_topic_links WHERE user_id=? AND parent_id=? AND child_id=?',
            [$uid,$this->id($uid,$parent),$this->id($uid,$child)]);
    }

    /** One indexed frontier; input labels include the approved variants of each topic. */
    public function neighbors(string $uid, array $labels, bool $parents): array {
        [$from,$to] = $parents ? ['child_id','parent_id'] : ['parent_id','child_id'];
        $keys = array_unique(array_map(static fn(string $s) => hash('sha256', mb_strtolower($s)), $labels));
        $rows = [];
        foreach (array_chunk($keys, 250) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $sql = "SELECT n.label AS source,t.label AS target FROM *PREFIX*library_topic_nodes n
                JOIN *PREFIX*library_topic_links e ON e.user_id=n.user_id AND e.$from=n.id
                JOIN *PREFIX*library_topic_nodes t ON t.user_id=e.user_id AND t.id=e.$to
                WHERE n.user_id=? AND n.label_key IN ($marks)";
            array_push($rows, ...$this->db->executeQuery($sql, [$uid,...$chunk])->fetchAllAssociative());
        }
        return $rows;
    }

    /** Fetch a single level. Ordering by label and ID keeps pagination deterministic. */
    public function page(string $uid, ?int $focus, bool $parents, int $offset, string $term = '', bool $descending = false): array {
        $sql = 'SELECT n.id,n.label,n.caption FROM *PREFIX*library_topic_nodes n ';
        $args = [$uid];
        if ($focus === null) {
            $sql .= 'WHERE n.user_id=?';
            if ($term === '') {
                $sql .= ' AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_topic_links e WHERE e.user_id=n.user_id AND e.child_id=n.id)';
            }
        } else {
            [$from,$to] = $parents ? ['child_id','parent_id'] : ['parent_id','child_id'];
            $sql .= "JOIN *PREFIX*library_topic_links e ON e.user_id=n.user_id AND e.$to=n.id WHERE e.user_id=? AND e.$from=?";
            $args[] = $focus;
        }
        if ($term !== '') {
            $sql .= " AND (LOWER(n.label) LIKE ? ESCAPE '!' OR LOWER(n.caption) LIKE ? ESCAPE '!')";
            $args[] = '%' . strtr(mb_strtolower($term), ['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
            $args[] = end($args);
        }
        $order = $descending ? 'n.label DESC,n.id DESC' : 'n.label,n.id';
        return $this->db->executeQuery($sql." ORDER BY $order LIMIT 41 OFFSET ".max(0,$offset), $args)->fetchAllAssociative();
    }
}
