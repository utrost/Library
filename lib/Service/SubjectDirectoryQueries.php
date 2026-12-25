<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class SubjectDirectoryQueries {
    public function __construct(
        private IDBConnection $db,
        private ?SubjectTopics $subjectTopics,
        private \Closure $catalogueScope,
    ) {}

    /** Follow facet membership through the default owned catalogue joins. */
    public function mysqlSubjectBookJoins(string $membership): string {
        return "STRAIGHT_JOIN *PREFIX*library_items i FORCE INDEX (lib_catalogue_topic_page)
                ON i.id = $membership.item_id AND i.user_id = $membership.user_id AND i.marked_for_deletion_at IS NULL
            STRAIGHT_JOIN *PREFIX*library_files f FORCE INDEX (lib_catalogue_count_files)
                ON f.id = i.library_file_id AND f.user_id = i.user_id
            STRAIGHT_JOIN *PREFIX*library_roots r ON r.id = f.root_id";
    }

    public function subjectMembership(IQueryBuilder $query, string $uid, array $values) {
        $facet = $this->db->getQueryBuilder();
        $facet->select('topic.item_id')->from('library_item_facets', 'topic')
            ->where($facet->expr()->eq('topic.user_id', $query->createNamedParameter($uid)))
            ->andWhere($facet->expr()->eq('topic.facet_type', $query->createNamedParameter('subject')))
            ->andWhere($facet->expr()->in('topic.normalized_value', $query->createNamedParameter($values, IQueryBuilder::PARAM_STR_ARRAY)));
        return $query->expr()->in('i.id', $query->createFunction($facet->getSQL()));
    }

    /** Page visible keys in index order when one key corresponds to one display label. */
    private function globalSubjectKeys(string $uid, ?string $pattern, int $offset, string $direction): array {
        $visible = ($this->catalogueScope)($uid, []);
        $visible->select('i.id')->andWhere('i.id = candidate.item_id');
        $user = $visible->createNamedParameter($uid);
        $type = $visible->createNamedParameter('subject');
        $where = $pattern === null ? '' : ' AND candidate.normalized_value LIKE '
            . $visible->createNamedParameter($pattern) . " ESCAPE '!'";
        $result = $this->db->executeQuery('SELECT candidate.normalized_value FROM *PREFIX*library_item_facets candidate'
            . " WHERE candidate.user_id = $user AND candidate.facet_type = $type" . $where
            . ' AND EXISTS (' . $visible->getSQL() . ')'
            . " GROUP BY candidate.normalized_value ORDER BY candidate.normalized_value $direction LIMIT 41 OFFSET " . $offset,
            $visible->getParameters(), $visible->getParameterTypes());
        try {
            return $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
    }

    /** Count visible books in bounded windows of distinct subject keys. */
    private function mysqlGlobalSubjectDirectory(string $uid, ?string $pattern, int $offset, string $direction): array {
        $visibleBooks = $this->mysqlSubjectBookJoins('book_subject');
        $batch = 48;
        $after = null;
        $skip = $offset;
        $subjects = [];

        do {
            // Discover keys independently so the index can skip past duplicate subjects
            // before the database starts checking book visibility.
            $keys = $this->mysqlSubjectKeyWindow($uid, $pattern, $after, $batch, $direction);
            if ($keys === []) break;
            // The facet index has one row per item and normalized subject.
            $result = $this->db->executeQuery("SELECT book_subject.normalized_value,
                MIN(book_subject.facet_value) AS label,
                HEX(WEIGHT_STRING(MIN(book_subject.facet_value))) AS label_order,
                COUNT(*) AS book_count
                FROM *PREFIX*library_item_facets book_subject FORCE INDEX (library_facets_lookup)
                $visibleBooks
                WHERE book_subject.user_id = :owner AND book_subject.facet_type = 'subject'
                    AND book_subject.normalized_value IN (:subjectKeys)
                    AND f.scan_status NOT IN ('sidecar', 'missing')
                GROUP BY book_subject.normalized_value
                ORDER BY book_subject.normalized_value $direction",
                ['owner' => $uid, 'subjectKeys' => $keys], ['subjectKeys' => IQueryBuilder::PARAM_STR_ARRAY]);
            try {
                while (($row = $result->fetchAssociative()) !== false) {
                    if ($skip > 0) {
                        --$skip;
                        continue;
                    }
                    $subjects[] = $row;
                    if (count($subjects) === 41) break;
                }
            } finally {
                $result->closeCursor();
            }
            $after = $keys[count($keys) - 1];
        } while (count($subjects) < 41 && count($keys) === $batch);

        $page = array_slice($subjects, 0, 40);
        usort($page, static fn(array $a, array $b): int => $direction === 'DESC' ? strcmp($b['label_order'], $a['label_order']) : strcmp($a['label_order'], $b['label_order']));
        return [
            'subjects' => array_map(static fn(array $row): array => [
                'label' => $row['label'], 'count' => (int)$row['book_count'], 'recorded' => true,
            ], $page),
            'nextOffset' => count($subjects) > 40 ? $offset + 40 : null,
            'order' => 'name',
        ];
    }

    private function mysqlSubjectKeyWindow(string $uid, ?string $pattern, ?string $after, int $limit, string $direction): array {
        $params = [$uid, 'subject'];
        $range = '';
        if ($after !== null) {
            $range = $direction === 'DESC' ? ' AND normalized_value < ?' : ' AND normalized_value > ?';
            $params[] = $after;
        }
        $keysSql = 'SELECT normalized_value
            FROM *PREFIX*library_item_facets FORCE INDEX (library_facets_lookup)
            WHERE user_id = ? AND facet_type = ?' . $range . '
            GROUP BY user_id, facet_type, normalized_value';
        if ($pattern !== null) {
            // LIMIT keeps the wildcard predicate outside the grouped vocabulary,
            // so MariaDB can skip duplicate facet rows before checking the term.
            $keysSql = "SELECT normalized_value FROM ($keysSql LIMIT 18446744073709551615) subject_vocabulary
                WHERE normalized_value LIKE ? ESCAPE '!'";
            $params[] = $pattern;
        }
        $order = $pattern === null ? 'user_id, facet_type, normalized_value' : 'normalized_value';
        $result = $this->db->executeQuery($keysSql . " ORDER BY $order $direction LIMIT $limit", $params);
        try {
            return $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
    }

    private function subjectExpressions(IQueryBuilder $scope, array $aliases, string $table): array {
        $label = "$table.facet_value";
        $key = "$table.normalized_value";
        if ($aliases !== []) {
            $labels = [];
            $canonicalKeys = [];
            foreach ($aliases as $source => $target) {
                $labels[] = 'WHEN ' . $scope->createNamedParameter((string)$source) . ' THEN ' . $scope->createNamedParameter($target);
                $canonicalKeys[] = 'WHEN ' . $scope->createNamedParameter((string)$source) . ' THEN ' . $scope->createNamedParameter(mb_strtolower($target));
            }
            $label = "CASE $key " . implode(' ', $labels) . " ELSE $label END";
            $key = "CASE $key " . implode(' ', $canonicalKeys) . " ELSE $key END";
        }
        return [$label, $key];
    }

    private function topicSearch(?string $pattern, string $search, array $aliases, array &$params, array &$types): string {
        $where = '';
        if ($pattern !== null) {
            $params['topicSearch'] = $pattern;
            $where = " WHERE topic_key LIKE :topicSearch ESCAPE '!'";
            $aliasMatches = array_values(array_filter($aliases, static fn(string $source): bool => str_contains($source, $search), ARRAY_FILTER_USE_KEY));
            if ($aliasMatches) {
                $params['topicAliases'] = array_unique(array_map('mb_strtolower', $aliasMatches));
                $types['topicAliases'] = IQueryBuilder::PARAM_STR_ARRAY;
                $where .= ' OR topic_key IN (:topicAliases)';
            }
        }
        return $where;
    }

    private function readPage(int $offset, ?int $nextOffset, string $order, string $sql, array $params, array $types): array {
        $result = $this->db->executeQuery($sql, $params, $types);
        try {
            $rows = $result->fetchAll();
        } finally {
            $result->closeCursor();
        }
        return [
            'subjects' => array_map(static fn(array $row): array => ['label' => $row['label'], 'count' => (int)$row['count'], 'recorded' => (bool)$row['recorded']],
                array_slice($rows, 0, 40)),
            'nextOffset' => $nextOffset ?? (count($rows) > 40 ? $offset + 40 : null),
            'order' => $order,
        ];
    }

    /** Only subjects affected by an alias can contain overlapping memberships. */
    private function mysqlAliasedDirectory(string $uid, array $aliases, ?string $pattern, string $search, int $offset, string $direction): array {
        $bindings = $this->db->getQueryBuilder();
        [$label, $key] = $this->subjectExpressions($bindings, $aliases, 'topic');
        $mappedKeys = array_values(array_unique(array_merge(array_map('strval', array_keys($aliases)), array_map('mb_strtolower', $aliases))));
        $params = $bindings->getParameters() + ['owner' => $uid, 'ordinary' => $mappedKeys, 'mapped' => $mappedKeys];
        $types = $bindings->getParameterTypes() + ['ordinary' => IQueryBuilder::PARAM_STR_ARRAY, 'mapped' => IQueryBuilder::PARAM_STR_ARRAY];
        $where = $this->topicSearch($pattern, $search, $aliases, $params, $types);
        $visible = ' FROM *PREFIX*library_item_facets topic FORCE INDEX (library_facets_lookup) '
            . $this->mysqlSubjectBookJoins('topic')
            . " WHERE topic.user_id=:owner AND topic.facet_type='subject' AND f.scan_status NOT IN ('sidecar','missing')";
        $ordinary = "SELECT topic.normalized_value AS topic_key, MIN(topic.facet_value) AS label, COUNT(*) AS count, 1 AS recorded
            $visible AND topic.normalized_value NOT IN (:ordinary) GROUP BY topic.normalized_value";
        $mapped = "SELECT topic_key, MIN(topic_label) AS label, COUNT(DISTINCT book_id) AS count, MAX(facet_value=topic_label) AS recorded
            FROM (SELECT i.id AS book_id, topic.facet_value, $label AS topic_label, $key AS topic_key
                  $visible AND topic.normalized_value IN (:mapped)) candidates GROUP BY topic_key";
        return $this->readPage($offset, null, 'name',
            "SELECT label,count,recorded FROM ($ordinary UNION ALL $mapped) directory$where ORDER BY label $direction LIMIT 41 OFFSET $offset",
            $params, $types);
    }

    /** Aggregate only the current catalogue scope. Aliases collapse before distinct-book counting. */
    public function subjectDirectory(string $uid, array $filters, string $term, int $offset, bool $recordedOnly = false, string $sort = ''): array {
        $direction = $sort === 'name_desc' ? 'DESC' : 'ASC';
        $aliases = $recordedOnly ? [] : ($this->subjectTopics?->aliases($uid) ?? []);
        $global = !array_filter(array_diff_key($filters, array_flip(['view', 'sort', 'searchScope'])));
        $search = mb_strtolower($term);
        $pattern = $search === '' ? null : DirectorySearch::pattern($search);
        $indexed = $global && $aliases === [];
        if ($global && $this->db->getDatabaseProvider() === 'mysql') {
            return $indexed ? $this->mysqlGlobalSubjectDirectory($uid, $pattern, $offset, $direction)
                : $this->mysqlAliasedDirectory($uid, $aliases, $pattern, $search, $offset, $direction);
        }
        $nextOffset = null;
        $scope = ($this->catalogueScope)($uid, $filters);
        $scope->innerJoin('i', 'library_item_facets', 'discovery_subject', $scope->expr()->andX(
            $scope->expr()->eq('discovery_subject.item_id', 'i.id'),
            $scope->expr()->eq('discovery_subject.user_id', 'i.user_id'),
            $scope->expr()->eq('discovery_subject.facet_type', $scope->createNamedParameter('subject')),
        ));
        if ($indexed) {
            $keys = $this->globalSubjectKeys($uid, $pattern, $offset, $direction);
            if ($keys === []) return ['subjects' => [], 'nextOffset' => null, 'order' => 'name'];
            $nextOffset = count($keys) > 40 ? $offset + 40 : null;
            $scope->andWhere($scope->expr()->in('discovery_subject.normalized_value',
                $scope->createNamedParameter(array_slice($keys, 0, 40), IQueryBuilder::PARAM_STR_ARRAY)));
        }
        [$label, $key] = $this->subjectExpressions($scope, $aliases, 'discovery_subject');
        $scope->selectAlias('i.id', 'book_id')->addSelect('discovery_subject.facet_value')
            ->addSelect($scope->createFunction($label . ' AS topic_label'), $scope->createFunction($key . ' AS topic_key'));
        $params = $scope->getParameters();
        $types = $scope->getParameterTypes();
        $where = $this->topicSearch($indexed ? null : $pattern, $search, $aliases, $params, $types);
        $byName = $global || $sort !== '';
        $order = $byName ? "topic_key $direction" : 'count DESC, MIN(topic_label) ASC';
        $pagination = $indexed ? '' : ' LIMIT 41 OFFSET ' . $offset;
        return $this->readPage($offset, $nextOffset, $byName ? 'name' : 'count',
            'SELECT MIN(topic_label) AS label, COUNT(DISTINCT book_id) AS count, MAX(CASE WHEN facet_value = topic_label THEN 1 ELSE 0 END) AS recorded FROM ('
            . $scope->getSQL() . ') subject_scope' . $where
            . ' GROUP BY topic_key ORDER BY ' . $order . $pagination, $params, $types);
    }

    public function accessibleSubjectBranches(string $uid, array $filters, array $branches): array {
        $visible = [];
        foreach ($branches as $parent => $sources) {
            $query = ($this->catalogueScope)($uid,$filters);
            $query->andWhere($this->subjectMembership($query,$uid,$sources));
            $result = $query->select('i.id')->setMaxResults(1)->executeQuery();
            try {
                if ($result->fetchOne() !== false) $visible[] = (string)$parent;
            } finally {
                $result->closeCursor();
            }
            if (count($visible) === 20) break;
        }
        return $visible;
    }

    public function subjectCounts(string $uid, array $filters, array $labels): array {
        $counts = [];
        foreach ($labels as $label) {
            $query = ($this->catalogueScope)($uid, $filters);
            $values = $this->subjectTopics?->sources($uid, $label) ?? [mb_strtolower($label)];
            $query->andWhere($this->subjectMembership($query, $uid, $values));
            $result = $query->selectAlias($query->createFunction('COUNT(DISTINCT i.id)'), 'item_count')->executeQuery();
            try { $counts[$label] = (int)$result->fetchOne(); }
            finally { $result->closeCursor(); }
        }
        return $counts;
    }
}
