<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\AppInfo\Application;
use OCA\Library\Presentation\BookDetailsUrl;
use OCA\Library\Presentation\MetadataStatus;
use OCA\Library\Reader\DefaultNextcloudFileProvider;
use OCA\Library\Service\FileCommentService;
use OCA\Library\Service\FileTagService;
use OCA\Library\Service\ItemService;
use OCA\Library\Service\MetadataBatchService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;

final class ItemPageController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ItemService $itemService,
        private FileTagService $fileTagService,
        private FileCommentService $fileCommentService,
        private DefaultNextcloudFileProvider $readerProvider,
        private IUserSession $userSession,
        private IURLGenerator $urlGenerator,
        private ?IL10N $l10n = null,
        private ?IFactory $l10nFactory = null,
        private ?MetadataBatchService $lookup = null,
        private ?\OCA\Library\Reader\ReadingActivity $readingActivity = null,
        private ?\OCA\Library\Service\BrowserPdfCover $browserPolicy = null,
        private ?\OCA\Library\Service\FileSyncRuns $fileSync = null,
        private ?\OCA\Library\Service\ProviderFileQueue $providerFiles = null,
        private ?\OCA\Library\Service\BookAccessService $bookAccess = null,
        private ?\OCA\Library\Service\ComicVineReference $comicVine = null,
        private ?\OCP\IDBConnection $syncDb = null,
        private ?\OCA\Library\Service\SubjectTopics $subjectTopics = null,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function sidebar(string $itemId): JSONResponse {
        $canonicalItemId = $this->canonicalSidebarItemId($itemId);
        $user = $this->userSession->getUser();
        if ($user === null || $canonicalItemId === null) {
            return $this->sidebarNotFoundResponse();
        }
        $item = $this->itemService->findItem($user->getUID(), $canonicalItemId);
        if ($item === null) {
            return $this->sidebarNotFoundResponse();
        }
        $id = (string)$item['id'];
        $fileId = (int)$item['fileId'];
        $item['shelfSyncMode'] = $this->syncDb ? (\OCA\Library\Service\ManagedShelfEvents::savePolicy($this->syncDb, $user->getUID(), (int)$id)['sync_mode'] ?? null) : null;
        $item['readingActivities'] = $this->readingActivity?->readersForItem($user->getUID(), (int)$id, 0, (string)$item['extension']) ?? [];
        $item['readingActivity'] = $item['readingActivities'][0] ?? null;
        $item['reviewRevision'] = \OCA\Library\Service\CurationInboxService::revision($item);
        $item['hasManualCover'] = trim((string)($item['coverOverrideData'] ?? '')) !== '';
        $item['coverUrl'] = $this->urlGenerator->linkToRoute('library.cover.show', ['itemId' => $id, 'v' => $item['coverCacheRevision'] ?? '', 'portable'=>($this->browserPolicy?->enabled() && strtolower($item['extension']??'')==='pdf') ? '1' : null]);
        $item['detailsUrl'] = $this->urlGenerator->linkToRoute('library.page.index') . '?details=' . $id;
        $item['updateUrl'] = $this->urlGenerator->linkToRoute('library.item.update', ['itemId' => $id]);
        $item['openUrl'] = $this->urlGenerator->linkToRoute('library.item.open', ['itemId' => $id]);
        $item['recordOpenUrl'] = $this->urlGenerator->linkToRoute('library.item.recordOpen', ['itemId' => $id]);
        $item['filesUrl'] = $this->readerProvider->getShowInFilesUrl($fileId, (string)($item['cachedPath'] ?? ''));
        $item['downloadUrl'] = $this->readerProvider->getDownloadUrl($user->getUID(), (string)($item['cachedPath'] ?? ''));
        return new JSONResponse(['item' => array_intersect_key($item, array_flip([
            'id', 'title', 'subtitle', 'creators', 'authors', 'authorSyncStatus', 'seriesSyncStatus', 'displayCreators', 'canonicalAuthors', 'canonicalSeries', 'canonicalGenres', 'publicationType', 'publication', 'publicationDate', 'series', 'seriesNumber', 'genre',
            'language', 'publisher', 'description', 'subjects', 'classifications', 'personalRating', 'printedIssue', 'coverDateLabel', 'coverDateEnd',
            'extension', 'shelf', 'shelfSyncMode', 'cachedPath', 'fileSize', 'scanStatus', 'scanError', 'workflowStatus', 'starred', 'markedForDeletionAt',
            'identifiers', 'reviewRevision', 'metadataRevision', 'metadataSource', 'fieldSources', 'fieldValues', 'userEdited', 'coverUrl', 'hasManualCover',
            'readingActivities', 'readingActivity', 'detailsUrl', 'updateUrl', 'openUrl', 'recordOpenUrl', 'filesUrl', 'downloadUrl',
        ]))]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function detailsContext(string $itemId): JSONResponse {
        $canonicalItemId = $this->canonicalSidebarItemId($itemId);
        $user = $this->userSession->getUser();
        if ($user === null || $canonicalItemId === null) {
            return $this->sidebarNotFoundResponse();
        }
        $item = $this->itemService->findItem($user->getUID(), $canonicalItemId);
        if ($item === null) {
            return $this->sidebarNotFoundResponse();
        }
        $id = (string)$item['id'];
        $fileId = (int)$item['fileId'];
        $tags = $this->fileTagService->tagsForItems([$item]);
        $currentTags = array_map(function (array $tag) use ($id): array {
            return [
                'id' => (string)$tag['id'],
                'name' => (string)$tag['name'],
                'removeUrl' => $this->urlGenerator->linkToRoute('library.tag.remove', ['itemId' => $id, 'tagId' => (string)$tag['id']]),
            ];
        }, $tags[$fileId] ?? []);
        $comments = $this->fileCommentService->commentsForItems([$item]);
        $actions = [];
        foreach ([
            'coverOverride' => 'library.cover.override', 'coverRevert' => 'library.cover.revert',
            'coverRefresh' => 'library.cover.show', 'star' => 'library.item.star',
            'workflowStatus' => 'library.item.workflowStatus', 'resetField' => 'library.item.resetfield',
            'resetFields' => 'library.item.resetfields', 'forgetMissing' => 'library.item.forgetMissing',
            'tag' => 'library.tag.assign', 'comment' => 'library.comment.add',
        ] as $name => $route) {
            $actions[$name] = $this->urlGenerator->linkToRoute($route, ['itemId' => $id]);
        }
        $fileWrites = [];
        if (in_array(strtolower($item['extension'] ?? ''), ['epub', 'pdf', 'cbz', 'cbr', 'rar'], true) && $this->bookAccess?->find($user->getUID(), (int)$id)) {
            $fileWrites['sync'] = $this->fileSync?->latestForBook($user->getUID(), (int)$id);
            $fileWrites['provider'] = $this->providerFiles?->recent($user->getUID(), (int)$id)[0] ?? null;
        }
        $syncDb=$this->syncDb;
        $policy=$syncDb ? \OCA\Library\Service\ManagedShelfEvents::savePolicy($syncDb,$user->getUID(),(int)$id) : null;
        $comicVineEnabled = $this->comicVine?->enabled() ?? false;
        return new JSONResponse([
            'outcomes' => $syncDb ? \OCP\Server::get(\OCA\Library\Service\EditOutcomePreview::class)->forSelection($user->getUID(),[(int)$id]) : null,
            'shelfSync' => !$policy ? null : ['mode'=>\OCA\Library\Service\ShelfDirection::flow($policy['sync_mode']),'status'=>!\OCA\Library\Service\ShelfDirection::supports($policy['sync_mode'],$policy['extension']) ? 'catalogue_only' : ($syncDb->executeQuery('SELECT status FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=? AND root_id=? AND epoch=?',[$user->getUID(),$id,$policy['id'],$policy['sync_epoch']])->fetchOne() ?: 'pending'),'url'=>$this->urlGenerator->linkToRoute('library.shelfsync.index',['root'=>$policy['id'],'filter'=>'all','after'=>(int)$id-1])],
            'comicVine' => $this->comicVine !== null && \OCA\Library\Service\ComicVineReference::eligible($item)
                ? ['enabled' => $comicVineEnabled,
                    'configured' => $comicVineEnabled && $this->comicVine->configured($user->getUID()),
                    'defaults' => \OCA\Library\Service\ComicVineReference::lookupDefaults($item),
                    'url' => $this->urlGenerator->linkToRoute('library.comic_vine.lookup', ['itemId' => $id]),
                    'settings' => $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']) . '#library-comicvine-key']
                : null,
            'fileWrites' => $fileWrites,
            'subjectPaths' => $this->subjectTopics?->bookPaths($user->getUID(), $item['subjects'] ?? []) ?? [],
            'tags' => $currentTags,
            'tagSuggestions' => $this->unassignedTagSuggestions($this->fileTagService->visibleAssignableTagNames(), $currentTags),
            'comments' => $comments[$fileId] ?? ['count' => 0, 'recent' => []],
            'actions' => $actions,
            'lookupOptions' => array_intersect_key($this->lookup?->options($user->getUID()) ?? [], array_flip(['providers', 'unavailable', 'defaultProvider'])),
            'metadataStatus' => MetadataStatus::forItem($item),
            'file' => array_intersect_key($item, array_flip(['fileId', 'libraryFileId', 'mimeType'])),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function canonicalSidebarItemId(string $itemId): ?int {
        // Keep this boundary portable across supported PHP/database platforms.
        // 2^31-1 also matches the sentinel used to construct the frontend route.
        if (!preg_match('/^[1-9][0-9]*$/D', $itemId)
            || strlen($itemId) > 10
            || (strlen($itemId) === 10 && strcmp($itemId, '2147483647') > 0)) {
            return null;
        }

        // Reject percent-encoded signs/digits instead of accepting a decoded alias.
        $requestUri = $this->request->getRequestUri();
        if (preg_match('~/items/([^/]*)/(?:sidebar|details-context)(?:[?#]|$)~', $requestUri, $matches)
            && $matches[1] !== $itemId) {
            return null;
        }

        return (int)$itemId;
    }

    private function sidebarNotFoundResponse(): JSONResponse {
        return new JSONResponse(['message' => $this->translate('Publication not found.')], 404);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(int $itemId): TemplateResponse|RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user === null || $this->itemService->findItem($user->getUID(), $itemId) === null) {
            return $this->notFoundResponse();
        }
        $parameters = ['itemId' => $itemId];
        foreach (BookDetailsUrl::FEEDBACK as $key) {
            $parameters[$key] = $this->request->getParam($key, '');
        }
        $response = new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, $parameters));
        $response->addHeader('Cache-Control', 'private, no-store');
        return $response;
    }

    private function notFoundResponse(): TemplateResponse {
        return new TemplateResponse('core', '404', [], 'guest', 404);
    }

    /**
     * @param array<int, string> $suggestions
     * @param array<int, array<string, mixed>> $currentTags
     * @return array<int, string>
     */
    private function unassignedTagSuggestions(array $suggestions, array $currentTags): array {
        $assignedNames = array_map('strval', array_column($currentTags, 'name'));
        $unassigned = array_diff($suggestions, $assignedNames);
        return array_values($unassigned);
    }

    /**
     * @return array{status:string,message:string,type:string}|null
     */
    private function tagFeedback(string $status, string $tagName): ?array {
        $safeName = trim($tagName) !== '' ? trim($tagName) : $this->translate('tag');
        return match ($status) {
            'added', 'created' => ['status' => $status, 'message' => $this->translate('Tag added: %s', [$safeName]), 'type' => 'success'],
            'already-assigned' => ['status' => $status, 'message' => $this->translate('Tag already assigned: %s', [$safeName]), 'type' => 'info'],
            'empty' => ['status' => $status, 'message' => $this->translate('Empty tag ignored.'), 'type' => 'info'],
            'not-assignable' => ['status' => $status, 'message' => $this->translate('Tag is not assignable: %s', [$safeName]), 'type' => 'warning'],
            'item-not-found' => ['status' => $status, 'message' => $this->translate('Publication not found for tag update.'), 'type' => 'warning'],
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $item
     */
    private function coverQualityExplanation(array $item): string {
        $extension = strtolower((string)($item['extension'] ?? ''));
        $scanStatus = (string)($item['scanStatus'] ?? '');

        $source = $this->translate('Library first asks the Nextcloud preview system for a cover image.');
        if ($extension === 'epub') {
            $source = $this->translate('Library first asks the Nextcloud preview system, then tries the EPUB package cover from the publication manifest.');
        } elseif ($extension === 'cbz') {
            $source = $this->translate('Library first asks the Nextcloud preview system, then tries the CBZ first image as a cover.');
        }

        $diagnostic = $scanStatus !== '' && $scanStatus !== 'indexed'
            ? ' ' . $this->translate('The file currently has scan status %s, so fixing scan diagnostics may also improve cover results.', [$scanStatus])
            : '';

        return $source . ' ' . $this->translate('If those sources are unavailable, Library shows a stable placeholder so the catalogue remains usable.') . $diagnostic;
    }

    private function translate(string $text, array $parameters = []): string {
        return $this->l10n?->t($text, $parameters) ?? vsprintf($text, $parameters);
    }
}
