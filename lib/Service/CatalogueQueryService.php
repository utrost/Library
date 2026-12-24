<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\BatchLimitExceededException;
use OCA\Library\Presentation\PublicationDate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Account-scoped catalogue queries, projections, pagination and facets. */
final class CatalogueQueryService {
    use CatalogueRulePredicates;

    public const SEARCH_COUNT_LIMIT = 101;
    private const PUBLICATION_FACET_LIMIT = 100;

    private const MULTI_VALUE_FACET_LIMIT = 200;

    private const BULK_ITEM_LIMIT = 5000;

    private const CATALOGUE_INTERNAL_COLUMNS = [
        'i.id',
        'i.publication_type',
        'i.title',
        'i.subtitle',
        'i.creators', 'i.authors_json',
        'i.publication',
        'i.series_name',
        'i.series_number',
        'i.genre',
        'i.printed_issue', 'i.cover_date_end', 'i.cover_date_label', 'i.publication_date',
        'i.language',
        'i.publisher',
        'i.description',
        'i.subjects_json',
        'i.classifications_json',
        'i.starred',
        'i.marked_for_deletion_at',
        'i.workflow_status',
        'i.workflow_sort_rank',
        'i.format_sort',
        'i.last_opened_at',
        'i.field_values',
        'i.cover_revision',
        'f.etag',
        'f.file_id',
        'f.cached_path',
        'f.extension',
        'f.scan_status',
        'f.scan_error',
        'r.label',
        'r.path',
    ];

    private const SCANNER_CONFLICT_INTERNAL_COLUMNS = [
        'i.metadata_source',
        'i.field_sources',
        'i.user_edited',
    ];

    private const FACET_FILTER_EXCLUSIONS = [
        'publicationTypes' => ['type'],
        'publishers' => ['publisher'],
        'publications' => ['publication'],
        'publicationYears' => ['year'],
        'creators' => ['creator'],
        'formats' => ['format'],
        'shelves' => ['shelf'],
        'scanStatuses' => ['status'],
        'workflowStatuses' => ['workflowStatus'],
        'subjects' => ['subject'],
        'classifications' => ['classification'],
    ];

    private const SEARCH_GRAM_MAX_QUERY_GRAMS = 32;

    private const SEARCH_GRAM_INLINE_CANDIDATE_LIMIT = 500;
    private const AUTHOR_PAGE_CANDIDATE_LIMIT = 4000;

    public function __construct(
        private IDBConnection $db,
        private ItemIdentifierReader $identifiers,
        private ?AuthorDisplayService $authorDisplay,
        private ?SeriesDisplayService $seriesDisplay,
        private ?GenreDisplayService $genreDisplay,
        private ?MetadataValueMappingService $valueMappings,
        private ?\OCA\Library\Reader\ReadingActivity $readingActivity,
        private ?SubjectTopics $subjectTopics = null,
        private ?CataloguePhraseIndex $phraseIndex = null,
        private ?CatalogueNameIndex $nameIndex = null,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listItems(string $userId): array {
        return $this->queryCatalogue($userId, [], ['page' => 1, 'limit' => 500])['items'];
    }

    /**
     * Fetches the small, independently ordered rows used by Home. This deliberately
     * does not call queryCatalogue(), so Home never builds catalogue totals/facets or
     * reads a catalogue page as a source for recommendations.
     *
     * @return array{continueReading:array<int, array<string, mixed>>,recentlyOpened:array<int, array<string, mixed>>,recentlyAdded:array<int, array<string, mixed>>}
     */
    public function homeRows(string $userId, int $rowLimit = 8): array {
        $rowLimit = max(1, min(12, $rowLimit));

        return [
            'continueReading' => array_values($this->checkpointRows($userId, $rowLimit)),
            'recentlyOpened' => $this->recentlyOpenedRows($userId, $rowLimit),
            'recentlyAdded' => $this->recentlyAddedRows($userId, $rowLimit),
        ];
    }

    /** Fetch the Dashboard row without reading the Home page's recently added books. */
    public function continueReadingRows(string $userId, int $rowLimit): array {
        $rowLimit = max(1, min(12, $rowLimit));
        $continue = $this->checkpointRows($userId, $rowLimit);
        if (count($continue) < $rowLimit) {
            $continue += array_column($this->recentlyOpenedRows($userId, $rowLimit), null, 'id');
        }
        return array_slice(array_values($continue), 0, $rowLimit);
    }

    private function recentlyOpenedRows(string $userId, int $rowLimit): array {
        $continueQuery = $this->catalogueQueryBuilder($userId, []);
        $continueQuery->andWhere($continueQuery->expr()->isNotNull('i.last_opened_at'))
            ->andWhere($continueQuery->expr()->gt('i.last_opened_at', $continueQuery->createNamedParameter(0)))
            ->orderBy('i.last_opened_at', 'DESC')
            ->addOrderBy('i.id', 'DESC');

        return $this->fetchBoundedCatalogueRows($continueQuery, $rowLimit, $userId);
    }

    private function checkpointRows(string $userId, int $rowLimit): array {
        $activity = $this->readingActivity?->recent($userId, $rowLimit) ?? [];
        $continue = [];
        if ($activity) {
            $saved = $this->catalogueQueryBuilder($userId, []);
            $saved->andWhere($saved->expr()->in('i.id', $saved->createNamedParameter(array_keys($activity), IQueryBuilder::PARAM_INT_ARRAY)));
            $items = array_column($this->fetchBoundedCatalogueRows($saved, $rowLimit, $userId), null, 'id');
            foreach ($activity as $id => $state) {
                $card = $state['sharedCard'] ?? $items[$id] ?? null;
                unset($state['sharedCard']);
                if ($card !== null) $continue[$id] = $card + ['readingActivity' => $state];
            }
        }
        return $continue;
    }

    private function recentlyAddedRows(string $userId, int $limit): array {
        // Read a small window through the owner/file index before joining the wide
        // catalogue projection. library_file_id is unique in library_items.
        $candidates = $this->db->getQueryBuilder();
        $result = $candidates->select('id')->from('library_items')
            ->where($candidates->expr()->eq('user_id', $candidates->createNamedParameter($userId)))
            ->andWhere($candidates->expr()->isNull('marked_for_deletion_at'))
            ->orderBy('library_file_id', 'DESC')->setMaxResults(2 * $limit)->executeQuery();
        try {
            $ids = $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
        if (!$ids) return [];

        $window = $this->catalogueQueryBuilder($userId, []);
        $window->orderBy('i.library_file_id', 'DESC')->addOrderBy('i.id', 'DESC');
        $window->andWhere($window->expr()->in('i.id', $window->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $rows = $this->fetchBoundedCatalogueRows($window, $limit, $userId);
        if (count($rows) < $limit && count($ids) === 2 * $limit) {
            // The window contained ineligible files. Preserve the full selection semantics.
            $all = $this->catalogueQueryBuilder($userId, []);
            $all->orderBy('i.library_file_id', 'DESC')->addOrderBy('i.id', 'DESC');
            return $this->fetchBoundedCatalogueRows($all, $limit, $userId);
        }
        return $rows;
    }

    /** @return array<int, array{shelf:string,itemCount:int}> */
    public function homeShelfSummaries(string $userId, int $limit = 8): array {
        $limit = max(1, min(12, $limit));
        $qb = $this->db->getQueryBuilder();
        $shelfExpression = $qb->createFunction("COALESCE(NULLIF(r.label, ''), r.path)");
        $result = $qb->selectAlias($shelfExpression, 'shelf')
            ->selectAlias($qb->createFunction('COUNT(i.id)'), 'item_count')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->andX(
                $qb->expr()->eq('i.library_file_id', 'f.id'), $qb->expr()->eq('i.user_id', 'f.user_id')
            ))
            ->innerJoin('f', 'library_roots', 'r', $qb->expr()->andX(
                $qb->expr()->eq('f.root_id', 'r.id'), $qb->expr()->eq('f.user_id', 'r.user_id')
            ))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('r.enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($qb->expr()->isNull('i.marked_for_deletion_at'))
            ->andWhere($qb->expr()->notIn('f.scan_status', $qb->createNamedParameter(['sidecar', 'missing'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->groupBy($shelfExpression)
            ->orderBy('item_count', 'DESC')
            ->addOrderBy('shelf', 'ASC')
            ->setMaxResults($limit)
            ->executeQuery();

        $shelves = [];
        while ($row = $result->fetch()) {
            $shelf = trim((string)($row['shelf'] ?? ''));
            if ($shelf !== '') {
                $shelves[] = ['shelf' => $shelf, 'itemCount' => (int)($row['item_count'] ?? 0)];
            }
        }
        $result->closeCursor();
        return $shelves;
    }

    /** @return array<int, array{id:int,shelf:string,path:string,enabled:bool,itemCount:int}> */
    public function shelfSummaries(string $userId, int $limit = 200): array {
        $limit = max(1, min(200, $limit));
        $qb = $this->db->getQueryBuilder();
        $shelfExpression = $qb->createFunction("COALESCE(NULLIF(r.label, ''), r.path)");
        $result = $qb->select('r.id', 'r.path', 'r.enabled')
            ->selectAlias($shelfExpression, 'shelf')
            ->selectAlias($qb->createFunction('COUNT(i.id)'), 'item_count')
            ->from('library_roots', 'r')
            ->leftJoin('r', 'library_files', 'f', $qb->expr()->andX(
                $qb->expr()->eq('f.root_id', 'r.id'),
                $qb->expr()->eq('f.user_id', $qb->createNamedParameter($userId)),
                $qb->expr()->notIn('f.scan_status', $qb->createNamedParameter(['sidecar', 'missing'], IQueryBuilder::PARAM_STR_ARRAY)),
            ))
            ->leftJoin('f', 'library_items', 'i', $qb->expr()->andX(
                $qb->expr()->eq('i.library_file_id', 'f.id'),
                $qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)),
                $qb->expr()->isNull('i.marked_for_deletion_at'),
            ))
            ->where($qb->expr()->eq('r.user_id', $qb->createNamedParameter($userId)))
            ->groupBy('r.id', 'r.path', 'r.enabled', $shelfExpression)
            ->orderBy('r.enabled', 'DESC')
            ->addOrderBy('shelf', 'ASC')
            ->setMaxResults($limit)
            ->executeQuery();

        $shelves = [];
        while ($row = $result->fetch()) {
            $shelves[] = [
                'id' => (int)$row['id'],
                'shelf' => (string)$row['shelf'],
                'path' => (string)$row['path'],
                'enabled' => (bool)$row['enabled'],
                'itemCount' => (int)($row['item_count'] ?? 0),
            ];
        }
        $result->closeCursor();
        return $shelves;
    }

    /** @return array<int, array{id:string,rootId:int,label:string,path:string,itemCount:int,childCount:int,hasChildren:bool}> */
    public function shelfTree(string $userId, int $limit = 200): array {
        $limit = max(1, min(200, $limit));
        $qb = $this->db->getQueryBuilder();
        $shelfExpression = $qb->createFunction("COALESCE(NULLIF(r.label, ''), r.path)");
        $result = $qb->select('r.id', 'r.path')
            ->selectAlias($shelfExpression, 'shelf')
            ->selectAlias($qb->createFunction('COUNT(i.id)'), 'item_count')
            ->from('library_roots', 'r')
            ->leftJoin('r', 'library_files', 'f', $qb->expr()->andX(
                $qb->expr()->eq('f.root_id', 'r.id'),
                $qb->expr()->eq('f.user_id', $qb->createNamedParameter($userId)),
                $qb->expr()->notIn('f.scan_status', $qb->createNamedParameter(['sidecar', 'missing'], IQueryBuilder::PARAM_STR_ARRAY)),
            ))
            ->leftJoin('f', 'library_items', 'i', $qb->expr()->andX(
                $qb->expr()->eq('i.library_file_id', 'f.id'),
                $qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)),
                $qb->expr()->isNull('i.marked_for_deletion_at'),
            ))
            ->where($qb->expr()->eq('r.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('r.enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->groupBy('r.id', 'r.path', $shelfExpression)
            ->orderBy('shelf', 'ASC')
            ->setMaxResults($limit)
            ->executeQuery();

        $roots = [];
        while ($row = $result->fetch()) {
            $rootId = (int)$row['id'];
            $rootPath = $this->normalizeShelfPath((string)$row['path']);
            $childQb = $this->db->getQueryBuilder();
            $childPrefix = rtrim($rootPath, '/') . '/';
            $hasChildren = (bool)$childQb->select('f.id')->from('library_files', 'f')
                ->innerJoin('f', 'library_items', 'i', $childQb->expr()->andX(
                    $childQb->expr()->eq('i.library_file_id', 'f.id'),
                    $childQb->expr()->eq('i.user_id', $childQb->createNamedParameter($userId)),
                    $childQb->expr()->isNull('i.marked_for_deletion_at'),
                ))
                ->where($childQb->expr()->eq('f.user_id', $childQb->createNamedParameter($userId)))
                ->andWhere($childQb->expr()->eq('f.root_id', $childQb->createNamedParameter($rootId)))
                ->andWhere($childQb->expr()->notIn('f.scan_status', $childQb->createNamedParameter(['sidecar', 'missing'], IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($childQb->expr()->like('f.cached_path', $childQb->createNamedParameter($this->escapeLikeParameter($childPrefix) . '%/%')))
                ->setMaxResults(1)->executeQuery()->fetch();
            $roots[] = ['id' => 'root-' . $rootId, 'rootId' => $rootId, 'label' => (string)$row['shelf'], 'path' => $rootPath, 'itemCount' => (int)($row['item_count'] ?? 0), 'childCount' => $hasChildren ? 1 : 0, 'hasChildren' => $hasChildren];
        }
        $result->closeCursor();
        return $roots;
    }

    /** @return array{nodes:array<int, array<string, mixed>>,hasMore:bool,nextOffset:int} */
    public function shelfChildren(string $userId, int $rootId, string $parentPath, int $limit = 100, int $offset = 0): array {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $parentPath = $this->normalizeShelfPath($parentPath);
        $rootQb = $this->db->getQueryBuilder();
        $root = $rootQb->select('r.path')->from('library_roots', 'r')
            ->where($rootQb->expr()->eq('r.id', $rootQb->createNamedParameter($rootId)))
            ->andWhere($rootQb->expr()->eq('r.user_id', $rootQb->createNamedParameter($userId)))
            ->andWhere($rootQb->expr()->eq('r.enabled', $rootQb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->executeQuery()->fetch();
        if ($root === false) return ['nodes' => [], 'hasMore' => false, 'nextOffset' => $offset];
        $rootPath = $this->normalizeShelfPath((string)$root['path']);
        if ($parentPath !== $rootPath && !str_starts_with($parentPath, rtrim($rootPath, '/') . '/')) return ['nodes' => [], 'hasMore' => false, 'nextOffset' => $offset];

        $prefix = rtrim($parentPath, '/') . '/';
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('f.cached_path')->selectAlias($qb->createFunction('COUNT(i.id)'), 'item_count')
            ->from('library_files', 'f')
            ->leftJoin('f', 'library_items', 'i', $qb->expr()->andX(
                $qb->expr()->eq('i.library_file_id', 'f.id'),
                $qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)),
                $qb->expr()->isNull('i.marked_for_deletion_at'),
            ))
            ->where($qb->expr()->eq('f.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('f.root_id', $qb->createNamedParameter($rootId)))
            ->andWhere($qb->expr()->notIn('f.scan_status', $qb->createNamedParameter(['sidecar', 'missing'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->like('f.cached_path', $qb->createNamedParameter($this->escapeLikeParameter($prefix) . '%/%')))
            ->groupBy('f.cached_path')->orderBy('f.cached_path', 'ASC')->executeQuery();
        $children = [];
        while ($row = $result->fetch()) {
            if ((int)($row['item_count'] ?? 0) === 0) continue;
            $relative = substr((string)$row['cached_path'], strlen($prefix));
            $slash = strpos($relative, '/');
            if ($slash === false) continue;
            $label = substr($relative, 0, $slash);
            $path = $prefix . $label;
            $children[$path] ??= ['id' => 'root-' . $rootId . '-' . $path, 'rootId' => $rootId, 'label' => $label, 'path' => $path, 'itemCount' => 0, 'childCount' => 0, 'hasChildren' => false];
            $children[$path]['itemCount'] += (int)($row['item_count'] ?? 0);
            $remainder = substr($relative, $slash + 1);
            if (str_contains($remainder, '/')) { $children[$path]['hasChildren'] = true; $children[$path]['childCount'] = 1; }
        }
        $result->closeCursor();
        $children = array_values($children);
        $nodes = array_slice($children, $offset, $limit);
        return [
            'nodes' => $nodes,
            'hasMore' => $offset + count($nodes) < count($children),
            'nextOffset' => $offset + count($nodes),
        ];
    }

    private function normalizeShelfPath(string $path): string {
        $path = str_replace('\\', '/', trim($path));
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** Keep source metadata editable while projecting preferred shared identities for display. */
    public function decorateSharedMetadata(string $uid, array $items): array {
        $items = $this->authorDisplay?->decorate($uid, $items) ?? $items;
        $items = $this->seriesDisplay?->decorate($uid, $items) ?? $items;
        return $this->genreDisplay?->decorate($uid, $items) ?? $items;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchBoundedCatalogueRows(IQueryBuilder $qb, int $limit, string $userId): array {
        $result = $qb->setFirstResult(0)->setMaxResults($limit)->executeQuery();
        $items = [];
        while ($row = $result->fetch()) {
            $items[] = $this->normalizeJoinedItemRow($row);
        }
        $result->closeCursor();
        return $this->decorateSharedMetadata($userId, $items);
    }

    /**
     * @return array<string, int>
     */
    public function smartViewCounts(string $userId, bool $includeScannerConflicts = true): array {
        $views = [
            'recently-opened' => ['recentlyOpened' => '1', 'sort' => 'lastOpened'],
            'starred' => ['starred' => '1'],
            'to-read' => ['workflowStatus' => 'to-read'],
            'reading' => ['workflowStatus' => 'reading'],
            'finished' => ['workflowStatus' => 'finished'],
            'needs-action' => ['workflowStatus' => 'needs-action'],
            'needs-metadata' => ['needsMetadata' => '1'],
            'scanner-conflicts' => ['scannerConflicts' => '1'],
            'metadata-errors' => ['status' => 'metadata_error'],
            'placeholder-covers' => ['coverReview' => 'placeholder'],
            'no-creator' => ['noCreator' => '1'],
            'no-publication' => ['noPublication' => '1'],
            'missing-date' => ['noDate' => '1'],
            'title-from-filename' => ['titleFromFilename' => '1'],
            'weak-filename-metadata' => ['weakMetadata' => 'filename'],
            'no-description' => ['noDescription' => '1'],
            'unsupported-containers' => ['unsupportedContainer' => '1'],
            'unreviewed-imports' => ['unreviewedImports' => '1'],
            'to-delete' => ['markedForDeletion' => '1'],
        ];

        $counts = [];
        foreach ($views as $key => $filters) {
            if (!$includeScannerConflicts && $key === 'scanner-conflicts') {
                continue;
            }
            $counts[$key] = $this->countCatalogue($userId, $filters);
        }
        return $counts;
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function countCatalogue(string $userId, array $filters): int {
        if (ValuePresence::scannerMode($filters) !== '') {
            return $this->countScannerConflictCatalogueItems($userId, $filters);
        }

        return $this->countCatalogueItems($userId, $filters);
    }

    /** Count only as far as the catalogue’s search label needs. */
    public function boundedSearchCount(string $userId, array $filters): int {
        if (ValuePresence::scannerMode($filters) !== '') {
            return $this->countScannerConflictCatalogueItems($userId, $filters, self::SEARCH_COUNT_LIMIT);
        }
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters)->setMaxResults(self::SEARCH_COUNT_LIMIT);
        if ($this->catalogueProjectionRequiresDistinct($filters)) $qb->selectDistinct('i.id');
        else $qb->select('i.id');
        $result = $qb->executeQuery();
        try { return count($result->fetchFirstColumn()); }
        finally { $result->closeCursor(); }
    }

    /** Distinct recorded values, using the same scope as the search results. */
    public function languageValues(string $userId, array $filters): array {
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters);
        $qb->selectDistinct('i.language')->andWhere($qb->expr()->isNotNull('i.language'));
        $result = $qb->executeQuery();
        try { return $result->fetchFirstColumn(); }
        finally { $result->closeCursor(); }
    }

    /** Freeze membership using the same joins and conflict test as the visible catalogue. */
    public function namingSelection(string $uid, array $filters, string $filename, ?array $ids = null): array {
        $matches = [];
        foreach ($this->namingRows($uid,$filters,$filename,$ids) as $row) $matches[(int)$row['id']] = true;
        return array_keys($matches);
    }

    public function namingRows(string $uid, array $filters, string $filename, ?array $ids = null): \Generator {
        if ($ids === []) return;
        if ($ids !== null && count($ids) > 400) {
            foreach (array_chunk($ids, 400) as $chunk) {
                yield from $this->namingRows($uid, $filters, $filename, $chunk);
            }
            return;
        }
        $scannerMode = ValuePresence::scannerMode($filters);
        if ($scannerMode !== '') {
            $qb = $this->catalogueQueryBuilder($uid, $filters, true);
            $qb->addSelect('i.protected_fields_json');
            if ($scannerMode === 'present') $this->applyScannerConflictCandidateFilter($qb);
        } else {
            $qb = $this->catalogueFilteredQueryBuilder($uid, $filters);
            $columns = ['i.id','f.cached_path','f.scan_status','i.user_edited','i.protected_fields_json','i.classifications_json','i.publication_date','i.printed_issue','i.cover_date_end','i.cover_date_label'];
            if ($this->catalogueProjectionRequiresDistinct($filters)) $qb->selectDistinct($columns);
            else $qb->select($columns);
        }
        if (!empty($filters['shelf']) && $ids === null) {
            // Resolve the small shelf list first so the files' owner/root index can bound a large search.
            $roots = $this->db->executeQuery("SELECT id FROM *PREFIX*library_roots WHERE user_id=? AND COALESCE(NULLIF(label,''),path)=?",
                [$uid,$filters['shelf']])->fetchFirstColumn();
            if (!$roots) return;
            $qb->andWhere($qb->expr()->in('f.root_id',$qb->createNamedParameter(array_map('intval',$roots),IQueryBuilder::PARAM_INT_ARRAY)));
        }
        if ($ids !== null) {
            $qb->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $qb->selectAlias('r.path','naming_root');
        $result = $qb->executeQuery();
        try {
            while ($row = $result->fetch()) {
                if ($filename !== '' && mb_stripos(basename($row['cached_path']), $filename) === false) continue;
                if ($scannerMode !== '' && !$this->matchesScannerMode($row, $scannerMode)) continue;
                yield $row;
            }
        } finally { $result->closeCursor(); }
    }

    public function filingSelection(string $userId, array $filters): array {
        $scannerMode = ValuePresence::scannerMode($filters);
        if ($scannerMode !== '') {
            $qb = $this->catalogueQueryBuilder($userId, $filters, true);
            if ($scannerMode === 'present') $this->applyScannerConflictCandidateFilter($qb);
            $result = $qb->executeQuery();
            $ids = [];
            try {
                while ($row = $result->fetch()) {
                    if ($this->matchesScannerMode($row, $scannerMode)) $ids[] = (int)$row['id'];
                }
            } finally { $result->closeCursor(); }
            return array_values(array_unique($ids));
        }
        $result = $this->catalogueFilteredQueryBuilder($userId, $filters)->selectDistinct('i.id')->executeQuery();
        try { return array_map('intval', array_column($result->fetchAll(), 'id')); }
        finally { $result->closeCursor(); }
    }

    /** @param ?list<int> $ids @return list<int> */
    public function scopedOcrSelection(string $userId, array $filters, ?array $ids, ?int $rootId): array {
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters)->selectDistinct('i.id')->setMaxResults(2001);
        if ($ids !== null) {
            $qb->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        } elseif ($rootId !== null) {
            $qb->andWhere($qb->expr()->eq('f.root_id', $qb->createNamedParameter($rootId, IQueryBuilder::PARAM_INT)));
        }
        $result = $qb->executeQuery();
        try { return array_map('intval', array_column($result->fetchAll(), 'id')); }
        finally { $result->closeCursor(); }
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, int>
     */
    public function itemIdsForCatalogueFilters(string $userId, array $filters, int $limit = 5000): array {
        $limit = max(1, min(self::BULK_ITEM_LIMIT, $limit));
        if (trim((string)($filters['scannerConflicts'] ?? '')) === '1') {
            $filtersWithoutConflict = $filters;
            unset($filtersWithoutConflict['scannerConflicts']);
            $baseResult = $this->queryCatalogue($userId, $filtersWithoutConflict, ['page' => 1, 'limit' => 1]);
            $baseTotal = (int)$baseResult['total'];
            if ($baseTotal > $limit) {
                throw new BatchLimitExceededException($limit);
            }

            $ids = [];
            $page = 1;
            do {
                $result = $this->queryCatalogue($userId, $filtersWithoutConflict, ['page' => $page, 'limit' => 500]);
                foreach ($result['items'] as $item) {
                    if ($this->itemHasScannerConflict($item)) {
                        $ids[] = (int)$item['id'];
                    }
                }
                $page++;
            } while (($page - 1) * 500 < $baseTotal && count($result['items']) > 0);

            return array_values(array_unique($ids));
        }

        $ids = [];
        $page = 1;
        do {
            $result = $this->queryCatalogue($userId, $filters, ['page' => $page, 'limit' => 500]);
            $total = (int)$result['total'];
            if ($total > $limit) {
                throw new BatchLimitExceededException($limit);
            }
            foreach ($result['items'] as $item) {
                $ids[] = (int)$item['id'];
            }
            $page++;
        } while (count($ids) < $total && count($result['items']) > 0);

        return array_values(array_unique($ids));
    }

    public function subjectBulkSnapshot(string $uid, array $filters, int $limit, string|array|null $recorded = null): array {
        $conflicts = ValuePresence::scannerMode($filters) !== '';
        if ($conflicts && $recorded === null) return $this->itemIdsForCatalogueFilters($uid, $filters, $limit);
        $query = $this->catalogueFilteredQueryBuilder($uid, $filters);
        if ($recorded !== null) {
            $query->andWhere($this->subjectMembership($query, $uid, array_map('mb_strtolower', (array)$recorded)));
        }
        if ($conflicts) {
            $ids = $this->itemIdsForCatalogueFilters($uid, $filters, $limit);
            if (!$ids) return [];
            $query->andWhere($query->expr()->in('i.id', $query->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $result = $query->selectDistinct('i.id')->orderBy('i.id', 'ASC')->setMaxResults($limit + 1)->executeQuery();
        try {
            $ids = array_map('intval', $result->fetchFirstColumn());
        } finally {
            $result->closeCursor();
        }
        if (count($ids) > $limit) throw new BatchLimitExceededException($limit);
        return $ids;
    }


    /** List full publisher credits rather than display prefixes from the suggestion index. */
    public function publisherMergeValues(string $uid, string $search): array {
        if (mb_strlen($search) > 512 || !mb_check_encoding($search, 'UTF-8')) throw new \InvalidArgumentException('search');
        $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)) . '%';
        $query = $this->catalogueFilteredQueryBuilder($uid, []);
        $result = $query->selectAlias('i.publisher', 'facet_value')
            ->addSelect($query->createFunction('COUNT(*) AS book_count'))
            ->andWhere('LOWER(i.publisher) LIKE ' . $query->createNamedParameter($prefix) . " ESCAPE '!'")
            ->groupBy('i.publisher')->orderBy('book_count', 'DESC')->addOrderBy('i.publisher', 'ASC')
            ->setMaxResults(30)->executeQuery();
        try {
            return $result->fetchAll();
        } finally {
            $result->closeCursor();
        }
    }

    /** Capture the union of the exact source credits, independent of browsing aliases. */
    public function publisherMergeSnapshot(string $uid, array $labels, int $limit): array {
        $scope = $this->catalogueFilteredQueryBuilder($uid, []);
        $scope->andWhere($scope->expr()->in('i.publisher', $scope->createNamedParameter($labels, IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $scope->selectDistinct('i.publisher')->executeQuery();
        try {
            $recorded = $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
        if (array_diff($labels, $recorded)) throw new \DomainException('metadata_merge_selection_changed');

        $sources = array_slice($labels, 1);
        $query = $this->catalogueFilteredQueryBuilder($uid, []);
        $result = $query->select('i.id', 'i.publisher')
            ->andWhere($query->expr()->in('i.publisher', $query->createNamedParameter($sources, IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('i.id', 'ASC')->setMaxResults($limit + 1)->executeQuery();
        $ids = [];
        $matched = 0;
        try {
            while (($row = $result->fetchAssociative()) !== false) {
                if (++$matched > $limit) throw new BatchLimitExceededException($limit);
                if (!in_array($row['publisher'], $sources, true)) continue;
                $ids[] = (int)$row['id'];
            }
        } finally {
            $result->closeCursor();
        }
        return $ids;
    }

    /** Verify exact recorded labels with the same index used by the subject directory. */
    public function recordedSubjectLabels(string $uid, array $labels): array {
        $query = $this->db->getQueryBuilder();
        $keys = array_map('mb_strtolower', $labels);
        $result = $query->selectDistinct('normalized_value')->from('library_item_facets')
            ->where($query->expr()->eq('user_id', $query->createNamedParameter($uid)))
            ->andWhere($query->expr()->eq('facet_type', $query->createNamedParameter('subject')))
            ->andWhere($query->expr()->in('normalized_value', $query->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)))
            ->executeQuery();
        try {
            return $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
    }


    /**
     * @param array{q?:string,type?:string,publication?:string,year?:string,language?:string,creator?:string,format?:string,publisher?:string,tag?:string,shelf?:string,status?:string,workflowStatus?:string,subject?:string,classification?:string,starred?:string,recentlyOpened?:string,sort?:string,scannerConflicts?:string,taggedFileIds?:array<int, int>} $filters
     * @param array{page:int,limit:int,deferTotal?:bool} $pagination
     * @return array{items:array<int, array<string, mixed>>,total:?int,hasNext:bool,facets:array{publicationTypes:array<int, string>,publishers:array<int, string>,shelves:array<int, string>,formats:array<int, string>,publications:array<int, string>,publicationSummaries:array<int, array{publication:string,itemCount:int}>,publicationYears:array<int, string>,creators:array<int, string>,scanStatuses:array<int, string>,workflowStatuses:array<int, string>,subjects:array<int, string>,classifications:array<int, string>}}
     */
    public function queryCatalogue(string $userId, array $filters, array $pagination, bool $includeFacets = true): array {
        $page = max(1, (int)($pagination['page'] ?? 1));
        $limit = max(1, min(500, (int)($pagination['limit'] ?? 100)));
        $offset = ($page - 1) * $limit;
        $includeTotal = !($pagination['deferTotal'] ?? false);

        if (ValuePresence::scannerMode($filters) !== '') {
            return $this->queryScannerConflictCatalogue($userId, $filters, $offset, $limit, $includeFacets, $includeTotal);
        }

        $metadataReviewProjection = ($filters['weakMetadata'] ?? '') === 'filename';
        $sort = (string)($filters['sort'] ?? 'title');
        $query = (string)($filters['q'] ?? '');
        // On a broad first page, verified literal title matches precede author
        // and metadata matches. Try that page before building the global search.
        if ($page === 1 && !$includeTotal && empty($pagination['cursor']) && $sort === 'relevance'
            && empty($filters['searchScope']) && $this->db->getDatabaseProvider() === 'mysql'
            && preg_match('/^\p{L}{3,}$/uD', $query) === 1) {
            $grams = $this->searchGramsForQuery($query);
            $leading = $this->selectiveSearchGram($userId, $grams, self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT) === null
                ? $this->leadingTitlePage($userId, $filters, $limit, $metadataReviewProjection, $grams) : null;
            if ($leading !== null) {
                return [
                    'items' => $this->projectAccessibleRows($userId, $leading),
                    'nextCursor' => '',
                    'previousCursor' => '',
                    'total' => null,
                    'hasNext' => true,
                    'readableLookAhead' => true,
                    'facets' => $includeFacets ? $this->catalogueFacets($userId, $filters) : $this->emptyCatalogueFacets(),
                ];
            }
        }
        $boundedLiteralSearch = false;
        $candidatePage = false;
        $qb = $this->catalogueQueryBuilder($userId, $filters, $metadataReviewProjection, $boundedLiteralSearch, $candidatePage);
        // Sorting a short candidate list is cheaper than probing every title for a match.
        $names = $sort === 'relevance' ? $this->nameMatch($qb, $userId, $filters) : null;
        if ($sort === 'relevance' && !$boundedLiteralSearch && $names === null && !$this->hasTitlePhrase($userId, $query)) {
            // Equal relevance can use the existing alphabetical cursor.
            $sort = 'title';
        }
        $rank = $sort === 'relevance' ? $qb->createFunction(CatalogueSearch::titleRank($qb, $query, $this->db->getDatabaseProvider(), $names) . ' AS search_rank') : null;
        $presence = ValuePresence::decode($filters['presence'] ?? '');
        // For combined missing-author filters MariaDB otherwise walks the title
        // index before applying the selective creator condition. Title is non-null.
        $rules = CatalogueRules::decode($filters['rules'] ?? '');
        while (count($rules['rows']) === 1 && isset($rules['rows'][0]['rows'])) $rules = $rules['rows'][0];
        $stackedBlankCreator = $this->db->getDatabaseProvider() === 'mysql' && count($rules['rows']) > 1 && $this->requiresBlankCreator($rules);
        $titleOrder = $sort === 'title' && ($this->usesMissingCreatorIndex($presence) || $stackedBlankCreator)
            ? $qb->createFunction("COALESCE(i.title, '')") : 'i.title';
        if ($rank !== null) {
            $qb->addSelect($rank)->orderBy('search_rank', 'ASC')->addOrderBy('i.title', 'ASC')->addOrderBy('i.id', 'ASC');
        } elseif ($titleOrder !== 'i.title') {
            $qb->orderBy($titleOrder, 'ASC')->addOrderBy('i.id', 'ASC');
        } else {
            $this->applyCatalogueSort($qb, $sort);
        }
        $cursor = $sort === 'title' ? CatalogueCursor::decode((string)($pagination['cursor'] ?? ''), $userId, $filters, $limit) : null;
        $backward = ($cursor['direction'] ?? '') === 'previous';
        if ($sort === 'title') $qb->addOrderBy('i.id', 'ASC');
        if ($cursor !== null) {
            $compare = $backward ? 'lt' : 'gt';
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->$compare('i.title', $qb->createNamedParameter($cursor['title'])),
                $qb->expr()->andX($qb->expr()->eq('i.title', $qb->createNamedParameter($cursor['title'])), $qb->expr()->$compare('i.id', $qb->createNamedParameter($cursor['id'])))
            ));
            if ($backward) $qb->orderBy($titleOrder, 'DESC')->addOrderBy('i.id', 'DESC');
        }
        $hasNext = false;
        $smallSubjectScope = $cursor === null && $sort === 'title' && $this->db->getDatabaseProvider() === 'mysql'
            ? $this->singleSubjectPageValues($userId, $filters) : null;
        $thinPage = SubjectTopics::filters($filters) !== [] || ($cursor === null && ($offset > 0 || $sort !== 'title'));
        $pageOrder = null;
        $indexed = $sort === 'title' ? $this->indexedRuleWindow($userId, $filters, $cursor, $offset, $includeTotal ? $limit : $limit + 1) : null;
        if ($indexed !== null) {
            try { $ids = array_map('intval', $indexed->fetchFirstColumn()); }
            finally { $indexed->closeCursor(); }
            $hasNext = count($ids) > $limit;
            $ids = array_slice($ids, 0, $limit);
            // Keep the normal filtered projection and cursor when hydrating just the visible rows.
            $qb->andWhere($ids ? $qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)) : '1=0');
            $thinPage = true;
            $offset = 0;
        } elseif ($smallSubjectScope !== null) {
            $ids = $this->subjectPageIds($userId, $smallSubjectScope, $offset, $includeTotal ? $limit : $limit + 1);
            $hasNext = count($ids) > $limit;
            $ids = array_slice($ids, 0, $limit);
            // The narrow query has already determined topic membership. Keep
            // the standard visibility rules when loading the selected rows.
            $qb = $this->catalogueQueryBuilder($userId, [], $metadataReviewProjection)
                ->orderBy('i.title', 'ASC')->addOrderBy('i.id', 'ASC');
            $qb->andWhere($ids === [] ? $qb->createFunction('1=0')
                : $qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
            $offset = 0;
        } elseif ($candidatePage && $thinPage && $cursor === null && empty($filters['rules'])) {
            // Nextcloud appends selectDistinct to the existing projection.
            if ($this->catalogueProjectionRequiresDistinct($filters)) $qb->select([])->selectDistinct(['i.id', 'i.title']);
            else $qb->select('i.id', 'i.title');
            if ($rank !== null) $qb->addSelect($rank);
            $selected = $qb->setFirstResult($offset)->setMaxResults($includeTotal ? $limit : $limit + 1)->executeQuery();
            try {
                $ids = array_map('intval', $selected->fetchFirstColumn());
            } finally {
                $selected->closeCursor();
            }
            $hasNext = count($ids) > $limit;
            $pageOrder = array_slice($ids, 0, $limit);
            // The ranked selection already applied search and the other filters.
            $visibility = array_intersect_key($filters, array_flip(['status', 'markedForDeletion']));
            if ((ValuePresence::decode($filters['presence'] ?? '')['markedForDeletion'] ?? '') === 'present') {
                $visibility['markedForDeletion'] = '1';
            }
            $qb = $this->catalogueQueryBuilder($userId, $visibility, $metadataReviewProjection);
            $qb->andWhere($pageOrder === [] ? $qb->createFunction('1=0')
                : $qb->expr()->in('i.id', $qb->createNamedParameter($pageOrder, IQueryBuilder::PARAM_INT_ARRAY)));
            $offset = 0;
        } elseif ($thinPage) {
            // Page through a narrow projection, then load only this page's metadata.
            // All filters/joins remain on both queries, including ownership constraints.
            $thin = clone $qb;
            $thinColumns = match ($sort) {
                'title', 'recent' => ['i.id', 'i.title', 'i.library_file_id'],
                'publicationDate', 'publicationIssue' => ['i.id', 'i.title', 'i.publication_date'],
                'publication' => ['i.id', 'i.title', 'i.publication', 'i.publication_date'],
                'lastOpened' => ['i.id', 'i.title', 'i.last_opened_at'],
                'format' => ['i.id', 'i.title', 'i.format_sort'],
                'workflowStatus' => ['i.id', 'i.title', 'i.workflow_sort_rank'],
                default => ['i.id', 'i.title'],
            };
            if ($rank !== null) $thinColumns[] = $rank;
            if ($this->catalogueProjectionRequiresDistinct($filters)) $thin->select([])->selectDistinct($thinColumns);
            else $thin->select($thinColumns);
            $thin->setFirstResult($cursor === null ? $offset : 0)->setMaxResults($includeTotal ? $limit : $limit + 1);
            $selected = $thin->executeQuery();
            $ids = array_map('intval', array_column($selected->fetchAll(), 'id')); $selected->closeCursor();
            $hasNext = count($ids) > $limit;
            $ids = array_slice($ids, 0, $limit);
            // Nextcloud's query-builder clone shares its SELECT part with the
            // original builder. Restore the full row before loading these IDs.
            $fullColumns = $metadataReviewProjection
                ? [...self::CATALOGUE_INTERNAL_COLUMNS, ...self::SCANNER_CONFLICT_INTERNAL_COLUMNS]
                : self::CATALOGUE_INTERNAL_COLUMNS;
            if ($this->catalogueProjectionRequiresDistinct($filters)) $qb->select([])->selectDistinct($fullColumns);
            else $qb->select($fullColumns);
            if ($rank !== null) $qb->addSelect($rank);
            $qb->andWhere($ids === [] ? $qb->createFunction('1=0')
                : $qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
            $offset = 0;
        }
        $result = $qb
            ->setFirstResult($cursor === null ? $offset : 0)
            ->setMaxResults($includeTotal || $thinPage ? $limit : $limit + 1)
            ->executeQuery();

        $rows = $result->fetchAll();
        $result->closeCursor();
        if ($pageOrder !== null) {
            $byId = array_column($rows, null, 'id');
            $rows = [];
            foreach ($pageOrder as $id) {
                if (isset($byId[$id])) $rows[] = $byId[$id];
            }
        }
        if (!$includeTotal && !$thinPage) {
            $hasNext = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
        }
        $readableLookAhead = $hasNext;
        if ($backward) {
            $rows = array_reverse($rows);
            $hasNext = $rows !== [];
        }
        $identifiers = $this->identifiers->catalogueIdentifiers($userId, array_map('intval', array_column($rows, 'id')));
        $items = array_map(fn(array $row): array => $this->normalizeJoinedItemRow($row, $identifiers[(int)$row['id']] ?? []), $rows);

        $total = $includeTotal ? $this->countCatalogueItems($userId, $filters) : null;
        if ($total === null && !$hasNext && !$backward && $cursor === null && $offset === 0 && $page === 1) {
            // A complete first page already proves the exact cardinality.
            $total = count($rows);
        }

        return [
            'items' => $this->decorateSharedMetadata($userId, $items),
            'nextCursor' => $sort === 'title' && $rows !== [] ? CatalogueCursor::encode($userId, $filters, $limit, $rows[array_key_last($rows)], 'next') : '',
            'previousCursor' => $sort === 'title' && $rows !== [] ? CatalogueCursor::encode($userId, $filters, $limit, $rows[0], 'previous') : '',
            'total' => $total,
            'hasNext' => $hasNext,
            'readableLookAhead' => $readableLookAhead,
            'facets' => $includeFacets ? $this->catalogueFacets($userId, $filters) : $this->emptyCatalogueFacets(),
        ];
    }

    /** @return array<string, array> */
    private function emptyCatalogueFacets(): array {
        return [
            'publicationTypes' => [], 'publishers' => [], 'shelves' => [], 'formats' => [],
            'publications' => [], 'publicationSummaries' => [], 'publicationYears' => [],
            'creators' => [], 'scanStatuses' => [], 'workflowStatuses' => [], 'subjects' => [],
            'classifications' => [],
        ];
    }

    private function countScannerConflictCatalogueItems(string $userId, array $filters, ?int $limit = null): int {
        $mode = ValuePresence::scannerMode($filters);
        $qb = $this->catalogueQueryBuilder($userId, $filters, true);
        if ($mode === 'present') $this->applyScannerConflictCandidateFilter($qb);
        $result = $qb->executeQuery();

        $count = 0;
        while ($row = $result->fetch()) {
            if ($this->matchesScannerMode($row, $mode)) {
                $count++;
                if ($count === $limit) break;
            }
        }
        $result->closeCursor();

        return $count;
    }

    private function queryScannerConflictCatalogue(string $userId, array $filters, int $offset, int $limit, bool $includeFacets = true, bool $includeTotal = true): array {
        $mode = ValuePresence::scannerMode($filters);
        $qb = $this->catalogueQueryBuilder($userId, $filters, true);
        if ($mode === 'present') $this->applyScannerConflictCandidateFilter($qb);
        $sort = (string)($filters['sort'] ?? 'title');
        $this->applyCatalogueSort($qb, $sort);
        if ($sort === 'title') $qb->addOrderBy('i.id', 'ASC');
        $result = $qb->executeQuery();

        $items = [];
        $matched = 0;
        while ($row = $result->fetch()) {
            if (!$this->matchesScannerMode($row, $mode)) continue;
            if ($matched >= $offset && $matched < $offset + $limit) $items[] = $this->normalizeJoinedItemRow($row);
            $matched++;
            if (!$includeTotal && $matched > $offset + $limit) break;
        }
        $result->closeCursor();

        return [
            'items' => $this->decorateSharedMetadata($userId, $items),
            'total' => $includeTotal ? $matched : null,
            'hasNext' => $matched > $offset + $limit,
            'facets' => $includeFacets ? $this->catalogueFacets($userId, $filters) : $this->emptyCatalogueFacets(),
        ];
    }

    private function matchesScannerMode(array $row, string $mode): bool {
        $hasConflict = !empty($row['user_edited']) && !in_array($row['field_values'] ?? null, [null, '', '[]', '{}'], true)
            && $this->normalizeJoinedItemRow($row, [])['hasScannerConflict'];
        return $hasConflict === ($mode === 'present');
    }

    private function applyScannerConflictCandidateFilter(IQueryBuilder $qb): void {
        // Exact conflict detection still happens in PHP so subject/classification
        // normalization and null handling stay identical. This indexed prefilter
        // bounds that pass to rows that can actually have user-vs-scanner drift.
        $qb->andWhere($qb->expr()->eq('i.user_edited', $qb->createNamedParameter(1)))
            ->andWhere($qb->expr()->isNotNull('i.field_values'))
            ->andWhere($qb->expr()->notIn('i.field_values', $qb->createNamedParameter(['', '[]', '{}'], IQueryBuilder::PARAM_STR_ARRAY)));
    }

    private function itemHasScannerConflict(array $item): bool {
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            if (!array_key_exists($field, $item['fieldValues'] ?? [])) {
                continue;
            }
            $candidate = (string)($item['fieldValues'][$field] ?? '');
            $current = ($field === 'subjects' || $field === 'classifications')
                ? ItemMetadata::jsonEncodeList(ItemMetadata::normalizeMultiValueField($item[$field] ?? []))
                : (string)($item[$field] ?? '');
            if ($current !== $candidate) {
                return true;
            }
        }
        return false;
    }

    private function scannerConflictCount(array $item): int {
        $count = 0;
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            if (!array_key_exists($field, $item['fieldValues'] ?? [])) {
                continue;
            }
            $candidate = (string)($item['fieldValues'][$field] ?? '');
            $current = ($field === 'subjects' || $field === 'classifications')
                ? ItemMetadata::jsonEncodeList(ItemMetadata::normalizeMultiValueField($item[$field] ?? []))
                : (string)($item[$field] ?? '');
            if ($current !== $candidate) {
                $count++;
            }
        }
        return $count;
    }

    /** A keyset page for acquisition readers. Apply the same indexed search and directory filters as the catalogue. */
    public function acquisitionPage(string $uid, array $filters, int $list, int $after, int $limit = 24): array {
        $limit = max(1, min(48, $limit));
        $unfiltered = $list === 0 && !array_filter($filters, static fn($value) => $value !== '');
        $rows = [];
        if ($unfiltered || trim((string)($filters['q'] ?? '')) !== '') {
            // Search the next owner-specific IDs first. Keep common searches from grouping
            // every matching posting before returning a single page of books.
            $width = $unfiltered ? $limit : 4 * $limit;
            $idQuery = $this->db->getQueryBuilder();
            $cursor = $idQuery->select('id')->from('library_items')
                ->where($idQuery->expr()->eq('user_id', $idQuery->createNamedParameter($uid)))
                ->andWhere($idQuery->expr()->gt('id', $idQuery->createNamedParameter($after)))
                ->andWhere($idQuery->expr()->isNull('marked_for_deletion_at'))
                ->orderBy('id', 'ASC')->setMaxResults($width + 1)->executeQuery();
            try { $ids = array_map('intval', array_column($cursor->fetchAll(), 'id')); } finally { $cursor->closeCursor(); }
            if (!$ids) return ['rows' => [], 'next' => null];
            $more = count($ids) > $width;
            $window = array_slice($ids, 0, $width);
            $rows = $this->acquisitionRows($uid, $filters, $list, $after, $limit + 1, $window);
            $after = end($window);
            if ($unfiltered) return ['rows' => $rows, 'next' => $more ? $after : null];
            if (!$more && count($rows) <= $limit) return ['rows' => $rows, 'next' => null];
        }

        // A sparse term or directory can start many pages later. Search the remaining
        // catalogue once, retaining any matches already found before the cursor.
        $remaining = $limit + 1 - count($rows);
        if ($remaining > 0) {
            $rows = [...$rows, ...$this->acquisitionRows($uid, $filters, $list, $after, $remaining, null)];
        }
        $next = count($rows) > $limit ? (int)$rows[$limit - 1]['id'] : null;
        return ['rows' => array_slice($rows, 0, $limit), 'next' => $next];
    }

    /** @param list<int>|null $window */
    private function acquisitionRows(string $uid, array $filters, int $list, int $after, int $limit, ?array $window): array {
        $qb = $this->catalogueFilteredQueryBuilder($uid, $filters, $window);
        $columns = ['i.id', 'i.title', 'i.creators', 'i.publisher', 'i.updated_at', 'f.extension', 'f.file_id'];
        if ($this->catalogueProjectionRequiresDistinct($filters)) {
            $qb->selectDistinct($columns);
        } else {
            $qb->select($columns);
        }
        $qb->andWhere($qb->expr()->gt('i.id', $qb->createNamedParameter($after)))
            ->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('missing')))
            ->orderBy('i.id', 'ASC')->setMaxResults($limit);
        if ($window !== null) $qb->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($window, IQueryBuilder::PARAM_INT_ARRAY)));
        if ($list > 0) {
            $qb->innerJoin('i', 'library_list_entries', 'oe', $qb->expr()->andX(
                $qb->expr()->eq('oe.item_id','i.id'), $qb->expr()->eq('oe.file_id','f.file_id')))
                ->innerJoin('oe', 'library_lists', 'ol', $qb->expr()->andX(
                    $qb->expr()->eq('ol.id','oe.list_id'), $qb->expr()->eq('ol.user_id','i.user_id')))
                ->andWhere($qb->expr()->eq('ol.id', $qb->createNamedParameter($list)));
        }
        $r = $qb->executeQuery();
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    }

    /**
     * Build a globally ordered candidate window with the same bibliographic filters
     * used by owned views. A caller must authorize each shared row before projection.
     *
     * @param array<int, array{owner:string,root?:int,mode?:string,path?:string}> $scopes
     */
    /** Fetch candidates only within the given live grant scopes and requested item IDs. */
    public function listedShareCandidates(array $grants, array $ids): \Generator {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        foreach ($grants as $grantId => $grant) {
            $selected = ($grant['access_mode'] ?? '') === 'library_only';
            $query = 'SELECT i.id, i.title, i.creators, f.file_id, f.cached_path, f.extension, f.root_id FROM *PREFIX*library_items i '
                . 'JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id ';
            if ($selected) $query .= 'JOIN *PREFIX*library_share_books b ON b.item_id=i.id AND b.file_id=f.file_id AND b.grant_id=? ';
            $query .= "WHERE i.user_id=? AND f.root_id=? AND i.marked_for_deletion_at IS NULL AND f.scan_status='indexed' AND i.id IN ($placeholders)";
            $params = $selected ? [$grantId] : [];
            array_push($params, $grant['owner_user_id'], (int)$grant['root_id'], ...array_map('intval', $ids));
            $result = $this->db->executeQuery($query, $params);
            try {
                while (($row = $result->fetch()) !== false) yield $row + ['grant_id' => $grantId];
            } finally {
                $result->closeCursor();
            }
        }
    }

    public function accessibleCandidates(string $recipient, array $scopes, array $filters, array $seek, bool $backward, int $batch): array {
        $sort = (string)($filters['sort'] ?? 'title');
        $descending = in_array($sort, ['recent', 'newest', 'publicationDate', 'lastOpened'], true);
        $order = ($descending !== $backward) ? 'DESC' : 'ASC';
        $statement = [];
        $parameters = [];
        $types = [];
        $presence = ValuePresence::decode($filters['presence'] ?? '');
        foreach ($scopes as $grantId => $scope) {
            $shared = $grantId !== 0;
            $libraryOnly = $shared && $scope['mode'] === 'library_only';
            $localFilters = $filters;
            if ($shared) {
                unset($localFilters['rules'], $localFilters['starred'], $localFilters['workflowStatus'], $localFilters['recentlyOpened']);
                $localPresence = array_diff_key($presence, array_flip(ValuePresence::PERSONAL_FIELDS));
                if ($libraryOnly) unset($localPresence['tag']);
                $localFilters['presence'] = $localPresence === [] ? '' : json_encode($localPresence, JSON_THROW_ON_ERROR);
                if (!empty($filters['sharedFolder'])) {
                    $localFilters['folder'] = $scope['path'] . '/' . $filters['sharedFolder'];
                }
            }
            $owner = $scope['owner'];
            $qb = $this->catalogueFilteredQueryBuilder($owner, $localFilters);
            if (isset($filters['_suggestionField'], $filters['_suggestionTerm'])) {
                $like = $qb->createNamedParameter('%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters['_suggestionTerm'])) . '%');
                $field = $filters['_suggestionField'];
                $expression = match ($field) {
                    'publication' => 'LOWER(i.publication)',
                    'publisher' => 'LOWER(i.publisher)',
                    'year' => 'i.publication_date',
                    'subject' => 'LOWER(i.subjects_json)',
                    'classification' => 'LOWER(i.classifications_json)',
                    default => 'LOWER(i.creators)',
                };
                $match = $qb->createFunction("$expression LIKE $like ESCAPE '!'");
                if ($field === 'subject' && !empty($filters['_branchSources'][$owner])) {
                    $match = $qb->expr()->orX($match, $this->subjectMembership($qb, $owner, $filters['_branchSources'][$owner]));
                }
                if ($field === 'genre') {
                    $match = $qb->createFunction('EXISTS (SELECT 1 FROM *PREFIX*library_item_genres x '
                        . 'JOIN *PREFIX*library_genres g ON g.id=x.genre_id AND g.user_id=x.user_id '
                        . "WHERE x.item_id=i.id AND x.user_id=i.user_id AND x.active=1 AND LOWER(g.display_name) LIKE $like ESCAPE '!')");
                }
                if ($field === 'creator') {
                    $canonical = $this->canonicalAuthorSearchPredicate($qb, $owner, $filters['_suggestionTerm']);
                    if ($canonical !== null) $match = $qb->expr()->orX($match, $canonical);
                }
                $qb->andWhere($match);
            }
            if ($shared) {
                $qb->andWhere($qb->expr()->eq('f.root_id', $qb->createNamedParameter($scope['root'], IQueryBuilder::PARAM_INT)))
                    ->andWhere($qb->expr()->eq('f.scan_status', $qb->createNamedParameter('indexed')))
                    ->innerJoin('f', 'filecache', 'shared_file', $qb->expr()->eq('shared_file.fileid', 'f.file_id'))
                    ->leftJoin('i', 'library_shared_preferences', 'preference', $qb->expr()->andX(
                        $qb->expr()->eq('preference.item_id', 'i.id'),
                        $qb->expr()->eq('preference.user_id', $qb->createNamedParameter($recipient)),
                    ));
                if ($libraryOnly) {
                    $qb->innerJoin('i', 'library_share_books', 'selected_book', $qb->expr()->andX(
                        $qb->expr()->eq('selected_book.item_id', 'i.id'),
                        $qb->expr()->eq('selected_book.file_id', 'f.file_id'),
                        $qb->expr()->eq('selected_book.grant_id', $qb->createNamedParameter($grantId, IQueryBuilder::PARAM_INT)),
                    ));
                    if (($presence['tag'] ?? '') === 'present') $qb->andWhere('1 = 0');
                }
                if (($filters['starred'] ?? '') === '1') $qb->andWhere('preference.starred = TRUE');
                if (($filters['recentlyOpened'] ?? '') === '1') $qb->andWhere('preference.last_opened_at > 0');
                $status = ItemMetadata::normalizeWorkflowStatus((string)($filters['workflowStatus'] ?? ''));
                if (($filters['workflowStatus'] ?? '') === 'not-set') $qb->andWhere("COALESCE(preference.workflow_status, '') = ''");
                elseif ($status !== '') $qb->andWhere($qb->expr()->eq('preference.workflow_status', $qb->createNamedParameter($status)));
                $this->applyPersonalPresence($qb, $presence, 'preference');
                $this->applyRules($qb,$owner,CatalogueRules::decode($filters['rules'] ?? ''), true, $libraryOnly, $recipient);
            }
            $sortExpressions = match ($sort) {
                'oldest', 'newest' => ['i.id', "''"],
                'recent' => ['i.library_file_id', "''"],
                'publicationDate', 'publicationIssue' => ["COALESCE(i.publication_date, '')", 'i.title'],
                'publication' => ["COALESCE(i.publication, '')", "COALESCE(i.publication_date, '')"],
                'lastOpened' => [$shared ? 'COALESCE(preference.last_opened_at, 0)' : 'COALESCE(i.last_opened_at, 0)', 'i.title'],
                'format' => ["COALESCE(i.format_sort, '')", 'i.title'],
                'relevance' => [$this->searchRank($qb, $owner, $localFilters), 'i.title'],
                'workflowStatus' => [$shared
                    ? "CASE preference.workflow_status WHEN 'to-read' THEN 1 WHEN 'reading' THEN 2 WHEN 'paused' THEN 3 WHEN 'needs-action' THEN 4 WHEN 'finished' THEN 5 WHEN 'reference' THEN 6 WHEN 'abandoned' THEN 7 ELSE 8 END"
                    : 'COALESCE(i.workflow_sort_rank, 100)', 'i.title'],
                default => ['i.title', "''"],
            };
            if ($this->catalogueProjectionRequiresDistinct($localFilters)) {
                $qb->selectDistinct(self::CATALOGUE_INTERNAL_COLUMNS);
            } else {
                $qb->select(self::CATALOGUE_INTERNAL_COLUMNS);
            }
            $qb->addSelect($qb->createFunction((string)(int)$grantId . ' AS grant_id'))
                ->addSelect($qb->createFunction($sortExpressions[0] . ' AS sort_primary'))
                ->addSelect($qb->createFunction($sortExpressions[1] . ' AS sort_secondary'));
            // Each builder allocates its own parameter names. Give the UNION
            // unique bindings while keeping all user input in bound parameters.
            $bindings = $qb->getParameters();
            $bindingTypes = $qb->getParameterTypes();
            $prefix = 'scope_' . (int)$grantId . '_';
            foreach ($bindings as $key => $value) {
                $parameters[$prefix . $key] = $value;
                if (isset($bindingTypes[$key])) $types[$prefix . $key] = $bindingTypes[$key];
            }
            $statement[] = preg_replace_callback('/:(\w+)/', static fn (array $m): string =>
                array_key_exists($m[1], $bindings) ? ':' . $prefix . $m[1] : $m[0], $qb->getSQL());
        }
        if ($statement === []) return [];
        $where = '';
        if ($seek !== []) {
            $compare = $order === 'DESC' ? '<' : '>';
            $where = " WHERE (sort_primary $compare :seek_primary_order OR (sort_primary = :seek_primary_equal AND "
                . "(sort_secondary $compare :seek_secondary_order OR (sort_secondary = :seek_secondary_equal AND id $compare :seek_id))))";
            $parameters += [
                'seek_primary_order' => $seek['sort_primary'], 'seek_primary_equal' => $seek['sort_primary'],
                'seek_secondary_order' => $seek['sort_secondary'], 'seek_secondary_equal' => $seek['sort_secondary'], 'seek_id' => $seek['id'],
            ];
            if (in_array($sort, ['oldest', 'newest', 'recent', 'lastOpened', 'workflowStatus', 'relevance'], true)) {
                $types['seek_primary_order'] = $types['seek_primary_equal'] = IQueryBuilder::PARAM_INT;
            }
            $types['seek_id'] = IQueryBuilder::PARAM_INT;
        }
        $result = $this->db->executeQuery('SELECT * FROM (' . implode(' UNION ALL ', $statement) . ') visible_candidates'
            . $where . " ORDER BY sort_primary $order, sort_secondary $order, id $order LIMIT " . max(1, min(160, $batch)),
            $parameters, $types);
        try { return $result->fetchAllAssociative(); }
        finally { $result->closeCursor(); }
    }

    public function projectAccessibleRows(string $owner, array $rows): array {
        $identifiers = $this->identifiers->catalogueIdentifiers($owner, array_map('intval', array_column($rows, 'id')));
        return $this->decorateSharedMetadata($owner, array_map(fn (array $row): array =>
            $this->normalizeJoinedItemRow($row, $identifiers[(int)$row['id']] ?? []), $rows));
    }

    private function leadingTitlePage(string $uid, array $filters, int $limit, bool $reviewProjection, array $grams): ?array {
        $size = min(1500, 10 * ($limit + 1));
        $query = trim((string)$filters['q']);
        $scope = array_diff_key($filters, ['q' => true]);
        $parameters = $this->db->getQueryBuilder();
        $owner = $parameters->createNamedParameter($uid);
        $contains = CatalogueSearch::titleContains($parameters, $query);
        $rank = CatalogueSearch::titleRank($parameters, $query, 'mysql');
        $result = $this->db->executeQuery(
            "SELECT i.id FROM *PREFIX*library_items i FORCE INDEX (library_items_usr_title)
             WHERE i.user_id=$owner AND $contains ORDER BY $rank, i.title, i.id LIMIT $size",
            $parameters->getParameters(),
            $parameters->getParameterTypes(),
        );
        try {
            $window = array_map('intval', $result->fetchFirstColumn());
        } finally {
            $result->closeCursor();
        }
        if (count($window) <= $limit) return null;

        // Literal title matches outrank names and other fields. Verify normal
        // membership in order so a partially built index cannot widen search.
        $ids = [];
        foreach (array_chunk($window, self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT) as $group) {
            // Every title in the window contains the literal term. If each
            // also has its complete posting set, only the other filters remain.
            // Incomplete postings still need the full membership check because
            // an exact title, author or curated name can qualify independently.
            $indexed = $this->searchGramCandidateIds($uid, $grams, $group, false);
            $verified = $this->catalogueFilteredQueryBuilder($uid, count($indexed) === count($group) ? $scope : $filters, $group);
            $verified->select('i.id')->andWhere($verified->expr()->in('i.id', $verified->createNamedParameter($group, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $verified->executeQuery();
            try {
                array_push($ids, ...array_intersect($group, $result->fetchFirstColumn()));
            } finally {
                $result->closeCursor();
            }
            if (count($ids) > $limit) break;
        }
        // A complete page and lookahead prove we never need a lower-ranked match.
        if (count($ids) <= $limit) return null;
        $ids = array_slice($ids, 0, $limit);
        $page = $this->catalogueQueryBuilder($uid, $scope, $reviewProjection);
        $page->andWhere($page->expr()->in('i.id', $page->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $page->executeQuery();
        try {
            $byId = array_column($result->fetchAllAssociative(), null, 'id');
        } finally {
            $result->closeCursor();
        }
        if (count($byId) !== $limit) return null;
        return array_map(static fn (int $id): array => $byId[$id], $ids);
    }

    private function catalogueQueryBuilder(string $userId, array $filters, bool $scannerConflictProjection = false, ?bool &$boundedLiteralSearch = null, ?bool &$candidatePage = null, bool $defaultVisibility = true): IQueryBuilder {
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters, null, $boundedLiteralSearch, $candidatePage, $defaultVisibility);
        $columns = self::CATALOGUE_INTERNAL_COLUMNS;
        if ($scannerConflictProjection) {
            $columns = [...$columns, ...self::SCANNER_CONFLICT_INTERNAL_COLUMNS];
        }
        if ($this->catalogueProjectionRequiresDistinct($filters)) {
            // One-to-many filter joins must keep pagination in catalogue-item
            // units instead of returning one row per matching child row.
            $qb->selectDistinct($columns);
        } else {
            $qb->select($columns);
        }
        return $qb;
    }

    private function catalogueProjectionRequiresDistinct(array $filters): bool {
        $query = mb_strtolower(trim((string)($filters['q'] ?? '')));
        return ($query !== '' && IdentifierService::normalizeSearchQuery($query) !== null)
            // Topic filters are semijoins and cannot duplicate catalogue rows.
            || trim((string)($filters['classification'] ?? '')) !== '';
    }

    private function catalogueFilteredQueryBuilder(string $userId, array $filters, ?array $window = null, ?bool &$boundedLiteralSearch = null, ?bool &$candidatePage = null, bool $defaultVisibility = true): IQueryBuilder {
        $qb = $this->db->getQueryBuilder();
        $qb->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->innerJoin('f', 'library_roots', 'r', $qb->expr()->eq('f.root_id', 'r.id'))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('f.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('sidecar')));

        $group = CatalogueRules::decode($filters['rules'] ?? '');
        $presence = ValuePresence::decode($filters['presence'] ?? '');
        if (($filters['markedForDeletion'] ?? '') === '1' || ($presence['markedForDeletion'] ?? '') === 'present') {
            $qb->andWhere($qb->expr()->isNotNull('i.marked_for_deletion_at'));
        } elseif ($defaultVisibility && ($filters['status'] ?? '') !== 'missing' && !CatalogueRules::includesExceptional($group,'markedForDeletion')) {
            if (CatalogueRules::includesExceptional($group,'status')) {
                $qb->andWhere("(i.marked_for_deletion_at IS NULL OR f.scan_status = 'missing')");
            } else {
                $qb->andWhere($qb->expr()->isNull('i.marked_for_deletion_at'));
            }
        }

        $query = mb_strtolower(trim((string)($filters['q'] ?? '')));
        $identifierSearch = $query === '' ? null : IdentifierService::normalizeSearchQuery($query);
        if ($identifierSearch !== null) {
            $qb->leftJoin('i', 'library_item_identifiers', 'idn', $qb->expr()->andX(
                $qb->expr()->eq('idn.item_id', 'i.id'),
                $qb->expr()->eq('idn.user_id', 'i.user_id')
            ));
        }

        $this->applyCatalogueFilters($qb, $userId, $filters, $window, $boundedLiteralSearch, $candidatePage, $defaultVisibility);
        if ($group['rows']) $this->applyRules($qb,$userId,$group);
        if ($presence !== []) $this->applyValuePresence($qb, $presence, $filters);
        return $qb;
    }

    private function applyValuePresence(IQueryBuilder $qb, array $presence, array $filters): void {
        $this->applyPersonalPresence($qb, $presence, 'i');
        foreach (array_diff_key($presence, array_flip(ValuePresence::PERSONAL_FIELDS)) as $field => $mode) {
            if ($field === 'scannerConflicts') {
                // Exact conflict matching is performed on the catalogue projection.
                if ($mode === 'missing' && trim((string)($filters[$field] ?? '')) === '1') $qb->andWhere('1 = 0');
                continue;
            }
            if ($field === 'creator' && $this->usesMissingCreatorIndex($presence)) {
                $author = $this->relatedValueExists('library_item_authors');
                $qb->andWhere("(i.creators IS NULL OR i.creators = '') AND NOT $author");
                continue;
            }
            if (isset(ValuePresence::TEXT_COLUMNS[$field])) {
                $predicate = 'TRIM(' . ValuePresence::TEXT_COLUMNS[$field] . ") <> ''";
            } elseif (isset(ValuePresence::FLAGS[$field])) {
                $predicate = ValuePresence::FLAGS[$field] . ($field === 'manuallyEdited' ? ' = TRUE' : ' = 1');
            } else {
                $predicate = match ($field) {
                    'year' => implode(' AND ', array_map(static fn (int $offset): string =>
                        "SUBSTR(i.publication_date, $offset, 1) BETWEEN '0' AND '9'", [1, 2, 3, 4])),
                    'creator' => "TRIM(i.creators) <> '' OR " . $this->relatedValueExists('library_item_authors'),
                    'seriesId' => "TRIM(i.series_name) <> '' OR " . $this->relatedValueExists('library_item_series'),
                    'genreId' => $this->relatedValueExists('library_item_genres', 'value_link.active = 1'),
                    // Test the recorded lists without joining the discovery index.
                    'subject' => "TRIM(i.subjects_json) NOT IN ('', '[]', '{}', 'null')",
                    'classification' => "TRIM(i.classifications_json) NOT IN ('', '[]', '{}', 'null')",
                    'tag' => $this->visibleTagExists($qb),
                    // A shelf root counts as the shelf. Only deeper directories count as subfolders.
                    'folder' => "LENGTH(f.cached_path) - LENGTH(REPLACE(f.cached_path, '/', '')) > "
                        . "LENGTH(r.path) - LENGTH(REPLACE(r.path, '/', '')) + CASE WHEN r.path LIKE '%/' THEN 0 ELSE 1 END",
                    'ocrQuality' => $this->relatedValueExists('library_ocr_state', "value_link.file_id = f.file_id AND value_link.etag = f.etag AND TRIM(value_link.quality) <> ''"),
                    'ocrDispatch' => $this->relatedValueExists('library_ocr_tasks', "value_link.file_id = f.file_id AND value_link.etag = f.etag AND value_link.status IN ('sent','ready','review','attention','keeping','replacing','applying','recovery_required')"),
                    'unsupportedContainer' => "LOWER(f.extension) IN ('7z', 'rar', 'cb7')",
                    'markedForDeletion' => 'i.marked_for_deletion_at IS NOT NULL',
                };
            }
            $this->applyPresencePredicate($qb, $predicate, $mode);
        }
    }

    private function usesMissingCreatorIndex(array $presence): bool {
        return count($presence) > 1 && ($presence['creator'] ?? '') === 'missing'
            && $this->db->getDatabaseProvider() === 'mysql';
    }

    private function applyPersonalPresence(IQueryBuilder $qb, array $presence, string $table): void {
        foreach (['workflowStatus' => "TRIM($table.workflow_status) <> ''", 'starred' => "$table.starred = TRUE",
            'recentlyOpened' => "$table.last_opened_at > 0"] as $field => $predicate) {
            if (isset($presence[$field])) $this->applyPresencePredicate($qb, $predicate, $presence[$field]);
        }
    }

    private function applyPresencePredicate(IQueryBuilder $qb, string $predicate, string $mode): void {
        // SQL NULL is absence too. CASE makes the two modes exact complements.
        $qb->andWhere("CASE WHEN ($predicate) THEN 1 ELSE 0 END = " . ($mode === 'present' ? '1' : '0'));
    }

    private function relatedValueExists(string $table, string $condition = '1 = 1'): string {
        $link = $this->db->getQueryBuilder();
        $link->select('value_link.item_id')->from($table, 'value_link')
            ->where('value_link.item_id = i.id AND value_link.user_id = i.user_id')->andWhere($condition);
        return 'EXISTS (' . $link->getSQL() . ')';
    }

    private function visibleTagExists(IQueryBuilder $qb, ?array $visibleTagIds = null): string {
        $visibleTagIds ??= \OCP\Server::get(FileTagService::class)->visibleTagIds();
        if ($visibleTagIds === []) return '1 = 0';
        $type = $this->db->getDatabaseProvider() === 'mysql' ? 'CHAR' : 'TEXT';
        $mapping = $this->db->getQueryBuilder();
        $mapping->select('tag_link.objectid')->from('systemtag_object_mapping', 'tag_link')
            ->where("tag_link.objectid = CAST(f.file_id AS $type)")
            ->andWhere($mapping->expr()->eq('tag_link.objecttype', $qb->createNamedParameter('files')))
            ->andWhere($mapping->expr()->in('tag_link.systemtagid', $qb->createNamedParameter(array_map('intval', $visibleTagIds), IQueryBuilder::PARAM_INT_ARRAY)));
        return 'EXISTS (' . $mapping->getSQL() . ')';
    }

    /** Use the same owner visibility and rule semantics for quality counts and their worklists. */
    public function qualityScope(string $uid, array $rules): IQueryBuilder {
        $query = $this->catalogueFilteredQueryBuilder($uid, []);
        $this->applyRules($query, $uid, ['match'=>'all', 'rows'=>$rules]);
        return $query;
    }

    public function qualityPredicate(IQueryBuilder $query, string $uid, string $field, string $op, array $values = []): string {
        $scannerPredicate = null;
        return $this->rulePredicate($query, $uid, compact('field','op','values'), false, false, $uid, $scannerPredicate);
    }

    public function statisticsScope(string $userId): IQueryBuilder {
        return $this->catalogueFilteredQueryBuilder($userId, []);
    }

    private function countCatalogueItems(string $userId, array $filters): int {
        $indexed = $this->indexedRuleWindow($userId, $filters);
        if ($indexed !== null) {
            try { return (int)$indexed->fetchOne(); }
            finally { $indexed->closeCursor(); }
        }
        if ($this->commonCatalogueScope($filters) && $this->db->getDatabaseProvider() === 'mysql') {
            return $this->countCommonCatalogueItems($userId, $filters);
        }
        if ($this->db->getDatabaseProvider() === 'mysql') {
            $subjects = $this->singleSubjectPageValues($userId, $filters);
            if ($subjects !== null) {
                if ($subjects === []) return 0;
                $result = $this->singleSubjectQuery($userId, $subjects, 'COUNT(*)', '');
                try {
                    return (int)$result->fetchOne();
                } finally {
                    $result->closeCursor();
                }
            }
        }
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters);
        $count = $this->catalogueProjectionRequiresDistinct($filters) ? 'COUNT(DISTINCT i.id)' : 'COUNT(*)';
        $qb->selectAlias($qb->createFunction($count), 'item_count');

        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row === false ? 0 : (int)$row['item_count'];
    }

    private function commonCatalogueScope(array $filters): bool {
        foreach ($filters as $key => $value) {
            if (in_array($key, ['sort', 'view', 'format', 'shelf'], true)) continue;
            if ($key === 'taggedFileIds' || (is_scalar($value) && trim((string)$value) !== '')) return false;
        }
        return true;
    }

    private function countCommonCatalogueItems(string $uid, array $filters): int {
        // Both covering indexes keep wide metadata rows off this exact count path.
        // The item-to-file relationship is unique, so each joined row counts once.
        $sql = 'SELECT COUNT(*) FROM *PREFIX*library_files f FORCE INDEX (lib_catalogue_count_files)
            STRAIGHT_JOIN *PREFIX*library_items i FORCE INDEX (lib_catalogue_count_items)
                ON i.user_id=f.user_id AND i.marked_for_deletion_at IS NULL AND i.library_file_id=f.id
            STRAIGHT_JOIN *PREFIX*library_roots r ON r.id=f.root_id
            WHERE f.user_id=? AND f.scan_status NOT IN (?, ?)';
        $params = [$uid, 'sidecar', 'missing'];
        $format = mb_strtolower(trim((string)($filters['format'] ?? '')));
        if ($format !== '') {
            $sql .= ' AND LOWER(f.extension)=?';
            $params[] = $format;
        }
        $shelf = trim((string)($filters['shelf'] ?? ''));
        if ($shelf !== '') {
            $sql .= " AND COALESCE(NULLIF(r.label,''),r.path)=?";
            $params[] = $shelf;
        }
        $result = $this->db->executeQuery($sql, $params);
        try {
            return (int)$result->fetchOne();
        } finally {
            $result->closeCursor();
        }
    }

    /** Available controls use the file index and configured shelves, independently of filtered results. */
    public function catalogueBrowseFormats(string $uid): array {
        if ($uid === '') return [];
        if ($this->db->getDatabaseProvider() === 'mysql') {
            // Group in existing index order so MariaDB can skip duplicate
            // extensions within each root without scanning all file rows.
            $sql = 'SELECT available.extension FROM (
                    SELECT f.root_id,f.extension FROM *PREFIX*library_files f FORCE INDEX (library_files_usr_root_ext)
                    WHERE f.user_id=? GROUP BY f.user_id,f.root_id,f.extension
                ) available
                JOIN *PREFIX*library_roots r ON r.id=available.root_id
                WHERE (
                    SELECT 1 FROM *PREFIX*library_files visible FORCE INDEX (library_files_usr_root_ext)
                    WHERE visible.user_id=? AND visible.root_id=available.root_id
                    AND visible.extension=available.extension AND visible.scan_status NOT IN (?, ?)
                    LIMIT 1
                ) = 1';
            $params = [$uid, $uid, 'missing', 'sidecar'];
        } else {
            $sql = 'SELECT DISTINCT f.extension FROM *PREFIX*library_files f
                WHERE f.user_id=? AND f.scan_status NOT IN (?, ?)';
            $params = [$uid, 'missing', 'sidecar'];
        }
        $result = $this->db->executeQuery($sql, $params);
        try {
            $formats = array_filter(array_map(static fn ($value): string => strtolower((string)$value), $result->fetchFirstColumn()));
            $formats = array_values(array_unique($formats));
            sort($formats);
            return $formats;
        } finally {
            $result->closeCursor();
        }
    }

    /** Catalogue filters use remote typeahead; full grouping belongs to explicit landing pages. */
    public function catalogueAuxiliaryFacets(string $userId, array $filters): array {
        $facetFilters = $this->facetFiltersFor($filters);
        return array_replace($this->emptyCatalogueFacets(), [
            'publicationTypes' => ItemMetadata::PUBLICATION_TYPES,
            'shelves' => $this->distinctCatalogueValues($userId, $facetFilters['shelves'], "COALESCE(NULLIF(r.label, ''), r.path)", 'shelf'),
            'formats' => $this->distinctCatalogueValues($userId, $facetFilters['formats'], 'LOWER(f.extension)', 'value'),
            'scanStatuses' => ['indexed', 'metadata_error', 'missing'],
            'workflowStatuses' => array_values(array_filter(ItemMetadata::WORKFLOW_STATUSES)),
        ]);
    }

    private function catalogueFacets(string $userId, array $filters): array {
        $facetFilters = $this->facetFiltersFor($filters);
        return [
            'publicationTypes' => $this->distinctCatalogueValues($userId, $facetFilters['publicationTypes'], 'i.publication_type', 'value'),
            // High-cardinality publisher choices are entered manually; exact
            // filtering remains in the query without eager facet fanout.
            'publishers' => [],
            'shelves' => $this->distinctCatalogueValues($userId, $facetFilters['shelves'], "COALESCE(NULLIF(r.label, ''), r.path)", 'shelf'),
            'formats' => $this->distinctCatalogueValues($userId, $facetFilters['formats'], 'LOWER(f.extension)', 'value'),
            'publications' => $this->distinctCatalogueValues($userId, $facetFilters['publications'], 'i.publication', 'publication', self::PUBLICATION_FACET_LIMIT),
            'publicationSummaries' => $this->topPublicationSummaries($userId, $facetFilters['publications']),
            'publicationYears' => $this->publicationYearFacetValues($userId, $facetFilters['publicationYears']),
            // Creator choices are fetched on demand by creatorSuggestions(). A full
            // creator facet is high-cardinality and needlessly fans out every
            // catalogue request, including the initial page load.
            'creators' => [],
            // High-cardinality subjects are fetched on demand from the facet index.
            'subjects' => [],
            'classifications' => [],
            'scanStatuses' => $this->scanStatusFacetValues($userId, $facetFilters['scanStatuses']),
            'workflowStatuses' => $this->distinctCatalogueValues($userId, $facetFilters['workflowStatuses'], 'i.workflow_status', 'value'),
        ];
    }

    private function facetFiltersFor(array $filters): array {
        $filtersByFacet = [];
        foreach (self::FACET_FILTER_EXCLUSIONS as $facet => $excludedKeys) {
            $filtersByFacet[$facet] = $filters;
            foreach ($excludedKeys as $excludedKey) {
                unset($filtersByFacet[$facet][$excludedKey]);
            }
        }
        return $filtersByFacet;
    }

    /**
     * @return array<int, array{publication:string,itemCount:int}>
     */
    private function topPublicationSummaries(string $userId, array $filters): array {
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters);
        $result = $qb->selectAlias($qb->createFunction('i.publication'), 'publication')
            ->selectAlias($qb->createFunction('COUNT(DISTINCT i.id)'), 'item_count')
            ->andWhere($qb->expr()->neq('i.publication', $qb->createNamedParameter('')))
            ->groupBy('i.publication')
            ->orderBy('item_count', 'DESC')
            ->addOrderBy('publication', 'ASC')
            ->setMaxResults(12)
            ->executeQuery();

        $summaries = [];
        while ($row = $result->fetch()) {
            $publication = trim((string)($row['publication'] ?? ''));
            if ($publication !== '') {
                $summaries[] = [
                    'publication' => $publication,
                    'itemCount' => (int)($row['item_count'] ?? 0),
                ];
            }
        }
        $result->closeCursor();
        return $summaries;
    }

    /**
     * @return array{itemCount:int,datedCount:int,undatedCount:int,earliestYear:string,latestYear:string,issueGroups:array<int, array<string, mixed>>,unknownIssueItems:array<int, array<string, mixed>>,gapRanges:array<int, string>}
     */
    public function publicationIssueContext(string $userId, string $publication): array {
        $publication = trim($publication);
        if ($publication === '') {
            return [
                'itemCount' => 0,
                'datedCount' => 0,
                'undatedCount' => 0,
                'earliestYear' => '',
                'latestYear' => '',
                'issueGroups' => [],
                'unknownIssueItems' => [],
                'gapRanges' => [],
            ];
        }

        $rows = $this->publicationIssueRows($userId, $publication);
        $datedCount = 0;
        $years = [];
        foreach ($rows as $row) {
            if ((string)($row['publicationDate'] ?? '') !== '') {
                $datedCount++;
                $years[] = substr((string)$row['publicationDate'], 0, 4);
            }
        }
        sort($years, SORT_STRING);
        $issueContext = $this->buildPublicationIssueGroups($rows);

        return [
            'itemCount' => count($rows),
            'datedCount' => $datedCount,
            'undatedCount' => max(0, count($rows) - $datedCount),
            'earliestYear' => $years[0] ?? '',
            'latestYear' => $years[count($years) - 1] ?? '',
            'issueGroups' => $issueContext['issueGroups'],
            'unknownIssueItems' => $issueContext['unknownIssueItems'],
            'gapRanges' => $issueContext['gapRanges'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function publicationIssueRows(string $userId, string $publication): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('i.id', 'i.title', 'i.subtitle', 'i.publication_type', 'i.printed_issue', 'i.cover_date_end', 'i.cover_date_label', 'i.publication_date', 'f.cached_path', 'f.extension')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('i.publication', $qb->createNamedParameter($publication)))
            ->andWhere($qb->expr()->notIn('f.scan_status', $qb->createNamedParameter(['sidecar', 'missing'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy($qb->createFunction("CASE WHEN i.publication_date IS NULL OR i.publication_date = '' THEN 1 ELSE 0 END"), 'ASC')
            ->addOrderBy('i.publication_date', 'ASC')
            ->addOrderBy('i.title', 'ASC')
            ->executeQuery();

        $rows = [];
        while ($row = $result->fetch()) {
            $title = (string)($row['title'] ?? '');
            $subtitle = (string)($row['subtitle'] ?? '');
            $path = (string)($row['cached_path'] ?? '');
            $printed = (string)($row['printed_issue'] ?? '');
            $wording = (string)($row['cover_date_label'] ?? '');
            $sequence = $this->deriveIssueSequence($title, $subtitle, $path);
            if ($printed !== '' || $wording !== '') {
                $key = \OCA\Library\Metadata\MagazineIssue::searchKey($printed);
                $sequence = $key !== null && ctype_digit($key) ? (int)$key : null;
            }
            $date = (string)($row['publication_date'] ?? '');
            $rows[] = [
                'itemId' => (int)($row['id'] ?? 0),
                'title' => $title,
                'publicationType' => (string)($row['publication_type'] ?? 'other'),
                'publicationDate' => $date,
                'issueNumber' => $sequence,
                'issueLabel' => $printed ?: ($wording ?: ($sequence !== null ? '#' . $sequence : ($date !== '' ? $date : 'Unknown issue/date'))),
                'coverDateLabel' => $wording,
                'volumeLabel' => $this->deriveVolumeLabel($title, $subtitle, $path),
                'monthLabel' => strlen($date) >= 7 ? substr($date, 0, 7) : ($date !== '' ? substr($date, 0, 4) : 'Unknown issue/date'),
                'unknownIssueDate' => $printed === '' && $sequence === null && $date === '', // unknown issue/date rows remain visible instead of disappearing
            ];
        }
        $result->closeCursor();
        return $rows;
    }

    private function deriveIssueSequence(string ...$values): ?int {
        $haystack = trim(implode(' ', array_filter($values, static fn (string $value): bool => trim($value) !== '')));
        if ($haystack === '') {
            return null;
        }
        foreach ([
            '/(?:^|[^a-z0-9])(?:issue|nr|no|number|#)\s*0*(\d{1,5})(?:\b|[^a-z0-9])/iu',
            '/(?:^|[^a-z0-9])0*(\d{1,5})\s*(?:of|von)\s*\d{1,5}(?:\b|[^a-z0-9])/iu',
            '/(?:^|[^a-z0-9])#\s*0*(\d{1,5})(?:\b|[^a-z0-9])/u',
        ] as $pattern) {
            if (preg_match($pattern, $haystack, $matches) === 1) {
                return max(1, (int)$matches[1]);
            }
        }
        return null;
    }

    private function deriveVolumeLabel(string ...$values): string {
        $haystack = trim(implode(' ', array_filter($values, static fn (string $value): bool => trim($value) !== '')));
        if ($haystack !== '' && preg_match('/(?:^|[^a-z0-9])(?:vol(?:ume)?|band|jahrgang)\s*0*(\d{1,4})(?:\b|[^a-z0-9])/iu', $haystack, $matches) === 1) {
            return 'Volume ' . (int)$matches[1];
        }
        return '';
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{issueGroups:array<int, array<string, mixed>>,unknownIssueItems:array<int, array<string, mixed>>,gapRanges:array<int, string>}
     */
    private function buildPublicationIssueGroups(array $rows): array {
        $groups = [];
        $unknown = [];
        $seenIssues = [];
        foreach ($rows as $row) {
            if (!empty($row['unknownIssueDate'])) {
                $unknown[] = $row;
            }
            $issueNumber = $row['issueNumber'] ?? null;
            if (is_int($issueNumber)) {
                $seenIssues[$issueNumber] = true;
            }
            $groupKey = trim((string)($row['volumeLabel'] ?? '')) !== ''
                ? (string)$row['volumeLabel']
                : (string)($row['monthLabel'] ?? 'Unknown issue/date');
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'label' => $groupKey,
                    'items' => [],
                ];
            }
            $groups[$groupKey]['items'][] = $row;
        }

        $gapRanges = [];
        if ($seenIssues !== []) {
            $issueNumbers = array_keys($seenIssues);
            sort($issueNumbers, SORT_NUMERIC);
            for ($issue = (int)$issueNumbers[0]; $issue <= (int)$issueNumbers[count($issueNumbers) - 1]; $issue++) {
                if (!isset($seenIssues[$issue])) {
                    $gapRanges[] = 'Gap #' . $issue;
                }
            }
        }

        return [
            'issueGroups' => array_values($groups),
            'unknownIssueItems' => $unknown,
            'gapRanges' => $gapRanges,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function distinctCatalogueValues(string $userId, array $filters, string $expression, string $alias, ?int $limit = null): array {
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters);
        $query = $qb->selectAlias($qb->createFunction($expression), $alias)
            ->groupBy($alias)
            ->orderBy($alias, 'ASC');
        if ($limit !== null) {
            $query->setMaxResults($limit);
        }
        $result = $query->executeQuery();

        $values = [];
        while ($row = $result->fetch()) {
            $value = trim((string)($row[$alias] ?? ''));
            if ($value !== '') {
                $values[] = $value;
            }
        }
        $result->closeCursor();
        return $values;
    }

    /** @return array<int, string> */
    public function publicationSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        unset($filters['publication']);
        if (mb_strlen(trim($query)) < 3) return [];
        return $this->indexedSuggestionValues($userId, $filters, 'publication', 'publication_suggestion', 'publication', $query, $limit);
    }

    /** @return array<int, string> */
    public function creatorSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        unset($filters['creator']);
        if (mb_strlen(trim($query)) < 3) return [];
        $limit = min(max($limit, 0), 20);
        if ($limit === 0) return [];
        $names = $this->indexedSuggestionValues($userId, $filters, 'creator', 'creator_suggestion', 'creator', $query, $limit);
        foreach ($this->preferredCreatorSuggestions($userId, $filters, $query, $limit) as $name) $names[] = $name;
        $names = array_values(array_unique($names));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return array_slice($names, 0, $limit);
    }

    /** Suggest only active preferred identities linked to books in the current view. */
    private function preferredCreatorSuggestions(string $userId, array $filters, string $query, int $limit, bool $identities = false): array {
        $authorIds = $this->matchingAuthorIds($userId, $query);
        if ($authorIds === []) return [];

        $books = $this->catalogueFilteredQueryBuilder($userId, $filters);
        $books->select($books->createFunction('1'))->innerJoin('i', 'library_item_authors', 'suggested_link', $books->expr()->andX(
            $books->expr()->eq('suggested_link.item_id', 'i.id'),
            $books->expr()->eq('suggested_link.user_id', 'i.user_id'),
            $books->expr()->eq('suggested_link.author_id', 'suggested_author.id'),
        ));
        $qb = $this->db->getQueryBuilder();
        $qb->select('suggested_author.display_name', 'suggested_author.sort_name')
            ->from('library_authors', 'suggested_author')
            ->where($qb->expr()->eq('suggested_author.user_id', $books->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNull('suggested_author.merged_into'));
        if (count($authorIds) <= self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT) {
            $qb->andWhere($qb->expr()->in('suggested_author.id', $books->createNamedParameter($authorIds, IQueryBuilder::PARAM_INT_ARRAY)));
        } else {
            $literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($query)));
            $display = $books->createNamedParameter('%' . $literal . '%');
            $sort = $books->createNamedParameter('%' . $literal . '%');
            $qb->andWhere($qb->expr()->orX(
                $qb->createFunction("LOWER(suggested_author.display_name) LIKE {$display} ESCAPE '!'"),
                $qb->createFunction("LOWER(suggested_author.sort_name) LIKE {$sort} ESCAPE '!'")));
        }
        // Check indexed book links for each matched identity. A highly credited
        // author still needs just one matching book to be offered as a suggestion.
        if ($identities) $qb->addSelect('suggested_author.id');
        $result = $qb->andWhere('EXISTS (' . $books->getSQL() . ')')
            ->setParameters($books->getParameters(), $books->getParameterTypes())
            ->groupBy('suggested_author.display_name', 'suggested_author.sort_name', 'suggested_author.id')
            ->orderBy('suggested_author.sort_name', 'ASC')
            ->setMaxResults($limit)
            ->executeQuery();
        $values = [];
        while ($row = $result->fetch()) $values[] = $identities ? ['id' => (int)$row['id'], 'name' => (string)$row['display_name']] : (string)$row['display_name'];
        $result->closeCursor();
        return $values;
    }

    public function creatorIdentities(string $userId, array $filters, string $query): array {
        return $this->preferredCreatorSuggestions($userId,$filters,$query,20,true);
    }

    /** @return array<int, string> */
    public function publisherSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        unset($filters['publisher']);
        if (mb_strlen(trim($query)) < 3) return [];
        $values = $this->indexedSuggestionValues($userId, $filters, 'publisher', 'publisher_suggestion', 'publisher', $query, $limit);
        return $this->valueMappings?->suggestions($userId, 'publisher', $values, $query, $limit) ?? $values;
    }

    /** @return array<int, string> */
    public function subjectSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        unset($filters['subject']);
        $query = mb_strtolower(trim($query));
        if (mb_strlen($query) < 3 || $limit < 1) return [];
        $limit = min($limit, 20);
        $page = $this->subjectDirectory($userId, $filters, $query, 0);
        return array_slice(array_column($page['subjects'], 'label'), 0, $limit);
    }

    /** @return array<int, string> */
    public function folderSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        unset($filters['folder']);
        $query = str_replace('\\', '/', trim($query));
        if (mb_strlen($query) < 3 || $limit < 1) return [];
        $limit = min($limit, 25);

        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('folder_suggestion.cached_path')
            ->from('library_files', 'folder_suggestion')
            ->where($qb->expr()->eq('folder_suggestion.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->like('folder_suggestion.cached_path', $qb->createNamedParameter($this->escapeLikeParameter($query) . '%')))
            ->orderBy('folder_suggestion.cached_path', 'ASC')
            ->setMaxResults($limit * 16)
            ->executeQuery();

        $folders = [];
        while (($row = $result->fetch()) && count($folders) < $limit) {
            $folder = str_replace('\\', '/', dirname((string)($row['cached_path'] ?? '')));
            while ($folder !== '.' && $folder !== '/' && mb_strlen($folder) >= mb_strlen($query)) {
                if (str_starts_with($folder, $query)) $folders[$folder] = true;
                $parent = dirname($folder);
                if ($parent === $folder) break;
                $folder = str_replace('\\', '/', $parent);
            }
        }
        $result->closeCursor();
        $values = array_keys($folders);
        sort($values, SORT_NATURAL | SORT_FLAG_CASE);
        return array_slice($values, 0, $limit);
    }

    /** @return array<int, string> */
    public function classificationSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        unset($filters['classification']);
        if (mb_strlen(trim($query)) < 3) return [];
        return $this->indexedSuggestionValues($userId, $filters, 'classification', 'classification_suggestion', 'classification', $query, $limit);
    }

    /** @return array<int, string> */
    public function yearSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        unset($filters['year']);
        if (mb_strlen(trim($query)) < 2) return [];
        return $this->indexedSuggestionValues($userId, $filters, 'year', 'year_suggestion', 'year', $query, $limit);
    }

    /** @return array<int, string> */
    private function indexedSuggestionValues(string $userId, array $filters, string $facetType, string $alias, string $resultKey, string $query, int $limit = 20): array {
        $query = mb_strtolower(trim($query));
        if ($query === '' || $limit < 1) return [];
        $limit = min($limit, 25);

        if ($this->suggestionFiltersAreEmpty($filters)) {
            return $this->unfilteredIndexedSuggestionValues($userId, $facetType, $query, $limit);
        }

        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters);
        $qb->innerJoin('i', 'library_item_facets', $alias, $qb->expr()->eq($alias . '.item_id', 'i.id'));
        $result = $qb->selectAlias($qb->createFunction($alias . '.facet_value'), $resultKey)
            ->andWhere($qb->expr()->eq($alias . '.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq($alias . '.facet_type', $qb->createNamedParameter($facetType)))
            ->andWhere($qb->expr()->like($alias . '.normalized_value', $qb->createNamedParameter($this->escapeLikeParameter($query) . '%')))
            ->groupBy($resultKey)
            ->orderBy($resultKey, 'ASC')
            ->setMaxResults($limit)
            ->executeQuery();
        $values = [];
        while ($row = $result->fetch()) {
            $value = trim((string)($row[$resultKey] ?? ''));
            if ($value !== '') $values[] = $value;
        }
        $result->closeCursor();
        return $values;
    }

    /** @return array<int, string> */
    private function unfilteredIndexedSuggestionValues(string $userId, string $facetType, string $query, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('facet_suggestion.normalized_value', 'facet_suggestion.facet_value')
            ->from('library_item_facets', 'facet_suggestion')
            ->where($qb->expr()->eq('facet_suggestion.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('facet_suggestion.facet_type', $qb->createNamedParameter($facetType)))
            ->andWhere($qb->expr()->like('facet_suggestion.normalized_value', $qb->createNamedParameter($this->escapeLikeParameter($query) . '%')))
            ->groupBy('facet_suggestion.normalized_value', 'facet_suggestion.facet_value')
            ->orderBy('facet_suggestion.normalized_value', 'ASC')
            ->addOrderBy('facet_suggestion.facet_value', 'ASC')
            // One value can have at most 16 normalized search keys. Reading that
            // many index groups keeps token matches discoverable without scanning
            // every item row for a broad prefix such as a publication year.
            ->setMaxResults($limit * 16)
            ->executeQuery();

        $values = [];
        while ($row = $result->fetch()) {
            $value = trim((string)($row['facet_value'] ?? ''));
            if ($value !== '') $values[$value] = true;
        }
        $result->closeCursor();
        $values = array_keys($values);
        sort($values, SORT_NATURAL | SORT_FLAG_CASE);
        return array_slice($values, 0, $limit);
    }

    private function suggestionFiltersAreEmpty(array $filters): bool {
        foreach ($filters as $key => $value) {
            if ($key === 'view' || $key === 'sort') {
                continue;
            }
            if ($key === 'taggedFileIds' || (is_scalar($value) && trim((string)$value) !== '')) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array<int, string>
     */
    private function indexedFacetValues(string $userId, string $facetType): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->selectAlias($qb->createFunction('MIN(facet.facet_value)'), 'facet_value')
            ->from('library_item_facets', 'facet')
            ->where($qb->expr()->eq('facet.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('facet.facet_type', $qb->createNamedParameter($facetType)))
            ->groupBy('facet.facet_value')
            ->orderBy('facet_value', 'ASC')
            ->setMaxResults(self::MULTI_VALUE_FACET_LIMIT)
            ->executeQuery();

        $values = [];
        while ($row = $result->fetch()) {
            $value = trim((string)($row['facet_value'] ?? ''));
            if ($value !== '') $values[] = $value;
        }
        $result->closeCursor();
        return $values;
    }

    /**
     * @return array<int, string>
     */
    private function publicationYearFacetValues(string $userId, array $filters): array {
        $qb = $this->catalogueFilteredQueryBuilder($userId, $filters);
        $result = $qb->selectAlias($qb->createFunction('SUBSTR(i.publication_date, 1, 4)'), 'year')
            ->andWhere($qb->expr()->like('i.publication_date', $qb->createNamedParameter('____%')))
            ->groupBy('year')
            ->orderBy('year', 'DESC')
            ->executeQuery();

        $years = [];
        while ($row = $result->fetch()) {
            $year = trim((string)($row['year'] ?? ''));
            if (preg_match('/^\\d{4}$/', $year) === 1) {
                $years[] = $year;
            }
        }
        $result->closeCursor();
        return $years;
    }

    /**
     * @return array<int, string>
     */
    private function scanStatusFacetValues(string $userId, array $filters): array {
        return $this->distinctCatalogueValues($userId, $filters, 'f.scan_status', 'value');
    }

    private function folderFileIdSubquery(IQueryBuilder $qb, string $userId, string $folder): string {
        $folder = str_replace('\\', '/', trim($folder));
        $folder = $folder === '/' ? '/' : rtrim($folder, '/');
        $folderPrefix = $folder === '/' ? '/' : $folder . '/';
        $userParameter = $qb->createNamedParameter($userId);
        $folderParameter = $qb->createNamedParameter($folder);
        $prefixParameter = $qb->createNamedParameter($this->escapeLikeParameter($folderPrefix) . '%');

        return "SELECT `folder_filter`.`id` FROM `*PREFIX*library_files` `folder_filter` "
            . "WHERE `folder_filter`.`user_id` = {$userParameter} "
            . "AND (`folder_filter`.`cached_path` = {$folderParameter} OR "
            . $qb->expr()->like('folder_filter.cached_path', $prefixParameter) . ')';
    }

    private function nameMatch(IQueryBuilder $qb, string $userId, array $filters): ?string {
        $query = (string)($filters['q'] ?? '');
        $scope = (string)($filters['searchScope'] ?? '');
        if ($scope === 'title_description' || CatalogueSearch::quotedPhrase($query) !== null) return null;
        $predicate = $this->nameIndex?->matchingPredicate($qb, $userId, $query, $scope);
        return $predicate === '1=0' && $scope !== 'title' ? null : $predicate;
    }

    private function searchRank(IQueryBuilder $qb, string $userId, array $filters): string {
        return CatalogueSearch::titleRank($qb, (string)($filters['q'] ?? ''),
            $this->db->getDatabaseProvider(), $this->nameMatch($qb, $userId, $filters));
    }

    private function hasTitlePhrase(string $userId, string $query): bool {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('i.id')->from('library_items', 'i')
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->createFunction(CatalogueSearch::titleContains($qb, $query)))
            ->setMaxResults(1)->executeQuery();
        try { return $result->fetchOne() !== false; }
        finally { $result->closeCursor(); }
    }

    /**
     * Use the user/title index to recognize a specific exact-title search before
     * building the deliberately broad substring fallback. Title equality uses
     * the database column's case-insensitive collation on supported Nextcloud
     * MySQL/MariaDB installations and avoids wrapping the indexed column.
     *
     * @return array<int, int>
     */
    private function exactTitleCandidateIds(string $userId, string $query, ?array $window): array {
        if (mb_strlen($query) < 4 || mb_strlen($query) > 255) {
            return [];
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('exact_title.id')
            ->from('library_items', 'exact_title')
            ->where($qb->expr()->eq('exact_title.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('exact_title.title', $qb->createNamedParameter($query)));
        if ($window !== null) $qb->andWhere($qb->expr()->in('exact_title.id', $qb->createNamedParameter($window, IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();

        $itemIds = [];
        while ($row = $result->fetch()) {
            $itemIds[] = (int)$row['id'];
        }
        $result->closeCursor();
        return $itemIds;
    }

    /** Resolve a complete preferred author name through the indexed identity key. */
    private function exactAuthorIds(string $userId, string $query): array {
        if (mb_strlen($query) > 255) return [];
        try { $key = AuthorIdentity::name($query)['comparison_key']; }
        catch (\InvalidArgumentException) { return []; }
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('a.id')->from('library_authors', 'a')
            ->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('a.comparison_key', $qb->createNamedParameter($key)))
            ->andWhere($qb->expr()->isNull('a.merged_into'))->executeQuery();
        try { return array_map('intval', array_column($result->fetchAll(), 'id')); }
        finally { $result->closeCursor(); }
    }

    /** Bounded name lookup; the extra row signals that an unbounded SQL fallback is required. */
    private function matchingAuthorIds(string $userId, string $query): array {
        $length = mb_strlen($query);
        if ($length < ItemSearchGrams::LENGTH || $length > 255) return [];
        $qb = $this->db->getQueryBuilder();
        $literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query));
        $display = $qb->createNamedParameter('%' . $literal . '%');
        $sort = $qb->createNamedParameter('%' . $literal . '%');
        $result = $qb->select('a.id')->from('library_authors', 'a')
            ->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNull('a.merged_into'))
            ->andWhere($qb->expr()->orX(
                $qb->createFunction("LOWER(a.display_name) LIKE {$display} ESCAPE '!'"),
                $qb->createFunction("LOWER(a.sort_name) LIKE {$sort} ESCAPE '!'")))
            ->setMaxResults(self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT + 1)->executeQuery();
        try { return array_map('intval', array_column($result->fetchAll(), 'id')); }
        finally { $result->closeCursor(); }
    }

    /** Collect selective matches before the catalogue joins and ranking. */
    private function boundedAuthorMatches(string $userId, string $query, ?string $phrase): ?array {
        $lookup = $this->db->getQueryBuilder();
        $raw = $this->nameIndex?->sourceCreditMatches($lookup, $userId, $phrase ?? $query);
        if ($raw === null) return null;
        $branches = [$raw];
        $canonical = $this->canonicalAuthorSearchPredicate($lookup, $userId, $phrase ?? $query);
        if ($canonical !== null) {
            $owner = $lookup->createNamedParameter($userId);
            $branches[] = "SELECT i.id FROM *PREFIX*library_items i WHERE i.user_id=$owner AND ($canonical)";
        }
        $indexed = $phrase === null ? $this->nameIndex?->matchingIds($lookup, $userId, $query, 'author') : null;
        if ($indexed !== null) $branches[] = $indexed;
        $limit = self::AUTHOR_PAGE_CANDIDATE_LIMIT;
        $sql = implode(' UNION ', $branches) . ' LIMIT ' . ($limit + 1);
        $result = $this->db->executeQuery($sql, $lookup->getParameters(), $lookup->getParameterTypes());
        try { $ids = array_map('intval', $result->fetchFirstColumn()); }
        finally { $result->closeCursor(); }
        return count($ids) > $limit ? null : $ids;
    }

    /** Keep selective searches on book primary keys, including freshly renamed authors. */
    private function canonicalAuthorSearchPredicate(IQueryBuilder $qb, string $userId, string $query): mixed {
        $exact = $this->exactAuthorIds($userId, $query);
        $partial = $this->matchingAuthorIds($userId, $query);
        if (count($partial) > self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT) {
            // Never truncate broad searches to the bounded probe's first 500 authors.
            $matches = [$qb->expr()->in('i.id', $qb->createFunction($this->partialAuthorSearchSubquery($qb, $userId, $query)))];
            if ($exact !== []) $matches[] = $qb->expr()->in('i.id', $qb->createFunction($this->authorSearchSubquery($qb, $userId, $exact)));
            return $qb->expr()->orX(...$matches);
        }
        $authorIds = array_values(array_unique([...$exact, ...$partial]));
        if ($authorIds === []) return null;
        $lookup = $this->db->getQueryBuilder();
        $result = $lookup->select('item_id')->from('library_item_authors')
            ->where($lookup->expr()->eq('user_id', $lookup->createNamedParameter($userId)))
            ->andWhere($lookup->expr()->in('author_id', $lookup->createNamedParameter($authorIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('item_id')->setMaxResults(self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT + 1)->executeQuery();
        try { $ids = array_map('intval', array_column($result->fetchAll(), 'item_id')); }
        finally { $result->closeCursor(); }
        if ($ids === []) return null;
        if (count($ids) <= self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT) {
            return $qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY));
        }
        return $qb->expr()->in('i.id', $qb->createFunction($this->authorSearchSubquery($qb, $userId, $authorIds)));
    }

    private function authorSearchSubquery(IQueryBuilder $qb, string $userId, array $authorIds): string {
        $links = $this->db->getQueryBuilder();
        $links->select('search_author.item_id')->from('library_item_authors', 'search_author')
            ->where($links->expr()->eq('search_author.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($links->expr()->in('search_author.author_id', $qb->createNamedParameter($authorIds, IQueryBuilder::PARAM_INT_ARRAY)));
        return $links->getSQL();
    }

    /** Search curated names through book-author links so a rename needs no book reindex. */
    private function partialAuthorSearchSubquery(IQueryBuilder $qb, string $userId, string $query): ?string {
        $length = mb_strlen($query);
        if ($length < ItemSearchGrams::LENGTH || $length > 255) return null;
        $literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query));
        $displayPattern = $qb->createNamedParameter('%' . $literal . '%');
        $sortPattern = $qb->createNamedParameter('%' . $literal . '%');
        $links = $this->db->getQueryBuilder();
        $links->select('search_author.item_id')->from('library_item_authors', 'search_author')
            ->innerJoin('search_author', 'library_authors', 'search_identity', $links->expr()->andX(
                $links->expr()->eq('search_identity.id', 'search_author.author_id'),
                $links->expr()->eq('search_identity.user_id', 'search_author.user_id')
            ))
            ->where($links->expr()->eq('search_author.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($links->expr()->isNull('search_identity.merged_into'))
            ->andWhere($links->expr()->orX(
                $links->createFunction("LOWER(search_identity.display_name) LIKE {$displayPattern} ESCAPE '!'"),
                $links->createFunction("LOWER(search_identity.sort_name) LIKE {$sortPattern} ESCAPE '!'"),
            ));
        return $links->getSQL();
    }

    /** @return array<int, string> */
    private function searchGramsForQuery(string $query): array {
        $grams = ItemSearchGrams::forText($query);
        return array_slice($grams, 0, self::SEARCH_GRAM_MAX_QUERY_GRAMS);
    }

    /**
     * Find a short posting list using bounded probes on (user_id, gram, item_id).
     * A common word combined with a rare word can otherwise sort millions of rows.
     */
    private function selectiveSearchGram(string $userId, array $grams, int $postingLimit): ?string {
        $columns = [];
        $parameters = [];
        foreach ($grams as $index => $gram) {
            $columns[] = '(SELECT item_id FROM *PREFIX*library_item_search_grams WHERE user_id=? AND gram=?
                ORDER BY item_id LIMIT 1 OFFSET ' . $postingLimit . ') AS g' . $index;
            $parameters[] = $userId;
            $parameters[] = $gram;
        }
        $result = $this->db->executeQuery('SELECT ' . implode(', ', $columns), $parameters);
        try { $row = $result->fetch(); } finally { $result->closeCursor(); }
        foreach ($grams as $index => $gram) {
            if ($row['g' . $index] === null) return (string)$gram;
        }
        return null;
    }

    /** @return array<int, int>|null Null delegates broad postings to SQL. */
    private function searchGramCandidateIds(string $userId, array $searchGrams, ?array $window, bool $probeBroad, bool $probeSingleTerm = false): ?array {
        if ($searchGrams === []) {
            return [];
        }
        // A longer single term can have a small intersection even when each
        // posting exceeds the inline limit. Keep the extra probes bounded.
        $postingLimit = $probeSingleTerm ? 8192 : self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT;
        $rare = $window === null ? $this->selectiveSearchGram($userId, $searchGrams, $postingLimit) : null;
        if ($window === null && $rare === null && !$probeBroad) return null;
        $qb = $this->db->getQueryBuilder();
        $qb->select('search_gram.item_id')
            ->from('library_item_search_grams', 'search_gram')
            ->where($qb->expr()->eq('search_gram.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('search_gram.gram', $qb->createNamedParameter($searchGrams, IQueryBuilder::PARAM_STR_ARRAY)))
            ->groupBy('search_gram.item_id')
            ->having($qb->expr()->eq($qb->createFunction('COUNT(DISTINCT search_gram.gram)'), $qb->createNamedParameter(count($searchGrams), IQueryBuilder::PARAM_INT)))
            ->setMaxResults(self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT + 1);
        if ($window !== null) {
            $qb->andWhere($qb->expr()->in('search_gram.item_id', $qb->createNamedParameter($window, IQueryBuilder::PARAM_INT_ARRAY)));
        } elseif ($rare !== null && count($searchGrams) > 1) {
            $qb->innerJoin('search_gram', 'library_item_search_grams', 'rare_gram', $qb->expr()->andX(
                $qb->expr()->eq('rare_gram.item_id', 'search_gram.item_id'),
                $qb->expr()->eq('rare_gram.user_id', $qb->createNamedParameter($userId)),
                $qb->expr()->eq('rare_gram.gram', $qb->createNamedParameter($rare))
            ));
        }
        $result = $qb->executeQuery();
        $itemIds = [];
        while ($row = $result->fetch()) {
            $itemIds[] = (int)$row['item_id'];
        }
        $result->closeCursor();
        return $itemIds;
    }

    /** @param array<int, string> $searchGrams */
    private function searchGramCandidateSubquery(IQueryBuilder $qb, string $userId, array $searchGrams, bool $grouped): string {
        if ($grouped) {
            $uid = $qb->createNamedParameter($userId);
            $grams = $qb->createNamedParameter($searchGrams, IQueryBuilder::PARAM_STR_ARRAY);
            $size = $qb->createNamedParameter(count($searchGrams), IQueryBuilder::PARAM_INT);
            // Materialize the narrowed posting set when catalogue predicates
            // also need the text or a filter. Correlated probes otherwise let
            // MariaDB start the search on the broad catalogue side.
            return "SELECT item_id FROM *PREFIX*library_item_search_grams
                WHERE user_id={$uid} AND gram IN ({$grams}) GROUP BY item_id HAVING COUNT(*)={$size}";
        }
        $anchor = $searchGrams[0];
        if (count($searchGrams) > 1) {
            $posting = $this->db->getQueryBuilder();
            $result = $posting->select('gram')->from('library_item_search_grams')
                ->where($posting->expr()->eq('user_id', $posting->createNamedParameter($userId)))
                ->andWhere($posting->expr()->in('gram', $posting->createNamedParameter($searchGrams, IQueryBuilder::PARAM_STR_ARRAY)))
                ->groupBy('gram')->orderBy($posting->createFunction('COUNT(*)'), 'ASC')->setMaxResults(1)->executeQuery();
            try {
                $anchor = $result->fetchOne() ?: $anchor;
            } finally {
                $result->closeCursor();
            }
        }

        $userParameter = $qb->createNamedParameter($userId);
        $anchorParameter = $qb->createNamedParameter($anchor);
        $sql = "SELECT search_gram.item_id FROM *PREFIX*library_item_search_grams search_gram
            WHERE search_gram.user_id={$userParameter} AND search_gram.gram={$anchorParameter}";
        // A posting is unique per item and gram. Probe the other keys from the
        // smallest posting instead of sorting every posting into item groups.
        foreach (array_diff($searchGrams, [$anchor]) as $gram) {
            $parameter = $qb->createNamedParameter($gram);
            $sql .= " AND EXISTS (SELECT 1 FROM *PREFIX*library_item_search_grams required_gram
                WHERE required_gram.item_id=search_gram.item_id
                AND required_gram.user_id=search_gram.user_id AND required_gram.gram={$parameter})";
        }
        return $sql;
    }

    private function applyCatalogueFilters(IQueryBuilder $qb, string $userId, array $filters, ?array $window, ?bool &$boundedLiteralSearch = null, ?bool &$candidatePage = null, bool $defaultVisibility = true): void {
        if (($filters['statistic'] ?? '') !== '') {
            LibraryStatisticsFilter::apply($qb, (string)$filters['statistic']);
        }
        if (($filters['manuallyEdited'] ?? '') === '1') {
            $qb->andWhere($qb->expr()->eq('i.user_edited', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        }
        $type = trim((string)($filters['type'] ?? ''));
        if ($type !== '') {
            $qb->andWhere($qb->expr()->eq('i.publication_type', $qb->createNamedParameter(ItemMetadata::normalizePublicationType($type))));
        }

        $publisher = trim((string)($filters['publisher'] ?? ''));
        if ($publisher !== '') {
            $values = $this->valueMappings?->sourcesForSelection($userId, 'publisher', $publisher) ?? [$publisher];
            $qb->andWhere($qb->expr()->in('i.publisher', $qb->createNamedParameter($values, IQueryBuilder::PARAM_STR_ARRAY)));
        }

        $publication = trim((string)($filters['publication'] ?? ''));
        if ($publication !== '') {
            $qb->andWhere($qb->expr()->eq('i.publication', $qb->createNamedParameter($publication)));
        }

        $year = trim((string)($filters['year'] ?? ''));
        if (preg_match('/^\\d{4}$/', $year) === 1) {
            // Publication year filter uses LIKE prefix matching for YYYY / YYYY-MM / YYYY-MM-DD values.
            $qb->andWhere($qb->expr()->like('i.publication_date', $qb->createNamedParameter($year . '%')));
        }

        $language = trim((string)($filters['language'] ?? ''));
        if ($language !== '') {
            // The editor stores multiple codes as "en; de". Match complete tokens,
            // so the link for "de" still finds that book without matching "de-AT".
            if (preg_match('/^[a-z]{2,3}(?:-[a-z]{2})?$/iD', $language) !== 1) {
                $qb->andWhere($qb->expr()->eq('i.id', $qb->createNamedParameter(-1)));
            } else {
                $code = strtolower($language);
                $qb->andWhere($qb->expr()->orX(
                    $qb->expr()->eq($qb->createFunction('LOWER(i.language)'), $qb->createNamedParameter($code)),
                    $qb->expr()->like($qb->createFunction('LOWER(i.language)'), $qb->createNamedParameter($code . ';%')),
                    $qb->expr()->like($qb->createFunction('LOWER(i.language)'), $qb->createNamedParameter('%;' . $code)),
                    $qb->expr()->like($qb->createFunction('LOWER(i.language)'), $qb->createNamedParameter('%; ' . $code)),
                    $qb->expr()->like($qb->createFunction('LOWER(i.language)'), $qb->createNamedParameter('%;' . $code . ';%')),
                    $qb->expr()->like($qb->createFunction('LOWER(i.language)'), $qb->createNamedParameter('%; ' . $code . ';%')),
                ));
            }
        }

        $creator = trim((string)($filters['creator'] ?? ''));
        $authorId = trim((string)($filters['authorId'] ?? ''));
        if ($authorId !== '') {
            if (preg_match('/^[1-9][0-9]{0,8}$/D', $authorId) !== 1) {
                $qb->andWhere($qb->expr()->eq('i.id', $qb->createNamedParameter(-1)));
            } else {
                // The relationship index is the source of truth for a chosen author.
                // It includes credits manually reassigned from another spelling.
                $links = $this->db->getQueryBuilder();
                $links->select('author_link.item_id')->from('library_item_authors', 'author_link')
                    ->where($links->expr()->eq('author_link.user_id', $qb->createNamedParameter($userId)))
                    ->andWhere($links->expr()->eq('author_link.author_id', $qb->createNamedParameter((int)$authorId)));
                $qb->andWhere($qb->expr()->in('i.id', $qb->createFunction($links->getSQL())));
            }
        }
        $seriesId = trim((string)($filters['seriesId'] ?? ''));
        if ($seriesId !== '') {
            if (preg_match('/^[1-9][0-9]{0,8}$/D', $seriesId) !== 1) {
                $qb->andWhere($qb->expr()->eq('i.id', $qb->createNamedParameter(-1)));
            } else {
                $links = $this->db->getQueryBuilder();
                $links->select('series_link.item_id')->from('library_item_series', 'series_link')
                    ->where($links->expr()->eq('series_link.user_id', $qb->createNamedParameter($userId)))
                    ->andWhere($links->expr()->eq('series_link.series_id', $qb->createNamedParameter((int)$seriesId)));
                $qb->andWhere($qb->expr()->in('i.id', $qb->createFunction($links->getSQL())));
            }
        }
        $genreId = trim((string)($filters['genreId'] ?? ''));
        if ($genreId !== '') {
            if (preg_match('/^[1-9][0-9]{0,8}$/D', $genreId) !== 1) {
                $qb->andWhere($qb->expr()->eq('i.id', $qb->createNamedParameter(-1)));
            } else {
                $descendants=$this->db->getQueryBuilder();
                $descendants->select('descendant_id')->from('library_genre_tree')->where($descendants->expr()->eq('user_id',$qb->createNamedParameter($userId)))->andWhere($descendants->expr()->eq('ancestor_id',$qb->createNamedParameter((int)$genreId)));
                $links = $this->db->getQueryBuilder();
                $links->select('genre_link.item_id')->from('library_item_genres', 'genre_link')
                    ->where($links->expr()->eq('genre_link.user_id', $qb->createNamedParameter($userId)))
                    ->andWhere($links->expr()->orX(
                        $links->expr()->eq('genre_link.genre_id', $qb->createNamedParameter((int)$genreId)),
                        $links->expr()->in('genre_link.genre_id',$qb->createFunction($descendants->getSQL()))
                    ))
                    ->andWhere($links->expr()->eq('genre_link.active', $qb->createNamedParameter(1)));
                $qb->andWhere($qb->expr()->in('i.id', $qb->createFunction($links->getSQL())));
            }
        }
        if ($creator !== '') {
            // A chosen preferred name must include books whose original credit
            // differs after an explicit author merge or reassignment.
            $canonicalAuthorIds = $this->exactAuthorIds($userId, $creator);
            $canonicalItemIds = [];
            if ($canonicalAuthorIds) {
                $lookup = $this->db->getQueryBuilder();
                $result = $lookup->select('item_id')->from('library_item_authors')
                    ->where($lookup->expr()->eq('user_id', $lookup->createNamedParameter($userId)))
                    ->andWhere($lookup->expr()->in('author_id', $lookup->createNamedParameter($canonicalAuthorIds, IQueryBuilder::PARAM_INT_ARRAY)))
                    ->groupBy('item_id')->setMaxResults(501)->executeQuery();
                $canonicalItemIds = array_map('intval', array_column($result->fetchAll(), 'item_id')); $result->closeCursor();
            }
            // Small indexed candidate sets avoid scanning a large catalogue for rare authors.
            $lookup = $this->db->getQueryBuilder();
            $result = $lookup->select('item_id')->from('library_item_facets')
                ->where($lookup->expr()->eq('user_id', $lookup->createNamedParameter($userId)))
                ->andWhere($lookup->expr()->eq('facet_type', $lookup->createNamedParameter('creator')))
                ->andWhere($lookup->expr()->eq('facet_value', $lookup->createNamedParameter($creator)))
                ->groupBy('item_id')->setMaxResults(501)->executeQuery();
            $authorIds = array_map('intval', array_column($result->fetchAll(), 'item_id')); $result->closeCursor();
            $lookup = $this->db->getQueryBuilder();
            $result = $lookup->select('id')->from('library_items')
                ->where($lookup->expr()->eq('user_id', $lookup->createNamedParameter($userId)))
                ->andWhere($lookup->expr()->eq('creators', $lookup->createNamedParameter($creator)))
                ->setMaxResults(501)->executeQuery();
            $legacyIds = array_map('intval', array_column($result->fetchAll(), 'id')); $result->closeCursor();
            $ids = array_values(array_unique([...$canonicalItemIds, ...$authorIds, ...$legacyIds]));
            if ($ids === []) {
                // Typed surnames/partial names are useful searches too. Exact saved
                // creator filters retain their existing membership when they match.
                $match = $this->canonicalAuthorSearchPredicate($qb, $userId, $creator);
                $qb->andWhere($match ?? $qb->expr()->eq('i.id', $qb->createNamedParameter(-1)));
            } elseif (count($canonicalItemIds) <= 500 && count($authorIds) <= 500 && count($legacyIds) <= 500 && count($ids) <= 500) {
                $qb->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($ids ?: [-1], IQueryBuilder::PARAM_INT_ARRAY)));
            } else {
                $author = $this->db->getQueryBuilder();
                $author->select('author_filter.item_id')->from('library_item_facets', 'author_filter')
                    ->where($author->expr()->eq('author_filter.user_id', $qb->createNamedParameter($userId)))
                    ->andWhere($author->expr()->eq('author_filter.facet_type', $qb->createNamedParameter('creator')))
                    ->andWhere($author->expr()->eq('author_filter.facet_value', $qb->createNamedParameter($creator)));
                $legacy = $this->db->getQueryBuilder();
                $legacy->select('legacy_author.id')->from('library_items', 'legacy_author')
                    ->where($legacy->expr()->eq('legacy_author.user_id', $qb->createNamedParameter($userId)))
                    ->andWhere($legacy->expr()->eq('legacy_author.creators', $qb->createNamedParameter($creator)));
                // Separate subqueries can be materialized; no correlated per-item lookup or truncated results.
                $matches = [$qb->expr()->in('i.id', $qb->createFunction($author->getSQL())), $qb->expr()->in('i.id', $qb->createFunction($legacy->getSQL()))];
                if ($canonicalAuthorIds) $matches[] = $qb->expr()->in('i.id', $qb->createFunction($this->authorSearchSubquery($qb, $userId, $canonicalAuthorIds)));
                $qb->andWhere($qb->expr()->orX(...$matches));
            }
        }

        $format = mb_strtolower(trim((string)($filters['format'] ?? '')));
        if ($format !== '') {
            $qb->andWhere($qb->expr()->eq($qb->createFunction('LOWER(f.extension)'), $qb->createNamedParameter($format)));
        }

        foreach (SubjectTopics::filters($filters) as $subject) {
            $values = $this->subjectSources($userId, $subject);
            $qb->andWhere($this->subjectMembership($qb, $userId, $values));
        }

        $classification = trim((string)($filters['classification'] ?? ''));
        if ($classification !== '') {
            $qb->andWhere($this->indexedFacetFilter($qb, $userId, 'classification', $classification));
        }

        $status = trim((string)($filters['status'] ?? ''));
        if ($status !== '') {
            $qb->andWhere($qb->expr()->eq('f.scan_status', $qb->createNamedParameter($status)));
        } elseif ($defaultVisibility && !CatalogueRules::includesExceptional(CatalogueRules::decode($filters['rules'] ?? ''),'status')) {
            $qb->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('missing')));
        }

        $starred = trim((string)($filters['starred'] ?? ''));
        if ($starred === '1') {
            $qb->andWhere($qb->expr()->eq('i.starred', $qb->createNamedParameter(1)));
        }

        if (trim((string)($filters['recentlyOpened'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->isNotNull('i.last_opened_at'))
                ->andWhere($qb->expr()->gt('i.last_opened_at', $qb->createNamedParameter(0)));
        }

        $this->applySmartCollectionFilters($qb, $filters);

        $shelf = trim((string)($filters['shelf'] ?? ''));
        if ($shelf !== '') {
            $qb->andWhere($qb->expr()->eq($qb->createFunction("COALESCE(NULLIF(r.label, ''), r.path)"), $qb->createNamedParameter($shelf)));
        }

        $folder = str_replace('\\', '/', trim((string)($filters['folder'] ?? '')));
        $folder = $folder === '/' ? '/' : rtrim($folder, '/');
        if ($folder !== '') {
            $qb->andWhere($qb->expr()->in('i.library_file_id', $qb->createFunction($this->folderFileIdSubquery($qb, $userId, $folder))));
        }

        if (array_key_exists('taggedFileIds', $filters)) {
            $taggedFileIds = array_values(array_unique(array_map('intval', (array)$filters['taggedFileIds'])));
            if ($taggedFileIds === []) {
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere($qb->expr()->in('f.file_id', $qb->createNamedParameter($taggedFileIds, IQueryBuilder::PARAM_INT_ARRAY)));
            }
        }

        if (!empty($filters['_titlePrefix'])) {
            $prefix = (string)$filters['_titlePrefix'];
            $column = $this->db->getDatabaseProvider() === 'mysql' ? 'i.title' : 'LOWER(i.title)';
            $value = $column === 'i.title' ? $prefix : mb_strtolower($prefix);
            $parameter = $qb->createNamedParameter(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value) . '%');
            $qb->andWhere($qb->createFunction("$column LIKE $parameter ESCAPE '!'"));
        }

        $query = trim((string)($filters['q'] ?? ''));
        if ($query !== '') {
            $phrase = CatalogueSearch::quotedPhrase($query);
            $scope = $filters['searchScope'] ?? '';
            $titleDescription = $scope === 'title_description';
            $text = $phrase ?? $query;
            if ($scope === 'author') {
                if ($window === null && $this->db->getDatabaseProvider() === 'mysql') {
                    $ids = $this->boundedAuthorMatches($userId, $query, $phrase);
                    if ($ids !== null) {
                        $qb->andWhere($ids === [] ? $qb->createFunction('1=0')
                            : $qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
                        return;
                    }
                }
                $matches = [$qb->createFunction(CatalogueSearch::authorContains($qb, $text))];
                $canonical = $this->canonicalAuthorSearchPredicate($qb, $userId, $text);
                if ($canonical !== null) $matches[] = $canonical;
                $names = $this->nameMatch($qb, $userId, $filters);
                if ($names !== null) $matches[] = $qb->createFunction($names);
                $qb->andWhere($qb->expr()->orX(...$matches));
                return;
            }
            $names = $this->nameMatch($qb, $userId, $filters);
            $nameMatch = $names === null ? null : $qb->createFunction($names);
            if ($scope === 'title' && $nameMatch !== null) {
                $qb->andWhere($nameMatch);
                return;
            }
            if ($phrase !== null || $titleDescription || $scope === 'title') {
                $provider = $this->db->getDatabaseProvider();
                if ($scope === 'title') {
                    CatalogueSearch::requireTitle($qb, $text, $provider, $phrase !== null);
                } else {
                    CatalogueSearch::requirePhrase($qb, $text, $titleDescription, $phrase === null ? null : $provider);
                }
                $indexed = ($phrase !== null || $scope === 'title')
                    ? $this->phraseIndex?->candidates($qb, $userId, $text, $phrase !== null) : null;
                if ($indexed !== null) {
                    $qb->andWhere($qb->expr()->in('i.id', $qb->createFunction($indexed)));
                    return;
                }
                $grams = $this->searchGramsForQuery($text);
                if ($grams !== []) {
                    // The index narrows candidates. The field predicate above verifies the whole phrase.
                    $candidates = $this->searchGramCandidateIds($userId, $grams, $window, false);
                    if ($candidates === []) {
                        $qb->andWhere('1 = 0');
                    } elseif ($candidates !== null && count($candidates) <= self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT) {
                        $qb->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($candidates, IQueryBuilder::PARAM_INT_ARRAY)));
                    } else {
                        $qb->andWhere($qb->expr()->in('i.id', $qb->createFunction($this->searchGramCandidateSubquery($qb, $userId, $grams, false))));
                    }
                }
                return;
            }
            $exactTitleItemIds = $this->exactTitleCandidateIds($userId, $query, $window);
            $authorPredicate = $this->canonicalAuthorSearchPredicate($qb, $userId, $query);
            $searchGrams = $this->searchGramsForQuery($query);
            $identifierSearch = IdentifierService::normalizeSearchQuery($query);
            $searchPredicates = $nameMatch === null ? [] : [$nameMatch];
            $issueKey = \OCA\Library\Metadata\MagazineIssue::searchKey($query);
            if ($issueKey !== null) $searchPredicates[] = $qb->expr()->eq('i.issue_search_key',$qb->createNamedParameter($issueKey));
            $parsed = \OCA\Library\Metadata\MagazineIssue::read($query . '.pdf')['values'];
            if (isset($parsed['publicationDate']) && mb_strtolower($parsed['coverDateLabel']) === mb_strtolower($query)) {
                $iso = $parsed['publicationDate'];
                $searchPredicates[] = $qb->expr()->eq('i.publication_date',$qb->createNamedParameter($iso));
                $searchPredicates[] = $qb->expr()->like('i.publication_date',$qb->createNamedParameter($iso . '-%'));
                $searchPredicates[] = $qb->expr()->andX($qb->expr()->lte('i.publication_date',$qb->createNamedParameter($iso)), $qb->expr()->gte('i.cover_date_end',$qb->createNamedParameter($iso)));
            }
            if ($exactTitleItemIds !== []) {
                $searchPredicates[] = $qb->expr()->in('i.id', $qb->createNamedParameter($exactTitleItemIds, IQueryBuilder::PARAM_INT_ARRAY));
            }
            if ($this->valueMappings !== null) {
                $mappedPublishers = $this->valueMappings->sourcesForTarget($userId, 'publisher', $query);
                if (count($mappedPublishers) > 1) {
                    $searchPredicates[] = $qb->expr()->in('i.publisher', $qb->createNamedParameter($mappedPublishers, IQueryBuilder::PARAM_STR_ARRAY));
                }
                $mappedSubjects = $this->valueMappings->sourcesForTarget($userId, 'subject', $query);
                if (count($mappedSubjects) > 1) {
                    $mapped = $this->db->getQueryBuilder();
                    $mapped->select('mapped_subject.item_id')->from('library_item_facets', 'mapped_subject')
                        ->where($mapped->expr()->eq('mapped_subject.user_id', $qb->createNamedParameter($userId)))
                        ->andWhere($mapped->expr()->eq('mapped_subject.facet_type', $qb->createNamedParameter('subject')))
                        ->andWhere($mapped->expr()->in('mapped_subject.facet_value', $qb->createNamedParameter($mappedSubjects, IQueryBuilder::PARAM_STR_ARRAY)));
                    $searchPredicates[] = $qb->expr()->in('i.id', $qb->createFunction($mapped->getSQL()));
                }
            }
            $wholeWords = CatalogueSearch::usesWholeWords($query);
            $positional = $wholeWords ? $this->phraseIndex?->wordMatchPredicate($qb, $userId, $query) : null;
            $candidate = null;
            $postingQuery = null;
            if ($positional !== null) {
                if ($positional !== '1=0') $candidate = $qb->createFunction($positional);
            } elseif ($searchGrams !== []) {
                $grouped = $identifierSearch !== null || !preg_match('/^\p{L}+$/uD', $query)
                    || !$this->suggestionFiltersAreEmpty(array_diff_key($filters, ['q' => true]));
                $probeSingleTerm = !$grouped && count($searchGrams) > 1 && mb_strlen($query) >= 6;
                $searchGramItemIds = $this->searchGramCandidateIds($userId, $searchGrams, $window, $grouped, $probeSingleTerm);
                $boundedLiteralSearch = $probeSingleTerm && $searchGramItemIds !== null
                    && count($searchGramItemIds) <= self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT;
                if ($searchGramItemIds !== null && $searchGramItemIds !== [] && count($searchGramItemIds) <= self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT) {
                    $candidate = $qb->expr()->in('i.id', $qb->createNamedParameter($searchGramItemIds, IQueryBuilder::PARAM_INT_ARRAY));
                } elseif ($searchGramItemIds !== []) {
                    $candidatePage = $candidatePage !== null && $this->db->getDatabaseProvider() === 'mysql'
                        && ($filters['sort'] ?? '') === 'relevance'
                        && $identifierSearch === null && preg_match('/^\p{L}+$/uD', $query) === 1;
                    $postingQuery = $this->searchGramCandidateSubquery($qb, $userId, $searchGrams, $grouped && !$candidatePage);
                    $candidate = $qb->expr()->in('i.id', $qb->createFunction($postingQuery));
                }
            }
            if ($candidatePage && $postingQuery !== null) {
                // Keep the text verification on the posting set; an OR at the
                // catalogue level lets MariaDB scan and rank the entire owner range.
                $uid = $qb->createNamedParameter($userId);
                $textMatch = CatalogueSearch::textMatches($qb, $query, null);
                $formatMatch = $format === '' ? '' : ' AND LOWER(f.extension)=' . $qb->createNamedParameter($format);
                $branches = ["SELECT i.id FROM ($postingQuery) postings
                    STRAIGHT_JOIN *PREFIX*library_items i ON i.id=postings.item_id AND i.user_id=$uid
                    STRAIGHT_JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=$uid
                    WHERE ($textMatch)$formatMatch"];
                if ($authorPredicate !== null) $searchPredicates[] = $authorPredicate;
                foreach ($searchPredicates as $predicate) {
                    $branches[] = "SELECT i.id FROM *PREFIX*library_items i WHERE i.user_id=$uid AND ($predicate)";
                }
                $union = implode(' UNION ', $branches);
                $qb->andWhere($qb->createFunction("i.id IN (SELECT id FROM ($union) search_matches)"));
                return;
            }
            if ($candidate !== null) {
                $provider = $wholeWords ? $this->db->getDatabaseProvider() : null;
                $searchPredicates[] = $qb->expr()->andX($candidate, CatalogueSearch::textMatches($qb, $query, $provider));
            }
            if ($identifierSearch !== null) {
                $searchPredicates[] = $qb->expr()->andX(
                    $qb->expr()->eq('idn.scheme', $qb->createNamedParameter($identifierSearch['scheme'])),
                    $qb->expr()->eq('idn.normalized_value', $qb->createNamedParameter($identifierSearch['normalizedValue']))
                );
            }
            if ($authorPredicate !== null) $searchPredicates[] = $authorPredicate;
            $qb->andWhere($searchPredicates === [] ? '1 = 0' : $qb->expr()->orX(...$searchPredicates));
        }
    }

    private function applySmartCollectionFilters(IQueryBuilder $qb, array $filters): void {
        $quality = $filters['ocrQuality'] ?? '';
        $dispatch = $filters['ocrDispatch'] ?? '';
        if ($quality !== '' || $dispatch !== '') {
            $qb->andWhere($qb->expr()->eq('f.extension',$qb->createNamedParameter('pdf')));
        }
        if (in_array($quality,OcrWorkflow::QUALITIES,true)) {
            $qb->leftJoin('i','library_ocr_state','ocr','ocr.user_id=i.user_id AND ocr.item_id=i.id AND ocr.file_id=f.file_id AND ocr.etag=f.etag');
            if ($quality==='unchecked') $qb->andWhere($qb->expr()->isNull('ocr.item_id'));
            else $qb->andWhere($qb->expr()->eq('ocr.quality',$qb->createNamedParameter($quality)));
        }
        if (in_array($dispatch,['sent','unsent','new_export'],true)) {
            $sub=$this->db->getQueryBuilder();
            $sub->select('ot.id')->from('library_ocr_tasks','ot')->where('ot.user_id=i.user_id AND ot.item_id=i.id AND ot.file_id=f.file_id AND ot.etag=f.etag')
                ->andWhere($dispatch==='new_export'
                    ? "ot.status IN ('sent','ready','review','attention','keeping','replacing','applying','recovery_required','kept','replaced')"
                    : "ot.status IN ('sent','ready','review','attention','keeping','replacing','applying','recovery_required')");
            if ($dispatch==='new_export') {
                $queued=$this->db->getQueryBuilder();
                $queued->select('oq.id')->from('library_ocr_tasks','oq')->where('oq.user_id=i.user_id AND oq.item_id=i.id')
                    ->andWhere("oq.action='export' AND oq.status='pending'");
                $qb->andWhere('NOT EXISTS ('.$queued->getSQL().')');
            }
            $qb->andWhere(($dispatch==='sent'?'EXISTS':'NOT EXISTS').' ('.$sub->getSQL().')');
        }
        $rawWorkflowStatus = trim((string)($filters['workflowStatus'] ?? ''));
        $workflowStatus = ItemMetadata::normalizeWorkflowStatus($rawWorkflowStatus);
        if ($rawWorkflowStatus === 'not-set') {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('i.workflow_status'),
                $qb->expr()->eq('i.workflow_status', $qb->createNamedParameter(''))
            ));
        } elseif ($workflowStatus !== '') {
            $qb->andWhere($qb->expr()->eq('i.workflow_status', $qb->createNamedParameter($workflowStatus)));
        }

        if (trim((string)($filters['noCreator'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('i.creators'),
                $qb->expr()->eq('i.creators', $qb->createNamedParameter(''))
            ));
        }

        if (trim((string)($filters['noPublication'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->eq('i.no_publication', $qb->createNamedParameter(1)));
        }

        if (trim((string)($filters['noDate'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('i.publication_date'),
                $qb->expr()->eq('i.publication_date', $qb->createNamedParameter(''))
            ));
        }

        if (trim((string)($filters['noDescription'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->eq('i.no_description', $qb->createNamedParameter(1)));
        }

        if (trim((string)($filters['titleFromFilename'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->eq('i.title_from_filename', $qb->createNamedParameter(1)));
        }

        if (trim((string)($filters['unsupportedContainer'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->in($qb->createFunction('LOWER(f.extension)'), $qb->createNamedParameter(['7z', 'rar', 'cb7'], IQueryBuilder::PARAM_STR_ARRAY)));
        }

        if (trim((string)($filters['needsMetadata'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->eq('i.needs_metadata', $qb->createNamedParameter(1)));
        }

        if (trim((string)($filters['weakMetadata'] ?? '')) === 'filename') {
            $qb->andWhere($qb->expr()->eq('i.weak_metadata', $qb->createNamedParameter(1)));
        }

        if (trim((string)($filters['unreviewedImports'] ?? '')) === '1') {
            $qb->andWhere($qb->expr()->eq('i.unreviewed_import', $qb->createNamedParameter(1)));
        }

        if (trim((string)($filters['coverReview'] ?? '')) === 'placeholder') {
            $qb->andWhere($qb->expr()->eq('i.cover_review', $qb->createNamedParameter(1)));
        }
    }

    private function singleSubjectPageValues(string $uid, array $filters): ?array {
        $topics = SubjectTopics::filters($filters);
        if (count($topics) !== 1) return null;
        foreach ($filters as $key => $value) {
            if (in_array($key, ['sort', 'view', 'subject', 'subjectFilters'], true)) continue;
            if ($key === 'taggedFileIds' || (is_scalar($value) && trim((string)$value) !== '')) return null;
        }
        return $this->subjectSources($uid, $topics[0]);
    }

    private function subjectSources(string $uid, string $subject): array {
        return $this->subjectTopics?->sources($uid, $subject)
            ?? array_map('mb_strtolower', $this->valueMappings?->sourcesForSelection($uid, 'subject', $subject) ?? [$subject]);
    }

    private function subjectPageIds(string $uid, array $subjects, int $offset, int $limit): array {
        if ($subjects === []) return [];
        $result = $this->singleSubjectQuery($uid, $subjects, 'i.id', "ORDER BY i.title ASC, i.id ASC LIMIT {$limit} OFFSET {$offset}");
        try {
            return array_map('intval', $result->fetchFirstColumn());
        } finally {
            $result->closeCursor();
        }
    }

    private function singleSubjectQuery(string $uid, array $subjects, string $projection, string $order): \OCP\DB\IResult {
        $slots = implode(',', array_fill(0, count($subjects), '?'));
        $visibleBooks = $this->mysqlSubjectBookJoins('matches');
        // Materialize unique topic IDs before the title sort. On MariaDB the
        // ordinary semijoin can choose a scan through the entire title index.
        return $this->db->executeQuery(
            "SELECT {$projection} FROM (
                SELECT DISTINCT topic.item_id, topic.user_id FROM *PREFIX*library_item_facets topic FORCE INDEX (library_facets_lookup)
                WHERE topic.user_id=? AND topic.facet_type=? AND topic.normalized_value IN ({$slots})
            ) matches
            $visibleBooks
            WHERE f.scan_status NOT IN ('sidecar', 'missing')
            {$order}",
            [$uid, 'subject', ...$subjects],
        );
    }

    /** Follow facet membership through the default owned catalogue joins. */
    private function mysqlSubjectBookJoins(string $membership): string {
        return "STRAIGHT_JOIN *PREFIX*library_items i FORCE INDEX (lib_catalogue_topic_page)
                ON i.id = $membership.item_id AND i.user_id = $membership.user_id AND i.marked_for_deletion_at IS NULL
            STRAIGHT_JOIN *PREFIX*library_files f FORCE INDEX (lib_catalogue_count_files)
                ON f.id = i.library_file_id AND f.user_id = i.user_id
            STRAIGHT_JOIN *PREFIX*library_roots r ON r.id = f.root_id";
    }

    private function subjectMembership(IQueryBuilder $query, string $uid, array $values) {
        $facet = $this->db->getQueryBuilder();
        $facet->select('topic.item_id')->from('library_item_facets', 'topic')
            ->where($facet->expr()->eq('topic.user_id', $query->createNamedParameter($uid)))
            ->andWhere($facet->expr()->eq('topic.facet_type', $query->createNamedParameter('subject')))
            ->andWhere($facet->expr()->in('topic.normalized_value', $query->createNamedParameter($values, IQueryBuilder::PARAM_STR_ARRAY)));
        return $query->expr()->in('i.id', $query->createFunction($facet->getSQL()));
    }

    /** Page visible keys in index order when one key corresponds to one display label. */
    private function globalSubjectKeys(string $uid, ?string $pattern, int $offset): array {
        $visible = $this->catalogueFilteredQueryBuilder($uid, []);
        $visible->select('i.id')->andWhere('i.id = candidate.item_id');
        $user = $visible->createNamedParameter($uid);
        $type = $visible->createNamedParameter('subject');
        $where = $pattern === null ? '' : ' AND candidate.normalized_value LIKE '
            . $visible->createNamedParameter($pattern) . " ESCAPE '!'";
        $result = $this->db->executeQuery('SELECT candidate.normalized_value FROM *PREFIX*library_item_facets candidate'
            . " WHERE candidate.user_id = $user AND candidate.facet_type = $type" . $where
            . ' AND EXISTS (' . $visible->getSQL() . ')'
            . ' GROUP BY candidate.normalized_value ORDER BY candidate.normalized_value LIMIT 41 OFFSET ' . $offset,
            $visible->getParameters(), $visible->getParameterTypes());
        try {
            return $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
    }

    /** Count visible books in bounded windows of distinct subject keys. */
    private function mysqlGlobalSubjectDirectory(string $uid, ?string $pattern, int $offset): array {
        $visibleBooks = $this->mysqlSubjectBookJoins('book_subject');
        $batch = 48;
        $after = null;
        $skip = $offset;
        $subjects = [];

        do {
            // Discover keys independently so the index can skip past duplicate subjects
            // before the database starts checking book visibility.
            $keys = $this->mysqlSubjectKeyWindow($uid, $pattern, $after, $batch);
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
                ORDER BY book_subject.normalized_value",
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
        usort($page, static fn(array $a, array $b): int => strcmp($a['label_order'], $b['label_order']));
        return [
            'subjects' => array_map(static fn(array $row): array => [
                'label' => $row['label'], 'count' => (int)$row['book_count'], 'recorded' => true,
            ], $page),
            'nextOffset' => count($subjects) > 40 ? $offset + 40 : null,
            'order' => 'name',
        ];
    }

    private function mysqlSubjectKeyWindow(string $uid, ?string $pattern, ?string $after, int $limit): array {
        $params = [$uid, 'subject'];
        $range = '';
        if ($after !== null) {
            $range = ' AND normalized_value > ?';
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
        $result = $this->db->executeQuery($keysSql . " ORDER BY $order LIMIT $limit", $params);
        try {
            return $result->fetchFirstColumn();
        } finally {
            $result->closeCursor();
        }
    }

    /** Aggregate only the current catalogue scope. Aliases collapse before distinct-book counting. */
    public function subjectDirectory(string $uid, array $filters, string $term, int $offset, bool $recordedOnly = false): array {
        $aliases = $recordedOnly ? [] : ($this->subjectTopics?->aliases($uid) ?? []);
        $global = !array_filter(array_diff_key($filters, array_flip(['view', 'sort', 'searchScope'])));
        $search = mb_strtolower($term);
        $pattern = $search === '' ? null : '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        $indexed = $global && $aliases === [];
        if ($indexed && $this->db->getDatabaseProvider() === 'mysql') {
            return $this->mysqlGlobalSubjectDirectory($uid, $pattern, $offset);
        }
        $nextOffset = null;
        $scope = $this->catalogueFilteredQueryBuilder($uid, $filters);
        $scope->innerJoin('i', 'library_item_facets', 'discovery_subject', $scope->expr()->andX(
            $scope->expr()->eq('discovery_subject.item_id', 'i.id'),
            $scope->expr()->eq('discovery_subject.user_id', 'i.user_id'),
            $scope->expr()->eq('discovery_subject.facet_type', $scope->createNamedParameter('subject')),
        ));
        if ($indexed) {
            $keys = $this->globalSubjectKeys($uid, $pattern, $offset);
            if ($keys === []) return ['subjects' => [], 'nextOffset' => null, 'order' => 'name'];
            $nextOffset = count($keys) > 40 ? $offset + 40 : null;
            $scope->andWhere($scope->expr()->in('discovery_subject.normalized_value',
                $scope->createNamedParameter(array_slice($keys, 0, 40), IQueryBuilder::PARAM_STR_ARRAY)));
        }
        $label = 'discovery_subject.facet_value';
        $key = 'discovery_subject.normalized_value';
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
        $scope->selectAlias('i.id', 'book_id')->addSelect('discovery_subject.facet_value')
            ->addSelect($scope->createFunction($label . ' AS topic_label'), $scope->createFunction($key . ' AS topic_key'));
        $params = $scope->getParameters();
        $types = $scope->getParameterTypes();
        $where = '';
        if (!$indexed && $pattern !== null) {
            $params['topicSearch'] = $pattern;
            $where = " WHERE topic_key LIKE :topicSearch ESCAPE '!'";
            $aliasMatches = array_values(array_filter($aliases, static fn(string $source): bool => str_contains($source, $search), ARRAY_FILTER_USE_KEY));
            if ($aliasMatches) {
                $params['topicAliases'] = array_unique(array_map('mb_strtolower', $aliasMatches));
                $types['topicAliases'] = IQueryBuilder::PARAM_STR_ARRAY;
                $where .= ' OR topic_key IN (:topicAliases)';
            }
        }
        $order = $global ? 'MIN(topic_label) ASC' : 'count DESC, MIN(topic_label) ASC';
        $pagination = $indexed ? '' : ' LIMIT 41 OFFSET ' . $offset;
        $result = $this->db->executeQuery('SELECT MIN(topic_label) AS label, COUNT(DISTINCT book_id) AS count, MAX(CASE WHEN facet_value = topic_label THEN 1 ELSE 0 END) AS recorded FROM ('
            . $scope->getSQL() . ') subject_scope' . $where
            . ' GROUP BY topic_key ORDER BY ' . $order . $pagination, $params, $types);
        try {
            $rows = $result->fetchAll();
        } finally {
            $result->closeCursor();
        }
        return [
            'subjects' => array_map(static fn(array $row): array => ['label' => $row['label'], 'count' => (int)$row['count'], 'recorded' => (bool)$row['recorded']],
                array_slice($rows, 0, 40)),
            'nextOffset' => $indexed ? $nextOffset : (count($rows) > 40 ? $offset + 40 : null),
            'order' => $global ? 'name' : 'count',
        ];
    }

    public function accessibleSubjectBranches(string $uid, array $filters, array $branches): array {
        $visible = [];
        foreach ($branches as $parent => $sources) {
            $query = $this->catalogueFilteredQueryBuilder($uid,$filters);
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
            $query = $this->catalogueFilteredQueryBuilder($uid, $filters);
            $values = $this->subjectTopics?->sources($uid, $label) ?? [mb_strtolower($label)];
            $query->andWhere($this->subjectMembership($query, $uid, $values));
            $result = $query->selectAlias($query->createFunction('COUNT(DISTINCT i.id)'), 'item_count')->executeQuery();
            try { $counts[$label] = (int)$result->fetchOne(); }
            finally { $result->closeCursor(); }
        }
        return $counts;
    }

    private function indexedFacetFilter(IQueryBuilder $qb, string $userId, string $facetType, string|array $value) {
        $facetValues = array_map(static fn(string $v): string => mb_substr(trim($v), 0, 255), is_array($value) ? $value : [$value]);
        $alias = $facetType === 'subject' ? 'subject_filter' : 'classification_filter';
        $qb->innerJoin('i', 'library_item_facets', $alias, $qb->expr()->eq($alias . '.item_id', 'i.id'));
        return $qb->expr()->andX(
            $qb->expr()->eq($alias . '.user_id', $qb->createNamedParameter($userId)),
            $qb->expr()->eq($alias . '.facet_type', $qb->createNamedParameter($facetType)),
            $qb->expr()->in($alias . '.facet_value', $qb->createNamedParameter($facetValues, IQueryBuilder::PARAM_STR_ARRAY))
        );
    }

    private function applyCatalogueSort(IQueryBuilder $qb, string $sort): void {
        if ($sort === 'workflowStatus') {
            $qb->orderBy('i.workflow_sort_rank', 'ASC')->addOrderBy('i.title', 'ASC')->addOrderBy('i.id', 'ASC');
            return;
        }
        match ($sort) {
            'recent' => $qb->orderBy('i.library_file_id', 'DESC')->addOrderBy('i.id', 'DESC'),
            'publicationDate' => $qb->orderBy('i.publication_date', 'DESC')->addOrderBy('i.title', 'DESC')->addOrderBy('i.id', 'DESC'),
            'publication' => $qb->orderBy('i.publication', 'ASC')->addOrderBy('i.publication_date', 'ASC')->addOrderBy('i.id', 'ASC'),
            'publicationIssue' => $qb->orderBy('i.publication_date', 'ASC')->addOrderBy('i.title', 'ASC')->addOrderBy('i.id', 'ASC'),
            'lastOpened' => $qb->orderBy('i.last_opened_at', 'DESC')->addOrderBy('i.title', 'DESC')->addOrderBy('i.id', 'DESC'),
            'format' => $qb->orderBy('i.format_sort', 'ASC')->addOrderBy('i.title', 'ASC')->addOrderBy('i.id', 'ASC'),
            default => $qb->orderBy('i.title', 'ASC'),
        };
    }

    private function escapeLikeParameter(string $value): string {
        return addcslashes($value, '%_');
    }

    public function normalizeJoinedItemRow(array $row, ?array $identifiers = null): array {
        $item = [
            'id' => (int)$row['id'],
            'libraryFileId' => (int)($row['library_file_id'] ?? 0),
            'fileId' => (int)($row['file_id'] ?? 0),
            'cachedPath' => (string)($row['cached_path'] ?? ''),
            'mimeType' => (string)($row['mime_type'] ?? ''),
            'extension' => $row['extension'] !== null ? (string)$row['extension'] : '',
            'scanStatus' => (string)$row['scan_status'],
            'scanError' => $row['scan_error'] !== null ? SafeDiagnostics::sanitizePublicError((string)$row['scan_error']) : '',
            'publicationType' => (string)$row['publication_type'],
            'title' => (string)$row['title'],
            'subtitle' => $row['subtitle'] !== null ? (string)$row['subtitle'] : '',
            'creators' => $row['creators'] !== null ? (string)$row['creators'] : '',
            'authors' => AuthorNames::read($row['authors_json'] ?? null, $row['creators'] ?? null),
            'authorSyncStatus' => isset($row['author_sync_status']) ? (int)$row['author_sync_status'] : null,
            'seriesSyncStatus' => isset($row['series_sync_status']) ? (int)$row['series_sync_status'] : null,
            'publication' => $row['publication'] !== null ? (string)$row['publication'] : '',
            'genre' => (string)($row['genre'] ?? ''),
            'seriesNumber' => (string)($row['series_number'] ?? ''),
            'series' => (string)($row['series_name'] ?? ''),
            'printedIssue' => $row['printed_issue'] ?? null,
            'coverDateEnd' => $row['cover_date_end'] ?? null,
            'coverDateLabel' => $row['cover_date_label'] ?? null,
            'publicationDate' => PublicationDate::forEditor($row['publication_date'] ?? ''),
            'language' => $row['language'] !== null ? (string)$row['language'] : '',
            'publisher' => $row['publisher'] !== null ? (string)$row['publisher'] : '',
            'description' => $row['description'] !== null ? (string)$row['description'] : '',
            'subjects' => ItemMetadata::decodeJsonList($row['subjects_json'] ?? null),
            'classifications' => ItemMetadata::decodeJsonList($row['classifications_json'] ?? null),
            'personalRating' => isset($row['personal_rating']) ? (int)$row['personal_rating'] : null,
            'coverOverrideUrl' => isset($row['cover_override_url']) ? (string)$row['cover_override_url'] : '',
            'coverRevision' => (string)($row['cover_revision'] ?? ''),
            'coverCacheRevision' => ItemService::coverCacheRevisionFor((string)($row['etag'] ?? ''), (string)($row['cover_revision'] ?? '')),
            'coverOverrideData' => isset($row['cover_override_data']) ? (string)$row['cover_override_data'] : '',
            'coverOverrideMimeType' => isset($row['cover_override_mime_type']) ? (string)$row['cover_override_mime_type'] : '',
            'starred' => (bool)$row['starred'],
            'markedForDeletionAt' => isset($row['marked_for_deletion_at']) ? (int)$row['marked_for_deletion_at'] : null,
            'workflowStatus' => (string)($row['workflow_status'] ?? ''),
            'lastOpenedAt' => (int)($row['last_opened_at'] ?? 0),
            'metadataSource' => (string)($row['metadata_source'] ?? ''),
            'fieldSources' => ItemMetadata::decodeJsonMap($row['field_sources'] ?? null),
            'fieldValues' => ItemMetadata::decodeJsonMap($row['field_values'] ?? null),
            'userEdited' => (bool)($row['user_edited'] ?? false),
            'identifiers' => $identifiers ?? $this->identifiers->itemIdentifiers((int)$row['id']),
            'shelf' => trim((string)($row['label'] ?? '')) !== '' ? (string)$row['label'] : (string)($row['path'] ?? ''),
        ];
        $item['hasScannerConflict'] = $this->itemHasScannerConflict($item);
        $item['scannerConflictCount'] = $this->scannerConflictCount($item);
        return $item;
    }
}
