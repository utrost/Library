<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Http\SharedBookDownloadResponse;
use OCA\Library\Reader\DefaultNextcloudFileProvider;
use OCA\Library\Reader\ReadingActivity;
use OCA\Library\Service\CoverThumbnailService;
use OCA\Library\Service\RootService;
use OCA\Library\Service\RootShareService;
use OCA\Library\Service\SecurityAuditLogger;
use OCA\Library\Service\UiAssets;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IPreview;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;
use Psr\Log\LoggerInterface;

/** A deliberately separate read-only surface: owner catalogue endpoints stay owner-scoped. */
final class RootShareController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private IUserSession $session,
        private IURLGenerator $urls,
        private RootService $roots,
        private RootShareService $sharing,
        private DefaultNextcloudFileProvider $files,
        private LoggerInterface $logger,
        private SecurityAuditLogger $audit,
        private IPreview $preview,
        private CoverThumbnailService $thumbnails,
        private ReadingActivity $readingActivity,
        private \OCP\Files\IRootFolder $root,
        private ?\OCA\Library\Service\SharedCatalogue $catalogue = null,
        private ?\OCA\Library\Service\SharedBookPreferences $preferences = null,
        private ?CoverController $covers = null,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(int $listId = 0): TemplateResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $roots = array_values(array_filter($this->roots->listRoots($uid), static fn (array $root): bool => $root['enabled'] && $root['path'] !== '/'));
        $notice = $this->request->getParam('result', '');
        $before = $this->request->getParam('before', '');
        $received = $this->sharing->receivedPage($uid, is_string($before) && ctype_digit($before) ? (int)$before : 0, 100, true);
        $lists = $this->sharing->shareableLists($uid);
        $listRoot = in_array($listId, array_column($lists, 'id'), true)
            ? $this->sharing->indexedListShareRoot($uid, $listId) : 0;
        return $this->page([
            'view' => 'index',
            'selectedBooksMode' => $listId > 0,
            'selectedListId' => $listRoot > 0 ? $listId : 0,
            'roots' => $roots,
            'selectedRootId' => $listRoot ?: (int)$this->request->getParam('rootId', 0),
            'shareableLists' => $lists,
            'owned' => $this->sharing->owned($uid),
            'received' => $received['items'],
            'unavailable' => $received['unavailable'],
            'receivedNext' => $received['nextCursor'],
            'notice' => $listId > 0 && $listRoot === 0 ? 'invalid_selection' : (is_string($notice) ? $notice : ''),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function recipients(): JSONResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        try {
            $scope = $this->request->getParam('rootId', '');
            $rootId = $scope === '' ? 0 : $this->positiveId($scope);
            $search = $this->request->getParam('search', '');
            if (!is_string($search)) {
                throw new \InvalidArgumentException('invalid_query');
            }
            return new JSONResponse(['users' => $this->sharing->recipientSuggestions($uid, $rootId, $search)], 200,
                ['Cache-Control' => 'private, no-store']);
        } catch (\InvalidArgumentException $error) {
            $status = $error->getMessage() === 'invalid_root' ? 404 : 400;
            return new JSONResponse(['error' => $status === 404 ? 'not_found' : 'invalid_query'], $status,
                ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $error) {
            $this->logger->error('Could not find Library share recipients', ['exception_class' => get_class($error)]);
            return new JSONResponse(['error' => 'lookup_unavailable'], 503, ['Cache-Control' => 'private, no-store']);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function eligibility(string $recipient): JSONResponse {
        $headers = ['Cache-Control' => 'private, no-store'];
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $recipient === '' || mb_strlen($recipient) > 64) return new JSONResponse(['error' => 'invalid_recipient'], 400, $headers);
        try {
            return new JSONResponse(['shelves' => $this->sharing->eligibleShelves($uid, $recipient)], 200, $headers);
        } catch (\InvalidArgumentException $error) {
            return new JSONResponse(['error' => 'unavailable'], 400, $headers);
        }
    }

    #[NoAdminRequired]
    public function preview(): TemplateResponse|RedirectResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        try {
            $rootId = $this->positiveId($this->request->getParam('rootId', ''));
            $recipient = $this->request->getParam('recipient', '');
            if (!is_string($recipient) || mb_strlen($recipient) > 64) {
                throw new \InvalidArgumentException('invalid_recipient');
            }
            $mode = $this->request->getParam('filesMode', 'reuse');
            $listId = $mode === 'library_only' ? $this->selectionId() : 0;
            return $this->page(['view' => 'confirm', 'grantPreview' => $this->sharing->previewGrant($uid, $rootId, $recipient,
                is_string($mode) ? $mode : '', $listId)]);
        } catch (\InvalidArgumentException $error) {
            return $this->redirect($this->grantErrorCode($error->getMessage()));
        } catch (\Throwable $error) {
            $this->logger->error('Could not review Library access', ['exception_class' => get_class($error)]);
            return $this->redirect('share_failed');
        }
    }

    #[NoAdminRequired]
    public function many(array $roots = [], string $people = '', array $approved = []): TemplateResponse|RedirectResponse {
        $owner = $this->session->getUser()?->getUID() ?? '';
        $people = array_values(array_unique(array_filter(array_map('trim', explode("\n", $people)), 'strlen')));
        if (!$roots || !$people || array_filter($roots,static fn($root)=>!is_scalar($root)) || count($roots) * count($people) > 100 || count($approved) > 100
            || array_filter($people, static fn ($uid) => mb_strlen($uid) > 64)) {
            return $this->redirect('invalid_selection_many');
        }
        if ($this->request->getParam('recheck') === '1') $approved = [];
        $rows = [];
        foreach (array_unique($roots, SORT_REGULAR) as $root) {
            if (!ctype_digit((string)$root)) return $this->redirect('invalid_selection_many');
            $rootId = (int)$root;
            $shelf = $this->roots->findRoot($owner, $rootId);
            if (!$shelf) return $this->redirect('invalid_root');
            foreach ($people as $person) {
                $key = count($rows);
                $row = ['root' => $shelf['label'] ?: $shelf['path'], 'person' => $person, 'status' => 'ready', 'file' => 0];
                try {
                    $preview = $this->sharing->previewGrant($owner, $rootId, $person, wholeShelfStatus: true);
                    $row['file'] = $preview['rootFileId'];
                    if (isset($approved[$key])) {
                        if ((string)$preview['rootFileId'] !== $approved[$key]) throw new \InvalidArgumentException('share_changed');
                        $grant = $this->sharing->grant($owner, $rootId, $person, $preview['rootFileId'], 'reuse');
                        $this->audit->info('library.root_share.grant', $owner, 'grant', 'root_share', 'success', ['target_id' => (int)$grant['id']]);
                        $row['status'] = 'shared';
                    }
                } catch (\InvalidArgumentException $error) {
                    $row['status'] = $this->grantErrorCode($error->getMessage());
                } catch (\Throwable $error) {
                    $this->logger->error('Could not process Library share', ['exception_class' => get_class($error)]);
                    $row['status'] = 'share_failed';
                }
                $rows[] = $row;
            }
        }
        return $this->page(['view'=>'many', 'matrix'=>$rows, 'roots'=>$roots, 'people'=>implode("\n", $people)]);
    }

    #[NoAdminRequired]
    public function grant(): RedirectResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        try {
            $rootId = $this->positiveId($this->request->getParam('rootId', ''));
            $recipient = $this->request->getParam('recipient', '');
            if (!is_string($recipient) || mb_strlen($recipient) > 64) {
                throw new \InvalidArgumentException('invalid_recipient');
            }
            $mode = $this->request->getParam('filesMode', '');
            $listId = $mode === 'library_only' ? $this->selectionId() : 0;
            $selectionHash = $this->request->getParam('selectionHash', '');
            try {
                $fileId = $this->positiveId($this->request->getParam('rootFileId', ''));
            } catch (\InvalidArgumentException) {
                throw new \InvalidArgumentException('share_changed');
            }
            if ($this->request->getParam('confirmed', '') !== '1'
                || !in_array($mode, ['reuse', 'library_only'], true)
                || !is_string($selectionHash)
                || ($mode === 'library_only' && preg_match('/^[a-f0-9]{64}$/D', $selectionHash) !== 1)) {
                throw new \InvalidArgumentException('share_changed');
            }
            $grant = $this->sharing->grant($uid, $rootId, $recipient, $fileId, $mode, $listId, $selectionHash);
            $this->audit->info('library.root_share.grant', $uid, 'grant', 'root_share', 'success', ['target_id' => (int)$grant['id']]);
            return $this->redirect('shared');
        } catch (\InvalidArgumentException $error) {
            $reason = $this->grantErrorCode($error->getMessage());
            $this->audit->warning('library.root_share.grant', $uid, 'grant', 'root', 'rejected', ['target_id' => $rootId, 'reason' => $reason]);
            return $this->redirect($reason);
        } catch (\Throwable $error) {
            $this->logger->error('Could not grant Library access', ['exception_class' => get_class($error)]);
            if ($error instanceof \RuntimeException && $error->getMessage() === 'file_share_cleanup_pending') {
                $this->audit->warning('library.root_share.grant', $uid, 'grant', 'root_share', 'partial', ['reason' => 'file_share_cleanup_pending']);
                return $this->redirect('files_share_cleanup_pending');
            }
            $this->audit->warning('library.root_share.grant', $uid, 'grant', 'root_share', 'failure', ['reason' => 'operation_failed']);
            return $this->redirect('share_failed');
        }
    }

    #[NoAdminRequired]
    public function revoke(int $grantId): RedirectResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        try {
            $revoked = $this->sharing->revoke($uid, $grantId);
            $this->audit->info('library.root_share.revoke', $uid, 'revoke', 'root_share', $revoked ? 'success' : 'not_authorized', ['target_id' => $grantId]);
            return $this->redirect($revoked ? 'revoked' : 'share_not_found');
        } catch (\Throwable $error) {
            $this->logger->error('Library share revocation needs cleanup', ['exception_class' => get_class($error)]);
            $this->audit->warning('library.root_share.revoke', $uid, 'revoke', 'root_share', 'partial', ['target_id' => $grantId, 'reason' => 'file_share_cleanup_pending']);
            return $this->redirect('cleanup_pending');
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(int $grantId): TemplateResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $grant = $this->sharing->visibleGrant($uid, $grantId);
        if ($grant === null) {
            return $this->notFound();
        }
        $cursor = $this->cursor();
        $requestedSearch = $this->request->getParam('search', '');
        $search = is_string($requestedSearch) ? trim($requestedSearch) : '';
        $searchError = !is_string($requestedSearch) || !mb_check_encoding($search, 'UTF-8')
            || preg_match('/[\p{Cc}]/u', $search) === 1
            || mb_strlen($search) > 100 || ($search !== '' && mb_strlen($search) < 3);
        if ($searchError) {
            $search = '';
        }
        try {
            $filters = $this->browseFilters();
            $page = $searchError ? ['items' => [], 'nextCursor' => null] : $this->sharing->books($uid, $grantId, $cursor, $search, $filters);
        } catch (\InvalidArgumentException|\OutOfBoundsException) {
            return $this->notFound();
        }
        $books = $page['items'];
        foreach ($books as &$book) {
            $book['coverUrl'] = $this->urls->linkToRoute('library.root_share.cover', ['grantId' => $grantId, 'itemId' => (int)$book['id']]);
        }
        unset($book);
        return $this->page([
            'view' => 'shelf', 'grantId' => $grantId,
            'search' => mb_substr($search, 0, 100),
            'after' => $cursor,
            'searchError' => $searchError,
            'filters' => $filters,
            'ownerName' => (string)$grant['owner_user_id'],
            'rootLabel' => trim((string)($grant['label'] ?? '')) ?: 'Shared shelf',
            'books' => $books, 'nextCursor' => $page['nextCursor'],
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function book(int $grantId, int $itemId): TemplateResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $grant = $this->sharing->visibleGrant($uid, $grantId);
        if ($grant === null) {
            return $this->notFound();
        }
        $book = $this->sharing->book($uid, $grantId, $itemId);
        $file = $this->sharing->bookFile($uid, $grantId, $itemId);
        if ($book === null || $file === null) {
            return $this->notFound();
        }
        $search = $this->request->getParam('search', '');
        $search = is_string($search) && mb_check_encoding($search, 'UTF-8')
            && preg_match('/[\p{Cc}]/u', $search) !== 1
            && mb_strlen($search) <= 100 && ($search === '' || mb_strlen($search) >= 3) ? $search : '';
        try {
            $filters = $this->browseFilters();
        } catch (\InvalidArgumentException) {
            return $this->notFound();
        }
        $libraryOnly = ($grant['access_mode'] ?? 'files') === 'library_only';
        $contentUrl = $this->urls->linkToRoute('library.root_share.content', ['grantId' => $grantId, 'itemId' => $itemId]);
        $format = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
        return $this->page([
            'view' => 'book', 'grantId' => $grantId, 'book' => $book,
            'readingActivities' => $this->readingActivity->readersForItem($uid, $itemId, $grantId, $book['format']),
            'itemBase' => $this->urls->linkToRoute('library.item.update', ['itemId'=>$itemId]),
            'backUrl' => $this->shelfUrl($grantId, $this->cursor(), $search, $filters),
            'coverUrl' => $this->urls->linkToRoute('library.root_share.cover', ['grantId' => $grantId, 'itemId' => $itemId]),
            'pairingUrl' => isset(\OCA\Library\Reader\ReadingFileAccess::FORMATS[$format])
                ? $this->urls->linkToRoute('library.reader_connection.pairing', ['itemId' => $itemId, 'grant' => $grantId]) : null,
            'downloadUrl' => $libraryOnly ? null : $contentUrl,
            'showInFilesUrl' => $libraryOnly ? null : $this->urls->linkToRoute('library.root_share.files',
                ['grantId' => $grantId, 'itemId' => $itemId, 'folder' => 1]),
            'openUrl' => $libraryOnly
                ? $contentUrl
                : $this->urls->linkToRoute('library.root_share.files', ['grantId' => $grantId, 'itemId' => $itemId]),
            'readUrl' => ($format === 'epub' || in_array($format, \OCA\Library\Reader\FixedPageSource::FORMATS, true))
                ? $this->urls->linkToRoute($format === 'epub' ? 'library.reader.show' : 'library.fixed_reader.show',['itemId'=>$itemId,'grant'=>$grantId,
                    'readerReturnTo'=>$this->shelfUrl($grantId, $this->cursor(), $search, $filters) . '#library-result-' . $itemId]) : null,
            'libraryOnly' => $libraryOnly,
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function details(int $grantId, int $itemId): JSONResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $item = $this->catalogue?->detail($uid, $grantId, $itemId, $this->request->getParam('subjectPaths') === '1');
        return new JSONResponse($item === null ? [] : ['item' => $item], $item === null ? 404 : 200,
            ['Cache-Control' => 'private, no-store']);
    }

    #[NoAdminRequired]
    public function preference(int $grantId, int $itemId): JSONResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $lease = $this->sharing->leaseBookFile($uid, $grantId, $itemId);
        if ($lease === null || $this->preferences === null) return new JSONResponse([], 404);
        try {
            $starred = $this->request->getParam('starred');
            $workflow = $this->request->getParam('workflowStatus');
            if (in_array($starred, ['0', '1'], true) && $workflow === null) {
                $this->preferences->save($uid, $itemId, 'starred', (int)$starred);
            } elseif ($starred === null && is_string($workflow)
                && ($workflow === '' || in_array($workflow, \OCA\Library\Service\ItemMetadata::WORKFLOW_STATUSES, true))) {
                $this->preferences->save($uid, $itemId, 'workflow_status', $workflow);
            } else {
                return new JSONResponse([], 422);
            }
            return new JSONResponse(['saved' => true], 200, ['Cache-Control' => 'private, no-store']);
        } finally {
            $lease->close();
        }
    }

    #[NoAdminRequired]
    public function recordOpen(int $grantId, int $itemId): JSONResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        if ($this->preferences === null || $this->sharing->bookFile($uid, $grantId, $itemId) === null) {
            return new JSONResponse([], 404);
        }
        $this->preferences->save($uid, $itemId, 'last_opened_at', time());
        return new JSONResponse([], 204, ['Cache-Control' => 'private, no-store']);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function open(int $grantId, int $itemId): RedirectResponse|TemplateResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $grant = $this->sharing->visibleGrant($uid, $grantId);
        $file = $grant === null ? null : $this->sharing->bookFile($uid, $grantId, $itemId);
        if ($file === null) return $this->notFound();
        $format = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
        $route = match (true) {
            $format === 'epub' => 'library.reader.show',
            in_array($format, \OCA\Library\Reader\FixedPageSource::FORMATS, true) => 'library.fixed_reader.show',
            ($grant['access_mode'] ?? '') === 'library_only' => 'library.root_share.content',
            default => 'library.root_share.files',
        };
        $params = str_starts_with($route, 'library.root_share.') ? ['grantId' => $grantId, 'itemId' => $itemId]
            : ['grant' => $grantId, 'itemId' => $itemId,
                'readerReturnTo' => $format === 'epub' ? $this->catalogue?->shelfUrl($grantId) : $this->catalogue?->detailsUrl($grantId, $itemId)];
        $source = $this->request->getParam('readerReturnTo', '');
        if (isset($params['readerReturnTo']) && is_string($source) && strlen($source) <= 4096
            && str_starts_with($source, '/') && !str_starts_with($source, '//')) {
            // The reader validates the return path against the catalogue and this grant.
            $params['readerReturnTo'] = $source;
        }
        return new RedirectResponse($this->urls->linkToRoute($route, $params));
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function files(int $grantId, int $itemId, bool $folder = false): RedirectResponse|TemplateResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $grant = $this->sharing->visibleGrant($uid, $grantId);
        if ($grant === null || ($grant['access_mode'] ?? 'files') !== 'files') {
            return $this->notFound();
        }
        $file = $this->sharing->bookFile($uid, $grantId, $itemId);
        if ($file === null) {
            return $this->notFound();
        }
        $url = $folder
            ? $this->files->getShowInFilesUrl((int)$file->getId(), $this->root->getUserFolder($uid)->getRelativePath($file->getPath()))
            : $this->files->getOpenUrl((int)$file->getId());
        $response = new RedirectResponse($url);
        $response->addHeader('Cache-Control', 'private, no-store');
        return $response;
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function content(int $grantId, int $itemId): SharedBookDownloadResponse|DataDownloadResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        $lease = $this->sharing->leaseBookFile($uid, $grantId, $itemId);
        if ($lease === null) {
            return new DataDownloadResponse('', 'unavailable', 'application/octet-stream', 404,
                ['Cache-Control' => 'private, no-store']);
        }
        return new SharedBookDownloadResponse($lease, $this->request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function cover(int $grantId, int $itemId): DataDownloadResponse {
        return $this->coverForRecipient($this->session->getUser()?->getUID() ?? '', $grantId, $itemId, $this->request->getParam('large') === '1');
    }

    public function coverForRecipient(string $uid, int $grantId, int $itemId, bool $large = false): DataDownloadResponse {
        $lease = $this->sharing->leaseBookFile($uid, $grantId, $itemId);
        if ($lease === null) {
            return new DataDownloadResponse('', 'unavailable', 'application/octet-stream', 404, ['Cache-Control' => 'private, no-store']);
        }
        try {
            $grant = $this->sharing->visibleGrant($uid, $grantId);
            if ($grant !== null && $this->covers !== null) {
                $cover = $this->covers->coverForAccount((string)$grant['owner_user_id'], $itemId, expectedFileId: (int)$lease->file->getId(), large: $large);
                $headers = array_change_key_case($cover->getHeaders());
                if ($large && $cover->getStatus() === 503) return $cover;
                $mime = $headers['content-type'] ?? '';
                if ($cover->getStatus() === 200 && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    return new DataDownloadResponse($cover->render(), 'shared-book-cover', $mime, 200,
                        ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
                }
            }
            return $this->renderCover($uid, $grantId, $itemId, $large);
        } finally {
            $lease->close();
        }
    }

    private function renderCover(string $uid, int $grantId, int $itemId, bool $large): DataDownloadResponse {
        $cover = $this->sharing->bookCover($uid, $grantId, $itemId);
        if ($cover === null) {
            return new DataDownloadResponse('', 'unavailable', 'application/octet-stream', 404, ['Cache-Control' => 'private, no-store']);
        }
        $file = $cover['file'];
        $mime = $cover['overrideMime'];
        $encoded = $cover['overrideData'];
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && $encoded !== '' && strlen($encoded) <= 8 * 1024 * 1024) {
            $bytes = base64_decode($encoded, true);
            if (is_string($bytes)) {
                try {
                    $rendered = $this->thumbnails->render($bytes, $mime, $large);
                } catch (\Throwable) {
                    $rendered = null;
                }
                if ($rendered !== null && in_array($rendered[1], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    return new DataDownloadResponse($rendered[0], 'shared-book-cover', $rendered[1], 200,
                        ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
                }
            }
        }
        try {
            if ($this->preview->isAvailable($file)) {
                $preview = $this->preview->getPreview(
                    $file,
                    $large ? CoverThumbnailService::LARGE_WIDTH : 120,
                    $large ? CoverThumbnailService::LARGE_HEIGHT : 180,
                    !$large,
                    $large ? IPreview::MODE_FILL : IPreview::MODE_COVER,
                );
                $mime = $preview->getMimeType();
                $bytes = $preview->getContent();
                if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && is_string($bytes) && strlen($bytes) <= 2 * 1024 * 1024) {
                    $rendered = $large ? $this->thumbnails->render($bytes, $mime, large: true) : [$bytes, $mime];
                    if ($rendered !== null) {
                        return new DataDownloadResponse($rendered[0], 'shared-book-cover', $rendered[1], 200, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
                    }
                }
            }
        } catch (\Throwable) {
            // A missing preview does not change file access or the catalogue response.
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="180" viewBox="0 0 120 180"><rect width="120" height="180" rx="8" fill="#dce5ed"/><text x="60" y="98" text-anchor="middle" font-family="sans-serif" font-size="28" fill="#345" font-weight="bold">LIB</text></svg>';
        return new DataDownloadResponse($svg, 'shared-book-placeholder.svg', 'image/svg+xml', 200, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function page(array $data): TemplateResponse {
        Util::addStyle('library', 'style');
        Util::addStyle('library', 'ui-contract');
        UiAssets::maintenance();
        $response = new TemplateResponse('library', 'root-share', $data + [
            'catalogueUrl' => $this->urls->linkToRoute('library.page.index'),
            'indexUrl' => $this->urls->linkToRoute('library.root_share.index'),
            'manyUrl' => $this->urls->linkToRoute('library.root_share.many'),
            'grantUrl' => $this->urls->linkToRoute('library.root_share.grant'),
            'previewUrl' => $this->urls->linkToRoute('library.root_share.preview'),
            'eligibilityUrl' => $this->urls->linkToRoute('library.root_share.eligibility'),
            'recipientSuggestionsUrl' => $this->urls->linkToRoute('library.root_share.recipients'),
            'languageUrl' => $this->urls->linkToRoute('library.language_review.index'),
            'valueMappingsUrl' => $this->urls->linkToRoute('library.value_mapping.index'),
            'settingsUrl' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']),
            'canManageCatalogue' => $this->roots->listEnabledRoots($this->session->getUser()?->getUID() ?? '') !== [],
            'requesttoken' => Util::callRegister(),
        ]);
        $response->addHeader('Cache-Control', 'private, no-store');
        return $response;
    }

    private function notFound(): TemplateResponse {
        $response = new TemplateResponse('core', '404', [], 'guest', 404);
        $response->addHeader('Cache-Control', 'private, no-store');
        return $response;
    }

    private function redirect(string $result): RedirectResponse {
        return new RedirectResponse($this->urls->linkToRoute('library.root_share.index') . '?result=' . rawurlencode($result));
    }

    private function positiveId(mixed $value): int {
        if (!is_scalar($value) || preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value) !== 1) {
            throw new \InvalidArgumentException('invalid_id');
        }
        return (int)$value;
    }

    private function selectionId(): int {
        try {
            return $this->positiveId($this->request->getParam('listId', ''));
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('invalid_selection');
        }
    }

    private function cursor(): int|string {
        $value = $this->request->getParam('after', '0');
        if (!is_string($value) || strlen($value) > 1024) return 0;
        return ctype_digit($value) ? (int)$value : $value;
    }

    private function browseFilters(): array {
        $filters = [];
        foreach (['author', 'series', 'genre'] as $name) {
            $value = $this->request->getParam($name, '');
            if ($value !== '') {
                $filters[$name] = $this->positiveId($value);
            }
        }
        $sort = $this->request->getParam('sort', '');
        if ($sort === 'newest') {
            $filters['sort'] = $sort;
        } elseif ($sort !== '' && $sort !== 'oldest') {
            throw new \InvalidArgumentException('invalid_sort');
        }
        return $filters;
    }

    private function shelfUrl(int $grantId, int|string $after, string $search, array $filters): string {
        $url = $this->urls->linkToRoute('library.root_share.show', ['grantId' => $grantId]);
        $query = $filters;
        if ($after !== 0 && $after !== '') $query['after'] = $after;
        if ($search !== '') $query['search'] = $search;
        return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function grantErrorCode(string $message): string {
        return in_array($message, ['selected_only', 'mount_sharing_disabled', 'files_acceptance_pending', 'files_access_required', 'recipient_has_writable_access', 'invalid_root', 'share_limit_reached', 'already_shared', 'existing_share_changed', 'revocation_pending', 'share_changed', 'invalid_selection', 'sharing_not_allowed'], true)
            ? $message : 'invalid_recipient';
    }
}
