<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;

final class SubjectTopics {
    private const MAX_EDGES = 256;
    private const MAX_FILTERS = 8;
    private array $aliases = [];
    private array $graphs = [];

    public function __construct(private IDBConnection $db, private MetadataValueMappingService $mappings) {}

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

    public function graph(string $uid): array {
        return $this->graphs[$uid] ??= $this->canonicalEdges($uid, $this->read($uid));
    }

    public function sources(string $uid, string $label): array {
        $labels = self::descendants($this->graph($uid), $this->canonical($uid, $label));
        foreach ($this->aliases($uid) as $source => $target) {
            if (isset($labels[mb_strtolower($target)])) $labels[$source] = $source;
        }
        return array_keys($labels);
    }

    public function edit(string $uid, string $child, string $parent, bool $remove): array {
        $child = $this->canonical($uid, self::label($child));
        $parent = $this->canonical($uid, self::label($parent));
        if ($child === '' || $parent === '') throw new \InvalidArgumentException('invalid_topic');
        $this->db->beginTransaction();
        try {
            $this->db->insertIfNotExist('*PREFIX*library_subject_topics', ['user_id' => $uid, 'links_json' => '[]'], ['user_id']);
            $this->db->executeStatement('UPDATE *PREFIX*library_subject_topics SET user_id=user_id WHERE user_id=?', [$uid]);
            $edges = $this->canonicalEdges($uid, $this->read($uid));
            $childKey = mb_strtolower($child);
            $parentKey = mb_strtolower($parent);
            $edges = array_values(array_filter($edges, static fn(array $edge): bool =>
                mb_strtolower($edge['child']) !== $childKey || mb_strtolower($edge['parent']) !== $parentKey));
            if (!$remove) {
                if (isset(self::descendants($edges, $child)[$parentKey])) throw new \DomainException('subject_cycle');
                $edges[] = ['child' => $child, 'parent' => $parent];
            }
            $json = json_encode($edges, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (count($edges) > self::MAX_EDGES || strlen($json) > 60000) throw new \LengthException('subject_link_limit');
            $this->db->executeStatement('UPDATE *PREFIX*library_subject_topics SET links_json=? WHERE user_id=?', [$json, $uid]);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $this->graphs[$uid] = $edges;
    }
}
