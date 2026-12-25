<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;

/** Rules are grouped inside the catalogue's normal owner, grant and visibility constraints. */
trait CatalogueRulePredicates {
    private function applyRules(IQueryBuilder $qb, string $owner, array $group, bool $shared = false, bool $libraryOnly = false, ?string $viewer = null): void {
        if (!$group['rows']) return;
        $scannerPredicate = null;
        $qb->andWhere($this->groupPredicate($qb, $owner, $group, $shared, $libraryOnly, $viewer ?? $owner, $scannerPredicate));
    }

    private function groupPredicate(IQueryBuilder $qb, string $owner, array $group, bool $shared, bool $libraryOnly, string $viewer, ?string &$scannerPredicate): string {
        $parts = [];
        foreach ($group['rows'] as $row) {
            $parts[] = isset($row['rows'])
                ? $this->groupPredicate($qb, $owner, $row, $shared, $libraryOnly, $viewer, $scannerPredicate)
                : '(' . $this->rulePredicate($qb, $owner, $row, $shared, $libraryOnly, $viewer, $scannerPredicate) . ')';
        }
        return '(' . implode($group['match'] === 'any' ? ' OR ' : ' AND ', $parts) . ')';
    }

    private function rulePredicate(IQueryBuilder $qb, string $owner, array $row, bool $shared, bool $libraryOnly, string $viewer, ?string &$scannerPredicate): string {
        ['field' => $field, 'op' => $op, 'values' => $values] = $row;
        if ($shared && in_array($field, ['folder','shelf','manuallyEdited','scannerConflicts','markedForDeletion','ocrQuality','ocrDispatch','unreviewedImports','needsMetadata','coverReview','weakMetadata'], true)) return '1=0';
        $personal = $shared ? 'preference' : 'i';
        $scalar = match ($field) {
            'publicationDate' => 'SUBSTR(i.publication_date,1,10)', 'title' => 'i.title', 'year' => 'SUBSTR(i.publication_date,1,4)', 'fileSize' => 'f.size',
            'workflowStatus' => "$personal.workflow_status", 'shelf' => "COALESCE(NULLIF(r.label,''),r.path)",
            default => ValuePresence::TEXT_COLUMNS[$field] ?? null,
        };
        $flag = match ($field) {
            'starred' => "$personal.starred = TRUE", 'recentlyOpened' => "$personal.last_opened_at > 0",
            'markedForDeletion' => 'i.marked_for_deletion_at IS NOT NULL',
            'unsupportedContainer' => "LOWER(f.extension) IN ('7z','rar','cb7')",
            'scannerConflicts' => $scannerPredicate ??= $this->scannerRulePredicate($owner),
            default => isset(ValuePresence::FLAGS[$field]) ? ValuePresence::FLAGS[$field] . ' = TRUE' : null,
        };
        if ($op === 'blankCredit') return "i.creators IS NULL OR i.creators = ''";
        if ($op === 'yes' || $op === 'no') return "CASE WHEN ($flag) THEN 1 ELSE 0 END = " . ($op === 'yes' ? '1' : '0');
        if ($op === 'missing' || $op === 'present') {
            $presence = match ($field) {
                'fileSize' => 'f.size IS NOT NULL',
                'year' => implode(' AND ', array_map(static fn ($n) => "SUBSTR(i.publication_date,$n,1) BETWEEN '0' AND '9'", [1,2,3,4])),
                'creator' => $this->ruleTextPresent($qb,'i.creators') . ' OR ' . $this->relatedValueExists('library_item_authors'),
                'seriesId' => $this->ruleTextPresent($qb,'i.series_name') . ' OR ' . $this->relatedValueExists('library_item_series'),
                'genreId' => $this->relatedValueExists('library_item_genres','value_link.active = 1'),
                'subject' => "TRIM(i.subjects_json) NOT IN ('','[]','{}','null')",
                'classification' => "TRIM(i.classifications_json) NOT IN ('','[]','{}','null')",
                'tag' => $libraryOnly ? '1=0' : $this->ruleTagExists($qb,$viewer),
                'folder' => "LENGTH(f.cached_path)-LENGTH(REPLACE(f.cached_path,'/','')) > LENGTH(r.path)-LENGTH(REPLACE(r.path,'/','')) + CASE WHEN r.path LIKE '%/' THEN 0 ELSE 1 END",
                'ocrQuality' => $this->relatedValueExists('library_ocr_state',"value_link.etag=f.etag AND value_link.file_id=f.file_id AND TRIM(value_link.quality)<>''"),
                'ocrDispatch' => $this->relatedValueExists('library_ocr_tasks',"value_link.etag=f.etag AND value_link.file_id=f.file_id AND value_link.status IN ('sent','ready','review','attention','keeping','replacing','applying','recovery_required')"),
                default => $flag !== null ? (isset(ValuePresence::FLAGS[$field]) ? ValuePresence::FLAGS[$field].' IS NOT NULL' : match ($field) {
                    'starred' => "$personal.starred IS NOT NULL", 'recentlyOpened' => "$personal.last_opened_at > 0", default => $flag
                }) : $this->ruleTextPresent($qb,$scalar),
            };
            if ($field === 'creator' && $op === 'missing' && $this->db->getDatabaseProvider() === 'mysql') {
                // A blank credit can only be null, empty, or start with XML whitespace.
                // This range uses the creator index; the full presence test still decides membership.
                $range = "(i.creators IS NULL OR i.creators = '' OR i.creators LIKE ' %'
                    OR i.creators LIKE CONCAT(CHAR(9),'%') OR i.creators LIKE CONCAT(CHAR(10),'%') OR i.creators LIKE CONCAT(CHAR(13),'%'))";
                // Other collations can ignore additional characters in the canonical comparison.
                $binaryCollation = "COLLATION(i.creators) IN ('utf8mb4_bin','utf8mb3_bin','utf8_bin','binary')";
                return "(NOT ($binaryCollation) OR $range) AND CASE WHEN ($presence) THEN 1 ELSE 0 END = 0";
            }
            return "CASE WHEN ($presence) THEN 1 ELSE 0 END = " . ($op === 'present' ? '1' : '0');
        }
        if ($op === 'topic') return (string)$this->subjects->subjectMembership($qb, $owner, $this->subjectSources($owner, $values[0]));
        if ($op === 'within') return 'f.id IN (' . $this->folderFileIdSubquery($qb, $owner, $values[0]) . ')';
        if ($op === 'identity' && $field === 'genreId') {
            return $this->legacyRuleMembership($qb, $owner, $field, $values[0]);
        }
        if ($op === 'identity') {
            [$table,$column] = match ($field) {
                'creator' => ['library_item_authors','author_id'],
                'seriesId' => ['library_item_series','series_id'],
            };
            $id = $qb->createNamedParameter((int)$values[0], IQueryBuilder::PARAM_INT);
            return $this->relatedValueExists($table, "value_link.$column=$id");
        }
        if ($op === 'legacy') {
            if ($field === 'publication') return 'i.no_publication=TRUE';
            if ($field === 'description') return 'i.no_description=TRUE';
            if ($field === 'year') return "COALESCE(i.publication_date,'')=''";
        }
        if ($field === 'publisher' && in_array($op, ['exact','legacy'],true)) {
            $sources = $this->valueMappings?->sourcesForSelection($owner,'publisher',$values[0]) ?? [$values[0]];
            return 'LOWER(i.publisher) IN (' . $qb->createNamedParameter(array_map('mb_strtolower',$sources),IQueryBuilder::PARAM_STR_ARRAY) . ')';
        }
        if ($op === 'legacy' || in_array($field, ['ocrQuality','ocrDispatch'], true)) {
            return $this->legacyRuleMembership($qb, $owner, $field, $values[0]);
        }
        if (in_array($field, ['year','fileSize','publicationDate'], true)) {
            $value = $qb->createNamedParameter($field === 'fileSize' ? (int)$values[0] : $values[0], $field === 'fileSize' ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
            $comparison = match ($op) {
                'between' => 'BETWEEN ' . $value . ' AND ' . $qb->createNamedParameter($field === 'fileSize' ? (int)$values[1] : $values[1], $field === 'fileSize' ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR),
                'gt' => '> ' . $value, 'lt' => '< ' . $value, default => '= ' . $value,
            };
            $validYear = $field === 'year' ? implode(' AND ', array_map(static fn ($n) => "SUBSTR(i.publication_date,$n,1) BETWEEN '0' AND '9'", [1,2,3,4])) . ' AND ' : '';
            return $validYear . "$scalar IS NOT NULL AND " . ($field === 'fileSize' ? '' : "$scalar <> '' AND ") . "$scalar $comparison";
        }
        if ($field === 'subject' && in_array($op, ['any','none'], true)) {
            $sources = [];
            foreach ($values as $label) {
                foreach ($this->valueMappings?->sourcesForSelection($owner, 'subject', $label) ?? [$label] as $source) {
                    $sources[mb_strtolower($source)] = true;
                }
            }
            $predicate = $this->subjects->subjectMembership($qb, $owner, array_keys($sources));
            return $op === 'none' ? "NOT ($predicate)" : (string)$predicate;
        }
        // Negate the whole book's match, including all linked names. A blank field has no matching text.
        if ($op === 'notContains') {
            $contains = $this->ruleValue($qb, $owner, $field, 'contains', $values[0], $scalar, $libraryOnly, $viewer);
            return "CASE WHEN ($contains) THEN 0 ELSE 1 END = 1";
        }
        $parts = [];
        foreach ($values as $value) {
            $parts[] = '(' . $this->ruleValue($qb, $owner, $field, $op, $value, $scalar, $libraryOnly, $viewer) . ')';
        }
        $matches = '(' . implode($op === 'all' ? ' AND ' : ' OR ', $parts) . ')';
        return $op === 'none' ? "CASE WHEN $matches THEN 0 ELSE 1 END = 1" : $matches;
    }

    /** Trim the XML/EPUB whitespace characters consistently on all supported databases. */
    private function ruleTextPresent(IQueryBuilder $qb, string $column): string {
        foreach (["\t","\n","\r"] as $space) {
            $parameter = $qb->createNamedParameter($space);
            $column = "REPLACE($column,$parameter,'')";
        }
        return "TRIM($column) <> ''";
    }

    private function ruleText(IQueryBuilder $qb, string $expression, string $op, string $value, string $suffix = '%'): string {
        $value = mb_strtolower($value);
        if (!in_array($op, ['starts','contains'], true)) return "$expression = " . $qb->createNamedParameter($value);
        $pattern = ($op === 'contains' ? '%' : '') . str_replace(['!', '%', '_'], ['!!','!%','!_'], $value) . $suffix;
        return "$expression LIKE " . $qb->createNamedParameter($pattern) . " ESCAPE '!'";
    }

    private function ruleValue(IQueryBuilder $qb, string $owner, string $field, string $op, string $value, ?string $scalar, bool $libraryOnly, string $viewer): string {
        if ($field === 'folder') {
            // A separator after the matched text keeps the publication filename out of the match.
            $path = str_replace('\\', '/', $value);
            $match = $this->ruleText($qb, 'LOWER(f.cached_path)', $op, $path, '%/%');
            // Files immediately under / have a one-character parent path.
            return $path === '/' ? "($match OR f.cached_path LIKE '/%')" : $match;
        }
        if ($field === 'language') {
            $code = mb_strtolower($value);
            $tokens = "LOWER(REPLACE(i.language,' ',''))";
            $matches = ["$tokens = " . $qb->createNamedParameter($code)];
            foreach ([$code . ';%', '%;' . $code, '%;' . $code . ';%'] as $pattern) $matches[] = "$tokens LIKE " . $qb->createNamedParameter($pattern);
            return implode(' OR ', $matches);
        }
        if ($field === 'title' && $op === 'exact' && $this->db->getDatabaseProvider() === 'mysql') {
            return $this->exactTitleRule($qb, $owner, $value);
        }
        if ($scalar !== null) return $this->ruleText($qb, "LOWER($scalar)", $op, $value);
        if ($field === 'tag') return $libraryOnly ? '1=0' : $this->ruleTagExists($qb,$viewer,$value);
        $parts = [];
        if (in_array($field, ['subject','creator','classification'], true)) {
            if ($field === 'subject' && in_array($op, ['exact','any','all','none'], true)) {
                $sources = $this->valueMappings?->sourcesForSelection($owner, 'subject', $value) ?? [$value];
                return (string)$this->subjects->subjectMembership($qb, $owner, array_map('mb_strtolower',$sources));
            }
            $match = $this->ruleText($qb,'v.normalized_value',$op,$value);
            $user = $qb->createNamedParameter($owner);
            $type = $qb->createNamedParameter($field);
            $parts[] = "i.id IN (SELECT v.item_id FROM *PREFIX*library_item_facets v WHERE v.user_id=$user AND v.facet_type=$type AND $match)";
        }
        if ($field === 'creator' || $field === 'seriesId' || $field === 'genreId') {
            [$link,$table,$key] = match ($field) {
                'creator' => ['library_item_authors','library_authors','author_id'],
                'seriesId' => ['library_item_series','library_series','series_id'],
                'genreId' => ['library_item_genres','library_genres','genre_id'],
            };
            $match = $this->ruleText($qb,'LOWER(n.display_name)',$op,$value);
            $user = $qb->createNamedParameter($owner);
            $active = $field === 'genreId' ? 'AND l.active=1' : '';
            $parts[] = "i.id IN (SELECT l.item_id FROM *PREFIX*$link l JOIN *PREFIX*$table n ON n.id=l.$key AND n.user_id=l.user_id WHERE l.user_id=$user $active AND $match)";
            if ($field !== 'genreId') $parts[] = $this->ruleText($qb, $field === 'creator' ? 'LOWER(i.creators)' : 'LOWER(i.series_name)', $op, $value);
        }
        return implode(' OR ', $parts);
    }

    /** A Match any group requires a blank creator only if every alternative does. */
    private function requiresBlankCreator(array $node): bool {
        if (!isset($node['rows'])) return $node['field'] === 'creator' && $node['op'] === 'missing';
        foreach ($node['rows'] as $child) {
            $required = $this->requiresBlankCreator($child);
            if ($node['match'] === 'all' && $required) return true;
            if ($node['match'] === 'any' && !$required) return false;
        }
        return $node['match'] === 'any' && $node['rows'] !== [];
    }

    /** Every disjunct must be covered by the same index to drive a window. */
    private function coveringRuleIndex(array $node, bool $count): ?string {
        if (isset($node['rows'])) {
            $index = null;
            foreach ($node['rows'] as $child) {
                $childIndex = $this->coveringRuleIndex($child, $count);
                if ($childIndex === null || ($index !== null && $index !== $childIndex)) return null;
                $index = $childIndex;
            }
            return $index;
        }
        if ($node['field'] === 'title' && in_array($node['op'], ['starts','contains','notContains'], true)) return 'library_items_usr_title';
        if ($node['field'] === 'publisher' && in_array($node['op'], ['starts','contains'], true)) return 'library_items_usr_publisher';
        if ($count && $node['field'] === 'creator' && $node['op'] === 'missing') return 'library_items_usr_creator';
        if ($count && in_array($node['field'], ['year','publicationDate'], true) && $node['op'] !== 'legacy') return 'library_items_usr_pubdate';
        return null;
    }

    /**
     * MariaDB otherwise walks the title index in display order and loads a wide item
     * row for each rejected key. Evaluate a required rule on its covering index first.
     * A null limit requests an exact count; null result leaves the regular plan in use.
     */
    private function indexedRuleWindow(string $owner, array $filters, ?array $cursor = null, int $offset = 0, ?int $limit = null): ?\OCP\DB\IResult {
        if (empty($filters['rules']) || !empty($filters['q']) || $this->db->getDatabaseProvider() !== 'mysql') return null;
        $group = CatalogueRules::decode($filters['rules']);
        $candidate = $group;
        $index = $this->coveringRuleIndex($group, $limit === null);
        if ($index !== null) {
            $group['rows'] = [];
        } else {
            // A required conjunct may drive a mixed filter. Its siblings still determine visibility.
            if ($group['match'] !== 'all' && count($group['rows']) !== 1) return null;
            foreach ($group['rows'] as $position => $candidate) {
                $index = $this->coveringRuleIndex($candidate, $limit === null);
                if ($index !== null) break;
                if (in_array($candidate['field'] ?? '', ['subject','classification'], true) && in_array($candidate['op'], ['starts','contains'], true)) {
                    $index = 'library_facets_lookup';
                    break;
                }
            }
            if ($index === null) return null;
            array_splice($group['rows'], $position, 1);
        }
        unset($filters['rules']);
        if ($group['rows']) $filters['rules'] = json_encode($group, JSON_THROW_ON_ERROR);
        // Keep all additional constraints in the ordinary permission-scoped query.
        if (array_filter(array_diff_key($filters, array_flip(['sort','view'])), static fn($v) => $v !== '' && $v !== null)) {
            $params = $this->catalogueFilteredQueryBuilder($owner, $filters);
            if ($this->catalogueProjectionRequiresDistinct($filters)) $params->select([])->selectDistinct(['i.id','i.title']);
            else $params->select(['i.id','i.title']);
            $visibility = 'STRAIGHT_JOIN (' . $params->getSQL() . ') visible ON visible.id=i.id';
        } else {
            $params = $this->db->getQueryBuilder();
            $visibility = "STRAIGHT_JOIN *PREFIX*library_items visible FORCE INDEX (lib_catalogue_topic_page)
                    ON visible.id=i.id AND visible.user_id=i.user_id AND visible.marked_for_deletion_at IS NULL
                STRAIGHT_JOIN *PREFIX*library_files f FORCE INDEX (lib_catalogue_count_files)
                    ON f.id=visible.library_file_id AND f.user_id=visible.user_id AND f.scan_status NOT IN ('sidecar','missing')
                STRAIGHT_JOIN *PREFIX*library_roots r ON r.id=f.root_id";
        }
        $user = $params->createNamedParameter($owner);
        if ($index === 'library_facets_lookup') {
            $type = $params->createNamedParameter($candidate['field']);
            $match = $this->ruleText($params, 'facet.normalized_value', $candidate['op'], $candidate['values'][0]);
            // One publication can have several matching subjects or classifications.
            $source = "(SELECT DISTINCT facet.item_id AS id, facet.user_id FROM *PREFIX*library_item_facets facet FORCE INDEX (library_facets_lookup)
                        WHERE facet.user_id=$user AND facet.facet_type=$type AND $match) i";
            $where = [];
        } else {
            $scannerPredicate = null;
            $predicate = $this->groupPredicate($params, $owner, isset($candidate['rows']) ? $candidate : ['match'=>'all','rows'=>[$candidate]], false, false, $owner, $scannerPredicate);
            $source = "*PREFIX*library_items i FORCE INDEX ($index)";
            $where = ["i.user_id=$user", "($predicate)"];
        }
        $select = $limit === null ? 'COUNT(*)' : 'i.id';
        $sql = "SELECT $select FROM $source $visibility";
        $orderBy = '';
        if ($limit !== null) {
            $sortTitle = $index === 'library_items_usr_title' ? 'i.title' : 'visible.title';
            $backward = ($cursor['direction'] ?? '') === 'previous';
            if ($cursor !== null) {
                $compare = $backward ? '<' : '>';
                $title = $params->createNamedParameter($cursor['title']);
                $equalTitle = $params->createNamedParameter($cursor['title']);
                $id = $params->createNamedParameter($cursor['id'], IQueryBuilder::PARAM_INT);
                $where[] = "($sortTitle $compare $title OR ($sortTitle=$equalTitle AND i.id $compare $id))";
                $offset = 0;
            }
            $order = $backward ? 'DESC' : 'ASC';
            $orderBy = " ORDER BY $sortTitle $order, i.id $order LIMIT $limit OFFSET $offset";
        }
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        return $this->db->executeQuery($sql . $orderBy, $params->getParameters(), $params->getParameterTypes());
    }

    private function exactTitleRule(IQueryBuilder $qb, string $owner, string $value): string {
        // LOWER(title) on the joined catalogue makes MariaDB visit wide metadata
        // rows for every title owned by this user. Find the stored spellings in
        // the covering index first, then use ordinary indexed title comparisons.
        $result = $this->db->executeQuery(
            'SELECT DISTINCT title FROM *PREFIX*library_items FORCE INDEX (library_items_usr_title)
             WHERE user_id = ? AND LOWER(title) = ? LIMIT 65',
            [$owner, mb_strtolower($value)]
        );
        try {
            $spellings = $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
        if ($spellings === []) return '1=0';
        $matches = $this->ruleText($qb, 'LOWER(i.title)', 'exact', $value);
        if (count($spellings) > 64) return $matches;
        $nativeTitles = $qb->createNamedParameter($spellings, IQueryBuilder::PARAM_STR_ARRAY);
        return "i.title IN ($nativeTitles) AND $matches";
    }

    private function ruleTagExists(IQueryBuilder $qb, string $viewer, ?string $tagName = null): string {
        $user = \OCP\Server::get(\OCP\IUserManager::class)->get($viewer);
        if ($user === null) return '1=0';
        $tags = \OCP\Server::get(FileTagService::class);
        $ids = $tagName === null ? $tags->visibleTagIds($user) : array_filter([$tags->exactVisibleTagId($tagName,$user)]);
        return $this->visibleTagExists($qb,$ids);
    }

    /** Preserve hierarchical, mapped and historical selections using their original evaluator. */
    private function legacyRuleMembership(IQueryBuilder $outer, string $owner, string $key, string $value): string {
        $query = $this->catalogueFilteredQueryBuilder($owner, [$key => $value], defaultVisibility: false);
        $sql = $query->select('i.id')->getSQL();
        $bindings = [];
        foreach ($query->getParameters() as $name => $parameter) {
            $bindings[$name] = $outer->createNamedParameter($parameter, $query->getParameterTypes()[$name] ?? IQueryBuilder::PARAM_STR);
        }
        return 'i.id IN (' . preg_replace_callback('/:(\w+)/', static fn($m) => $bindings[$m[1]] ?? $m[0], $sql) . ')';
    }

    private function scannerRulePredicate(string $owner): string {
        $query = $this->catalogueQueryBuilder($owner, [], true, defaultVisibility: false);
        $this->applyScannerConflictCandidateFilter($query);
        $result = $query->executeQuery();
        $ids = [];
        try {
            while ($row = $result->fetch()) {
                if ($this->matchesScannerMode($row, 'present')) $ids[] = (int)$row['id'];
            }
        } finally { $result->closeCursor(); }
        return $ids ? 'i.id IN (' . implode(',', $ids) . ')' : '1=0';
    }
}
