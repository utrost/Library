<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;

final class SubjectTopics {
    private const MAX_FILTERS = 8;
    private array $aliases = [];
    private array $graphs = [];

    private SubjectHierarchy $hierarchy;

    public function __construct(private IDBConnection $db, private MetadataValueMappingService $mappings) {
        $this->hierarchy = new SubjectHierarchy($db);
    }

    public static function label(mixed $value, bool $multiline = false): string {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return '';
        // Stored subjects can contain line breaks. Keep them in exact catalogue lookups.
        $controls = $multiline ? '/(?![\r\n\t])\p{Cc}/u' : '/\p{Cc}/u';
        if (preg_match($controls, $value)) return '';
        $value = trim($value);
        return mb_strlen($value) <= 255 ? $value : '';
    }

    /** Keep the existing single-subject URL while adding an independent AND group per label. */
    public static function filters(array $params): array {
        $raw = $params['subjectFilters'] ?? '';
        $extra = is_string($raw) && strlen($raw) <= 9000 ? json_decode($raw, true, 4) : null;
        $labels = [];
        foreach ([$params['subject'] ?? '', ...array_slice(is_array($extra) ? array_values($extra) : [], 0, self::MAX_FILTERS)] as $value) {
            $label = self::label($value, multiline: true);
            if ($label !== '') $labels[mb_strtolower($label)] = $label;
        }
        return array_slice(array_values($labels), 0, self::MAX_FILTERS);
    }

    public function aliases(string $uid): array {
        if (!isset($this->aliases[$uid])) {
            $this->aliases[$uid] = [];
            foreach ($this->mappings->mappings($uid, 'subject') as $mapping) {
                $this->aliases[$uid][mb_strtolower($mapping['source_value'])] = $mapping['target_value'];
            }
        }
        return $this->aliases[$uid];
    }

    public function canonical(string $uid, string $value): string {
        return $this->aliases($uid)[mb_strtolower($value)] ?? $value;
    }

    private function read(string $uid): array {
        $result = $this->db->executeQuery('SELECT links_json FROM *PREFIX*library_subject_topics WHERE user_id=?', [$uid]);
        try {
            $raw = $result->fetchOne();
            return $raw === false ? [] : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } finally {
            $result->closeCursor();
        }
    }

    /** Return a keyed set of the topic and every descendant, visiting each topic once. */
    public static function descendants(array $edges, string $label): array {
        $children = [];
        foreach ($edges as $edge) $children[mb_strtolower($edge['parent'])][] = $edge['child'];
        $pending = [$label];
        $found = [];
        while ($pending) {
            $next = array_pop($pending);
            $key = mb_strtolower($next);
            if (isset($found[$key])) continue;
            $found[$key] = $next;
            foreach ($children[$key] ?? [] as $child) $pending[] = $child;
        }
        return $found;
    }

    private function canonicalEdges(string $uid, array $stored): array {
        if (!$this->aliases($uid)) return $stored;
        $edges = [];
        foreach ($stored as $edge) {
            $child = $this->canonical($uid, $edge['child']);
            $parent = $this->canonical($uid, $edge['parent']);
            $key = mb_strtolower($child);
            // Aliases can change independently. Ignore links whose resolved labels would form a cycle.
            if (isset(self::descendants($edges, $child)[mb_strtolower($parent)])) continue;
            $edges[$key . "\0" . mb_strtolower($parent)] = ['child' => $child, 'parent' => $parent];
        }
        return array_values($edges);
    }

    /** When approved variants name graph nodes, resolve their links using the legacy cycle rule. */
    private array $mappedNodes = [];

    public function hasMappedNodes(string $uid): bool {
        if (!array_key_exists($uid,$this->mappedNodes)) {
            $keys = array_map(static fn(string $label) => hash('sha256',$label), array_keys($this->aliases($uid)));
            $this->mappedNodes[$uid] = $keys && (bool)$this->db->executeQuery(
                'SELECT 1 FROM *PREFIX*library_topic_nodes WHERE user_id=? AND label_key IN (' . implode(',',array_fill(0,count($keys),'?')) . ') LIMIT 1',
                [$uid,...$keys]
            )->fetchOne();
        }
        return $this->mappedNodes[$uid];
    }

    /** Page resolved labels after an alias has joined two previously distinct topic identities. */
    public function mappedPage(string $uid, ?string $focus, bool $parents, int $offset, string $term = ''): array {
        $edges = $this->graph($uid);
        $children = [];
        foreach ($edges as $edge) $children[mb_strtolower($edge['child'])] = true;
        $labels = [];
        if ($focus === null) {
            $cursor = $this->db->executeQuery('SELECT label FROM *PREFIX*library_topic_nodes WHERE user_id=?',[$uid]);
            while (($raw = $cursor->fetchOne()) !== false) {
                $label = $this->canonical($uid,$raw);
                $key = mb_strtolower($label);
                if (($term !== '' || !isset($children[$key])) && mb_stripos($label,$term) !== false) $labels[$key] = $label;
            }
        } else {
            foreach ($edges as $edge) {
                $source = $edge[$parents ? 'child' : 'parent'];
                $label = $edge[$parents ? 'parent' : 'child'];
                if (mb_strtolower($source) === mb_strtolower($focus) && mb_stripos($label,$term) !== false) $labels[mb_strtolower($label)] = $label;
            }
        }
        ksort($labels,SORT_STRING);
        return array_map(fn(string $label) => ['label'=>$label,'id'=>$this->hierarchy->id($uid,$label)],array_values(array_slice($labels,$offset,41)));
    }

    public function graph(string $uid): array {
        return $this->graphs[$uid] ??= $this->canonicalEdges($uid, $this->hierarchy->indexed($uid) ? $this->hierarchy->links($uid) : $this->read($uid));
    }

    /** Reachable subjects only. Shared discovery uses the upward edges of accessible books. */
    public function walk(string $uid, string $label, bool $parents = false): array {
        $label = $this->canonical($uid, $label);
        $seen = [mb_strtolower($label) => $label];
        $edges = [];
        $front = $seen;
        $aliases = $this->aliases($uid);
        $indexed = $this->hierarchy->indexed($uid);
        $indexed = $indexed && !$this->hasMappedNodes($uid);
        $legacy = $indexed ? [] : $this->graph($uid);
        while ($front) {
            $labels = $front;
            foreach ($aliases as $raw => $target) {
                if (isset($front[mb_strtolower($target)])) $labels[$raw] = $raw;
            }
            if ($indexed) {
                $next = $this->hierarchy->neighbors($uid,array_values($labels),$parents);
            } else {
                $next = [];
                foreach ($legacy as $edge) {
                    $from = $edge[$parents ? 'child' : 'parent'];
                    if (isset($front[mb_strtolower($from)])) $next[] = ['source'=>$from,'target'=>$edge[$parents ? 'parent' : 'child']];
                }
            }
            $front = [];
            foreach ($next as $link) {
                $source = $this->canonical($uid,$link['source']);
                $target = $this->canonical($uid,$link['target']);
                $key = mb_strtolower($target);
                $edge = $parents ? ['parent'=>$target,'child'=>$source] : ['parent'=>$source,'child'=>$target];
                if (mb_strtolower($source) === $key) continue;
                $edges[json_encode($edge, JSON_THROW_ON_ERROR)] = $edge;
                if (!isset($seen[$key])) $front[$key] = $seen[$key] = $target;
            }
        }
        return ['labels'=>$seen, 'edges'=>array_values($edges)];
    }

    /** Candidate labels still need a scoped, readable publication before being suggested. */
    public function matchingBranches(string $uid, string $term): array {
        if ($this->hierarchy->indexed($uid)) {
            $parents = $this->hierarchy->matchingParents($uid,$term);
        } else {
            $parents = array_filter(array_column($this->graph($uid),'parent'), static fn($label) => mb_stripos($label,$term) !== false);
        }
        $branches = [];
        foreach (array_unique($parents) as $parent) {
            $label = $this->canonical($uid,$parent);
            $branches[$label] = $this->sources($uid,$label);
        }
        return $branches;
    }

    /** Bound the number of paths rendered for a diamond-shaped graph. The directory can navigate every parent. */
    public function bookPaths(string $uid, array $subjects): array {
        if (!$subjects) return [];
        $hasLinks = $this->hierarchy->indexed($uid) ? $this->hierarchy->hasRelationships($uid) : (bool)$this->graph($uid);
        if (!$hasLinks) return [];
        $groups = [];
        $nodes = [];
        foreach (array_unique($subjects) as $direct) {
            $walk = $this->walk($uid,$direct,true);
            if (!$walk['edges']) continue;
            $parents = [];
            foreach ($walk['edges'] as $edge) {
                $parents[mb_strtolower($edge['child'])][] = $edge['parent'];
            }
            $stack = [[$this->canonical($uid,$direct)]];
            $paths = [];
            while ($stack && count($paths) < 4) {
                $path = array_pop($stack);
                $up = $parents[mb_strtolower(end($path))] ?? [];
                if ($up) {
                    sort($up,SORT_STRING);
                    foreach (array_reverse($up) as $parent) {
                        if (!in_array($parent,$path,true)) $stack[] = [...$path,$parent];
                    }
                    continue;
                }
                $steps = [];
                foreach (array_reverse($path) as $label) {
                    if (!isset($nodes[$label])) {
                        $id = $this->hierarchy->id($uid,$label);
                        $nodes[$label] = ['label'=>$label,'caption'=>$id === null ? $label : ($this->hierarchy->caption($uid,$id) ?? $label)];
                    }
                    $steps[] = $nodes[$label];
                }
                $paths[] = $steps;
            }
            $groups[] = ['subject'=>$direct,'paths'=>$paths,'more'=>(bool)$stack];
        }
        return $groups;
    }

    /** Display labels of every reachable parent, in deterministic file order. */
    public function fileParents(string $uid, array $direct): array {
        $this->invalidate($uid);
        $parents = [];
        foreach ($direct as $label) {
            $walk = $this->walk($uid,$label,true);
            foreach ($walk['edges'] as $edge) {
                $parent = $edge['parent'];
                $key = mb_strtolower($parent);
                if (isset($parents[$key])) continue;
                $id = $this->hierarchy->id($uid,$parent);
                $parents[$key] = $id === null ? $parent : ($this->hierarchy->caption($uid,$id) ?? $parent);
            }
        }
        $labels = array_values(array_unique($parents));
        sort($labels,SORT_STRING);
        return $labels;
    }

    public function sources(string $uid, string $label): array {
        $labels = $this->walk($uid,$label)['labels'];
        foreach ($this->aliases($uid) as $source => $target) {
            if (isset($labels[mb_strtolower($target)])) $labels[$source] = $source;
        }
        return array_keys($labels);
    }

    /** Preview what identifying these labels as one topic would do to direct links. */
    public function mergeImpact(string $uid, array $sources, string $target): array {
        $targetKey = mb_strtolower($target);
        $replace = array_fill_keys(array_map('mb_strtolower',$sources),true);
        $graph = $this->graph($uid);
        $seen = [];
        $affected = [];
        foreach ($graph as $edge) {
            $parent = mb_strtolower($edge['parent']);
            $child = mb_strtolower($edge['child']);
            $afterParent = isset($replace[$parent]) ? $targetKey : $parent;
            $afterChild = isset($replace[$child]) ? $targetKey : $child;
            $key = $afterParent . "\0" . $afterChild;
            $seen[$key][] = $edge;
        }
        $merged = [];
        foreach ($seen as $key=>$original) {
            [$parent,$child] = explode("\0",$key,2);
            $merged[] = ['parent'=>$parent,'child'=>$child];
            if (count($original)>1) foreach ($original as $edge) $affected[] = $edge + ['reason'=>'duplicate'];
        }
        foreach ($merged as $edge) {
            if ($edge['child'] !== $targetKey && $edge['parent'] !== $targetKey) continue;
            if (isset(self::descendants($merged,$edge['child'])[$edge['parent']])) {
                foreach ($seen[$edge['parent']."\0".$edge['child']] as $original) $affected[] = $original + ['reason'=>'cycle'];
            }
        }
        return $affected;
    }

    /** Hash the ordered owner posting list without loading a popular branch's books into memory. */
    private function publicationDigest(string $uid, array $labels): string {
        foreach ($this->aliases($uid) as $source => $target) {
            if (isset($labels[mb_strtolower($target)])) $labels[$source] = $source;
        }
        $keys = array_keys($labels);
        $marks = implode(',',array_fill(0,count($keys),'?'));
        $result = $this->db->executeQuery("SELECT DISTINCT item_id FROM *PREFIX*library_item_facets
            WHERE user_id=? AND facet_type='subject' AND normalized_value IN ($marks) ORDER BY item_id",[$uid,...$keys]);
        $hash = hash_init('sha256');
        while (($id=$result->fetchOne()) !== false) hash_update($hash,$id."\n");
        $result->closeCursor();
        return hash_final($hash);
    }

    /** One legacy account is a bounded batch of at most 256 links. Compare under the write lock. */
    private function migrateLocked(string $uid): void {
        if ($this->hierarchy->indexed($uid)) return;
        $legacy = $this->read($uid);
        foreach ($legacy as $edge) $this->hierarchy->connect($uid, $edge['parent'], $edge['child']);
        $expected = $this->canonicalEdges($uid, $legacy);
        $actual = $this->canonicalEdges($uid, $this->hierarchy->links($uid));
        sort($expected);
        sort($actual);
        if ($expected !== $actual) throw new \DomainException('subject_migration_mismatch');
        foreach (array_unique(array_column($expected,'parent')) as $label) {
            $before = self::descendants($expected,$label);
            $after = self::descendants($actual,$label);
            if (array_diff_key($before,$after) || array_diff_key($after,$before) ||
                $this->publicationDigest($uid,$before) !== $this->publicationDigest($uid,$after)) {
                throw new \DomainException('subject_migration_mismatch');
            }
        }
        $this->db->executeStatement('UPDATE *PREFIX*library_subject_topics SET indexed=1 WHERE user_id=?', [$uid]);
    }

    public function migrateOne(): bool {
        $uid = $this->db->executeQuery('SELECT user_id FROM *PREFIX*library_subject_topics WHERE indexed=0 ORDER BY user_id LIMIT 1')->fetchOne();
        if ($uid === false) return false;
        $this->transaction((string)$uid, static fn() => null);
        return true;
    }

    public function transaction(string $uid, callable $work): mixed {
        $this->db->beginTransaction();
        try {
            $this->hierarchy->lock($uid);
            $this->invalidate($uid);
            $this->migrateLocked($uid);
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        } finally {
            $this->invalidate($uid);
        }
    }

    public function invalidate(string $uid): void {
        unset($this->graphs[$uid], $this->aliases[$uid], $this->mappedNodes[$uid]);
    }

    public function saveTopic(string $uid, string $label, string $caption): int {
        if ($label === '' || self::label($label) !== $label || self::label($caption) !== $caption) throw new \InvalidArgumentException('invalid_topic');
        return $this->transaction($uid,function () use ($uid,$label,$caption) {
            $id = $this->hierarchy->id($uid,$this->canonical($uid,$label),true);
            $this->hierarchy->setCaption($uid,$id,$caption);
            return $id;
        });
    }

    public function edit(string $uid, string $child, string $parent, bool $remove): array {
        $this->transaction($uid, fn() => $this->changeLocked($uid, $child, $parent, $remove));
        return $this->graph($uid);
    }

    public function changeLocked(string $uid, string $child, string $parent, bool $remove): void {
        $child = $this->canonical($uid, self::label($child));
        $parent = $this->canonical($uid, self::label($parent));
        if ($child === '' || $parent === '') throw new \InvalidArgumentException('invalid_topic');
        $edges = $this->graph($uid);
        $childKey = mb_strtolower($child);
        $parentKey = mb_strtolower($parent);
        if ($remove) {
            foreach ($this->hierarchy->links($uid) as $raw) {
                if (mb_strtolower($this->canonical($uid,$raw['child'])) === $childKey &&
                    mb_strtolower($this->canonical($uid,$raw['parent'])) === $parentKey) {
                    $this->hierarchy->disconnect($uid,$raw['parent'],$raw['child']);
                }
            }
        } else {
            if (isset(self::descendants($edges,$child)[$parentKey])) throw new \DomainException('subject_cycle');
            foreach ($edges as $edge) {
                if (mb_strtolower($edge['child']) === $childKey && mb_strtolower($edge['parent']) === $parentKey) throw new \DomainException('duplicate_topic_link');
            }
            $this->hierarchy->connect($uid,$parent,$child);
        }
        $this->invalidate($uid);
    }
}
