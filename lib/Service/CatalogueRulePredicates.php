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
            return "CASE WHEN ($presence) THEN 1 ELSE 0 END = " . ($op === 'present' ? '1' : '0');
        }
        if ($op === 'topic') return (string)$this->subjectMembership($qb, $owner, $this->subjectSources($owner, $values[0]));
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
            $predicate = $this->subjectMembership($qb, $owner, array_keys($sources));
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

    private function ruleText(IQueryBuilder $qb, string $expression, string $op, string $value): string {
        $value = mb_strtolower($value);
        if (!in_array($op, ['starts','contains'], true)) return "$expression = " . $qb->createNamedParameter($value);
        $pattern = ($op === 'contains' ? '%' : '') . str_replace(['!', '%', '_'], ['!!','!%','!_'], $value) . '%';
        return "$expression LIKE " . $qb->createNamedParameter($pattern) . " ESCAPE '!'";
    }

    private function ruleValue(IQueryBuilder $qb, string $owner, string $field, string $op, string $value, ?string $scalar, bool $libraryOnly, string $viewer): string {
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
                return (string)$this->subjectMembership($qb, $owner, array_map('mb_strtolower',$sources));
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
