<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Presentation\BookDetailsUrl;

use OCA\Library\Exception\BatchLimitExceededException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCA\Library\Reader\FixedPageSource;
use OCA\Library\Service\BrowserPdfCover;
use OCP\AppFramework\Http\RedirectResponse;
use OCA\Library\Service\ArchiveCoverService;
use OCA\Library\Service\CoverThumbnailService;
use OCA\Library\Service\PdfFirstPageCover;
use OCA\Library\Service\EpubCoverReader;
use OCA\Library\Service\ItemService;
use OCA\Library\Service\FileIndexService;
use OCA\Library\Service\ManualCoverUploadService;
use OCA\Library\Service\ManualCoverValidationException;
use OCA\Library\Service\ManualCoverValidator;
use OCA\Library\Service\SecurityAuditLogger;
use OCA\Library\Service\SelectedItemIds;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Throwable;
use ZipArchive;
use Psr\Log\LoggerInterface;
use OCA\Library\Instrumentation\MonotonicClock;

class CoverController extends Controller {
    private MonotonicClock $clock;
    private ManualCoverUploadService $manualCoverUploadService;
    private ?SecurityAuditLogger $securityAudit = null;
    private int $coverStartedAt = 0;
    private ?array $thumbnailContext = null;
    private bool $thumbnailHit = false;
    public function __construct(
        string $appName,
        IRequest $request,
        private IUserSession $userSession,
        private IDBConnection $db,
        private IRootFolder $rootFolder,
        private IPreview $previewManager,
        private ItemService $itemService,
        private FileIndexService $fileIndexService,
        private IURLGenerator $urlGenerator,
        private ArchiveCoverService $archiveCoverService,
        private LoggerInterface $logger,
        ?MonotonicClock $clock = null,
        ?ManualCoverUploadService $manualCoverUploadService = null,
        ?SecurityAuditLogger $securityAudit = null,
        private ?CoverThumbnailService $thumbnails = null,
        private ?PdfFirstPageCover $pdfFirstPage = null,
        private ?BrowserPdfCover $browserPolicy = null,
    ) {
        parent::__construct($appName, $request);
        $this->securityAudit = $securityAudit;
        $this->clock = $clock ?? new MonotonicClock();
        $this->manualCoverUploadService = $manualCoverUploadService ?? new ManualCoverUploadService(new ManualCoverValidator());
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(int $itemId): DataDownloadResponse {
        $user = $this->userSession->getUser();
        $cachedOnly=$this->request->getParam('cachedOnly') === '1';
        $response=$this->coverForAccount($user?->getUID() ?? '', $itemId, $this->isRefreshRequest(), $cachedOnly);
        if (!$cachedOnly && $this->request->getParam('portable')==='1' && $this->browserPolicy?->enabled()
            && ($response->getHeaders()['X-Library-Cover-Status'] ?? '')==='placeholder') {
            // A participating image element starts its on-demand browser workflow on error.
            // Keep the normal SVG response for every other caller, including shared links.
            $empty=new DataDownloadResponse('', 'cover', 'application/octet-stream');
            $empty->setStatus($response->getStatus()===503 ? 503 : 422);
            $empty->addHeader('Cache-Control','private, no-store');
            return $empty;
        }
        return $response;
    }

    /** Called with an authenticated account identity, never a request parameter. */
    public function coverForAccount(string $userId, int $itemId, bool $refreshRequested = false, bool $cachedOnly = false): DataDownloadResponse {
        $this->coverStartedAt = $this->clock->now();
        $this->thumbnailContext = null;
        $this->thumbnailHit = false;
        if ($userId === '') {
            return $this->placeholderResponse('LIB', 'not-authenticated');
        }

        $source = $this->findCoverSource($userId, $itemId);
        if ($source === null) {
            return $this->placeholderResponse('LIB', 'item-not-found');
        }
        $file = $this->findUserFileById($userId, (int)$source['file_id']);
        if (!$file instanceof File || !$file->isReadable()) {
            return $this->placeholderResponse('LIB', 'file-not-found');
        }

        $revision = $this->coverRevision($file,$source);
        $this->thumbnailContext = [$userId, $itemId, $revision];
        if ($cachedOnly) {
            if ($this->thumbnails?->enabled() && ($response = $this->cachedCover($file)) !== null) return $response;
            $this->thumbnailContext = null;
            return $this->buildCover($userId, $itemId, $file, false, true);
        }
        if ($this->thumbnails === null || !$this->thumbnails->enabled()) {
            return $this->buildCover($userId, $itemId, $file, $refreshRequested);
        }
        $retryPdf = $this->pdfFirstPage !== null && $file->getMimeType() === 'application/pdf';
        if (!$refreshRequested && ($response = $this->cachedCover($file,$retryPdf)) !== null) {
            return $response;
        }

        $lock = $this->thumbnails->acquireBuildLock($userId, $itemId);
        if ($lock === null) return $this->busyCover('cover-in-progress');
        try {
            if ((!$refreshRequested || $lock['waited']) && ($response = $this->cachedCover($file,$retryPdf)) !== null) {
                return $response;
            }
            return $this->buildCover($userId, $itemId, $file, $refreshRequested);
        } finally {
            $this->thumbnails->releaseBuildLock($lock['key']);
        }
    }

    private function coverRevision(File $file,array $source): string {
        $cacheVersion = in_array(strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)), ['cbz', 'cbr', 'cb7'], true) ? 'v3-comic|' : 'v2|';
        return hash('sha256', $cacheVersion . $file->getId() . '|' . $file->getEtag() . '|' . $source['cover_revision']);
    }

    #[NoAdminRequired]
    public function browser(int $itemId, string $revision = '', string $image = '', bool $page = false): JSONResponse|DataDownloadResponse {
        $json = static fn(array $data, int $status = 200) =>
            new JSONResponse($data, $status, ['Cache-Control' => 'private, no-store']);
        $uid = $this->userSession->getUser()?->getUID();
        if (!$uid || !$this->browserPolicy?->enabled() || !$this->thumbnails?->enabled()) {
            return $json(['error' => 'disabled'], 403);
        }

        $lock = null;
        try {
            if ($image !== '') {
                $lock = $this->thumbnails->acquireBuildLock($uid, $itemId);
                if (!$lock) return $json(['error' => 'busy'], 503);
            }
            $source = $this->findCoverSource($uid, $itemId);
            $file = $source ? $this->findUserFileById($uid, (int)$source['file_id']) : null;
            if (!$file instanceof File || !$this->browserPolicy->allows($file)) {
                return $json(['error' => 'unavailable'], 404);
            }
            $current = $this->coverRevision($file, $source);
            if ($image !== '') {
                $jpeg = $this->browserPolicy->jpeg($image);
                if (!hash_equals($current, $revision)) return $json(['error' => 'edition'], 409);
            }
            $cached = $this->thumbnails->get($uid, $itemId, $current);
            if (!$cached) return $json(['error' => 'retry-cover'], 409);
            if ($cached['status'] !== 'placeholder') {
                return $json(['ready' => true, 'reason' => $cached['reason']]);
            }

            // Only a current negative server result can be replaced by an owner-supplied derivative.
            if ($image !== '') {
                $this->thumbnails->put($uid, $itemId, $current, [
                    'content' => $jpeg, 'mime' => 'image/jpeg', 'filename' => "library-cover-$itemId.jpg",
                    'status' => 'preview', 'reason' => 'browser-pdf-first-page',
                ]);
                $saved = $this->thumbnails->get($uid, $itemId, $current);
                if (($saved['reason'] ?? '') !== 'browser-pdf-first-page') {
                    return $json(['error' => 'cache-unavailable'], 503);
                }
                return $json(['ready' => true, 'reason' => 'browser-pdf-first-page']);
            }
            $size = (int)$file->getSize();
            if ($size < 1) return $json(['error' => 'damaged'], 422);
            if ($size > FixedPageSource::REMOTE_PDF_LIMIT && (!$file->getStorage()->isLocal() || $file->isEncrypted())) {
                return $json(['error' => 'remote-pdf'], 422);
            }
            // PDF.js reserves address space for the document even with range transport.
            // Keep that allocation bounded on phones and at the 2 GiB source boundary.
            $needsPage = $size > 64 * 1024 * 1024;
            if ($page) {
                if (!$needsPage || !hash_equals($current, $revision)) return $json(['error' => 'edition'], 409);
                $slot = $this->thumbnails->acquirePdfRenderSlot();
                if ($slot === null) return $json(['error' => 'busy'], 503);
                try {
                    $stream = $this->pdfFirstPage?->extract($file, FixedPageSource::REMOTE_PDF_LIMIT);
                    if (!$stream) return $json(['error' => 'page-extraction'], 422);
                    try {
                        $content = stream_get_contents($stream);
                    } finally {
                        fclose($stream);
                    }
                    if (!$content) return $json(['error' => 'page-extraction'], 422);
                    $response = new DataDownloadResponse($content, 'first-page.pdf', 'application/octet-stream');
                    $response->addHeader('Cache-Control', 'private, no-store');
                    $response->addHeader('Content-Length', (string)strlen($content));
                    return $response;
                } finally {
                    $this->thumbnails->releaseBuildLock($slot);
                }
            }
            return $json([
                'pageUrl' => $needsPage ? $this->urlGenerator->linkToRoute('library.cover.browser', ['itemId' => $itemId]) : null,
                'revision' => $current,
                'size' => $size,
                'module' => $this->urlGenerator->linkTo('library', 'reader/browser-cover.mjs'),
                'bytes' => $this->urlGenerator->linkToRoute('library.fixed_reader.bytes', [
                    'itemId' => $itemId, 'revision' => FixedPageSource::revision($file),
                ]),
            ]);
        } catch (\DomainException|\LengthException $e) {
            return $json(['error' => 'thumbnail-image'], 422);
        } finally {
            if ($lock) $this->thumbnails->releaseBuildLock($lock['key']);
        }
    }

    private function busyCover(string $reason): DataDownloadResponse {
        $this->thumbnailContext = null;
        $response = $this->placeholderResponse('LIB', $reason);
        $response->setStatus(503);
        $response->addHeader('Retry-After', '2');
        $response->addHeader('Cache-Control', 'private, no-store');
        return $response;
    }

    private function cachedCover(File $file, bool $retryPdf = false): ?DataDownloadResponse {
        $cached = $this->thumbnails->get(...$this->thumbnailContext);
        if ($cached === null || ($cached['reason']==='browser-pdf-first-page' && !$this->browserPolicy?->allows($file)) || ($retryPdf && $cached['status'] === 'placeholder' && in_array($cached['reason'], ['preview-error','preview-unavailable','pdf-first-page-unavailable'], true))) {
            return null;
        }
        $this->thumbnailHit = true;
        return $this->coverResponse($cached['content'], $cached['filename'], $cached['mime'], $cached['status'],
            $cached['reason'], $cached['status'] === 'placeholder' ? 300 : 3600, $this->isRefreshRequest());
    }

    private function buildCover(string $userId, int $itemId, File $file, bool $refreshRequested, bool $cachedOnly = false): DataDownloadResponse {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('cover_override_data', 'cover_override_mime_type')->from('library_items')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();
        $override = $result->fetch();
        $result->closeCursor();
        if (!empty($override['cover_override_data'])) {
            $mime = $override['cover_override_mime_type'] ?? 'image/jpeg';
            return $this->coverResponse(base64_decode($override['cover_override_data'], true) ?: '',
                'library-cover-manual-' . $itemId . '.' . $this->coverExtension($mime), $mime,
                'manual-cover', 'manual-cover-upload', 3600, $refreshRequested);
        }

        if ($cachedOnly) return $this->placeholderResponse($this->coverInitials($file->getName()), 'cover-not-cached');

        if ($this->thumbnails !== null && $file->getMimeType() === 'application/pdf') {
            $slot = $this->thumbnails->acquirePdfRenderSlot();
            if ($slot === null) return $this->busyCover('pdf-render-busy');
            try {
                return $this->automaticCover($file, $itemId, $refreshRequested);
            } finally {
                $this->thumbnails->releaseBuildLock($slot);
            }
        }
        return $this->automaticCover($file, $itemId, $refreshRequested);
    }

    private function automaticCover(File $file, int $itemId, bool $refreshRequested): DataDownloadResponse {
        if (in_array(strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)), ['cbr', 'cb7'], true)) {
            $signature = $this->comicSignature($file);
            if (str_starts_with($signature, "7z\xBC\xAF\x27\x1C")) {
                return $this->externalComicCover($file, $itemId, 'application/x-7z-compressed');
            }
            if (str_starts_with($signature, "PK\x03\x04")) {
                return $this->extractCbzFirstImageCover($file, $itemId, true)
                    ?? $this->placeholderResponse($this->coverInitials($file->getName()), 'cbr-cover-unavailable');
            }
            return $this->rarCover($file, $itemId);
        }

        $previewAvailable = false;
        try {
            $previewAvailable = $this->previewManager->isAvailable($file);
            if ($previewAvailable) {
                $preview = $this->previewManager->getPreview($file, 360, 520, true, IPreview::MODE_COVER);
                return $this->coverResponse(
                    $preview->getContent(),
                    'library-cover-' . $itemId . '.' . ($preview->getExtension() ?: 'jpg'),
                    $preview->getMimeType(),
                    'preview',
                    'preview-manager',
                    3600,
                    $refreshRequested
                );
            }
        } catch (Throwable $e) {
            // Fall through to CBZ first-image cover or SVG placeholder.
            $previewError = 'preview-error';
        }

        if ($previewAvailable && $this->pdfFirstPage !== null && $file->getMimeType() === 'application/pdf') {
            try {
                $image = $this->pdfFirstPage->render($file);
                if ($image !== null) return $this->coverResponse($image, 'library-cover-'.$itemId.'.jpg', 'image/jpeg',
                    'preview', 'pdf-first-page', 3600, $refreshRequested);
            } catch (\GuzzleHttp\Exception\TransferException $error) {
                $status = (int)$error->getCode();
                if ($status === 0 || $status === 408 || $status === 429 || $status >= 500) return $this->busyCover('pdf-render-unavailable');
            } catch (Throwable) {
                // A missing or unreadable source has no usable page.
            }
            return $this->placeholderResponse($this->coverInitials($file->getName()), 'pdf-page-unavailable');
        }

        $epubCover = $this->extractEpubCover($file, $itemId);
        if ($epubCover !== null) {
            return $epubCover;
        }

        if ($this->isCbzFile($file)) {
            $signature = $this->comicSignature($file);
            if (str_starts_with($signature, "7z\xBC\xAF\x27\x1C")) {
                return $this->externalComicCover($file, $itemId, 'application/x-7z-compressed');
            }
            if (str_starts_with($signature, "Rar!\x1a\x07")) {
                return $this->rarCover($file, $itemId, true)
                    ?? $this->externalComicCover($file, $itemId, 'application/x-rar-compressed');
            }
            $cbzCover = $this->extractCbzFirstImageCover($file, $itemId);
            if ($cbzCover !== null) {
                return $cbzCover;
            }
        }
        return $this->placeholderResponse($this->coverInitials($file->getName()), $previewError ?? ($this->isCbzFile($file) ? 'cbz-cover-unavailable' : 'preview-unavailable'));
    }

    #[NoAdminRequired]
    public function override(int $itemId): RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user !== null) {
            $upload = $_FILES['coverOverrideFile'] ?? null;
            $data = null;
            $mimeType = null;
            if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $validated = $this->manualCoverUploadService->validateUpload($upload);
                    $data = base64_encode($validated['content']);
                    $mimeType = $validated['mimeType'];
                } catch (ManualCoverValidationException) {
                    // Keep decoder details private and expose only a bounded result code.
                    $this->securityAudit?->warning('library.manual_cover.replace', $user->getUID(), 'replace', 'manual_cover', 'rejected', [
                        'target_id' => $itemId,
                        'reason' => 'invalid_upload',
                    ]);
                    return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]) . '&coverUploadError=invalid');
                }
            }
            if ($data === null && trim((string)$this->request->getParam('coverOverrideUrl', '')) !== '') {
                $this->securityAudit?->warning('library.manual_cover.replace', $user->getUID(), 'replace', 'manual_cover', 'rejected', [
                    'target_id' => $itemId,
                    'reason' => 'remote_url_disabled',
                ]);
                return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]) . '&coverUploadError=remote-url-disabled');
            }
            if ($data !== null) {
                try {
                    $changed = $this->itemService->setManualCoverOverride($user->getUID(), $itemId, $data, $mimeType);
                } catch (\OutOfBoundsException) {
                    $changed = false;
                }
                $this->securityAudit?->warning('library.manual_cover.replace', $user->getUID(), 'replace', 'manual_cover', $changed ? 'success' : 'rejected', [
                    'target_id' => $itemId,
                    'reason' => $changed ? 'validated_upload' : 'item_unavailable',
                ]);
                return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]) . ($changed ? '&coverRefresh=1' : ''));
            }
        }

        return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]));
    }

    #[NoAdminRequired]
    public function revert(int $itemId): RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user !== null) {
            try {
                $changed = $this->itemService->clearManualCoverOverride($user->getUID(), $itemId);
            } catch (\OutOfBoundsException) {
                $changed = false;
            }
            $this->securityAudit?->warning('library.manual_cover.revert', $user->getUID(), 'revert', 'manual_cover', $changed ? 'success' : 'rejected', [
                'target_id' => $itemId,
                'reason' => $changed ? 'manual_cover_cleared' : 'item_unavailable',
            ]);
            return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]) . ($changed ? '&coverRefresh=1' : ''));
        }

        return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]));
    }

    #[NoAdminRequired]
    public function batchrefresh(): RedirectResponse {
        $user = $this->userSession->getUser();
        $filters = $this->catalogueFiltersFromRequest();
        $requested = 0;
        $selectedItemIds = [];
        if ($user !== null) {
            try {
                $selectedItemIds = $this->fileIndexService->coverRefreshItemIds(
                    $user->getUID(),
                    SelectedItemIds::parse($this->request->getParam('itemIds', null)),
                );
                $requested = count($selectedItemIds);
            } catch (BatchLimitExceededException $e) {
                $this->securityAudit?->warning('library.cover_refresh.limit_rejected', $user->getUID(), 'refresh', 'cover_batch', 'rejected', [
                    'reason' => 'selection_limit',
                ]);
                $query = array_filter($filters, static fn (string $value): bool => $value !== '');
                $query['batchLimitError'] = '1';
                return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query($query));
            } catch (\InvalidArgumentException $e) {
                $this->securityAudit?->warning('library.cover_refresh.selection_rejected', $user->getUID(), 'refresh', 'cover_batch', 'rejected', [
                    'reason' => 'invalid_selection',
                ]);
                $query = array_filter($filters, static fn (string $value): bool => $value !== '');
                $query['batchSelectionError'] = '1';
                return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query($query));
            }
        }

        $query = array_filter($filters, static fn (string $value): bool => $value !== '');
        if ($requested > 0) {
            $query['coverRefresh'] = '1';
            $query['coverRefreshItemIds'] = $selectedItemIds;
        }
        $query['batchCoverRefreshResult'] = '1';
        $query['batchCoverRefreshRequested'] = (string)$requested;
        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query($query));
    }

    private function catalogueFiltersFromRequest(): array {
        $filters = [];
        foreach (['q', 'type', 'publication', 'year', 'creator', 'format', 'tag', 'shelf', 'folder', 'status', 'workflowStatus', 'subject', 'classification', 'scannerConflicts', 'starred', 'recentlyOpened', 'needsMetadata', 'coverReview', 'noCreator', 'noPublication', 'noDate', 'titleFromFilename', 'noDescription', 'unsupportedContainer', 'weakMetadata', 'unreviewedImports', 'sort'] as $key) {
            $filters[$key] = trim((string)$this->request->getParam($key, ''));
        }
        if ($filters['sort'] === '') {
            $filters['sort'] = 'title';
        }
        return $filters;
    }

    private function isEpubFile(File $file): bool {
        $extension = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
        $mimeType = strtolower($file->getMimetype());
        return $extension === 'epub' || $mimeType === 'application/epub+zip';
    }

    private function extractEpubCover(File $file, int $itemId): ?DataDownloadResponse {
        // EPUB cover fallback: read META-INF/container.xml, then package OPF cover-image metadata.
        if (!$this->isEpubFile($file) || !class_exists(ZipArchive::class)) {
            return null;
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'library-epub-cover-');
        if ($temporaryPath === false) {
            return null;
        }

        try {
            if (!$this->copyFileToTemporaryPath($file, $temporaryPath)) {
                return null;
            }
            $zip = new ZipArchive();
            if ($zip->open($temporaryPath) !== true) {
                return null;
            }

            if ($zip->numFiles > ArchiveCoverService::MAX_ENTRY_COUNT) {
                $zip->close();
                $this->auditArchiveBlock($itemId, 'blocked-resource-limit');
                return null;
            }
            $sourceBytes = max(1, (int)filesize($temporaryPath));
            if (!$this->zipArchiveWithinBudget($zip, $sourceBytes)) {
                $zip->close();
                $this->auditArchiveBlock($itemId, 'blocked-resource-limit');
                return null;
            }
            try {
                $cover = (new EpubCoverReader($this->archiveCoverService, $zip, $sourceBytes))->cover();
            } finally {
                $zip->close();
            }
            if ($cover === null) {
                return null;
            }
            return $this->coverResponse($cover['content'],
                'library-cover-' . $itemId . '.' . $this->coverExtension($cover['mimeType']),
                $cover['mimeType'], 'epub-cover', $cover['reason'], 3600, $this->isRefreshRequest());
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($temporaryPath);
        }
    }

    private function isCbzFile(File $file): bool {
        $extension = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
        $mimeType = strtolower($file->getMimetype());
        return $extension === 'cbz' || $mimeType === 'application/comicbook+zip' || $mimeType === 'application/x-cbz';
    }

    private function comicSignature(File $file): string {
        if ($file->getSize() > ArchiveCoverService::MAX_SOURCE_BYTES) return '';
        try {
            $stream = $file->fopen('rb');
            if (!is_resource($stream)) return '';
            try {
                return (string)fread($stream, 8);
            } finally {
                fclose($stream);
            }
        } catch (Throwable) {
            return '';
        }
    }

    private function rarCover(File $file, int $itemId, bool $allowLegacyReader = false): ?DataDownloadResponse {
        $result = $this->archiveCoverService->readCbr($file, true);
        if ($allowLegacyReader && $result['status'] === 'blocked-missing-archive-extractor') return null;
        if (in_array($result['status'], ['blocked-extractor-timeout', 'blocked-resource-limit'], true)) {
            $this->auditArchiveBlock($itemId, $result['status']);
        }
        $image = $result['status'] === 'ok' ? $this->archiveCoverService->validateExtractedCover($result['content']) : null;
        if ($image !== null) {
            return $this->coverResponse($image['content'], 'library-cover-' . $itemId . '.' . $this->coverExtension($image['mimeType']),
                $image['mimeType'], 'rar-first-image', 'cbr-first-image', 3600, $this->isRefreshRequest());
        }
        return $this->placeholderResponse($this->coverInitials($file->getName()), $result['status'] === 'ok' ? 'cbr-cover-unavailable' : $result['status']);
    }

    private function extractCbzFirstImageCover(File $file, int $itemId, bool $identifiedZip = false): ?DataDownloadResponse {
        // CBZ first-image cover fallback: use the first page image when Nextcloud has no preview provider.
        if ((!$identifiedZip && !$this->isCbzFile($file)) || !class_exists(ZipArchive::class)) {
            return null;
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'library-cbz-cover-');
        if ($temporaryPath === false) {
            return null;
        }

        try {
            if (!$this->copyFileToTemporaryPath($file, $temporaryPath)) {
                return null;
            }
            $zip = new ZipArchive();
            if ($zip->open($temporaryPath) !== true) {
                return null;
            }

            if ($zip->numFiles > ArchiveCoverService::MAX_ENTRY_COUNT) {
                $zip->close();
                $this->auditArchiveBlock($itemId, 'blocked-resource-limit');
                return null;
            }
            $sourceBytes = max(1, (int)filesize($temporaryPath));
            if (!$this->zipArchiveWithinBudget($zip, $sourceBytes)) {
                $zip->close();
                $this->auditArchiveBlock($itemId, 'blocked-resource-limit');
                return null;
            }

            $imageEntries = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                if (!is_string($name) || !$this->archiveCoverService->isSafeEntryName($name)) {
                    $zip->close();
                    return null;
                }
                if (str_ends_with($name, '/')) {
                    continue;
                }
                $stat = $zip->statIndex($index);
                if (!$this->zipEntryAllowed($stat, $sourceBytes, ArchiveCoverService::MAX_UNCOMPRESSED_BYTES)) {
                    $zip->close();
                    $this->auditArchiveBlock($itemId, 'blocked-resource-limit');
                    return null;
                }
                $mimeType = $this->coverMimeType($name);
                if ($mimeType !== null) {
                    $imageEntries[$name] = ['index' => $index, 'mimeType' => $mimeType, 'stat' => $stat];
                }
            }

            if ($imageEntries === []) {
                $zip->close();
                return null;
            }

            uksort($imageEntries, 'strnatcasecmp');
            $first = reset($imageEntries);
            $firstName = $zip->getNameIndex((int)$first['index']);
            if (!is_string($firstName) || !$this->zipEntryAllowed($first['stat'], $sourceBytes, ArchiveCoverService::MAX_EXTRACTED_BYTES)) {
                $zip->close();
                $this->auditArchiveBlock($itemId, 'blocked-resource-limit');
                return null;
            }
            $content = $this->archiveCoverService->readZipEntryBounded($zip, $firstName, ArchiveCoverService::MAX_EXTRACTED_BYTES);
            $zip->close();
            if (!is_string($content) || $content === '') {
                return null;
            }
            $validated = $this->archiveCoverService->validateExtractedCover($content);
            if ($validated === null) {
                return null;
            }

            return $this->coverResponse(
                $validated['content'],
                'library-cover-' . $itemId . '.' . $this->coverExtension($validated['mimeType']),
                $validated['mimeType'],
                'cbz-first-image',
                'cbz-first-image',
                3600,
                $this->isRefreshRequest()
            );
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($temporaryPath);
        }
    }

    private function externalComicCover(File $file, int $itemId, string $containerType): DataDownloadResponse {
        return $this->extractArchiveFirstImageCover($file, $itemId, $containerType)
            ?? $this->placeholderResponse($this->coverInitials($file->getName()), 'archive-cover-unavailable');
    }

    private function extractArchiveFirstImageCover(File $file, int $itemId, string $containerType): ?DataDownloadResponse {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'library-archive-cover-');
        if ($temporaryPath === false) {
            return null;
        }
        try {
            if (!$this->copyFileToTemporaryPath($file, $temporaryPath)) {
                return null;
            }
            $actualContainerType = $this->actualContainerType($temporaryPath);
            if ($actualContainerType !== $containerType) {
                return null;
            }
            $archiveCover = $this->archiveCoverService->firstImageCover($temporaryPath, $actualContainerType);
            if (($archiveCover['content'] ?? null) === null || ($archiveCover['mimeType'] ?? null) === null) {
                $reason = (string)($archiveCover['status'] ?? 'blocked-archive-cover');
                if (in_array($reason, ['blocked-extractor-timeout', 'blocked-resource-limit'], true)) {
                    $this->auditArchiveBlock($itemId, $reason);
                }
                return null;
            }
            $status = $actualContainerType === 'application/x-7z-compressed' ? 'sevenzip-first-image' : 'rar-first-image';
            return $this->coverResponse(
                (string)$archiveCover['content'],
                'library-cover-' . $itemId . '.' . $this->coverExtension((string)$archiveCover['mimeType']),
                (string)$archiveCover['mimeType'],
                $status,
                'inspect-only; files are left as-is; ' . (string)$archiveCover['reason'],
                3600,
                $this->isRefreshRequest()
            );
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($temporaryPath);
        }
    }

    private function auditArchiveBlock(int $itemId, string $reason): void {
        $this->securityAudit?->warning('library.archive_cover.blocked', $this->userSession->getUser()?->getUID() ?? '', 'extract', 'archive_cover', 'blocked', [
            'target_id' => $itemId,
            'reason' => $reason,
        ]);
    }

    private function actualContainerType(string $temporaryPath): string {
        $handle = @fopen($temporaryPath, 'r');
        if (!is_resource($handle)) {
            return 'unavailable';
        }
        $magic = (string)fread($handle, 8);
        fclose($handle);
        if (str_starts_with($magic, "PK\x03\x04")) {
            return 'application/zip';
        }
        if (str_starts_with($magic, "7z\xBC\xAF\x27\x1C")) {
            return 'application/x-7z-compressed';
        }
        if (str_starts_with($magic, "Rar!\x1A\x07")) {
            return 'application/x-rar-compressed';
        }
        return 'unknown:' . bin2hex($magic);
    }

    private function copyFileToTemporaryPath(File $file, string $temporaryPath): bool {
        if ($file->getSize() > ArchiveCoverService::MAX_SOURCE_BYTES) return false;
        $source = $file->fopen('r');
        if (!is_resource($source)) {
            return false;
        }
        try {
            return $this->archiveCoverService->copyArchiveSource($source, $temporaryPath);
        } finally {
            fclose($source);
        }
    }

    private function zipEntryAllowed(mixed $stat, int $sourceBytes, int $maximumBytes): bool {
        if (!is_array($stat)) {
            return false;
        }
        $size = (int)($stat['size'] ?? -1);
        $compressedSize = (int)($stat['comp_size'] ?? 0);
        return $size >= 0 && $size <= $maximumBytes
            && $this->archiveCoverService->entryWithinBudget($size, $compressedSize, $sourceBytes);
    }

    /** Validate the whole ZIP while member sizes are available, not only the selected cover. */
    private function zipArchiveWithinBudget(ZipArchive $zip, int $sourceBytes): bool {
        $metadataBytes = 0;
        $totalUncompressed = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $stat = $zip->statIndex($index);
            if (!is_string($name) || !$this->archiveCoverService->isSafeZipMemberName($name) || !is_array($stat)) {
                return false;
            }
            $nameBytes = strlen($name);
            if ($nameBytes > ArchiveCoverService::MAX_METADATA_BYTES - $metadataBytes) {
                return false;
            }
            $metadataBytes += $nameBytes;
            $size = $stat['size'] ?? null;
            if (!is_int($size) || $size < 0) {
                return false;
            }
            $totalUncompressed = $this->archiveCoverService->addUncompressedToAggregate($totalUncompressed, $size, $sourceBytes);
            if ($totalUncompressed === null) {
                return false;
            }
        }
        return true;
    }

    private function coverMimeType(string $name): ?string {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
    }

    private function coverExtension(string $mimeType): string {
        return match ($mimeType) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            default => 'jpg',
        };
    }

    private function findCoverSource(string $userId, int $itemId): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('f.file_id', 'i.cover_revision')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->where($qb->expr()->eq('i.id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('f.user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();

        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }

        return $row;
    }

    private function findUserFileById(string $userId, int $fileId): ?File {
        $nodes = $this->rootFolder->getUserFolder($userId)->getById($fileId);
        foreach ($nodes as $node) {
            if ($node instanceof File) {
                return $node;
            }
        }
        return null;
    }

    private function placeholderResponse(string $label, string $reason = 'preview-unavailable'): DataDownloadResponse {
        $safeLabel = htmlspecialchars(mb_substr($label, 0, 3), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="360" height="520" viewBox="0 0 360 520" role="img" aria-label="Library cover placeholder">'
            . '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#e8edf7"/><stop offset="1" stop-color="#ccd8ea"/></linearGradient></defs>'
            . '<rect width="360" height="520" rx="24" fill="url(#g)"/>'
            . '<rect x="34" y="42" width="292" height="436" rx="18" fill="rgba(255,255,255,0.55)" stroke="rgba(20,44,74,0.16)"/>'
            . '<text x="180" y="276" text-anchor="middle" font-family="sans-serif" font-size="64" font-weight="700" fill="#46627f">' . $safeLabel . '</text>'
            . '</svg>';

        return $this->coverResponse(
            $svg,
            'library-cover-placeholder.svg',
            'image/svg+xml',
            'placeholder',
            $reason,
            300,
            $this->isRefreshRequest()
        );
    }

    private function isRefreshRequest(): bool {
        return (string)$this->request->getParam('refresh', '0') === '1';
    }

    private function coverResponse(string $content, string $filename, string $mimeType, string $status, string $reason, int $maxAge, bool $refreshRequested = false): DataDownloadResponse {
        if ($this->thumbnails !== null && $this->thumbnailContext !== null && !$this->thumbnailHit) {
            $rendered = $this->thumbnails->render($content, $mimeType);
            if ($rendered === null) {
                // Generated SVG is small and never decoded as a raster.
                return $this->placeholderResponse('LIB', 'thumbnail-unavailable');
            }
            [$content, $mimeType] = $rendered;
            $filename = pathinfo($filename, PATHINFO_FILENAME) . '.' . $this->coverExtension($mimeType);
            $this->thumbnails->put(...[...$this->thumbnailContext, ['content' => $content, 'mime' => $mimeType, 'filename' => $filename, 'status' => $status, 'reason' => $reason]]);
        }
        $headers = [
            'X-Library-Thumbnail-Cache' => $this->thumbnailHit ? 'hit' : 'miss',
            'Cache-Control' => ($refreshRequested || $reason === 'browser-pdf-first-page') ? 'private, no-store' : 'private, max-age=' . $maxAge,
            'X-Library-Cover-Status' => $status,
            'X-Library-Cover-Reason' => mb_substr($reason, 0, 160),
        ];
        if ($refreshRequested) {
            $headers['X-Library-Cover-Refresh'] = 'refresh-requested';
        }
        $durationMs = $this->clock->elapsedMs($this->coverStartedAt);
        $safeStatus = in_array($status, ['manual-cover', 'preview', 'epub-cover', 'cbz-first-image', 'sevenzip-first-image', 'rar-first-image', 'placeholder'], true) ? $status : 'placeholder';
        $context = ['event_schema' => 1, 'status' => $safeStatus, 'refresh_requested' => $refreshRequested,
            'duration_ms' => $durationMs, 'returned_bytes' => strlen($content)];
        try {
            if ($durationMs >= 1000) { $this->logger->warning('library.cover.slow', $context); }
            else { $this->logger->debug('library.cover.built', $context); }
        } catch (Throwable) {
            // Operational logging must not break cover responses.
        }

        return new DataDownloadResponse(
            $content,
            $filename,
            $mimeType,
            200,
            $headers
        );
    }

    private function coverInitials(string $name): string {
        $base = trim((string)pathinfo($name, PATHINFO_FILENAME));
        if ($base === '') {
            return 'LIB';
        }
        return mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N}]+/u', '', $base) ?: 'LIB', 0, 3));
    }
}
