<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Presentation\BookDetailsUrl;

use OCA\Library\AppInfo\Application;
use OCA\Library\Exception\BatchLimitExceededException;
use OCA\Library\Exception\MetadataConflictException;
use OCA\Library\Service\ItemService;
use OCA\Library\Service\ComicVineReview;
use OCA\Library\Service\SelectedItemIds;
use OCA\Library\Service\SafeDiagnostics;
use OCA\Library\Service\SecurityAuditLogger;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Util;

final class ItemController extends Controller {
    private ?SecurityAuditLogger $securityAudit = null;

    public function __construct(
        string $appName,
        IRequest $request,
        private ItemService $itemService,
        private IUserSession $userSession,
        private IURLGenerator $urlGenerator,
        private IRootFolder $rootFolder,
        private ?IFactory $l10nFactory = null,
        ?SecurityAuditLogger $securityAudit = null,
        private ?\OCA\Library\Service\MetadataBatchService $lookups = null,
        private ?\OCA\Library\Service\FileSyncRuns $fileSync = null,
        private ?\OCP\IConfig $config = null,
    ) {
        parent::__construct($appName, $request);
        $this->securityAudit = $securityAudit;
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function open(int $itemId): RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user !== null) {
            $item = $this->itemService->findItem($user->getUID(), $itemId);
            if ($item !== null) {
                try {
                    $folder = $this->rootFolder->getUserFolder($user->getUID());
                } catch (\Throwable) {
                    $folder = null;
                }
                if ($folder !== null) {
                    try {
                        foreach ($folder->getById((int)$item['fileId']) as $node) {
                            if ($node instanceof File && $node->isReadable() && $node->getStorage()->file_exists($node->getInternalPath())) {
                                return $this->openFile($itemId, $node);
                            }
                        }
                    } catch (\Throwable) {
                        // A stale file ID must not prevent lookup by its saved path.
                    }
                    try {
                        // External storage can assign new Nextcloud IDs after a remount.
                        // Resolve the indexed path without changing Library's metadata or lists.
                        $node = $folder->get((string)$item['cachedPath']);
                        if ($node instanceof File && $node->isReadable() && $node->getStorage()->file_exists($node->getInternalPath())) {
                            return $this->openFile($itemId, $node);
                        }
                    } catch (\Throwable) {
                        // A missing or inaccessible source should stay on this publication.
                    }
                }

                return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?details=' . $itemId . '&openUnavailable=1');
            }
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
    }

    private function openFile(int $itemId, File $file): RedirectResponse {
        $format = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
        if (($format === 'epub' && \OCA\Library\Reader\ReaderSource::supports($file))
            || in_array($format, \OCA\Library\Reader\FixedPageSource::FORMATS, true)) {
            $params = ['itemId' => $itemId];
            $readerReturnTo=$this->request->getParam('readerReturnTo','');
            if (is_string($readerReturnTo) && strlen($readerReturnTo)<=4096 && str_starts_with($readerReturnTo,'/') && !str_starts_with($readerReturnTo,'//')) {
                $params['readerReturnTo']=$readerReturnTo;
            }
            return new RedirectResponse($this->urlGenerator->linkToRoute($format === 'epub' ? 'library.reader.show' : 'library.fixed_reader.show', $params));
        }
        return new RedirectResponse($this->urlGenerator->getAbsoluteURL('/f/' . $file->getId()));
    }

    #[NoAdminRequired]
    public function recordOpen(int $itemId): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new JSONResponse(['recorded' => false], 401, [
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $item = $this->itemService->markOpened($user->getUID(), $itemId);
        return new JSONResponse(['recorded' => $item !== null], $item !== null ? 200 : 404, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[NoAdminRequired]
    public function saveFileSyncPreference(string $enabled = '0'): RedirectResponse|JSONResponse {
        $uid = $this->userSession->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 401);
        if (!in_array($enabled, ['0', '1'], true)) return new JSONResponse([], 422);
        $this->config->setUserValue($uid, 'library', 'sync_manual_edits', $enabled);
        return new RedirectResponse($this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']) . '#library-settings-metadata-heading');
    }

    #[NoAdminRequired]
    public function update(int $itemId): RedirectResponse|JSONResponse|TemplateResponse {
        $user = $this->userSession->getUser();
        $metadataAutosave = (string)$this->request->getParam('metadataAutosave', '0') === '1';
        $queueFileSync = $metadataAutosave && (string)$this->request->getParam('queueFileSync', '0') === '1';
        $fileSyncStatus = null;
        $syncRun = null;
        if ($user === null) {
            return $metadataAutosave
                ? new JSONResponse(['saved' => false, 'error' => 'Sign in to edit this publication.'], 401, ['Cache-Control' => 'private, no-store'])
                : new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
        }
        $usePreference = $metadataAutosave && $this->request->getParam('useFileSyncPreference') === '1'
            && $this->config?->getUserValue($user->getUID(), 'library', 'sync_manual_edits', '0') === '1';
        $queueFileSync = $queueFileSync || $usePreference;
        if ($user !== null) {
            $draft = [];
            try {
                $revision = (string)$this->request->getParam('metadataRevision', '');
                if (preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1) throw new MetadataConflictException('metadata_revision_required');
                $stamp = $this->request->getParam('outcomeStamp');
                if ($stamp !== null) {
                    $live = (array)\OCP\Server::get(\OCA\Library\Service\EditOutcomePreview::class)->forSelection($user->getUID(),[$itemId])['stamps'];
                    if (($live[$itemId] ?? null) !== $stamp) throw new MetadataConflictException('metadata_changed');
                }
                $fileApproval = $metadataAutosave ? $this->request->getParam('fileChangeApproval') : null;
                if ($fileApproval !== null) {
                    if (!is_string($fileApproval) || !preg_match('/^[a-f0-9]{64}$/D', $fileApproval)) throw new \InvalidArgumentException();
                    $renameMode = $this->request->getParam('fileChangeRule');
                    if (!in_array($renameMode, ['current-shelf','author-title-year'], true)) throw new \InvalidArgumentException();
                    $beforeFiling = $this->itemService->findItem($user->getUID(), $itemId);
                    if (!$beforeFiling) throw new \InvalidArgumentException();
                    $previousNames = \OCP\Server::get(\OCA\Library\Service\FilingTransfer::class)->inlineOrigin($user->getUID(), $beforeFiling);
                }
                $creatorNames = null;
                $simpleEditor = (string)$this->request->getParam('simpleEditor', '0') === '1';
                if (!$simpleEditor && $this->request->getParam('creatorFormat') === 'lines') {
                    $input = $this->request->getParam('creators', '');
                    $parts = is_array($input) ? $input : explode("\n", (string)$input);
                    $creatorNames = \OCA\Library\Service\AuthorNames::normalize(array_values(array_filter(array_map(static fn($s) => is_string($s) ? trim($s) : $s, $parts), static fn($s) => $s !== '')));
                }
                $draft = [
                    'publicationType' => (string)$this->request->getParam('publicationType', 'other'),
                    'title' => (string)$this->request->getParam('title', ''),
                    'subtitle' => (string)$this->request->getParam('subtitle', ''),
                    'publication' => (string)$this->request->getParam('publication', ''),
                    'publicationDate' => (string)$this->request->getParam('publicationDate', ''),
                    'language' => $this->normalizeRequestList($this->request->getParam('language', $this->request->getParam('language[]', ''))),
                    'publisher' => (string)$this->request->getParam('publisher', ''),
                    'description' => (string)$this->request->getParam('description', ''),
                    'subjects' => $this->normalizeRequestValueList($this->request->getParam('subjects', $this->request->getParam('subjects[]', ''))),
                    'classifications' => $this->normalizeRequestValueList($this->request->getParam('classifications', $this->request->getParam('classifications[]', ''))),
                    'personalRating' => (string)$this->request->getParam('personalRating', ''),
                    'identifiers' => $this->normalizeIdentifierRequest($this->request->getParam('identifiers', [])),
                ];
                foreach (['printedIssue','coverDateEnd','coverDateLabel'] as $field) {
                    $value = $this->request->getParam($field);
                    if ($value !== null) $draft[$field] = (string)$value;
                }
                if ($simpleEditor) {
                    // The compact editor sends only changed fields. Preserve imported
                    // values that may need separate review, such as an unknown language.
                    foreach (array_keys($draft) as $field) {
                        if ($field === 'identifiers') {
                            if ((string)$this->request->getParam('identifiersPresent', '0') !== '1') unset($draft[$field]);
                        } elseif ($this->request->getParam($field, $this->request->getParam($field . '[]', null)) === null) {
                            unset($draft[$field]);
                        }
                    }
                } else {
                    $draft['creators'] = $creatorNames !== null ? implode('; ', $creatorNames) : $this->normalizeCreatorInput($this->request->getParam('creators', ''));
                    foreach (array_filter([
                        'authors' => $this->request->getParam('authors', $creatorNames),
                        'series' => $this->request->getParam('series'),
                        'seriesNumber' => $this->request->getParam('seriesNumber'),
                        'genre' => $this->request->getParam('genre'),
                    ], static fn(mixed $value): bool => $value !== null) as $field => $value) $draft[$field] = $value;
                }
                $links = null;
                if ($simpleEditor) {
                    $rawLinks = $this->request->getParam('editorLinks', '');
                    if (!is_string($rawLinks) || strlen($rawLinks) > 8192) throw new \InvalidArgumentException('editor_links');
                    $links = json_decode($rawLinks, true);
                    if (!is_array($links) || array_is_list($links)) throw new \InvalidArgumentException('editor_links');
                }
                $rawApproval=$this->request->getParam('lookupApproval','');
                if (!is_string($rawApproval) || strlen($rawApproval)>4096) throw new \InvalidArgumentException('lookup_approval');
                $reviewRevision = $this->request->getParam('reviewRevision');
                if ($reviewRevision !== null && !is_string($reviewRevision)) throw new \InvalidArgumentException('review_revision');
                $approval = $rawApproval === '' ? [] : json_decode($rawApproval, true);
                if (!is_array($approval)) throw new \InvalidArgumentException('lookup_approval');
                if ($rawApproval !== '' && !array_key_exists('comicVineToken', $approval)) {
                    $savedReviewRevision = ($this->lookups ?? \OC::$server->get(\OCA\Library\Service\MetadataBatchService::class))->saveEditor($user->getUID(),$itemId,$approval,$draft,$revision,$links,$reviewRevision, $queueFileSync, $fileSyncStatus, $syncRun,$this->request->getParam('queueFileSync')==='0' && $this->request->getParam('inheritShelf')!=='1');
                } else {
                    $sources = null;
                    $historySource = [];
                    if (array_key_exists('comicVineToken', $approval)) {
                        if ($links === null) throw new \InvalidArgumentException('editor_links');
                        // Browsers encode textarea line breaks as CRLF in form submissions.
                        if (isset($draft['description'])) $draft['description'] = str_replace(["\r\n", "\r"], "\n", $draft['description']);
                        [$sources, $historySource] = \OCP\Server::get(ComicVineReview::class)->accept(
                            $user->getUID(), $itemId, $revision, $approval, $draft, $links
                        );
                    }
                    $afterSave = $queueFileSync ? function (array $before, array $after) use ($user, $itemId, &$fileSyncStatus, &$syncRun): void {
                        $sync = $this->fileSync ??= \OC::$server->get(\OCA\Library\Service\FileSyncRuns::class);
                        try {
                            $fileSyncStatus = $sync->queueEdit($user->getUID(), $itemId, $before, $after, $syncRun) ? 'queued' : 'unchanged';
                        } catch (\DomainException|\LengthException|\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Files\ConnectionLostException) {
                            $fileSyncStatus = 'unavailable';
                        }
                    } : ($this->request->getParam('queueFileSync') === '0' && $this->request->getParam('inheritShelf')!=='1' ? fn(array $before,array $after)=>\OCA\Library\Service\ManagedShelfEvents::localOnly(\OCP\Server::get(\OCP\IDBConnection::class),$user->getUID(),$itemId,$before,$after) : null);
                    $saved = $this->itemService->updateItem($user->getUID(), $itemId, $draft, $revision, $links, $sources, reviewRevision: $reviewRevision, afterSave: $afterSave, historySource: $historySource);
                    $savedReviewRevision = $saved ? \OCA\Library\Service\CurationInboxService::revision($saved) : null;
                }
            } catch (\OutOfBoundsException $e) {
                return $metadataAutosave
                    ? new JSONResponse(['saved' => false, 'error' => 'Publication not found.'], 404, ['Cache-Control' => 'private, no-store'])
                    : new TemplateResponse('core', '404', [], 'guest', 404);
            } catch (MetadataConflictException $e) {
                $message = 'This publication changed since you opened it. Reload the details before saving again.';
                if ($metadataAutosave) return new JSONResponse(['saved' => false, 'error' => $message], 409, ['Cache-Control' => 'private, no-store']);
                $current = $this->itemService->findItem($user->getUID(), $itemId);
                if ($current === null) return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
                Util::addStyle(Application::APP_ID, 'style');
                \OCP\Util::addStyle('library', 'ui-contract');
        \OCA\Library\Service\UiAssets::maintenance();
                $response = new TemplateResponse(Application::APP_ID, 'metadata-conflict', [
                    'message' => $message,
                    'draft' => $draft,
                    'current' => $current,
                    'updateUrl' => $this->urlGenerator->linkToRoute('library.item.update', ['itemId' => $itemId]),
                    'detailsUrl' => BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]),
                ], 'user', 409);
                $response->addHeader('Cache-Control', 'private, no-store');
                return $response;
            } catch (\DomainException $e) {
                return new JSONResponse(['saved'=>false,'error'=>'The lookup approval or cover has expired. Compare the edition again before saving.'],409,['Cache-Control'=>'private, no-store']);
            } catch (\InvalidArgumentException $e) {
                $safeError = $this->safeValidationError($e);
                if ($metadataAutosave) {
                    return new JSONResponse(['saved' => false, 'error' => $safeError], 422, [
                        'Cache-Control' => 'private, no-store',
                    ]);
                }
                $returnTo = (string)$this->request->getParam('returnTo', '');
                if ($returnTo === 'details') {
                    return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, [
                        'itemId' => $itemId,
                        'metadataError' => $safeError,
                    ]));
                }
                return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
            }
        }

        $returnTo = (string)$this->request->getParam('returnTo', '');
        if ($metadataAutosave) {
            $saved = $this->itemService->findItem($user->getUID(), $itemId);
            $payload = ['saved' => true, 'reviewRevision' => $savedReviewRevision, 'metadataRevision' => $saved['metadataRevision'] ?? null];
            if ($fileApproval !== null && $fileSyncStatus==='unavailable') {
                $payload['filingError']=true;
            } elseif ($fileApproval !== null) {
                try {
                    $sameAuthors = array_column($beforeFiling['canonicalAuthors'] ?? [], 'id') === array_column($saved['canonicalAuthors'] ?? [], 'id');
                    $payload['filingJob'] = \OCP\Server::get(\OCA\Library\Service\FilingJobs::class)->queueInline($user->getUID(), $itemId, $previousNames, $sameAuthors, $renameMode, $fileApproval, $syncRun, immediate: true);
                } catch (\Throwable $e) {
                    $payload['filingError'] = true;
                }
            }
            if ($queueFileSync) $payload['fileSyncStatus'] = $fileSyncStatus;
            if ($syncRun !== null) $payload['fileSyncRun']=$syncRun;
            return new JSONResponse($payload, 200, [
                'Cache-Control' => 'private, no-store',
            ]);
        }
        if ($returnTo === 'details') {
            return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId, 'metadataSaved' => '1']));
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
    }

    #[NoAdminRequired]
    public function resetfield(int $itemId): RedirectResponse|JSONResponse {
        $field = (string)$this->request->getParam('field', '');
        $user = $this->userSession->getUser();
        $returnTo = (string)$this->request->getParam('returnTo', '');
        if ($returnTo === 'review') {
            if ($user === null) {
                return new JSONResponse(['applied' => false], 401, ['Cache-Control' => 'private, no-store']);
            }
            try {
                $applied = $this->itemService->resetFieldToScannerCandidate($user->getUID(), $itemId, $field);
            } catch (\Throwable) {
                return new JSONResponse(['applied' => false], 500, ['Cache-Control' => 'private, no-store']);
            }
            return new JSONResponse(['applied' => $applied], $applied ? 200 : 409, ['Cache-Control' => 'private, no-store']);
        }
        if ($user !== null) {
            $this->itemService->resetFieldToScannerCandidate($user->getUID(), $itemId, $field);
        }

        if ($returnTo === 'details') {
            return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]));
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
    }

    #[NoAdminRequired]
    public function resetfields(int $itemId): RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user !== null) {
            $this->itemService->resetAllFieldsToScannerCandidates($user->getUID(), $itemId);
        }

        $returnTo = (string)$this->request->getParam('returnTo', '');
        if ($returnTo === 'details') {
            return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]));
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
    }

    #[NoAdminRequired]
    public function batchresetfilteredfields(): RedirectResponse {
        $user = $this->userSession->getUser();
        $filters = $this->catalogueFiltersFromRequest();
        $result = ['requestedItems' => 0, 'resetItems' => 0, 'skippedItems' => 0];
        if ($user !== null) {
            try {
                $itemIds = SelectedItemIds::parse($this->request->getParam('itemIds', null));
                $result = $this->itemService->bulkResetFieldsToScannerCandidates($user->getUID(), $itemIds);
                $this->securityAudit?->warning('library.metadata_batch.reset', $user->getUID(), 'reset', 'metadata_batch', 'success', [
                    'target_count' => (int)($result['requestedItems'] ?? count($itemIds)),
                    'reason' => 'scanner_candidate_reset',
                ]);
            } catch (BatchLimitExceededException $e) {
                $this->securityAudit?->warning('library.metadata_batch.limit_rejected', $user->getUID(), 'reset', 'metadata_batch', 'rejected', [
                    'target_count' => 0,
                    'reason' => 'batch_limit_exceeded',
                ]);
                return $this->batchLimitRedirect($filters);
            } catch (\InvalidArgumentException $e) {
                $this->securityAudit?->warning('library.metadata_batch.selection_rejected', $user->getUID(), 'reset', 'metadata_batch', 'rejected', [
                    'target_count' => 0,
                    'reason' => 'invalid_selection',
                ]);
                return $this->batchSelectionRedirect($filters);
            }
        }

        $query = array_filter($filters, static fn (string $value): bool => $value !== '');
        $query['batchMetadataResetResult'] = '1';
        $query['batchMetadataRequested'] = (string)($result['requestedItems'] ?? 0);
        $query['batchMetadataReset'] = (string)($result['resetItems'] ?? 0);
        $query['batchMetadataSkipped'] = (string)($result['skippedItems'] ?? 0);
        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query($query));
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function batchpreviewmetadataedit(): TemplateResponse {
        $user = $this->userSession->getUser();
        $filters = $this->catalogueFiltersFromRequest();
        $result = [
            'batchMetadataEditPreviewResult' => true,
            'previewOnly' => true,
            'requestedItems' => 0,
            'changedItems' => 0,
            'unchangedItems' => 0,
            'skippedItems' => 0,
            'examples' => [],
        ];
        $itemIds = [];
        if ($user !== null) {
            try {
                $itemIds = SelectedItemIds::parse($this->request->getParam('itemIds', null));
                $result = array_merge($result, $this->itemService->previewBatchMetadataEdit($user->getUID(), $itemIds,
                    (string)$this->request->getParam('bulkEditField', ''),
                    (string)$this->request->getParam('bulkEditValue', ''),
                ));
            } catch (BatchLimitExceededException $e) {
                $result['batchMetadataEditPreviewResult'] = false;
                $result['batchLimitError'] = true;
                $result['error'] = $e->getMessage();
            } catch (\InvalidArgumentException $e) {
                $result['batchMetadataEditPreviewResult'] = false;
                $result['batchSelectionError'] = true;
                $result['error'] = $e->getMessage();
            }
        }
        Util::addStyle('library', 'style');
        \OCP\Util::addStyle('library', 'ui-contract');
        \OCA\Library\Service\UiAssets::maintenance();
        $language = $this->l10nFactory?->findLanguage($this->appName) ?? 'en';
        return new TemplateResponse($this->appName, 'batch-metadata-edit-preview', [
            'catalogueUrl' => $this->urlGenerator->linkToRoute('library.page.index'),
            'languageUrl' => $this->urlGenerator->linkToRoute('library.language_review.index'),
            'valueMappingsUrl' => $this->urlGenerator->linkToRoute('library.value_mapping.index'),
            'settingsUrl' => $this->urlGenerator->getAbsoluteURL('/settings/user/library'),
            'language' => $language,
            'direction' => $this->l10nFactory?->getLanguageDirection($language) ?? 'ltr',
            'result' => $result,
            'filters' => array_filter($filters, static fn (string $value): bool => $value !== ''),
            'itemIds' => $itemIds,
            'applyUrl' => $this->urlGenerator->linkToRoute('library.item.batchapplymetadataedit'),
            'backUrl' => $this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query(array_filter($filters, static fn (string $value): bool => $value !== '')),
        ]);
    }

    #[NoAdminRequired]
    public function batchapplymetadataedit(): RedirectResponse {
        $user = $this->userSession->getUser();
        $filters = $this->catalogueFiltersFromRequest();
        $result = ['requestedItems' => 0, 'appliedItems' => 0, 'unchangedItems' => 0, 'skippedItems' => 0];
        if ($user !== null && (string)$this->request->getParam('confirmBatchMetadataApply', '') === 'APPLY') {
            try {
                $itemIdsParamPresent = array_key_exists('itemIds', $this->request->getParams());
                $requestedItemIds = $this->request->getParam('itemIds', null);
                $explicitItemIds = SelectedItemIds::parse($itemIdsParamPresent ? $requestedItemIds : null);
                $revisions=json_decode((string)$this->request->getParam('revisions',''),true);
                if (!is_array($revisions)) $revisions=[];
                $result = $this->itemService->applyBatchMetadataEdit($user->getUID(), $explicitItemIds,
                        (string)$this->request->getParam('bulkEditField', ''),
                        (string)$this->request->getParam('bulkEditValue', ''), $revisions,
                    );
                $this->securityAudit?->warning('library.metadata_batch.edit', $user->getUID(), 'edit', 'metadata_batch', 'success', [
                    'target_count' => (int)($result['requestedItems'] ?? count($explicitItemIds)),
                    'reason' => 'batch_metadata_edit',
                ]);
            } catch (BatchLimitExceededException $e) {
                $this->securityAudit?->warning('library.metadata_batch.limit_rejected', $user->getUID(), 'edit', 'metadata_batch', 'rejected', [
                    'target_count' => 0,
                    'reason' => 'batch_limit_exceeded',
                ]);
                return $this->batchLimitRedirect($filters);
            } catch (\InvalidArgumentException $e) {
                $this->securityAudit?->warning('library.metadata_batch.selection_rejected', $user->getUID(), 'edit', 'metadata_batch', 'rejected', [
                    'target_count' => 0,
                    'reason' => 'invalid_selection',
                ]);
                return $this->batchSelectionRedirect($filters);
            }
        }

        $query = array_filter($filters, static fn (string $value): bool => $value !== '');
        $query['batchMetadataApplyResult'] = '1';
        $query['batchMetadataRequested'] = (string)($result['requestedItems'] ?? 0);
        $query['batchMetadataApplied'] = (string)($result['appliedItems'] ?? 0);
        $query['batchMetadataUnchanged'] = (string)($result['unchangedItems'] ?? 0);
        $query['batchMetadataSkipped'] = (string)($result['skippedItems'] ?? 0);
        $query['batchMetadataField'] = (string)($result['field'] ?? (string)$this->request->getParam('bulkEditField', ''));
        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query($query));
    }

    private function catalogueFiltersFromRequest(): array {
        $filters = ['rules' => \OCA\Library\Service\CatalogueRules::normalize($this->request->getParam('rules', '')), 'presence' => \OCA\Library\Service\ValuePresence::normalize($this->request->getParam('presence', ''))];
        foreach (['q', 'searchScope', 'type', 'publication', 'year', 'creator', 'format', 'tag', 'shelf', 'folder', 'status', 'workflowStatus', 'subject', 'subjectFilters', 'classification', 'scannerConflicts', 'starred', 'recentlyOpened', 'markedForDeletion', 'needsMetadata', 'coverReview', 'noCreator', 'noPublication', 'noDate', 'titleFromFilename', 'noDescription', 'unsupportedContainer', 'weakMetadata', 'unreviewedImports', 'sort'] as $key) {
            $filters[$key] = trim((string)$this->request->getParam($key, ''));
        }
        $statistic = $this->request->getParam('statistic', '');
        if ($statistic !== '') {
            $filters['statistic'] = \OCA\Library\Service\LibraryStatisticsFilter::requestValue($statistic);
            $filters['genreId'] = trim((string)$this->request->getParam('genreId', ''));
        }
        if ($filters['sort'] === '') {
            $filters['sort'] = 'title';
        }
        return $filters;
    }

    private function batchLimitRedirect(array $filters): RedirectResponse {
        $query = array_filter($filters, static fn (string $value): bool => $value !== '');
        $query['batchLimitError'] = '1';
        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query($query));
    }

    private function batchSelectionRedirect(array $filters): RedirectResponse {
        $query = array_filter($filters, static fn (string $value): bool => $value !== '');
        $query['batchSelectionError'] = '1';
        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index') . '?' . http_build_query($query));
    }

    #[NoAdminRequired]
    public function star(int $itemId): RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user !== null) {
            $this->itemService->setStarred($user->getUID(), $itemId, (string)$this->request->getParam('starred', '') === '1');
        }

        $returnTo = (string)$this->request->getParam('returnTo', '');
        if ($returnTo === 'details') {
            return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]));
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
    }

    #[NoAdminRequired]
    public function markForDeletion(int $itemId): JSONResponse {
        $headers = ['Cache-Control' => 'private, no-store'];
        $user = $this->userSession->getUser();
        if ($user === null) return new JSONResponse(['error' => 'unauthenticated'], 401, $headers);
        $value = $this->request->getParam('marked', null);
        if ($value !== '0' && $value !== '1') return new JSONResponse(['error' => 'invalid_mark'], 422, $headers);
        $markedAt = $this->itemService->setMarkedForDeletion($user->getUID(), $itemId, $value === '1');
        if ($markedAt === null) return new JSONResponse(['error' => 'not_found'], 404, $headers);
        return new JSONResponse(['markedForDeletionAt' => $markedAt > 0 ? $markedAt : null], 200, $headers);
    }

    #[NoAdminRequired]
    public function personalRating(int $itemId): JSONResponse {
        $headers = ['Cache-Control' => 'private, no-store'];
        $user = $this->userSession->getUser();
        if ($user === null) return new JSONResponse(['error' => 'unauthenticated'], 401, $headers);
        try {
            $rating = $this->request->getParam('personalRating', '');
            $revision = $this->request->getParam('metadataRevision', '');
            if ((!is_string($rating) && !is_int($rating)) || !is_string($revision)) throw new \InvalidArgumentException('rating');
            return new JSONResponse($this->itemService->setPersonalRating($user->getUID(), $itemId, $rating, $revision), 200, $headers);
        } catch (MetadataConflictException) {
            return new JSONResponse(['error' => 'metadata_changed'], 409, $headers);
        } catch (\OutOfBoundsException) {
            return new JSONResponse(['error' => 'not_found'], 404, $headers);
        } catch (\InvalidArgumentException) {
            return new JSONResponse(['error' => 'invalid_rating'], 422, $headers);
        }
    }

    #[NoAdminRequired]
    public function workflowStatus(int $itemId): RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user !== null) {
            $this->itemService->setWorkflowStatus($user->getUID(), $itemId, (string)$this->request->getParam('workflowStatus', ''));
        }

        $returnTo = (string)$this->request->getParam('returnTo', '');
        if ($returnTo === 'details') {
            return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]));
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
    }

    #[NoAdminRequired]
    public function forgetMissing(int $itemId): RedirectResponse {
        $user = $this->userSession->getUser();
        if ($user !== null) {
            $this->itemService->forgetMissingItem($user->getUID(), $itemId);
        }

        $returnTo = (string)$this->request->getParam('returnTo', '');
        if ($returnTo === 'details') {
            $item = $user !== null ? $this->itemService->findItem($user->getUID(), $itemId) : null;
            if ($item !== null) {
                return new RedirectResponse(BookDetailsUrl::forItem($this->urlGenerator, ['itemId' => $itemId]));
            }
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute('library.page.index'));
    }

    /**
     * @param mixed $value
     * @return array<int, array{scheme:string,displayValue:string}>
     */
    private function normalizeIdentifierRequest(mixed $value): array {
        if (!is_array($value)) {
            return [];
        }
        $normalized = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }
            $scheme = strtolower(trim((string)($row['scheme'] ?? '')));
            $displayValue = trim((string)($row['displayValue'] ?? ''));
            if ($displayValue !== '' && in_array($scheme, ['isbn', 'issn', 'asin', 'ggkey'], true)) {
                $normalized[] = ['scheme' => $scheme, 'displayValue' => $displayValue];
            }
        }
        return $normalized;
    }

    /**
     * @param mixed $value
     */
    private function normalizeCreatorInput(mixed $value): string {
        $parts = is_array($value) ? $value : (preg_split('/[;\n]+/u', (string)$value) ?: []);
        $normalized = [];
        foreach ($parts as $part) {
            $entry = trim((string)$part);
            if ($entry !== '') {
                $normalized[] = $entry;
            }
        }
        return implode('; ', $normalized);
    }

    /**
     * @param mixed $value
     */
    private function normalizeRequestList(mixed $value): string {
        $parts = is_array($value) ? $value : (preg_split('/[;,\n]+/u', (string)$value) ?: []);
        $normalized = [];
        foreach ($parts as $part) {
            $entry = trim((string)$part);
            if ($entry !== '') {
                $normalized[] = $entry;
            }
        }
        return implode('; ', $normalized);
    }

    /** Keep each submitted chip intact, including punctuation in its name. */
    private function normalizeRequestValueList(mixed $value): array {
        $parts = is_array($value) ? $value : (preg_split('/[;\n]+/u', (string)$value) ?: []);
        $normalized = [];
        foreach ($parts as $part) {
            if (!is_string($part)) continue;
            $entry = trim($part);
            if ($entry !== '') $normalized[] = $entry;
        }
        return $normalized;
    }

    private function safeValidationError(\InvalidArgumentException $e): string {
        $message = trim($e->getMessage());
        if ($message !== '' && SafeDiagnostics::sanitizePublicError($message) === $message) {
            return $message;
        }
        $diagnostic = SafeDiagnostics::fromThrowable(
            'metadata_validation_failed',
            'Metadata validation failed. Review the highlighted fields and try again.',
            $e,
        );
        SafeDiagnostics::log($diagnostic);
        return SafeDiagnostics::publicText($diagnostic);
    }
}
