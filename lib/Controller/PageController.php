<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\AppInfo\Application;
use OCA\Library\Service\CatalogueNameIndex;
use OCA\Library\Service\CatalogueQueryService;
use OCA\Library\Service\CatalogueSearch;
use OCA\Library\Service\ItemMetadata;
use OCA\Library\Service\ComicVineReference;
use OCA\Library\Reader\DefaultNextcloudFileProvider;
use OCA\Library\Service\FileIndexService;
use OCA\Library\Service\FileTagService;
use OCA\Library\Service\ItemService;
use OCA\Library\Service\LibraryHealthService;
use OCA\Library\Service\RootService;
use OCA\Library\Service\SavedCollectionService;
use OCA\Library\Service\ScanJobService;
use OCA\Library\Service\SelectedItemIds;
use OCA\Library\Service\ShelfCountSnapshot;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Services\IInitialState;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\L10N\IFactory;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;
use Psr\Log\LoggerInterface;
use OCA\Library\Instrumentation\MonotonicClock;
use OCA\Library\Http\ReviewQueryPolicy;
use Throwable;

class PageController extends Controller {
    private const APP_VERSION = '0.6.4';
    public const VUE_SCRIPT_ASSET = 'library-main-0-6-4-catalogue-filters-v59';
    public const VUE_STYLE_ASSET = 'library-vue-0-6-4-catalogue-filters-v59';
    private MonotonicClock $clock;
    /** @var array<string, true> */
    private array $invalidReviewKeys = [];

    private const CATALOGUE_ITEM_KEYS = [
        'id', 'title', 'creators', 'authors', 'displayCreators', 'canonicalAuthors', 'canonicalSeries', 'canonicalGenres', 'publicationType', 'publication',
        'publicationDate', 'description', 'language', 'starred', 'workflowStatus',
        'lastOpenedAt', 'extension', 'shelf', 'scanStatus', 'scanError',
        'hasScannerConflict', 'scannerConflictCount', 'nextcloudTags',
        'coverUrl', 'starUrl', 'openUrl', 'recordOpenUrl', 'filesUrl', 'downloadUrl',
        'detailsUrl', 'subjects', 'classifications',
    ];

    private const SCANNER_CONFLICT_ITEM_EXTRA_KEYS = [
        'cachedPath', 'subtitle', 'publisher', 'series', 'seriesNumber', 'genre',
        'metadataSource', 'fieldSources', 'fieldValues',
        'resetFieldUrl',
    ];

    public function __construct(
        string $appName,
        IRequest $request,
        private DefaultNextcloudFileProvider $readerProvider,
        private RootService $rootService,
        private FileIndexService $fileIndexService,
        private FileTagService $fileTagService,
        private ItemService $itemService,
        private SavedCollectionService $savedCollectionService,
        private LibraryHealthService $libraryHealthService,
        private ScanJobService $scanJobService,
        private IInitialState $initialState,
        private IFactory $l10nFactory,
        private IUserSession $userSession,
        private IURLGenerator $urlGenerator,
        private LoggerInterface $logger,
        ?MonotonicClock $clock = null,
        private ?\OCA\Library\Service\DuplicateIndexService $duplicateIndex = null,
        private ?\OCA\Library\Service\FilingJobs $filingJobs = null,
        private ?\OCA\Library\Service\BrowserPdfCover $browserPolicy = null,
        private ?ShelfCountSnapshot $shelfCounts = null,
        private ?\OCA\Library\Service\SharedCatalogue $shared = null,
        private ?ComicVineReference $comicVine = null,
    ) {
        parent::__construct($appName, $request);
        $this->clock = $clock ?? new MonotonicClock();
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        Util::addStyle(Application::APP_ID, 'style');
        \OCP\Util::addStyle('library', 'ui-contract');
        Util::addStyle(Application::APP_ID, self::VUE_STYLE_ASSET);
        Util::addScript(Application::APP_ID, 'library-shell');
        if ($this->browserPolicy?->enabled()) Util::addScript(Application::APP_ID, 'pdf-covers-v1');
        Util::addScript(Application::APP_ID, 'library-reader-return-v1');
        Util::addScript(Application::APP_ID, self::VUE_SCRIPT_ASSET);

        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $this->initialState->provideInitialState('writeFiles', $userId !== '' && \OCP\Server::get(\OCP\IConfig::class)->getUserValue($userId,'library','sync_manual_edits','0') === '1');
        $this->initialState->provideInitialState('duplicateSuggestions', $this->duplicateIndex?->status($userId)['enabled'] ?? false);
        $showQuality = $this->request->getParam('quality') === '1';
        $showStatistics = $this->request->getParam('statistics') === '1';
        $showHome = (string)$this->request->getParam('home', '0') === '1';
        $showShelves = (string)$this->request->getParam('shelves', '0') === '1';
        $showSubjects = in_array($this->request->getParam('subjects'), ['1', ''], true) || $this->request->getParam('genres') === '1';
        $detailsId = (string)$this->request->getParam('details', '');
        $detailsGrant = max(0, (int)$this->request->getParam('grant', 0));
        if ($showSubjects || $showQuality || $showStatistics || (string)$this->request->getParam('authors', '0') === '1' || (string)$this->request->getParam('series', '0') === '1' || (string)$this->request->getParam('duplicates', '0') === '1' || (string)$this->request->getParam('lists', '0') === '1' || (string)$this->request->getParam('infer', '0') === '1' || $detailsId !== '' || (string)$this->request->getParam('curation', '0') === '1' || (string)$this->request->getParam('metadataLookup', '0') === '1') {
            $catalogueUrl = $this->urlGenerator->linkToRoute('library.page.index');
            $language = $this->l10nFactory->findLanguage(Application::APP_ID);
            $surface = ((string)$this->request->getParam('curation', '0') === '1' || (string)$this->request->getParam('metadataLookup', '0') === '1') ? 'workbench' : 'lists';
            if ($detailsId !== '') {
                $surface = 'details';
            } elseif ((string)$this->request->getParam('authors', '0') === '1') {
                $surface = 'authors';
            } elseif ((string)$this->request->getParam('series', '0') === '1') {
                $surface = 'series';
            } elseif ($showSubjects) {
                $surface = 'subjects';
            } elseif ((string)$this->request->getParam('duplicates', '0') === '1') {
                $surface = 'duplicates';
            } elseif ((string)$this->request->getParam('infer', '0') === '1') {
                $surface = 'inference';
            } elseif ($showQuality) {
                $surface = 'quality';
            } elseif ($showStatistics) {
                $surface = 'statistics';
            }
            $this->initialState->provideInitialState('catalogue', [
                'surface' => $surface, 'detailsId' => $detailsId, 'detailsGrant' => $detailsGrant,
                'savedCollections' => $userId !== '' && $surface === 'lists' && $this->request->getParam('savedSearches') === '1'
                    ? $this->savedCollectionsPending($userId) : [],
                'savedCollectionDeleteBaseUrl' => $this->urlGenerator->linkToRoute('library.saved_collection.delete', ['collectionId' => '__COLLECTION_ID__']),
                'rootCount' => count($this->rootService->listRoots($userId)),
                'enabledRootCount' => count($this->rootService->listEnabledRoots($userId)),
                'sharedShelfCount' => count($this->sharedGrants($userId)), 'items' => [], 'activeFilters' => $showSubjects ? $this->catalogueFiltersFromRequest() : (object)[], 'cataloguePagination' => (object)[],
                'language' => $language, 'direction' => $this->l10nFactory->getLanguageDirection($language),
                'catalogueRootUrl' => $catalogueUrl,
                'homeUrl' => $catalogueUrl . '?home=1', 'shelvesUrl' => $catalogueUrl . '?shelves=1',
                'settingsUrl' => $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']),
            ]);
            $response = $this->catalogueTemplateResponse();
            if ($surface === 'details' && $detailsGrant === 0 && $userId !== ''
                && $this->comicVine?->enabled() && $this->comicVine->configured($userId)) {
                foreach (ComicVineReference::COVER_ORIGINS as $origin) {
                    $response->getContentSecurityPolicy()->addAllowedImageDomain($origin . '/a/uploads/');
                }
            }
            if ($surface === 'details' && $detailsGrant > 0) {
                $response->addHeader('Cache-Control', 'private, no-store');
                if (!ctype_digit($detailsId) || !($this->shared?->canReadBook($userId, $detailsGrant, (int)$detailsId) ?? false)) {
                    $response->setStatus(404);
                }
            }
            return $response;
        }
        $this->initialState->provideInitialState(
            'catalogue',
            $showHome
                ? $this->buildHomeState($userId)
                : ($showShelves ? $this->buildShelvesState($userId) : $this->buildCatalogueState($userId, [], [], 'index')),
        );

        $response = $this->catalogueTemplateResponse();
        // Owned book details can also open in the current catalogue document.
        if (!$showHome && !$showShelves && $userId !== '' && $this->comicVine?->enabled() && $this->comicVine->configured($userId)) {
            foreach (ComicVineReference::COVER_ORIGINS as $origin) {
                $response->getContentSecurityPolicy()->addAllowedImageDomain($origin . '/a/uploads/');
            }
        }
        return $response;
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function shelfChildren(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $rootId = max(0, (int)$this->request->getParam('rootId', '0'));
        $parent = (string)$this->request->getParam('parent', '');
        $limit = max(1, min(100, (int)$this->request->getParam('limit', '100')));
        $offset = max(0, (int)$this->request->getParam('offset', '0'));
        $grant = max(0, (int)$this->request->getParam('grant', 0));
        if ($grant > 0) {
            $page = $this->shared?->folders($userId, $grant, $parent, $limit, $offset) ?? ['items' => [], 'hasMore' => false];
            return new JSONResponse(['nodes' => $page['items'], 'hasMore' => $page['hasMore'],
                'nextOffset' => $offset + count($page['items'])], 200, ['Cache-Control' => 'private, no-store']);
        }
        $page = $userId !== '' && $rootId > 0
            ? $this->itemService->shelfChildren($userId, $rootId, $parent, $limit, $offset)
            : ['nodes' => [], 'hasMore' => false, 'nextOffset' => $offset];
        $catalogueRootUrl = $this->urlGenerator->linkToRoute('library.page.index');
        foreach ($page['nodes'] as &$node) {
            $node['url'] = $catalogueRootUrl . '?' . http_build_query(['folder' => $node['path']]);
        }
        unset($node);
        return new JSONResponse([
            'nodes' => $page['nodes'],
            'hasMore' => $page['hasMore'],
            'nextOffset' => $page['nextOffset'],
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function publication(string $publication): TemplateResponse {
        Util::addStyle(Application::APP_ID, 'style');
        \OCP\Util::addStyle('library', 'ui-contract');
        Util::addStyle(Application::APP_ID, self::VUE_STYLE_ASSET);
        Util::addScript(Application::APP_ID, 'library-shell');
        Util::addScript(Application::APP_ID, 'library-reader-return-v1');
        Util::addScript(Application::APP_ID, self::VUE_SCRIPT_ASSET);

        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $this->initialState->provideInitialState('catalogue', $this->buildCatalogueState($userId, [
            'publication' => $publication,
            'sort' => 'publicationIssue',
        ], [
            'discoveryPage' => 'publication',
            'discoveryTitle' => $publication,
            'publicationIssueContext' => $this->enrichPublicationIssueContextForVue($this->itemService->publicationIssueContext($userId, $publication)),
        ], 'publication'));

        return $this->catalogueTemplateResponse();
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function year(string $year): TemplateResponse {
        Util::addStyle(Application::APP_ID, 'style');
        \OCP\Util::addStyle('library', 'ui-contract');
        Util::addStyle(Application::APP_ID, self::VUE_STYLE_ASSET);
        Util::addScript(Application::APP_ID, 'library-shell');
        Util::addScript(Application::APP_ID, 'library-reader-return-v1');
        Util::addScript(Application::APP_ID, self::VUE_SCRIPT_ASSET);

        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $this->initialState->provideInitialState('catalogue', $this->buildCatalogueState($userId, [
            'year' => $year,
            'sort' => 'publicationDate',
        ], [
            'discoveryPage' => 'year',
            'discoveryTitle' => $year,
        ], 'year'));

        return $this->catalogueTemplateResponse();
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function creator(string $creator): TemplateResponse {
        Util::addStyle(Application::APP_ID, 'style');
        \OCP\Util::addStyle('library', 'ui-contract');
        Util::addStyle(Application::APP_ID, self::VUE_STYLE_ASSET);
        Util::addScript(Application::APP_ID, 'library-shell');
        Util::addScript(Application::APP_ID, 'library-reader-return-v1');
        Util::addScript(Application::APP_ID, self::VUE_SCRIPT_ASSET);

        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $this->initialState->provideInitialState('catalogue', $this->buildCatalogueState($userId, [
            'creator' => $creator,
            'sort' => 'publication',
        ], [
            'discoveryPage' => 'creator',
            'discoveryTitle' => $creator,
        ], 'creator'));

        return $this->catalogueTemplateResponse();
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function catalogue(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        if ((string)$this->request->getParam('hydrate', '0') === 'total') {
            $filters = $this->catalogueFiltersFromRequest();
            if ($this->usesSharedCatalogue($userId, $filters)) {
                return new JSONResponse(['total' => null], 200, ['Cache-Control' => 'private, no-store']);
            }
            if ($filters['tag'] !== '') {
                $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
            }
            if ($userId !== '' && $filters['q'] !== '' && (string)$this->request->getParam('bounded', '') === '1') {
                $count = $this->itemService->boundedSearchCount($userId, $filters);
                if ($count === CatalogueQueryService::SEARCH_COUNT_LIMIT) return new JSONResponse(['total' => null, 'totalLowerBound' => $count]);
                return new JSONResponse(['total' => $count]);
            }
            return new JSONResponse(['total' => $userId === '' ? 0 : $this->itemService->countCatalogue($userId, $filters)]);
        }
        if ((string)$this->request->getParam('hydrate', '0') === 'languages') {
            return $this->catalogueLanguages($userId);
        }
        if ((string)$this->request->getParam('hydrate', '0') === 'home') {
            $catalogueRootUrl = $this->urlGenerator->linkToRoute('library.page.index');
            $shelves = $userId === '' ? [] : $this->itemService->homeShelfSummaries($userId, 8);
            foreach ($shelves as &$shelf) $shelf['url'] = $catalogueRootUrl . '?' . http_build_query(['shelf' => $shelf['shelf']]);
            unset($shelf);
            return new JSONResponse([
                'homeShelves' => [...$this->sharedShelves($userId), ...$shelves],
                'needsAttentionCount' => $userId === '' ? 0 : $this->itemService->countCatalogue($userId, ['needsMetadata' => '1']),
            ]);
        }
        if ((string)$this->request->getParam('hydrate', '0') === 'shelves') {
            $catalogueRootUrl = $this->urlGenerator->linkToRoute('library.page.index');
            $tree = $userId === '' ? [] : ($this->shelfCounts?->refresh($userId) ?? $this->itemService->shelfTree($userId, 200));
            foreach ($tree as &$node) $node['url'] = $catalogueRootUrl . '?' . http_build_query(['folder' => $node['path']]);
            unset($node);
            return new JSONResponse(['shelfTree' => [...$tree, ...$this->sharedShelves($userId)]]);
        }
        if ((string)$this->request->getParam('hydrate', '0') === 'counts') {
            return new JSONResponse([
                'smartViewCounts' => $userId === '' ? [] : $this->itemService->smartViewCounts($userId, false),
                'smartViewCountsPending' => ['scanner-conflicts'],
            ]);
        }
        $state = $this->buildCatalogueState($userId, [], [], 'catalogue_api');
        return new JSONResponse($state, 200, $state['sharedCatalogue'] ? ['Cache-Control' => 'private, no-store'] : []);
    }

    private function catalogueLanguages(string $uid): JSONResponse {
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($uid === '') return new JSONResponse(['languages' => []], 200, $headers);
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['language']);
        if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        if ($this->usesSharedCatalogue($uid, $filters)) {
            // Derive suggestions from books that passed the recipient’s permission checks.
            $page = $this->shared->query($uid, $this->sharedGrants($uid), $filters, ['limit' => 500]);
            $values = array_column($page['items'], 'language');
        } else {
            $values = $this->itemService->catalogueLanguageValues($uid, $filters);
        }
        $languages = [];
        foreach ($values as $value) {
            foreach (explode(';', (string)$value) as $code) {
                $code = strtolower(trim($code));
                if ($code !== 'und' && preg_match('/^[a-z]{2,3}(?:-[a-z]{2})?$/D', $code) === 1) $languages[$code] = true;
            }
        }
        return new JSONResponse(['languages' => array_keys($languages)], 200, $headers);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function subjectDirectory(): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID() ?? '';
        if ($uid === '') return new JSONResponse(['error' => 'forbidden'], 403);
        $filters = $this->catalogueFiltersFromRequest();
        if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        $term = \OCA\Library\Service\SubjectTopics::label($this->request->getParam('findSubject', ''));
        $focus = \OCA\Library\Service\SubjectTopics::label($this->request->getParam('topic', ''), multiline: true);
        $topics = \OCP\Server::get(\OCA\Library\Service\SubjectTopics::class);
        $headers = ['Cache-Control' => 'private, no-store'];
        $owned = (int)count($this->rootService->listEnabledRoots($uid)) > 0;
        if ($filters['share'] !== '' || (!$owned && $filters['folder'] === '' && $this->usesSharedCatalogue($uid, $filters))) {
            $grants = $this->sharedGrants($uid);
            $result = $this->shared?->subjectWindow($uid, $grants, $filters, $topics, (string)$this->request->getParam('subjectCursor', ''),
                $focus,max(0,(int)$this->request->getParam('relationOffset',0)))
                ?? ['matches' => [], 'nextCursor' => ''];
            return new JSONResponse($result + ['shared' => true, 'mayEdit' => false], 200, $headers);
        }
        $catalogue = \OCP\Server::get(\OCA\Library\Service\CatalogueQueryService::class);
        $offset = max(0, min(40000, (int)$this->request->getParam('subjectOffset', 0)));
        if ($this->request->getParam('recordedSubjects') === '1') {
            return new JSONResponse($catalogue->subjectDirectory($uid, [], $term, $offset, recordedOnly: true)
                + ['mayEdit' => true], 200, $headers);
        }
        $hierarchy = \OCP\Server::get(\OCA\Library\Service\SubjectHierarchy::class);
        if ($hierarchy->indexed($uid)) {
            $topicId = (int)$this->request->getParam('topicId',0);
            if ($topicId > 0) $focus = $hierarchy->label($uid,$topicId) ?? $focus;
            $id = $focus === '' ? null : $hierarchy->id($uid,$topics->canonical($uid,$focus));
            $result = $focus === '' || $term !== ''
                ? $catalogue->subjectDirectory($uid,$filters,$term,$offset)
                : ['subjects'=>[], 'nextOffset'=>null,'order'=>'name'];
            $branchOffset = max(0,(int)$this->request->getParam('branchOffset',0));
            $parentOffset = max(0,(int)$this->request->getParam('parentOffset',0));
            $level = $id !== null || $focus === '' ? $hierarchy->page($uid,$id,false,$branchOffset,$term) : [];
            $up = $id === null ? [] : $hierarchy->page($uid,$id,true,$parentOffset);
            if ($topics->hasMappedNodes($uid)) {
                $focus = $topics->canonical($uid,$focus);
                $level = $topics->mappedPage($uid,$focus === '' ? null : $focus,false,$branchOffset,$term);
                $up = $focus === '' ? [] : $topics->mappedPage($uid,$focus,true,$parentOffset);
            }
            $counts = $catalogue->subjectCounts($uid,$filters,array_unique(array_column(array_slice($level,0,40),'label')));
            $unscoped = !array_filter(array_diff_key($filters,array_flip(['view','sort','searchScope'])));
            $branch = [];
            foreach (array_slice($level,0,40) as $node) {
                $count = $counts[$node['label']] ?? 0;
                if ($count || $unscoped) $branch[] = $node + ['count'=>$count];
            }
            $visible = array_intersect(array_column($result['subjects'],'label'),array_keys($counts));
            foreach ($result['subjects'] as &$row) {
                if (in_array($row['label'],$visible,true)) $row['count'] = $counts[$row['label']];
            }
            unset($row);
            return new JSONResponse($result + [
                'hasRelationships'=>$hierarchy->hasRelationships($uid), 'focus'=>$focus, 'topicId'=>$id, 'caption'=>$id === null ? null : $hierarchy->caption($uid,$id), 'branch'=>$branch,
                'nextBranch'=>count($level)>40 ? $branchOffset+40 : null,
                'nextParents'=>count($up)>40 ? $parentOffset+40 : null,
                'parents'=>array_column(array_slice($up,0,40),'label'), 'children'=>array_column($branch,'label'),
                'mayEdit'=>true, 'sharedShelves'=>$filters['folder'] === '' && $filters['shelf'] === '' ? $this->sharedShelves($uid) : [],
            ],200,$headers);
        }
        $result = $catalogue->subjectDirectory($uid,$filters,$term,$offset);
        $edges = $topics->graph($uid);
        $parents = [];
        $children = [];
        $parentNames = [];
        $focusKey = mb_strtolower($focus);
        foreach ($edges as $edge) {
            $key = mb_strtolower($edge['parent']);
            $parentNames[$key] = $edge['parent'];
            if (mb_strtolower($edge['child']) === $focusKey) $parents[] = $edge['parent'];
            if ($key === $focusKey && ($term === '' || mb_stripos($edge['child'], $term) !== false)) $children[] = $edge['child'];
        }
        $rows = [];
        foreach ($result['subjects'] as $entry) $rows[mb_strtolower($entry['label'])] = $entry;
        $branches = array_keys($rows);
        if ($offset === 0) $branches = array_values(array_unique([...$branches, ...array_keys($parentNames)]));
        $countLabels = [];
        foreach ($branches as $key) {
            if (isset($parentNames[$key]) && ($focus === '' || isset($rows[$key]))
                && ($term === '' || isset($rows[$key]) || mb_stripos($parentNames[$key], $term) !== false)) {
                $countLabels[] = $parentNames[$key];
            }
        }
        $counts = $catalogue->subjectCounts($uid, $filters, array_unique([...array_slice($countLabels, 0, 40), ...array_slice($children, 0, 40)]));
        foreach ($counts as $label => $count) {
            $label = (string)$label;
            $key = mb_strtolower($label);
            if (isset($rows[$key])) $rows[$key]['count'] = $count;
            elseif ($count > 0) $rows[$key] = ['label' => $label, 'count' => $count, 'recorded' => false];
        }
        $result['subjects'] = array_values($rows);
        return new JSONResponse($result + ['hasRelationships' => (bool)$edges, 'parents' => $parents, 'children' => $children, 'mayEdit' => true,
            'sharedShelves' => $filters['folder'] === '' && $filters['shelf'] === '' ? $this->sharedShelves($uid) : []], 200, $headers);
    }

    #[NoAdminRequired]
    public function subjectProposals(): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID() ?? '';
        if ($uid === '' || !$this->rootService->listEnabledRoots($uid)) return new JSONResponse(['error'=>'forbidden'],403);
        $service = \OCP\Server::get(\OCA\Library\Service\SubjectProposals::class);
        $headers = ['Cache-Control'=>'private, no-store'];
        try {
            $draft = $this->request->getParam('draft');
            if ($draft !== null) {
                if (!is_array($draft) || ($draft['version'] ?? null) !== 1 || !is_array($draft['proposals'] ?? null)
                    || !array_is_list($draft['proposals']) || !$draft['proposals'] || count($draft['proposals']) > 40) throw new \InvalidArgumentException('invalid_draft');
                $rows = [];
                foreach ($draft['proposals'] as $input) {
                    if (!is_array($input)) throw new \InvalidArgumentException('invalid_proposal');
                    $row = $service->preview($uid,$input);
                    $rows[$row['key']] = $row;
                }
                return new JSONResponse(['rows'=>array_values($rows)],200,$headers);
            }
            $input = $this->request->getParam('proposal');
            if (!is_array($input)) throw new \InvalidArgumentException('invalid_proposal');
            $row = $service->decide($uid,$input,(string)$this->request->getParam('action'),(string)$this->request->getParam('token'));
            return new JSONResponse(['row'=>$row],200,$headers);
        } catch (\DomainException|\OutOfBoundsException $e) {
            return new JSONResponse(['error'=>$e->getMessage()],409,$headers);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error'=>$e->getMessage()],400,$headers);
        }
    }

    #[NoAdminRequired]
    public function subjectRelationship(): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID() ?? '';
        if ($uid === '' || !$this->rootService->listEnabledRoots($uid)) return new JSONResponse(['error' => 'forbidden'], 403);
        $topics = \OCP\Server::get(\OCA\Library\Service\SubjectTopics::class);
        try {
            if ($this->request->getParam('topicOnly') === true) {
                $id = $topics->saveTopic($uid,(string)$this->request->getParam('child',''),(string)$this->request->getParam('caption',''));
                return new JSONResponse(['id'=>$id],200,['Cache-Control'=>'private, no-store']);
            }
            $edges = $topics->edit(
                $uid, $topics::label($this->request->getParam('child')), $topics::label($this->request->getParam('parent')),
                $this->request->getParam('remove') === true,
            );
            return new JSONResponse(['links' => $edges], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\InvalidArgumentException|\DomainException|\LengthException $error) {
            return new JSONResponse(['error' => $error->getMessage()], 400);
        }
    }

    #[NoAdminRequired]
    public function editOutcomes(): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID();
        if (!$uid) return new JSONResponse([],403);
        try {
            $ids = $this->request->getParam('ids',[]);
            if (!is_array($ids)) throw new \InvalidArgumentException();
            if ($this->request->getParam('scope') === 'matching') {
                $filters = $this->catalogueFiltersFromRequest();
                if ($filters['share'] !== '' || $filters['sharedFolder'] !== '') return new JSONResponse([],403);
                if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
                $recorded = $this->request->getParam('recorded');
                $ids = \OCP\Server::get(\OCA\Library\Service\CatalogueQueryService::class)->subjectBulkSnapshot($uid,$filters,5000,is_string($recorded) ? $recorded : null);
            }
            return new JSONResponse(\OCP\Server::get(\OCA\Library\Service\EditOutcomePreview::class)->forSelection($uid,$ids),200,['Cache-Control'=>'private, no-store']);
        } catch (\InvalidArgumentException|\OCA\Library\Exception\BatchLimitExceededException) { return new JSONResponse([],422); }
    }

    #[NoAdminRequired]
    public function addSubjects(): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID() ?? '';
        if ($uid === '') return new JSONResponse(['error' => 'forbidden'], 403);
        $scope = $this->request->getParam('scope');
        $ids = $this->request->getParam('ids', []);
        $values = $this->request->getParam('values', []);
        $mode = $this->request->getParam('mode', 'add');
        $requestId = $this->request->getParam('requestId', '');
        if (!in_array($scope, ['selected', 'matching'], true) || !is_array($ids) || !is_array($values) || !is_string($requestId)) {
            return new JSONResponse(['error' => 'invalid_selection'], 400);
        }
        $filters = $this->catalogueFiltersFromRequest();
        if ($filters['share'] !== '' || $filters['sharedFolder'] !== '') return new JSONResponse(['error' => 'forbidden'], 403);
        if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        try {
            $job = \OCP\Server::get(\OCA\Library\Service\CurationJobService::class)->create(
                $uid, $ids, ['field' => 'subjects', 'mode' => $mode, 'value' => $values, 'outcomeStamps'=>$this->request->getParam('outcomeStamps'), 'inheritShelf'=>$this->request->getParam('inheritShelf') === true, 'directApply'=>$this->request->getParam('directApply') === true, 'writeFiles'=>$this->request->getParam('writeFiles') === true], $requestId, $scope === 'matching' ? $filters : null,
                $this->request->getParam('subjectDirectory') === true,
            );
            return new JSONResponse($job, 200, ['Cache-Control' => 'private, no-store']);
        } catch (\OCA\Library\Exception\BatchLimitExceededException) {
            return new JSONResponse(['error' => 'batch_limit'], 400);
        } catch (\InvalidArgumentException|\DomainException $error) {
            return new JSONResponse(['error' => $error->getMessage()], 400);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function genreSuggestions(): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID() ?? '';
        $filters = $this->catalogueFiltersFromRequest();
        $selectedId = max(0, (int)$this->request->getParam('selectedId', 0));
        $term = trim((string)$this->request->getParam('search', ''));
        $result = $uid !== '' && $this->shared !== null
            ? $this->shared->genreSuggestions($uid, $this->sharedGrants($uid), $filters, $term, $selectedId)
            : ['genres' => [], 'selectedGenre' => null];
        return new JSONResponse($result, 200, ['Cache-Control' => 'private, no-store']);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function titleSuggestions(): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID() ?? '';
        $term = trim((string)$this->request->getParam('titleSearch', ''));
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($uid === '' || mb_strlen($term) < 2 || mb_strlen($term) > 180) return new JSONResponse(['titles' => []], 200, $headers);
        $filters = $this->catalogueFiltersFromRequest();
        if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        $scope = $filters['searchScope'];
        $filters['q'] = '';
        $filters['searchScope'] = '';
        $filters['sort'] = 'title';
        $shared = $this->usesSharedCatalogue($uid, $filters);
        $grants = $shared ? $this->sharedGrants($uid) : [];
        $find = function (array $criteria, int $limit) use ($filters, $uid, $grants, $shared): array {
            $criteria = array_replace($filters, $criteria);
            $pagination = ['limit' => $limit, 'deferTotal' => true];
            return ($shared
                ? $this->shared->query($uid, $grants, $criteria, $pagination)
                : $this->itemService->queryCatalogue($uid, $criteria, $pagination, false))['items'];
        };
        if ((string)$this->request->getParam('correction', '') === '1') {
            $correction = $scope === 'author' ? '' : $this->titleCorrection($find, $term);
            return new JSONResponse(['correction' => $correction], 200, $headers);
        }
        $books = $find(['_titlePrefix' => $term], 6);
        if ($books === [] && mb_strlen($term) >= 5) $books = $find(['_titlePrefix' => mb_substr($term, 0, -1)], 6);
        $titles = array_map(fn(array $book): array => [
            'id' => $book['id'],
            'title' => $book['title'],
            'author' => $book['displayCreators'] ?? $book['creators'] ?? '',
            'year' => substr($book['publicationDate'] ?? '', 0, 4),
            'format' => strtoupper($book['extension'] ?? ''),
            'url' => $book['detailsUrl'] ?? ($this->urlGenerator->linkToRoute('library.page.index') . '?details=' . $book['id']),
        ], $books);
        return new JSONResponse(['titles' => $titles], 200, $headers);
    }

    private function titleCorrection(callable $find, string $query): string {
        $terms = CatalogueNameIndex::terms($query);
        if ($terms === [] || count($terms) > 5) return '';

        if (mb_strlen($terms[0]) >= 4) {
            $books = $find(['_titlePrefix' => mb_substr($terms[0], 0, 3)], 24);
            $correction = CatalogueSearch::correctedTitle($books, $terms);
            if ($correction !== '') return $correction;
        }
        if (count($terms) === 1) return '';

        $anchors = array_filter($terms, static fn(string $word): bool => mb_strlen($word) >= 4);
        usort($anchors, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach (array_slice($anchors, 0, 2) as $anchor) {
            $books = $find(['q' => $anchor, 'searchScope' => 'title'], 24);
            $correction = CatalogueSearch::correctedTitle($books, $terms);
            if ($correction !== '') return $correction;
        }
        return '';
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function publicationSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('publicationSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['publication']);
        if ($this->usesSharedCatalogue($userId, $filters)) {
            return new JSONResponse(['publications' => $this->shared->suggestions(
                $userId, $this->sharedGrants($userId), $filters, 'publication', $query,
            )], 200, ['Cache-Control' => 'private, no-store']);
        }

        return new JSONResponse([
            'publications' => $userId === '' || mb_strlen($query) < 3
                ? []
                : $this->itemService->publicationSuggestions($userId, $filters, $query, 20),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function creatorSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('creatorSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['creator']);
        if ($this->usesSharedCatalogue($userId, $filters)) {
            $identities = $this->request->getParam('identities') === '1' ? [] : null;
            $names = $this->shared->suggestions($userId, $this->sharedGrants($userId), $filters, 'creator', $query, false, $identities);
            return new JSONResponse(['creators' => $names, 'identities' => array_values($identities ?? [])], 200, ['Cache-Control' => 'private, no-store']);
        }

        return new JSONResponse([
            'identities' => $userId !== '' && $this->request->getParam('identities') === '1' ? $this->itemService->creatorIdentities($userId, $filters, $query) : [],
            'creators' => $userId === '' || mb_strlen($query) < 3 ? [] : $this->itemService->creatorSuggestions($userId, $filters, $query, 20),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function publisherSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('publisherSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['publisher']);
        if ($this->usesSharedCatalogue($userId, $filters)) {
            return new JSONResponse(['publishers' => $this->shared->suggestions(
                $userId, $this->sharedGrants($userId), $filters, 'publisher', $query,
            )], 200, ['Cache-Control' => 'private, no-store']);
        }

        return new JSONResponse([
            'publishers' => $userId === '' || mb_strlen($query) < 3 ? [] : $this->itemService->publisherSuggestions($userId, $filters, $query, 20),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function subjectSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('subjectSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['subject']);
        $includeBranches = $this->request->getParam('includeBranches') === '1';
        if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        if ($this->usesSharedCatalogue($userId, $filters)) {
            return new JSONResponse(['subjects' => $this->shared->suggestions(
                $userId, $this->sharedGrants($userId), $filters, 'subject', $query, $includeBranches,
            )], 200, ['Cache-Control' => 'private, no-store']);
        }

        $values = $userId === '' || mb_strlen($query) < 3 ? [] : $this->itemService->subjectSuggestions($userId, $filters, $query, 20);
        if ($includeBranches && $userId !== '' && mb_strlen($query) >= 3 && mb_strlen($query) <= 160) {
            $parentSources = \OCP\Server::get(\OCA\Library\Service\SubjectTopics::class)->matchingBranches($userId,$query);
            $visible = \OCP\Server::get(\OCA\Library\Service\CatalogueQueryService::class)->accessibleSubjectBranches($userId,$filters,$parentSources);
            $values = array_slice(array_values(array_unique([...$visible,...$values])),0,20);
        }
        return new JSONResponse(['subjects' => $values], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function classificationSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('classificationSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['classification']);
        if ($this->usesSharedCatalogue($userId, $filters)) {
            return new JSONResponse(['classifications' => $this->shared->suggestions(
                $userId, $this->sharedGrants($userId), $filters, 'classification', $query,
            )], 200, ['Cache-Control' => 'private, no-store']);
        }

        return new JSONResponse([
            'classifications' => $userId === '' || mb_strlen($query) < 3 ? [] : $this->itemService->classificationSuggestions($userId, $filters, $query, 20),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function tagSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('tagSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['tag']);

        return new JSONResponse([
            'tags' => $userId === '' || mb_strlen($query) < 2 ? [] : $this->fileTagService->visibleAssignableTagSuggestions($query, 20),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function folderSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('folderSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['folder']);

        return new JSONResponse([
            'folders' => $userId === '' || mb_strlen($query) < 3 ? [] : $this->itemService->folderSuggestions($userId, $filters, $query, 20),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function yearSuggestions(): JSONResponse {
        $user = $this->userSession->getUser();
        $userId = $user !== null ? $user->getUID() : '';
        $query = trim((string)$this->request->getParam('yearSearch', ''));
        $filters = $this->catalogueFiltersFromRequest();
        unset($filters['year']);
        if ($this->usesSharedCatalogue($userId, $filters)) {
            return new JSONResponse(['years' => $this->shared->suggestions(
                $userId, $this->sharedGrants($userId), $filters, 'year', $query,
            )], 200, ['Cache-Control' => 'private, no-store']);
        }

        return new JSONResponse([
            'years' => $userId === '' || mb_strlen($query) < 2 ? [] : $this->itemService->yearSuggestions($userId, $filters, $query, 20),
        ]);
    }

    private function catalogueTemplateResponse(): TemplateResponse {
        $language = $this->l10nFactory->findLanguage(Application::APP_ID);
        $direction = $this->l10nFactory->getLanguageDirection($language);
        return new TemplateResponse(Application::APP_ID, 'main', [
            'settingsUrl' => $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']),
            'language' => $language,
            'direction' => $direction,
        ]);
    }

    /** @return array<string, mixed> */
    #[NoAdminRequired]
    public function previewFilteredFiling(int $rootId,string $path,string $name='',string $authorLayout='', string $rename=''): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 404);
        $filters = $this->catalogueFiltersFromRequest();
        if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        try {
            $jobs = $this->filingJobs ?? \OCP\Server::get(\OCA\Library\Service\FilingJobs::class);
            $result = $jobs->preview($uid, fn() => $this->itemService->filingSelection($uid, $filters), $rootId, $path, $name, $authorLayout, $rename,(string)$this->request->getParam('convention',''));
            return new JSONResponse($result, 200, ['Cache-Control'=>'private, no-store']);
        } catch (\InvalidArgumentException) { return new JSONResponse(['error'=>'Invalid selection'], 400); }
        catch (\DomainException $error) { return new JSONResponse(['error'=>$error->getMessage()], 409); }
        catch (\OCP\Files\NotPermittedException) { return new JSONResponse(['error'=>'Permission denied'], 403); }
        catch (\OCP\Files\NotFoundException) { return new JSONResponse(['error'=>'File or shelf unavailable'], 404); }
    }

    #[NoAdminRequired]
    public function ocrSelection(): JSONResponse {
        $uid=$this->userSession->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404);
        $filters=$this->catalogueFiltersFromRequest();
        if ($filters['format']!=='' && strtolower($filters['format'])!=='pdf') return new JSONResponse(['ids'=>[]]);
        $filters['format']='pdf';
        $selected = $this->request->getParam('itemIds');
        $root = $this->request->getParam('ocrRootId');
        if ($selected !== null || $root !== null) {
            if ($selected !== null && $root !== null) return new JSONResponse(['error'=>'Invalid OCR selection'],400);
            if (is_array($selected) && count($selected) > 2000) return new JSONResponse(['error'=>'Select 2000 publications or fewer'],409);
            try {
                $ids = $selected === null ? null : SelectedItemIds::parse($selected);
                $rootId = $root === null ? null : SelectedItemIds::parse([$root])[0];
            } catch (\InvalidArgumentException) {
                return new JSONResponse(['error'=>'Invalid OCR selection'],400);
            }
            $eligible = $this->itemService->scopedOcrSelection($uid, $filters, $ids, $rootId);
            if (count($eligible) > 2000) return new JSONResponse(['error'=>'Narrow your search to 2000 PDFs or fewer'],409);
            return new JSONResponse(['ids'=>$eligible],200,['Cache-Control'=>'private, no-store']);
        }
        if ($filters['tag']!=='') $filters['taggedFileIds']=$this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        if ($this->itemService->countCatalogue($uid,$filters)>2000) return new JSONResponse(['error'=>'Narrow your search to 2000 PDFs or fewer'],409);
        return new JSONResponse(['ids'=>$this->itemService->filingSelection($uid,$filters)],200,['Cache-Control'=>'private, no-store']);
    }

    #[NoAdminRequired]
    public function namingRun(string $action, string $id='', array $rule=[], int $page=1, string $rowStatus='', int $item=0, bool $remember=false): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 404);
        $service = \OCP\Server::get(\OCA\Library\Service\NamingRunService::class);
        try {
            if ($action === 'list') $result = ['runs'=>$service->recent($uid)];
            elseif ($action === 'discover') $result = $service->discover($uid,$this->catalogueFiltersFromRequest(),$rule,$page);
            else {
                if ($action === 'preview') $id = $service->start($uid,$this->catalogueFiltersFromRequest(),$rule);
                elseif ($action === 'advance') $service->advance($uid,$id);
                elseif ($action !== 'show') $service->command($uid,$id,$action,$item,$remember);
                $result = $service->detail($uid,$id,$page,$rowStatus);
            }
            return new JSONResponse($result,200,['Cache-Control'=>'private, no-store']);
        } catch (\OutOfBoundsException) { return new JSONResponse([],404); }
        catch (\DomainException|\InvalidArgumentException $e) { return new JSONResponse(['error'=>$e->getMessage()],409); }
    }

    #[NoAdminRequired]
    public function fileSync(string $action,string $id='',array $selection=[],int $page=1,string $status='',array $destinations=[],bool $conflicts=false,int $focusItem=0): JSONResponse {
        $uid=$this->userSession->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404);
        $service=\OCP\Server::get(\OCA\Library\Service\FileSyncRuns::class);
        try {
            if ($action==='list') $result=['runs'=>$service->recent($uid),'fields'=>\OCA\Library\WriteBack\EpubMetadataWriter::syncFields()];
            else {
                if ($action==='syncEdits') $id=$service->syncManualEdits($uid,$this->catalogueFiltersFromRequest(),$selection['ids'] ?? null);
                elseif ($action === 'previewDirectoryChange') {
                    $field = (string)($selection['field'] ?? '');
                    $books = \OCP\Server::get(\OCA\Library\Service\DirectoryChangeBooks::class)->revisions($uid, $field, $id);
                    $id = $service->create($uid, [], ['fields'=>[$field], 'ids'=>array_keys($books)]);
                }
                elseif ($action === 'previewSubjectEdits') {
                    $ids = \OCP\Server::get(\OCA\Library\Service\CurationJobService::class)->appliedSubjectItems($uid, $id);
                    $id = $service->previewSubjectEdits($uid, $ids);
                }
                elseif ($action==='chooseCredits') $service->chooseCredits($uid,$id,$selection);
                elseif ($action==='chooseFields') $service->chooseFields($uid,$id,$selection);
                elseif ($action==='preview') $id=$service->create($uid,$this->catalogueFiltersFromRequest(),$selection);
                elseif ($action==='recheck') $id=$service->reviewChanged($uid,$id);
                elseif ($action==='approve' && $conflicts) throw new \DomainException('select_individual_destinations');
                elseif ($action!=='show') $service->command($uid,$id,$action,$destinations);
                $result=$service->detail($uid,$id,$page,$status,$focusItem);
            }
            return new JSONResponse($result,200,['Cache-Control'=>'private, no-store']);
        } catch (\OutOfBoundsException) { return new JSONResponse([],404); }
        catch (\DomainException|\InvalidArgumentException $e) { return new JSONResponse(['error'=>$e->getMessage()],409); }
        catch (\OCP\Lock\LockedException) { return new JSONResponse(['error'=>'worker_busy'],409); }
    }

    private function catalogueFiltersFromRequest(): array {
        $scope = (string)$this->request->getParam('searchScope', '');
        $statistic = $this->request->getParam('statistic', '');
        return [
            'share' => trim((string)$this->request->getParam('share', '')),
            'sharedFolder' => trim((string)$this->request->getParam('sharedFolder', '')),
            'q' => trim((string)$this->request->getParam('q', '')),
            'statistic' => $statistic === '' ? '' : \OCA\Library\Service\LibraryStatisticsFilter::requestValue($statistic),
            'searchScope' => in_array($scope, \OCA\Library\Service\CatalogueSearch::SCOPES, true)
                && trim((string)$this->request->getParam('q', '')) !== '' ? $scope : '',
            'view' => trim((string)$this->request->getParam('view', 'compact')),
            'type' => trim((string)$this->request->getParam('type', '')),
            'publisher' => trim((string)$this->request->getParam('publisher', '')),
            'publication' => trim((string)$this->request->getParam('publication', '')),
            'year' => trim((string)$this->request->getParam('year', '')),
            'language' => trim((string)$this->request->getParam('language', '')),
            'creator' => trim((string)$this->request->getParam('creator', '')),
            'authorId' => trim((string)$this->request->getParam('authorId', '')),
            'seriesId' => trim((string)$this->request->getParam('seriesId', '')),
            'genreId' => trim((string)$this->request->getParam('genreId', '')),
            'format' => trim((string)$this->request->getParam('format', '')),
            'tag' => trim((string)$this->request->getParam('tag', '')),
            'shelf' => trim((string)$this->request->getParam('shelf', '')),
            'folder' => trim((string)$this->request->getParam('folder', '')),
            'status' => $this->normalizeScalarFilter($this->request->getParam('status', '')),
            'ocrQuality' => $this->request->getParam('ocrQuality', ''),
            'ocrDispatch' => $this->request->getParam('ocrDispatch', ''),
            'workflowStatus' => trim((string)$this->request->getParam('workflowStatus', '')),
            'subject' => \OCA\Library\Service\SubjectTopics::label($this->request->getParam('subject', ''), multiline: true),
            'subjectFilters' => $this->subjectFiltersFromRequest(),
            'rules' => \OCA\Library\Service\CatalogueRules::normalize($this->request->getParam('rules', '')),
            'presence' => \OCA\Library\Service\ValuePresence::normalize($this->request->getParam('presence', '')),
            'classification' => trim((string)$this->request->getParam('classification', '')),
            'manuallyEdited' => $this->request->getParam('manuallyEdited') === '1' ? '1' : '',
            'scannerConflicts' => $this->normalizeReviewFilter('scannerConflicts', $this->request->getParam('scannerConflicts', '')),
            'starred' => trim((string)$this->request->getParam('starred', '')),
            'recentlyOpened' => trim((string)$this->request->getParam('recentlyOpened', '')),
            'markedForDeletion' => $this->normalizeReviewFilter('markedForDeletion', $this->request->getParam('markedForDeletion', '')),
            'needsMetadata' => $this->normalizeReviewFilter('needsMetadata', $this->request->getParam('needsMetadata', '')),
            'coverReview' => $this->normalizeReviewFilter('coverReview', $this->request->getParam('coverReview', '')),
            'noCreator' => $this->normalizeReviewFilter('noCreator', $this->request->getParam('noCreator', '')),
            'noPublication' => $this->normalizeReviewFilter('noPublication', $this->request->getParam('noPublication', '')),
            'noDate' => $this->normalizeReviewFilter('noDate', $this->request->getParam('noDate', '')),
            'titleFromFilename' => $this->normalizeReviewFilter('titleFromFilename', $this->request->getParam('titleFromFilename', '')),
            'noDescription' => $this->normalizeReviewFilter('noDescription', $this->request->getParam('noDescription', '')),
            'unsupportedContainer' => $this->normalizeReviewFilter('unsupportedContainer', $this->request->getParam('unsupportedContainer', '')),
            'weakMetadata' => $this->normalizeReviewFilter('weakMetadata', $this->request->getParam('weakMetadata', '')),
            'unreviewedImports' => $this->normalizeReviewFilter('unreviewedImports', $this->request->getParam('unreviewedImports', '')),
            'sort' => trim((string)$this->request->getParam('sort', '')),
        ];
    }

    private function subjectFiltersFromRequest(): string {
        $labels = \OCA\Library\Service\SubjectTopics::filters(['subjectFilters' => $this->request->getParam('subjectFilters', '')]);
        return $labels === [] ? '' : json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function buildHomeState(string $userId): array {
        $activeFilters = $this->catalogueFiltersFromRequest();
        $received = $this->sharedShelves($userId);
        $rows = $userId !== '' ? $this->itemService->homeRows($userId, 12) : ['continueReading' => [], 'recentlyOpened' => [], 'recentlyAdded' => []];
        if ($received !== []) {
            $opened = $this->shared->query($userId, $this->sharedGrants($userId),
                ['recentlyOpened' => '1', 'sort' => 'lastOpened'], ['limit' => 12], false)['items'];
            $recent = array_merge($rows['recentlyOpened'], $opened);
            usort($recent, static fn(array $a, array $b): int => [$b['lastOpenedAt'] ?? 0, $b['id']] <=> [$a['lastOpenedAt'] ?? 0, $a['id']]);
            $rows['recentlyOpened'] = array_slice($recent, 0, 12);
        }
        $allItems = array_values(array_filter(array_merge($rows['recentlyOpened'], $rows['recentlyAdded'], $rows['continueReading']),
            static fn(array $item): bool => empty($item['shared'])));
        $tags = $this->fileTagService->tagsForItems($allItems);
        $enrichedById = [];
        foreach ($this->enrichItemsForVue($userId, $allItems, $tags, false) as $item) {
            $enrichedById[(int)$item['id']] = $item;
        }
        $enrichRow = static fn (array $row): array => array_values(array_map(
            static fn (array $item): array => !empty($item['shared']) ? $item :
                $enrichedById[(int)$item['id']] + array_intersect_key($item, ['readingActivity' => true]),
            $row,
        ));
        $catalogueRootUrl = $this->urlGenerator->linkToRoute('library.page.index');
        $roots = $this->rootService->listRoots($userId);
        return [
            'surface' => 'home',
            'savedCollections' => $userId === '' ? [] : $this->savedCollectionsPending($userId),
            'language' => $this->l10nFactory->findLanguage(Application::APP_ID),
            'direction' => $this->l10nFactory->getLanguageDirection($this->l10nFactory->findLanguage(Application::APP_ID)),
            'items' => [],
            'activeFilters' => $activeFilters,
            'cataloguePagination' => ['page' => 1, 'limit' => 0, 'total' => 0, 'visible' => 0, 'from' => 0, 'to' => 0, 'previousUrl' => '', 'nextUrl' => ''],
            'homeRows' => [
                'continueReading' => $enrichRow($rows['continueReading']),
                'recentlyOpened' => $enrichRow($rows['recentlyOpened']),
                'recentlyAdded' => $enrichRow($rows['recentlyAdded']),
            ],
            'homeShelves' => $received, 'sharedShelfCount' => count($received),
            'needsAttention' => [
                'count' => null,
                'url' => $catalogueRootUrl . '?needsMetadata=1',
            ],
            'rootCount' => count($roots),
            'enabledRootCount' => count(array_filter($roots, static fn (array $root): bool => (bool)($root['enabled'] ?? false))),
            'catalogueRootUrl' => $catalogueRootUrl,
            'homeUrl' => $catalogueRootUrl . '?home=1',
            'shelvesUrl' => $catalogueRootUrl . '?shelves=1',
            'reviewUrl' => $catalogueRootUrl . '?scannerConflicts=1',
            'settingsUrl' => $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']),
            'itemSidebarUrlTemplate' => str_replace('2147483647', '__ITEM_ID__', $this->urlGenerator->linkToRoute('library.item_page.sidebar', ['itemId' => '2147483647'])),
        ];
    }

    private function buildShelvesState(string $userId): array {
        $activeFilters = $this->catalogueFiltersFromRequest();
        $catalogueRootUrl = $this->urlGenerator->linkToRoute('library.page.index');
        $roots = $userId !== '' ? $this->rootService->listEnabledRoots($userId) : [];
        $snapshot = $this->shelfCounts?->read($userId, $roots) ?? ['counts' => [], 'pending' => $roots !== []];
        $shelfTree = array_map(static function (array $root) use ($catalogueRootUrl, $snapshot): array {
            $path = (string)$root['path'];
            $count = $snapshot['counts'][$root['id']] ?? null;
            return ['id' => 'root-' . $root['id'], 'rootId' => (int)$root['id'], 'label' => (string)($root['label'] ?? $path),
                'path' => $path, 'itemCount' => $count['itemCount'] ?? null, 'hasChildren' => $count['hasChildren'] ?? null,
                'url' => $catalogueRootUrl . '?' . http_build_query(['folder' => $path])];
        }, $roots);
        $language = $this->l10nFactory->findLanguage(Application::APP_ID);

        return [
            'surface' => 'shelves',
            'language' => $language,
            'direction' => $this->l10nFactory->getLanguageDirection($language),
            'items' => [],
            'activeFilters' => $activeFilters,
            'cataloguePagination' => ['page' => 1, 'limit' => 0, 'total' => 0, 'visible' => 0, 'from' => 0, 'to' => 0, 'previousUrl' => '', 'nextUrl' => ''],
            'shelfSummaries' => [],
            'shelfTree' => [...$shelfTree, ...$this->sharedShelves($userId)],
            'sharedShelfCount' => count($this->sharedGrants($userId)), 'rootCount' => count($roots), 'enabledRootCount' => count($roots),
            'shelfCountsPending' => $snapshot['pending'],
            'shelfChildrenUrl' => $this->urlGenerator->linkToRoute('library.page.shelfChildren'),
            'catalogueRootUrl' => $catalogueRootUrl,
            'homeUrl' => $catalogueRootUrl . '?home=1',
            'shelvesUrl' => $catalogueRootUrl . '?shelves=1',
            'reviewUrl' => $catalogueRootUrl . '?scannerConflicts=1',
            'settingsUrl' => $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']),
            'itemSidebarUrlTemplate' => str_replace('2147483647', '__ITEM_ID__', $this->urlGenerator->linkToRoute('library.item_page.sidebar', ['itemId' => '2147483647'])),
        ];
    }

    private function buildCatalogueState(string $userId, array $filterOverrides = [], array $pageContext = [], string $surface = 'catalogue_api'): array {
        $totalStarted = $this->clock->now();
        $durations = ['catalogue_query_ms' => 0, 'tag_enrichment_ms' => 0, 'auxiliary_ms' => 0, 'projection_ms' => 0];
        $this->invalidReviewKeys = ReviewQueryPolicy::invalidKeysFromRequestUri($this->request->getRequestUri());
        $batchCoverRefreshRequested = (string)$this->request->getParam('coverRefresh', '0') === '1';
        $coverRefreshItemIds = [];
        if ($batchCoverRefreshRequested && $userId !== '') {
            try {
                $coverRefreshItemIds = $this->fileIndexService->coverRefreshItemIds(
                    $userId,
                    $this->request->getParam('coverRefreshItemIds', null),
                );
            } catch (\OCA\Library\Exception\BatchLimitExceededException) {
                $coverRefreshItemIds = [];
            }
        }
        $activeFilters = $this->catalogueFiltersFromRequest();
        foreach ($filterOverrides as $key => $value) {
            $activeFilters[$key] = isset(ReviewQueryPolicy::FILTER_VALUES[$key])
                ? $this->normalizeReviewFilter($key, $value)
                : trim((string)$value);
        }
        $defaultSort = $activeFilters['q'] === '' ? 'title' : 'relevance';
        if (!in_array($activeFilters['sort'], ['title', 'relevance', 'recent', 'publicationDate', 'publication', 'publicationIssue', 'lastOpened', 'format', 'workflowStatus'], true)
            || ($activeFilters['sort'] === 'relevance' && $activeFilters['q'] === '')) {
            $activeFilters['sort'] = $defaultSort;
        }
        if (!in_array($activeFilters['view'], ['compact', 'gallery', 'list', 'shelf'], true)) {
            $activeFilters['view'] = 'compact';
        }
        if ($activeFilters['tag'] !== '') {
            $activeFilters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($activeFilters['tag']);
        }
        $pagination = $this->buildPagination(
            (int)$this->request->getParam('page', 1),
            (int)$this->request->getParam('limit', 100),
        );
        $pagination['cursor'] = (string)$this->request->getParam('cursor', '');
        $pagination['deferTotal'] = true;
        $phaseStarted = $this->clock->now();
        $roots = $this->rootService->listRoots($userId);
        $durations['auxiliary_ms'] += $this->clock->elapsedMs($phaseStarted);
        $phaseStarted = $this->clock->now();
        $fastCatalogueApi = $surface === 'catalogue_api' && (string)$this->request->getParam('hydrate', '0') !== '1';
        // The issue contents already summarize this publication. Avoid loading
        // catalogue-wide discovery rankings and sidebar counts on its critical path.
        $leanHydration = $surface === 'publication'
            || ($surface === 'catalogue_api' && (string)$this->request->getParam('hydrate', '0') === '1');
        $includeFacets = $surface !== 'index' && !$fastCatalogueApi && !$leanHydration;
        $sharedCatalogue = $this->usesSharedCatalogue($userId, $activeFilters);
        $unfiltered = array_filter(array_diff_key($activeFilters, ['sort' => true, 'view' => true]),
            static fn ($value): bool => $value !== '') === [];
        if ($fastCatalogueApi && !$sharedCatalogue && $unfiltered && $this->request->getParam('includeTotal') === '1') {
            $pagination['deferTotal'] = false;
        }
        $sharedShelves = $this->sharedShelves($userId);
        $activeShare = null;
        if ($sharedCatalogue) {
            $catalogue = $this->shared->query($userId, $this->sharedGrants($userId), $activeFilters, $pagination);
            foreach ($sharedShelves as $shelf) {
                if ((string)$shelf['grant'] === $activeFilters['share']) $activeShare = $shelf;
            }
        } else {
            $catalogue = $userId !== '' ? $this->itemService->queryCatalogue($userId, $activeFilters, $pagination, $includeFacets) : [
            'items' => [],
            'total' => 0,
            'hasNext' => false,
            'facets' => ['publicationTypes' => [], 'publishers' => [], 'shelves' => [], 'formats' => [], 'scanStatuses' => ['indexed', 'metadata_error', 'missing'], 'workflowStatuses' => [], 'subjects' => [], 'classifications' => [], 'publications' => [], 'publicationSummaries' => [], 'publicationYears' => [], 'creators' => []],
        ];
        }
        $durations['catalogue_query_ms'] = $this->clock->elapsedMs($phaseStarted);
        if ($leanHydration && !$sharedCatalogue) $catalogue['facets'] = $this->itemService->catalogueAuxiliaryFacets($userId, $activeFilters);
        $initialBrowse = $surface === 'index' && !$sharedCatalogue && $unfiltered;
        if ($initialBrowse) {
            $labels = array_map(static fn (array $root): string => (string)($root['label'] ?: $root['path']), $roots);
            $shelves = array_values(array_unique($labels));
            sort($shelves, SORT_NATURAL | SORT_FLAG_CASE);
            $catalogue['facets']['shelves'] = $shelves;
            $catalogue['facets']['formats'] = $this->itemService->catalogueBrowseFormats($userId);
            $catalogue['facets']['publicationTypes'] = ItemMetadata::PUBLICATION_TYPES;
            $catalogue['facets']['workflowStatuses'] = array_values(array_filter(ItemMetadata::WORKFLOW_STATUSES));
        }
        $items = $catalogue['items'];
        unset($pagination['deferTotal']);
        $pagination['total'] = $catalogue['total'];
        $pagination['totalPending'] = !$sharedCatalogue && $pagination['total'] === null;
        $pagination['visible'] = count($items);
        $pagination['from'] = $items === [] ? 0 : (($pagination['page'] - 1) * $pagination['limit']) + 1;
        $pagination['to'] = $pagination['from'] === 0 ? 0 : $pagination['from'] + $pagination['visible'] - 1;
        $pagination['previousUrl'] = ($sharedCatalogue ? !empty($catalogue['previousCursor']) : $pagination['page'] > 1) ? $this->paginationUrl($activeFilters, $pagination, $pagination['page'] - 1, $catalogue['previousCursor'] ?? '') : '';
        $pagination['nextUrl'] = ($pagination['total'] === null ? ($catalogue['hasNext'] ?? false) : $pagination['to'] < $pagination['total']) ? $this->paginationUrl($activeFilters, $pagination, $pagination['page'] + 1, $catalogue['nextCursor'] ?? '') : '';
        if ($activeFilters['q'] !== '') {
            $extra = $catalogue['readableLookAhead'] ?? (!$sharedCatalogue && ($catalogue['hasNext'] ?? false));
            $verified = max($pagination['total'] ?? 0, $pagination['visible'] + (int)$extra);
            if ($verified >= CatalogueQueryService::SEARCH_COUNT_LIMIT) {
                $pagination['total'] = null;
                $pagination['totalLowerBound'] = CatalogueQueryService::SEARCH_COUNT_LIMIT;
                $pagination['totalPending'] = false;
            }
        }


        $phaseStarted = $this->clock->now();
        $ownedItems = array_values(array_filter($items, static fn(array $item): bool => empty($item['shared'])));
        $fileTagsByFileId = $this->fileTagService->tagsForItems($ownedItems);
        $durations['tag_enrichment_ms'] = $this->clock->elapsedMs($phaseStarted);
        $metadataReviewProjection = ($activeFilters['scannerConflicts'] ?? '') === '1'
            || ($activeFilters['weakMetadata'] ?? '') === 'filename';
        $phaseStarted = $this->clock->now();
        $ownedItems = array_column($this->enrichItemsForVue(
            $userId, $ownedItems, $fileTagsByFileId, $metadataReviewProjection, $coverRefreshItemIds,
        ), null, 'id');
        $query = $activeFilters['q'];
        $items = array_map(static function (array $item) use ($ownedItems, $query, $activeFilters): array {
            $projected = !empty($item['shared']) ? $item : $ownedItems[$item['id']];
            if ($query !== '' && !in_array($activeFilters['searchScope'], ['title', 'author'], true)) {
                $projected['searchMatch'] = CatalogueSearch::matchField(
                    $item, $query, $activeFilters['searchScope'] === 'title_description',
                );
                $projected['searchExcerpt'] = CatalogueSearch::matchExcerpt($item, $query, $projected['searchMatch']);
            }
            return $projected;
        }, $items);
        $durations['projection_ms'] = $this->clock->elapsedMs($phaseStarted);

        $phaseStarted = $this->clock->now();
        $smartViewCounts = $userId === '' ? [] : ($surface === 'index' || $fastCatalogueApi || $leanHydration ? [] : $this->itemService->smartViewCounts($userId, false));
        $smartViewCountsPending = $surface === 'index' || $fastCatalogueApi || $leanHydration ? [
            'recently-opened', 'starred', 'to-read', 'reading', 'finished', 'needs-action',
            'needs-metadata', 'scanner-conflicts', 'metadata-errors', 'placeholder-covers',
            'no-creator', 'no-publication', 'missing-date', 'title-from-filename',
            'weak-filename-metadata', 'no-description', 'unsupported-containers', 'unreviewed-imports', 'to-delete',
        ] : ['scanner-conflicts'];
        $savedCollections = $userId === '' ? [] : ($surface === 'index' || $fastCatalogueApi || $leanHydration
            ? $this->savedCollectionsPending($userId)
            : $this->savedCollectionsWithCounts($userId, false));
        $durations['auxiliary_ms'] += $this->clock->elapsedMs($phaseStarted);
        $catalogueRootUrl = $this->urlGenerator->linkToRoute('library.page.index');
        $language = $this->l10nFactory->findLanguage(Application::APP_ID);
        $direction = $this->l10nFactory->getLanguageDirection($language);
        $state = [
            'surface' => $surface,
            'sharedCatalogue' => $sharedCatalogue,
            'sharedShelfCount' => count($sharedShelves),
            'sharedShelves' => $sharedShelves,
            'activeShare' => $activeShare,
            'shelfChildrenUrl' => $this->urlGenerator->linkToRoute('library.page.shelfChildren'),
            'shareUnavailable' => $activeFilters['share'] !== '' && $activeShare === null,
            'permissionWindow' => $catalogue['permissionWindow'] ?? false,
            'facetsDeferred' => $fastCatalogueApi && !$sharedCatalogue,
            'catalogueFacetsReady' => $initialBrowse,
            'publicationIssueContext' => null,
            ...$pageContext,
            'language' => $language,
            'direction' => $direction,
            'items' => $items,
            'scannerConflictCount' => array_sum(array_map(static fn (array $item): int => (int)($item['scannerConflictCount'] ?? 0), $items)),
            'shelves' => $catalogue['facets']['shelves'],
            'formats' => $catalogue['facets']['formats'],
            'publicationTypes' => $catalogue['facets']['publicationTypes'],
            // Publisher choices are fetched on demand. Keep the active exact
            // filter in activeFilters without serializing the full facet.
            'publishers' => [],
            'publications' => $catalogue['facets']['publications'],
            'publicationSummaries' => array_map(function (array $summary): array {
                $summary['publicationLandingUrl'] = $this->urlGenerator->linkToRoute('library.page.publication', ['publication' => (string)($summary['publication'] ?? '')]);
                return $summary;
            }, $catalogue['facets']['publicationSummaries']),
            'publicationYears' => $catalogue['facets']['publicationYears'],
            'publicationYearLandingUrls' => array_reduce($catalogue['facets']['publicationYears'], function (array $carry, string $year): array {
                $carry[$year] = $this->urlGenerator->linkToRoute('library.page.year', ['year' => $year]);
                return $carry;
            }, []),
            // Creator matches and navigation are served by creatorSuggestionsUrl.
            // Keep these legacy state keys empty so catalogue responses never
            // serialize the high-cardinality facet or a URL map for every creator.
            'creators' => [],
            'creatorLandingUrls' => [],
            'scanStatuses' => $catalogue['facets']['scanStatuses'],
            'workflowStatuses' => $catalogue['facets']['workflowStatuses'],
            // Subject matches are loaded from the normalized facet index on demand.
            'subjects' => [],
            // High-cardinality classifications are fetched from the normalized facet index on demand.
            'classifications' => [],
            'cataloguePagination' => $pagination,
            'activeFilters' => $activeFilters,
            'rootCount' => count($roots),
            'enabledRootCount' => count(array_filter($roots, static fn (array $root): bool => (bool)($root['enabled'] ?? false))),
            'folderTrail' => $activeShare ? $this->shared->folderTrail($activeShare,
                \OCA\Library\Service\SharedCatalogue::relativeFolder($activeFilters['sharedFolder']) ?? '')
                : $this->folderTrail($activeFilters['folder'], $roots, $catalogueRootUrl),
            'catalogueRootUrl' => $catalogueRootUrl,
            'homeUrl' => $catalogueRootUrl . '?home=1',
            'shelvesUrl' => $catalogueRootUrl . '?shelves=1',
            'reviewUrl' => $catalogueRootUrl . '?scannerConflicts=1',
            'settingsUrl' => $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']),
            'metadataExportUrl' => $this->urlGenerator->linkToRoute('library.export.metadata'),
            'metadataSidecarManifestUrl' => $this->urlGenerator->linkToRoute('library.export.sidecarManifest'),
            'metadataSidecarBundleUrl' => $this->urlGenerator->linkToRoute('library.export.sidecarBundle'),
            'catalogueEndpointUrl' => $this->urlGenerator->linkToRoute('library.page.catalogue'),
            'filingItemStatusUrl' => $this->urlGenerator->linkToRoute('library.filing.action', ['command' => 'itemStatus']),
            'publicationSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.publicationSuggestions'),
            'creatorSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.creatorSuggestions'),
            'publisherSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.publisherSuggestions'),
            'subjectSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.subjectSuggestions'),
            'classificationSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.classificationSuggestions'),
            'tagSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.tagSuggestions'),
            'folderSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.folderSuggestions'),
            'yearSuggestionsUrl' => $this->urlGenerator->linkToRoute('library.page.yearSuggestions'),
            'itemSidebarUrlTemplate' => str_replace('2147483647', '__ITEM_ID__', $this->urlGenerator->linkToRoute('library.item_page.sidebar', ['itemId' => '2147483647'])),
            'batchTagUrl' => $this->urlGenerator->linkToRoute('library.tag.batchassign'),
            'batchTagRemoveUrl' => $this->urlGenerator->linkToRoute('library.tag.batchremove'),
            'batchMetadataResetUrl' => $this->urlGenerator->linkToRoute('library.item.batchresetfilteredfields'),
            'batchMetadataEditPreviewUrl' => $this->urlGenerator->linkToRoute('library.item.batchpreviewmetadataedit'),
            'batchCoverRefreshUrl' => $this->urlGenerator->linkToRoute('library.cover.batchrefresh'),
            'batchCoverRefreshRequested' => $batchCoverRefreshRequested,
            'scannerConflictReviewUrl' => $catalogueRootUrl . '?scannerConflicts=1',
            'metadataErrorsUrl' => $this->urlGenerator->linkToRoute('library.health.metadataErrors'),
            'metadataErrorsTsvUrl' => $this->urlGenerator->linkToRoute('library.health.metadataErrorsTsv'),
            'coverProbeUrl' => $this->urlGenerator->linkToRoute('library.health.coverProbe'),
            'importHealthSummaryUrl' => $this->urlGenerator->linkToRoute('library.health.importSummary'),
            'smartViewCounts' => $smartViewCounts,
            'smartViewCountsPending' => $smartViewCountsPending,
            'savedCollections' => $savedCollections,
            'savedCollectionSaveUrl' => $this->urlGenerator->linkToRoute('library.saved_collection.save'),
            'savedCollectionDeleteBaseUrl' => $this->urlGenerator->linkToRoute('library.saved_collection.delete', ['collectionId' => '__COLLECTION_ID__']),
            'importHealthSummary' => [],
        ];
        $durations['total_ms'] = $this->clock->elapsedMs($totalStarted);
        $context = ['event_schema' => 1, 'surface' => in_array($surface, ['index', 'catalogue_api', 'publication', 'year', 'creator'], true) ? $surface : 'catalogue_api',
            ...$durations, 'items_returned' => count($items), 'total_items' => $catalogue['total'],
            'page' => $pagination['page'], 'limit' => $pagination['limit'],
            'active_filter_count' => count(array_filter($activeFilters, static fn ($value, $key): bool => $key !== 'taggedFileIds' && trim((string)$value) !== '' && !($key === 'sort' && $value === 'title') && !($key === 'view' && $value === 'compact'), ARRAY_FILTER_USE_BOTH)),
            'has_text_search' => $activeFilters['q'] !== '', 'scanner_conflict_projection' => $metadataReviewProjection];
        try {
            if ($durations['total_ms'] >= 500) { $this->logger->warning('library.catalogue.slow', $context); }
            else { $this->logger->debug('library.catalogue.built', $context); }
        } catch (Throwable) {
            // Operational logging must not break catalogue requests.
        }
        return $state;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function savedCollectionsWithCounts(string $userId, bool $includeScannerConflicts = true): array {
        return array_map(function (array $collection) use ($userId, $includeScannerConflicts): array {
            $filters = (array)($collection['filters'] ?? []);
            if (!$includeScannerConflicts && \OCA\Library\Service\ValuePresence::scannerMode($filters) !== '') {
                $collection['count'] = null;
                $collection['countPending'] = true;
                return $collection;
            }
            $collection['count'] = $this->itemService->countCatalogue($userId, $filters);
            return $collection;
        }, $this->savedCollectionService->listCollections($userId));
    }

    /** @return list<array{label:string,url:string}> */
    private function folderTrail(string $folder, array $roots, string $catalogueUrl): array {
        $folder = str_replace('\\', '/', $folder);
        $folder = $folder === '/' ? '/' : rtrim($folder, '/');
        if ($folder === '') return [];

        $shelf = null;
        foreach ($roots as $root) {
            $path = (string)$root['path'];
            if ($folder !== $path && !str_starts_with($folder, rtrim($path, '/') . '/')) continue;
            if ($shelf === null || strlen($path) > strlen($shelf['path'])) $shelf = $root;
        }

        $path = $shelf['path'] ?? $folder;
        $name = $path === '/' ? $path : basename($path);
        $trail = [['label' => $shelf['label'] ?? $name, 'url' => $catalogueUrl . '?' . http_build_query(['folder' => $path])]];
        $relative = ltrim(substr($folder, strlen($path)), '/');
        if ($relative === '') return $trail;
        foreach (explode('/', $relative) as $segment) {
            $path = rtrim($path, '/') . '/' . $segment;
            $trail[] = ['label' => $segment, 'url' => $catalogueUrl . '?' . http_build_query(['folder' => $path])];
        }
        return $trail;
    }

    /** @return array<int, array<string, mixed>> */
    private function savedCollectionsPending(string $userId): array {
        return array_map(static function (array $collection): array {
            $collection['count'] = null;
            $collection['countPending'] = true;
            return $collection;
        }, $this->savedCollectionService->listCollections($userId));
    }

    private function enrichPublicationIssueContextForVue(array $context): array {
        foreach (($context['issueGroups'] ?? []) as $groupIndex => $group) {
            foreach (($group['items'] ?? []) as $itemIndex => $issue) {
                $context['issueGroups'][$groupIndex]['items'][$itemIndex]['detailsUrl'] = $this->urlGenerator->linkToRoute('library.page.index') . '?details=' . (int)($issue['itemId'] ?? 0);
            }
        }
        foreach (($context['unknownIssueItems'] ?? []) as $itemIndex => $issue) {
            $context['unknownIssueItems'][$itemIndex]['detailsUrl'] = $this->urlGenerator->linkToRoute('library.page.index') . '?details=' . (int)($issue['itemId'] ?? 0);
        }
        return $context;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<int, array<int, array{id:int,name:string}>> $fileTagsByFileId
     * @return array<int, array<string, mixed>>
     */
    private function enrichItemsForVue(string $userId, array $items, array $fileTagsByFileId, bool $scannerConflictProjection, array $coverRefreshItemIds = []): array {
        $portable = $this->browserPolicy?->enabled();
        $coverRefreshItemIdSet = array_fill_keys($coverRefreshItemIds, true);
        return array_map(function (array $item) use ($fileTagsByFileId, $userId, $scannerConflictProjection, $coverRefreshItemIdSet, $portable): array {
            $itemId = (string)$item['id'];
            $fileId = (int)$item['fileId'];
            $item['starUrl'] = $this->urlGenerator->linkToRoute('library.item.star', ['itemId' => $itemId]);
            $item['coverUrl'] = $this->urlGenerator->linkToRoute('library.cover.show', [
                'itemId' => $itemId,
                'v' => $item['coverCacheRevision'] ?? '',
                'portable' => $portable && strtolower($item['extension'] ?? '')==='pdf' ? '1' : null,
                'refresh' => isset($coverRefreshItemIdSet[(int)$itemId]) ? '1' : null,
            ]);
            $item['detailsUrl'] = $this->urlGenerator->linkToRoute('library.page.index') . '?details=' . $itemId;
            $item['openUrl'] = $this->urlGenerator->linkToRoute('library.item.open', ['itemId' => $itemId]);
            $item['recordOpenUrl'] = $this->urlGenerator->linkToRoute('library.item.recordOpen', ['itemId' => $itemId]);
            $item['resetFieldUrl'] = $this->urlGenerator->linkToRoute('library.item.resetfield', ['itemId' => $itemId]);
            $item['filesUrl'] = $this->readerProvider->getShowInFilesUrl($fileId, (string)($item['cachedPath'] ?? ''));
            $item['downloadUrl'] = $this->readerProvider->getDownloadUrl($userId, (string)($item['cachedPath'] ?? ''));
            $item['nextcloudTags'] = $fileTagsByFileId[$fileId] ?? [];
            return $this->projectCatalogueItem($item, $scannerConflictProjection);
        }, $items);
    }

    private function projectCatalogueItem(array $item, bool $scannerConflictProjection): array {
        $keys = self::CATALOGUE_ITEM_KEYS;
        if ($scannerConflictProjection) {
            $keys = [...$keys, ...self::SCANNER_CONFLICT_ITEM_EXTRA_KEYS];
        }
        return array_intersect_key($item, array_flip($keys));
    }

    private ?array $grants = null;

    private function sharedGrants(string $userId): array {
        return $this->grants ??= $this->shared?->grants($userId) ?? [];
    }

    private function sharedShelves(string $userId): array {
        return $this->shared?->shelves($this->sharedGrants($userId)) ?? [];
    }

    private function usesSharedCatalogue(string $userId, array $filters): bool {
        if ($this->shared === null || $userId === '') return false;
        if ($filters['share'] !== '') return true;
        // An owned folder breadcrumb is scoped to the owner's Files namespace.
        return $filters['folder'] === '' && $filters['status'] !== 'missing'
            && \OCA\Library\Service\SharedCatalogue::canIncludeShared($filters)
            && $this->sharedGrants($userId) !== [];
    }

    private function normalizeReviewFilter(string $key, mixed $value): string {
        return ReviewQueryPolicy::normalizeReviewValue($key, $value, $this->invalidReviewKeys);
    }

    private function normalizeScalarFilter(mixed $value): string {
        return ReviewQueryPolicy::normalizeStatus($value, $this->invalidReviewKeys);
    }

    /**
     * @return array{page:int,limit:int,total:int,visible:int,from:int,to:int,previousUrl:string,nextUrl:string}
     */
    private function buildPagination(int $page, int $limit): array {
        $limit = max(1, min(500, $limit));
        return [
            'page' => max(1, $page),
            'limit' => $limit,
            'total' => 0,
            'visible' => 0,
            'from' => 0,
            'to' => 0,
            'previousUrl' => '',
            'nextUrl' => '',
        ];
    }

    /**
     * @param array{q:string,view:string,type:string,publisher:string,publication:string,year:string,creator:string,tag:string,shelf:string,format:string,status:string,workflowStatus:string,subject:string,classification:string,scannerConflicts:string,starred:string,recentlyOpened:string,needsMetadata:string,coverReview:string,noCreator:string,noPublication:string,weakMetadata:string,unreviewedImports:string,sort:string} $activeFilters
     * @param array{limit:int} $pagination
     */
    private function paginationUrl(array $activeFilters, array $pagination, int $page, string $cursor = ''): string {
        $query = [];
        foreach (['q', 'share', 'sharedFolder', 'searchScope', 'view', 'type', 'publisher', 'publication', 'year', 'language', 'creator', 'authorId', 'seriesId', 'genreId', 'format', 'tag', 'shelf', 'folder', 'status', 'ocrQuality', 'ocrDispatch', 'workflowStatus', 'subject', 'subjectFilters', 'rules', 'presence', 'classification', 'manuallyEdited', 'scannerConflicts', 'starred', 'recentlyOpened', 'markedForDeletion', 'needsMetadata', 'coverReview', 'noCreator', 'noPublication', 'noDate', 'titleFromFilename', 'noDescription', 'unsupportedContainer', 'weakMetadata', 'unreviewedImports', 'statistic', 'sort'] as $param) {
            $value = trim((string)($activeFilters[$param] ?? ''));
            if ($value !== '' && !($param === 'sort' && $value === ($activeFilters['q'] === '' ? 'title' : 'relevance')) && !($param === 'view' && $value === 'compact')) {
                $query[$param] = $value;
            }
        }
        $query['limit'] = (string)$pagination['limit'];
        $query['page'] = (string)max(1, $page);
        if ($cursor !== '') $query['cursor'] = $cursor;
        return '?' . http_build_query($query);
    }

}
