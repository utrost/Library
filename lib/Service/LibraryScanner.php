<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Metadata\PublicationMetadataService;
use OCA\Library\Metadata\MetadataFastPathDecision;
use OCA\Library\Exception\ScanCancelledException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use Throwable;
use OCA\Library\Instrumentation\MonotonicClock;

final class LibraryScanner {
    private MonotonicClock $clock;
    /** @var array<string,int> */
    private array $metrics = [];
    /** @var array<string,bool> Whether each root had file rows before this scan began. */
    private array $reconciliationRoots = [];
    private array $managedRootScopes = [];
    private int $scanStartedAt = 0;
    private bool $observeLocal = false;
    private array $directRoots = [];
    private const SUPPORTED_MIME_TYPES = [
        'application/pdf',
        'application/epub+zip',
        'application/comicbook+zip',
        'application/x-cbz',
        'application/oebps-package+xml',
    ];

    public function __construct(
        private RootService $rootService,
        private FileIndexService $fileIndexService,
        private ItemService $itemService,
        private PublicationMetadataService $metadataService,
        private IRootFolder $rootFolder,
        ?MonotonicClock $clock = null,
        private ?ScanChangeJournal $changeJournal = null,
        private ?IncrementalScanPlanner $targetPlanner = null,
        private ?NamingRunService $namingRuns = null,
        private ?DirectDiskScan $directDiskScan = null,
        private ?LocalPublicationIdentity $localIdentity = null,
        private ?ShelfRelink $relink = null,
    ) {
        $this->clock = $clock ?? new MonotonicClock();
    }

    /** Absolute Files paths owned by nested shelves outside this scheduled job. */
    private array $excludedPaths = [];

    public function scanScheduledShelf(string $uid,int $id,bool $full,callable $progress): array {
        $roots = $this->rootService->listRoots($uid);
        $root = array_column($roots,null,'id')[$id] ?? null;
        if (!$root || !$root['enabled']) throw new \RuntimeException('Scoped root not found or disabled');
        $parent = rtrim($root['path'],'/').'/';
        try {
            foreach ($roots as $other) {
                if ($other['id'] !== $id && str_starts_with($other['path'],$parent)) {
                    $this->excludedPaths[] = '/'.$uid.'/files'.rtrim($other['path'],'/');
                }
            }
            return $full ? $this->scan($uid,$id,$progress) : $this->scanIncremental($uid,$progress,'',$id);
        } finally { $this->excludedPaths = []; }
    }

    private function excluded(string $absolute): bool {
        $path = rtrim($absolute,'/');
        foreach ($this->excludedPaths as $nested) if ($path === $nested || str_starts_with($path,$nested.'/')) return true;
        return false;
    }

    /** Scan coalesced changed directories, leaving event generations intact on failure. */
    public function scanIncremental(string $userId, ?callable $progress = null, string $afterHash = '', ?int $onlyRootId = null): array {
        $started = $this->beginMetrics();
        $roots = $this->filterRootsForScope($userId, $onlyRootId);
        $snapshot = $this->journal()->page($userId, $afterHash, ScanChangeJournal::PAGE_SIZE, $onlyRootId);
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $summary = $this->emptyChangeSummary();
        $indexed = 0; $units = 0; $errors = [];
        $refreshed = [];
        if ($afterHash === '') {
            $directRootIds = $this->directDiskScan?->rootIds() ?? [];
            foreach ($roots as $root) {
                $rootId = (int)$root['id'];
                if (!in_array($rootId, $directRootIds, true)) continue;
                $refreshed[$rootId] = true;
                $this->scanRoot($userId, $userFolder, $root, true, count($roots), $summary, $indexed, $units, $errors, $progress);
            }
        }
        $work = array_filter(($this->targetPlanner ??= new IncrementalScanPlanner())->plan($snapshot, $roots),
            static fn (array $entry): bool => !isset($refreshed[$entry['rootId']]));
        foreach ($work as &$entry) {
            if ($entry['folder'] || $this->excluded('/'.$userId.'/files'.$entry['path'])) continue;
            try {
                $live = $userFolder->get(ltrim($entry['path'], '/'));
                if ($live instanceof File && $live->getStorage()->file_exists($live->getInternalPath())) $entry['priority'] = 0;
            } catch (Throwable) {}
        }
        unset($entry);
        // Resolve live destinations before old/missing paths, including cross-root moves.
        usort($work, static fn($a, $b) => $a['priority'] <=> $b['priority']);
        foreach ($work as $entry) {
            $path = $entry['path'];
            if ($this->excluded('/'.$userId.'/files'.$path)) continue;
            $rootId = $entry['rootId'];
            try {
                $seen = [];
                if ($entry['folder']) {
                    try {
                        $folder = $this->resolveRootFolder($userFolder, $path);
                    } catch (NotFoundException) {
                        // A vanished mount must never be treated as an empty shelf.
                        foreach ($roots as $root) {
                            if ($root['path'] === $path) throw new \RuntimeException('Configured root is unavailable');
                        }
                        $summary['filesMissing'] += $this->fileIndexService->markMissingUnderPathExcept($userId, $rootId, $path, [], $this->absenceCheck($userFolder,$userId,$rootId));
                        continue;
                    }
                    $this->scanFolder($userId, $rootId, $folder, $seen, $summary, $indexed, $units,
                        function (int $count, int $traversal, string $current) use ($progress, $roots, &$errors, &$summary): void {
                            $this->reportProgress($progress, count($roots), $count, count($errors), 'Scanning changed directory', $summary, $traversal, $current);
                        });
                    $summary['filesMissing'] += $this->fileIndexService->markMissingUnderPathExcept($userId, $rootId, $path, $seen, $this->absenceCheck($userFolder,$userId,$rootId));
                } else {
                    $this->scanChangedFileTarget($userId, $rootId, $userFolder, $path, $summary, $indexed, $units, $progress, count($roots));
                }
            } catch (ScanCancelledException $e) { throw $e;
            } catch (Throwable $e) {
                $diagnostic = SafeDiagnostics::fromThrowable('root_scan_failed','Changed directory scan failed. Retry or run a full scan.', $e,
                    ['userId'=>$userId,'rootId'=>$rootId,'path'=>$path]);
                SafeDiagnostics::log($diagnostic);
                $errors[] = SafeDiagnostics::publicText($diagnostic);
            }
        }
        return ['roots'=>count($roots),'indexed'=>$indexed,'errors'=>$errors,...$summary,...$this->finishMetrics($started),'journalSnapshot'=>$snapshot,'journalCursor'=>$snapshot === [] ? $afterHash : $snapshot[array_key_last($snapshot)]['hash']];
    }

    private function journal(): ScanChangeJournal {
        return $this->changeJournal ??= \OC::$server->get(ScanChangeJournal::class);
    }

    private function scanChangedFileTarget(string $userId, int $rootId, Folder $userFolder, string $path, array &$summary,
        int &$indexed, int &$units, ?callable $progress, int $rootsTotal): void {
        $embedded=ShelfDirection::embedded($this->managedScope($userId,$path)['syncMode'] ?? 'legacy');
        if ($embedded && strtolower(pathinfo($path,PATHINFO_EXTENSION))==='opf') return;
        $parent = $this->resolveRootFolder($userFolder, dirname($path));
        $name = basename($path);
        $names = [$name];
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $stem = pathinfo($name, PATHINFO_FILENAME);
        if ($extension === 'opf') {
            foreach (['pdf','epub','cbz','cbr', 'cb7'] as $ext) $names[] = $stem . '.' . $ext;
        } elseif (!$embedded && in_array($extension, ['pdf','epub','cbz','cbr', 'cb7'], true)) {
            $names[] = $stem . '.opf';
        }
        foreach (array_unique($names) as $candidate) {
            $candidatePath = (dirname($path) === '/' ? '' : dirname($path)) . '/' . $candidate;
            $units++;
            if ($progress) $this->reportProgress($progress, $rootsTotal, $indexed, 0, 'Checking changed publication', $summary, $units, $candidatePath);
            $node = $parent->nodeExists($candidate) ? $parent->get($candidate) : null;
            if (!$node instanceof File || !$node->getStorage()->file_exists($node->getInternalPath())) {
                $summary['filesMissing'] += $this->fileIndexService->markMissingAtPath($userId, $rootId, $candidatePath);
                continue;
            }
            if (!$node->isReadable()) throw new \RuntimeException('Changed publication is no longer readable');
            if (!$this->isSupported($node,$userId)) continue;
            if ($this->isSuppressedOpfSidecar($node)) {
                if ($this->cleanupSuppressedOpfSidecar($userId, $rootId, $node) !== null) $indexed++;
            } else {
                $seen = [];
                if ($this->scanFile($userId, $rootId, $node, $seen, false, null, $summary)) $indexed++;
            }
        }
    }

    /**
     * @return array{roots:int,indexed:int,errors:array<int,string>}
     */
    public function scan(string $userId, ?int $onlyRootId = null, ?callable $progress = null): array {
        $scanStarted = $this->beginMetrics();
        $journalSnapshot = $onlyRootId === null && ($this->changeJournal !== null || class_exists(\OC::class))
            ? $this->journal()->page($userId) : null;
        $indexed = 0;
        $summary = $this->emptyChangeSummary();
        $errors = [];
        $scopeRootId = $onlyRootId;
        $roots = $this->filterRootsForScope($userId, $scopeRootId);
        $rootsDigest = $onlyRootId === null ? hash('sha256', implode("\n", array_map(static fn($root) => (int)$root['id'] . "\0" . (string)$root['path'], $roots)) . ($roots === [] ? '' : "\n")) : null;
        $rootsTotal = count($roots);
        $traversalUnits = 0;
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Scanning enabled roots…', [], $traversalUnits);

        $directRootIds = $this->directDiskScan?->rootIds() ?? [];
        foreach ($roots as $root) {
            $this->scanRoot($userId, $userFolder, $root, in_array((int)$root['id'], $directRootIds, true),
                $rootsTotal, $summary, $indexed, $traversalUnits, $errors, $progress);
        }

        if ($rootsDigest!==null && $roots && !$errors && !$summary['metadataErrors'] && empty($summary['filesSkipped']) && $this->relink) {
            $summary['pathsUpdated']+=$this->relink->afterDiscovery($userId,$rootsDigest,$directRootIds);
        }

        return [
            'roots' => $rootsTotal,
            'indexed' => $indexed,
            'errors' => $errors,
            ...$summary,
            ...$this->finishMetrics($scanStarted),
            'journalSnapshot' => $journalSnapshot,
            'journalCursor' => $journalSnapshot ? $journalSnapshot[array_key_last($journalSnapshot)]['hash'] : '',
            'rootsDigest' => $rootsDigest,
        ];
    }

    /**
     * @return array{roots:int,indexed:int,errors:array<int,string>}
     */
    public function retryMetadataErrors(string $userId, ?callable $progress = null, ?int $rootId = null, array $reasons = []): array {
        $scanStarted = $this->beginMetrics();
        $files = $this->fileIndexService->metadataErrorFiles($userId, $rootId, $reasons);
        $indexed = 0;
        $errors = [];
        $rootsTotal = count($this->rootService->listEnabledRoots($userId));
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $traversalUnits = 0;
        $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Retrying metadata errors…');

        foreach ($files as $file) {
            $traversalUnits++;
            $currentPath = (string)$file['cachedPath'];
            $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Retrying metadata errors: ' . $currentPath, [], $traversalUnits, $currentPath);
            $nodes = $userFolder->getById((int)$file['fileId']);
            $node = $nodes[0] ?? null;
            if (!$node instanceof File) {
                $this->fileIndexService->markScanError($userId, (int)$file['id'], 'metadata retry failed: source file not found');
                $errors[] = (string)$file['cachedPath'] . ': source file not found';
                $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Retrying metadata errors');
                continue;
            }

            $seenLibraryFileIds = [];
            if (!$this->scanFile($userId, (int)$file['rootId'], $node, $seenLibraryFileIds, true, (int)$file['rootId'])) {
                $message = 'repair failed: source file is outside enabled Library roots';
                $this->fileIndexService->markMissingRecheckError($userId, (int)$file['id'], $message);
                $errors[] = (string)$file['cachedPath'] . ': source file is outside enabled Library roots';
                $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Retrying metadata errors');
                continue;
            }
            $indexed++;
            $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Retrying metadata errors: ' . (string)$file['cachedPath'], [], 0, (string)$file['cachedPath']);
        }

        return [
            'roots' => $rootsTotal,
            'indexed' => $indexed,
            'errors' => $errors,
            ...$this->finishMetrics($scanStarted),
        ];
    }

    /**
     * @return array{roots:int,indexed:int,errors:array<int,string>}
     */
    public function recheckMissingFiles(string $userId, ?callable $progress = null): array {
        $scanStarted = $this->beginMetrics();
        $files = $this->fileIndexService->missingFiles($userId);
        $indexed = 0;
        $errors = [];
        $rootsTotal = count($this->rootService->listEnabledRoots($userId));
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $traversalUnits = 0;
        $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Rechecking missing files…');

        foreach ($files as $file) {
            $traversalUnits++;
            $currentPath = (string)$file['cachedPath'];
            $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Rechecking missing files: ' . $currentPath, [], $traversalUnits, $currentPath);
            $nodes = $userFolder->getById((int)$file['fileId']);
            $node = $nodes[0] ?? null;
            if (!$node instanceof File) {
                $this->fileIndexService->markMissingRecheckError($userId, (int)$file['id'], 'missing recheck failed: source file not found');
                $errors[] = (string)$file['cachedPath'] . ': source file not found';
                $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Rechecking missing files');
                continue;
            }

            $seenLibraryFileIds = [];
            if (!$this->scanFile($userId, (int)$file['rootId'], $node, $seenLibraryFileIds, true, (int)$file['rootId'])) {
                $message = 'missing recheck failed: source file is outside enabled Library roots';
                $this->fileIndexService->markMissingRecheckError($userId, (int)$file['id'], $message);
                $errors[] = (string)$file['cachedPath'] . ': source file is outside enabled Library roots';
                $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Rechecking missing files');
                continue;
            }
            $indexed++;
            $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Rechecking missing files: ' . (string)$file['cachedPath'], [], 0, (string)$file['cachedPath']);
        }

        return [
            'roots' => $rootsTotal,
            'indexed' => $indexed,
            'errors' => $errors,
            ...$this->finishMetrics($scanStarted),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function filterRootsForScope(string $userId, ?int $scopeRootId): array {
        $roots = $this->rootService->listEnabledRoots($userId);
        if ($scopeRootId === null || $scopeRootId <= 0) {
            return $roots;
        }

        foreach ($roots as $root) {
            if ((int)$root['id'] === $scopeRootId) {
                return [$root];
            }
        }

        throw new \RuntimeException('Scoped root not found or disabled');
    }

    /**
     * @param array<int, array<string, mixed>> $enabledRoots
     */
    private function repairRootId(array $enabledRoots, int $originalRootId, string $currentPath): ?int {
        $fallbackRootId = null;
        foreach ($enabledRoots as $root) {
            if (!$this->pathIsWithinRoot($currentPath, (string)$root['path'])) {
                continue;
            }

            $rootId = (int)$root['id'];
            if ($rootId === $originalRootId) {
                return $rootId;
            }
            $fallbackRootId ??= $rootId;
        }

        return $fallbackRootId;
    }

    /** @return array{rootId:int,path:string}|null */
    private function repairObservation(string $userId, int $originalRootId, File $node): ?array {
        $path = $this->displayPath($node, $userId);
        $enabledRoots = $this->rootService->listEnabledRoots($userId);
        $rootId = $this->repairRootId($enabledRoots, $originalRootId, $path);
        if ($rootId === null) {
            return null;
        }

        return ['rootId' => $rootId, 'path' => $path];
    }

    private function pathIsWithinRoot(string $path, string $rootPath): bool {
        $normalizedPath = '/' . trim($path, '/');
        $normalizedRoot = '/' . trim($rootPath, '/');
        if ($normalizedRoot === '/') {
            return true;
        }

        return $normalizedPath === $normalizedRoot || str_starts_with($normalizedPath, $normalizedRoot . '/');
    }

    /** Resolve an explicit folder within the most specific enabled shelf of this account. */
    public function folderScanRoot(string $userId, string $path): ?array {
        if ($path === '' || $path === '/' || !str_starts_with($path, '/') || mb_strlen($path) > 1024
            || str_contains($path, '\\') || preg_match('~[\x00-\x1f\x7f]|(?:^|/)\.{1,2}(?:/|$)|//|/$~', $path)) return null;
        $match = null;
        foreach ($this->rootService->listEnabledRoots($userId) as $root) {
            if ($this->pathIsWithinRoot($path, $root['path'])
                && ($match === null || strlen($root['path']) > strlen($match['path']))) $match = $root;
        }
        if ($match === null) return null;
        try {
            $this->resolveScanFolder($userId, $this->rootFolder->getUserFolder($userId), $path);
            return $match;
        } catch (NotFoundException|\OCP\Files\StorageNotAvailableException|\RuntimeException) {
            return null;
        }
    }

    public function scanDirectory(string $userId, int $rootId, string $path, ?callable $progress = null): array {
        $started = $this->beginMetrics();
        $root = $this->folderScanRoot($userId, $path);
        if ($root === null || (int)$root['id'] !== $rootId) {
            throw new \RuntimeException('The folder is outside an enabled shelf or is unavailable');
        }
        $indexed = $units = 0;
        $summary = $this->emptyChangeSummary();
        $errors = [];
        $this->scanRoot($userId, $this->rootFolder->getUserFolder($userId), $root, false,
            1, $summary, $indexed, $units, $errors, $progress, $path);
        return ['roots' => 1, 'indexed' => $indexed, 'errors' => $errors, ...$summary, ...$this->finishMetrics($started)];
    }

    private function resolveScanFolder(string $userId, Folder $userFolder, string $path): Folder {
        $folder = $this->resolveRootFolder($userFolder, $path);
        if ($this->displayPath($folder, $userId) !== $path || $folder->getMountPoint()->getMountType() === 'shared'
            || !$folder->isReadable() || !$folder->getStorage()->is_dir($folder->getInternalPath())) {
            throw new \RuntimeException('The folder is unavailable or is a received Files share');
        }
        return $folder;
    }

    private function scanRoot(string $userId, Folder $userFolder, array $root, bool $refreshDisk,
        int $rootsTotal, array &$summary, int &$indexed, int &$traversalUnits, array &$errors, ?callable $progress, ?string $folderPath = null): void {
        $rootId = (int)$root['id'];
        $path = $folderPath ?? (string)$root['path'];
        try {
            $resolve = fn(): Folder => $folderPath === null ? $this->resolveRootFolder($userFolder, $path)
                : $this->resolveScanFolder($userId, $userFolder, $path);
            $folder = $resolve();
            if ($refreshDisk || ($folderPath !== null && $this->directDiskScan?->supports($folder))) {
                $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Refreshing Nextcloud Files cache',
                    $summary, ++$traversalUnits, $path);
                $this->directDiskScan->refresh($folder,$this->excludedPaths);
                if ($path === $root['path']) $this->directDiskScan->refreshed($rootId);
                $folder = $resolve();
                $this->observeLocal = true;
            }
            $seenLibraryFileIds = [];
            $this->scanFolder($userId, $rootId, $folder, $seenLibraryFileIds, $summary, $indexed, $traversalUnits,
                function (int $count, int $units, string $currentPath) use ($progress, $rootsTotal, &$errors, &$summary, $path): void {
                    $this->reportProgress($progress, $rootsTotal, $count, count($errors), 'Scanning ' . $path, $summary, $units, $currentPath);
                });
            $started = $this->clock->now();
            try {
                // Verify the exact folder and its backing storage remain available before reconciling absences.
                if ($folderPath !== null) {
                    $current = $resolve();
                    if ($folder->getId() !== $current->getId() || $folder->getStorage()->getId() !== $current->getStorage()->getId()) {
                        throw new \RuntimeException('The folder changed during the scan');
                    }
                    $summary['filesMissing'] += $this->fileIndexService->markMissingUnderPathExcept($userId, $rootId, $folderPath, $seenLibraryFileIds, $this->absenceCheck($userFolder,$userId,$rootId));
                } else {
                    $summary['filesMissing'] += $this->fileIndexService->markMissingExcept($userId, $rootId, $seenLibraryFileIds, $this->absenceCheck($userFolder,$userId,$rootId));
                }
            } finally {
                $this->metrics['missingUpdateDurationMs'] += $this->clock->elapsedMs($started);
            }
            if ($folderPath === null) $this->rootService->markScanned($rootId);
            $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Finished ' . $path, $summary, $traversalUnits);
        } catch (ScanCancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            $diagnostic = SafeDiagnostics::fromThrowable('root_scan_failed',
                'Library root scan failed. Check server logs with the diagnostic id.', $e,
                ['userId' => $userId, 'rootId' => $rootId, 'path' => $path]);
            SafeDiagnostics::log($diagnostic);
            $errors[] = sprintf('%s: %s', $path, SafeDiagnostics::publicText($diagnostic));
            $this->reportProgress($progress, $rootsTotal, $indexed, count($errors), 'Scan error: ' . $path, $summary, $traversalUnits);
        } finally {
            $this->observeLocal = false;
        }
    }

    private function resolveRootFolder(Folder $userFolder, string $path): Folder {
        if ($path === '/' || $path === '') {
            return $userFolder;
        }

        $node = $userFolder->get(ltrim($path, '/'));
        if (!$node instanceof Folder) {
            throw new \RuntimeException('Configured root is not a folder');
        }

        return $node;
    }

    private function scanFolder(string $userId, int $rootId, Folder $folder, array &$seenLibraryFileIds, array &$summary, int &$indexed, int &$traversalUnits, ?callable $progress = null): void {
        if (method_exists($folder, 'search')) {
            $this->scanPagedFolder($userId, $rootId, $folder, $seenLibraryFileIds, $summary, $indexed, $traversalUnits, $progress);
            return;
        }
        $nodes = $folder->getDirectoryListing();
        $currentPath = $this->displayPath($folder, $userId);
        $traversalUnits++;
        if ($progress !== null) { $progress($indexed, $traversalUnits, $currentPath); }
        // Retain only names for deferred subfolders, never an ancestor's Node array.
        // Public Folder listing is eager: peak still includes the widest single folder.
        $subfolders = [];
        while ($nodes !== []) {
            $key = array_key_first($nodes);
            $node = $nodes[$key]; unset($nodes[$key]);
            $traversalUnits++;
            if ($this->excluded($node->getPath())) continue;
            if ($node instanceof Folder) {
                $subfolders[] = $node->getName();
                unset($node);
                continue;
            }

            if (!$node instanceof File || !$this->includeInTraversal($node,$summary,$userId,$seenLibraryFileIds)) {
                continue;
            }

            $currentPath = $this->displayPath($node, $userId);
            if ($progress !== null) { $progress($indexed, $traversalUnits, $currentPath); }

            if ($this->isSuppressedOpfSidecar($node)) {
                $preservedSidecarId = $this->cleanupSuppressedOpfSidecar($userId, $rootId, $node);
                if ($preservedSidecarId !== null) {
                    $seenLibraryFileIds[] = $preservedSidecarId;
                    $indexed++;
                    if ($progress !== null) {
                        $progress($indexed, $traversalUnits, $currentPath);
                    }
                }
                continue;
            }

            if ($this->scanFile($userId, $rootId, $node, $seenLibraryFileIds, false, null, $summary)) {
                $indexed++;
                if ($progress !== null) {
                    $progress($indexed, $traversalUnits, $currentPath);
                }
            }
        }
        unset($node, $nodes);
        foreach ($subfolders as $name) {
            $child = $folder->get($name);
            if (!$child instanceof Folder) throw new \RuntimeException('Folder changed during scan');
            $this->scanFolder($userId, $rootId, $child, $seenLibraryFileIds, $summary, $indexed, $traversalUnits, $progress);
            unset($child);
        }
    }

    /** Snapshot public search results before opening live nodes, which can refresh the file cache. */
    private function scanPagedFolder(string $userId, int $rootId, Folder $folder, array &$seenLibraryFileIds, array &$summary, int &$indexed, int &$traversalUnits, ?callable $progress): void {
        $scope = $this->scanScopeIdentity($folder);
        $manifest = tmpfile();
        if ($manifest === false) throw new \RuntimeException('Cannot create private scan manifest');
        $checkpoint = function () use ($folder, $userId, &$indexed, &$traversalUnits, $progress): void {
            ++$traversalUnits;
            if ($progress) $progress($indexed, $traversalUnits, $this->displayPath($folder, $userId));
        };
        try {
            $expected = $this->discoverMembership($folder, $manifest, $checkpoint);
            if (!rewind($manifest)) throw new \RuntimeException('Cannot rewind scan manifest');
            $processed = hash_init('sha256');
            while (!feof($manifest)) {
                $page = [];
                while (count($page) < ScanSearchQuery::PAGE_SIZE && ($line = fgets($manifest)) !== false) {
                    hash_update($processed, $line);
                    $page[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                }
                if (!feof($manifest) && count($page) < ScanSearchQuery::PAGE_SIZE) throw new \RuntimeException('Cannot read scan manifest');
                $observations = $this->fileIndexService->findByFileIds($userId, array_column($page, 0));
                foreach ($page as [$fileId, $relative, $storageId, $isFile]) {
                    ++$traversalUnits;
                    if ($progress) $progress($indexed, $traversalUnits, rtrim($this->displayPath($folder, $userId), '/') . '/' . $relative);
                    if (!$isFile) continue;
                    $previous = $observations[$fileId] ?? null;
                    try {
                        $node = $folder->get($relative);
                        if (!$node instanceof File || $node->getId() !== $fileId || $node->getStorage()->getId() !== $storageId) {
                            throw new \RuntimeException('Source identity changed during scan');
                        }
                        if (!$this->includeInTraversal($node,$summary,$userId,$seenLibraryFileIds,$previous !== null,$previous['id'] ?? null)) continue;
                        if (!$node->getStorage()->file_exists($node->getInternalPath())) throw new NotFoundException();
                        if (!$node->isReadable() || !$node->getStorage()->isReadable($node->getInternalPath())) {
                            throw new \OCP\Files\NotPermittedException();
                        }
                        if ($this->isSuppressedOpfSidecar($node)) {
                            $id = $this->cleanupSuppressedOpfSidecar($userId, $rootId, $node);
                            if ($id !== null) { $seenLibraryFileIds[] = $id; ++$indexed; }
                        } elseif ($this->scanFile($userId, $rootId, $node, $seenLibraryFileIds, false, null, $summary, $previous)) {
                            ++$indexed;
                        }
                    } catch (NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\ForbiddenException $e) {
                        if ($previous !== null) $seenLibraryFileIds[] = $previous['id'];
                        $code = $e instanceof NotFoundException ? 'scan_file_unavailable' : 'scan_file_unreadable';
                        $summary['filesSkipped']++;
                        SafeDiagnostics::log(SafeDiagnostics::fromThrowable($code, 'Source file skipped during scan.', new \RuntimeException($code),
                            ['rootId' => $rootId, 'fileId' => $fileId]));
                    }
                }
            }

            if (hash_final($processed) !== $expected) throw new \RuntimeException('Incomplete scan manifest');

            // An unknown-size Local mount can generate a different ETag on every lookup.
            // Compare membership even on equal ETags (e.g. changes inside nested mounts).
            $fresh = $folder->getParent()->get($folder->getName());
            if (!$fresh instanceof Folder || $this->scanScopeIdentity($fresh) !== $scope
                || $this->discoverMembership($fresh, null, $checkpoint) !== $expected) {
                throw new \RuntimeException('Root membership changed during scan; retry');
            }
            $fresh = $folder->getParent()->get($folder->getName());
            if (!$fresh instanceof Folder || $this->scanScopeIdentity($fresh) !== $scope) throw new \RuntimeException('Root identity changed during verification');
        } finally {
            fclose($manifest);
        }
    }

    private function scanScopeIdentity(Folder $folder): array {
        $storage = $folder->getStorage();
        if (!$folder->isReadable() || !$storage->is_dir($folder->getInternalPath()) || !$storage->isReadable($folder->getInternalPath())) {
            throw new \RuntimeException('Root storage is unavailable');
        }
        $mounts = [];
        foreach ($this->rootFolder->getMountsIn($folder->getPath()) as $mount) {
            if ($this->excluded($mount->getMountPoint())) continue;
            $childStorage = $mount->getStorage();
            if (!$childStorage || !$childStorage->is_dir('') || !$childStorage->isReadable('')) throw new \RuntimeException('Nested storage is unavailable');
            $mounts[$mount->getMountPoint()] = $childStorage->getId();
        }
        ksort($mounts);
        return [$folder->getId(), $folder->getPath(), $storage->getId(), $mounts];
    }

    /** @param resource|null $manifest */
    private function discoverMembership(Folder $folder, $manifest, callable $checkpoint): string {
        $hash = hash_init('sha256');
        $lastId = 0;
        for ($offset = 0; ; $offset += ScanSearchQuery::PAGE_SIZE) {
            $checkpoint();
            $nodes = $folder->search(new ScanSearchQuery($offset));
            if ($nodes === []) break;
            foreach ($nodes as $node) {
                $id = (int)$node->getId();
                $relative = $folder->getRelativePath($node->getPath());
                if ($relative === null || $relative === '' || $id <= $lastId) throw new \RuntimeException('Ambiguous or shifted search result');
                $lastId = $id;
                if ($this->excluded($node->getPath())) continue;
                $record = json_encode([$id, ltrim($relative, '/'), $node->getStorage()->getId(), $node instanceof File], JSON_THROW_ON_ERROR) . "\n";
                if ($manifest !== null && fwrite($manifest, $record) !== strlen($record)) throw new \RuntimeException('Cannot write scan manifest');
                hash_update($hash, $record);
            }
        }
        return hash_final($hash);
    }

    /** Check both the saved ID and physical path, including cache misses and nested mounts. */
    private function absenceCheck(Folder $userFolder,string $uid,int $root): callable {
        return function (int $fileId, string $path) use ($userFolder,$uid,$root): bool {
            if ($this->excluded('/'.$uid.'/files'.$path)) return false;
            foreach ($userFolder->getById($fileId) as $node) {
                if (!$node->getStorage()->file_exists($node->getInternalPath())) continue;
                $old=$this->managedScope($uid,$path);
                if (!ShelfDirection::embedded($old['syncMode'] ?? 'legacy') || (int)$old['id']!==$root
                    || !$node instanceof File || !$node->isReadable() || $node->getMountPoint()->getMountType()==='shared'
                    || !str_starts_with($node->getPath(),$userFolder->getPath().'/')) return false;
                $newPath=$this->displayPath($node,$uid);
                $destination=$this->managedScope($uid,$newPath);
                if ($newPath===$path || (int)($destination['id'] ?? 0)===$root) return false;
                // The exact ID is elsewhere. Still verify the old path and its storage below.
            }
            $absolute = rtrim($userFolder->getPath(), '/') . '/' . ltrim($path, '/');
            $mount = $this->rootFolder->getMount($absolute);
            $storage = $mount->getStorage();
            if (!$storage || !$storage->is_dir('') || !$storage->isReadable('')) return false;
            $internal = trim($mount->getInternalPath($absolute), '/');
            if ($internal==='') return false;
            if ($storage->file_exists($internal)) {
                $replacement=$userFolder->get(ltrim($path,'/'));
                if (!$replacement instanceof File || !$replacement->isReadable() || $replacement->getId()===$fileId) return false;
                $indexed=$this->fileIndexService->findByFileId($uid,$replacement->getId());
                return $indexed && $indexed['cachedPath']===$path && (int)$indexed['rootId']===$root;
            }
            // A missing child under an unreadable ancestor is inconclusive.
            $parent = '';
            foreach (explode('/', $internal) as $component) {
                $parent = ltrim($parent . '/' . $component, '/');
                if (!$storage->file_exists($parent)) return true;
                if (!$storage->isReadable($parent)) return false;
            }
            return false;
        };
    }

    private function emptyChangeSummary(): array {
        return [
            'filesAdded' => 0,
            'pathsUpdated' => 0,
            'filesUnchanged' => 0,
            'filesMissing' => 0,
            'metadataErrors' => 0,
            'filesSkipped' => 0,
            'unsupportedArchives' => 0,
        ];
    }

    private function beginMetrics(): int {
        $this->directRoots=$this->directDiskScan?->rootIds() ?? [];
        $this->managedRootScopes=[];
        $this->reconciliationRoots = [];
        $this->metrics = [
            'fingerprintSkips' => 0, 'cachedWarningSkips'=>0, 'metadataExtractions' => 0, 'itemRefreshes' => 0,
            'fileIndexDurationMs' => 0, 'fingerprintDurationMs' => 0,
            'metadataExtractionDurationMs' => 0, 'itemRefreshDurationMs' => 0,
            'missingUpdateDurationMs' => 0,
        ];
        $this->scanStartedAt = $this->clock->now();
        return $this->scanStartedAt;
    }

    private function finishMetrics(int $startedAt): array {
        return [...$this->metrics, 'scannerDurationMs' => $this->clock->elapsedMs($startedAt)];
    }

    private function incrementChangeCount(array &$summary, string $changeStatus): void {
        match ($changeStatus) {
            'added' => $summary['filesAdded']++,
            'path_updated', 'relinked' => $summary['pathsUpdated']++,
            default => $summary['filesUnchanged']++,
        };
    }

    private function reportProgress(?callable $progress, int $rootsTotal, int $filesIndexed, int $errorCount, string $summary, array $changeSummary = [], int $traversalUnits = 0, ?string $currentPath = null): void {
        if ($progress === null) {
            return;
        }

        $progress([
            'roots' => $rootsTotal,
            'indexed' => $filesIndexed,
            'traversalUnits' => $traversalUnits,
            'errors' => $errorCount,
            'summary' => $summary,
            'currentPath' => $currentPath,
            'filesAdded' => (int)($changeSummary['filesAdded'] ?? 0),
            'pathsUpdated' => (int)($changeSummary['pathsUpdated'] ?? 0),
            'filesUnchanged' => (int)($changeSummary['filesUnchanged'] ?? 0),
            'filesMissing' => (int)($changeSummary['filesMissing'] ?? 0),
            'metadataErrors' => (int)($changeSummary['metadataErrors'] ?? 0),
            'fingerprintSkips' => $this->metrics['fingerprintSkips'],
            'cachedWarningSkips'=>$this->metrics['cachedWarningSkips'],
            'metadataExtractions' => $this->metrics['metadataExtractions'],
            'itemRefreshes' => $this->metrics['itemRefreshes'],
            'fileIndexDurationMs' => $this->metrics['fileIndexDurationMs'],
            'fingerprintDurationMs' => $this->metrics['fingerprintDurationMs'],
            'metadataExtractionDurationMs' => $this->metrics['metadataExtractionDurationMs'],
            'itemRefreshDurationMs' => $this->metrics['itemRefreshDurationMs'],
            'missingUpdateDurationMs' => $this->metrics['missingUpdateDurationMs'],
            'scannerDurationMs' => $this->scanStartedAt > 0 ? $this->clock->elapsedMs($this->scanStartedAt) : 0,
        ]);
    }

    private function scanFile(string $userId, int $rootId, File $node, array &$seenLibraryFileIds, bool $force = false, ?int $repairOriginalRootId = null, ?array &$summary = null, ?array $observation = null): bool {
        $fileIndexStarted = $this->clock->now();
        $localObserver = ($this->observeLocal || in_array($rootId,$this->directRoots,true)) ? $this->localIdentity : null;
        try {
            $file = [
                'fileId' => $node->getId(),
                'mimeType' => $node->getMimetype(),
                'extension' => strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION)),
                'etag' => $node->getEtag(),
                'mtime' => $node->getMTime(),
                'size' => $node->getSize(),
            ];
            if ($repairOriginalRootId !== null) {
                $repair = $this->repairObservation($userId, $repairOriginalRootId, $node);
                if ($repair === null) {
                    return false;
                }
                $rootId = $repair['rootId'];
                $file['cachedPath'] = $repair['path'];
            } else {
                $file['cachedPath'] = $this->displayPath($node, $userId);
            }
            $shelf=$this->managedScope($userId,$file['cachedPath']);
            $embeddedOnly=ShelfDirection::embedded($shelf['syncMode'] ?? 'legacy');
            if ($embeddedOnly && $file['extension']==='opf') return false;
            if ($shelf!==null) $rootId=(int)$shelf['id'];
            $canReconcile = $this->rootHadFilesAtStart($userId, $rootId);
            if (($local = $localObserver?->observe($node)) !== null) {
                $observation ??= $this->fileIndexService->findByFileId($userId, $file['fileId']);
                if (isset($observation['localRevision']) && $observation['localRevision'] !== $local['localRevision']
                    && $observation['etag'] === $file['etag']) {
                    $file['etag'] = $localObserver->refreshRevision($node, $local['localRevision'], $file['etag']);
                    $node = $node->getParent()->get($node->getName());
                }
                $file += $local;
            }
            $indexedFile = $this->fileIndexService->upsertFile(
                $userId, $rootId, $file, $observation,
                $canReconcile ? fn (int $oldFileId): bool => $this->oldFileIdUnavailable($userId, $node, $oldFileId) : null,
            );
        } finally {
            $this->metrics['fileIndexDurationMs'] += $this->clock->elapsedMs($fileIndexStarted);
        }
        $seenLibraryFileIds[] = (int)$indexedFile['id'];
        if ($indexedFile['changeStatus'] === 'filing') return false;
        if ($summary !== null) {
            $this->incrementChangeCount($summary, (string)($indexedFile['changeStatus'] ?? 'unchanged'));
        }

        try {
            $fingerprintStarted = $this->clock->now();
            try { $fingerprint = $this->metadataService->metadataInputFingerprint($node, $rootId, $localObserver, $local['localRevision'] ?? null, $embeddedOnly); }
            finally { $this->metrics['fingerprintDurationMs'] += $this->clock->elapsedMs($fingerprintStarted); }
            $revision = PublicationMetadataService::PIPELINE_REVISION;
            $isComicArchive = in_array($file['extension'], ['cbz', 'cbr', 'cb7', 'rar'], true);
            if ($isComicArchive) $revision .= '-comic-1';
            $warningRevision = $isComicArchive ? $revision . '-archive-2' : $revision;
            // Avoid reopening unaffected archives after the conservative ISSN change.
            if ($revision==='metadata-pipeline-v10' && ($indexedFile['previousMetadataExtractorRevision']??null)==='metadata-pipeline-v9'
                && MetadataFastPathDecision::shouldSkip($force,(string)($indexedFile['changeStatus']??'unchanged'),$indexedFile['previousScanStatus']??null,
                    $fingerprint,$indexedFile['previousMetadataInputFingerprint']??null,'metadata-pipeline-v9','metadata-pipeline-v9',
                    fn()=>$this->itemService->canReuseV9ScannerMetadata($userId,(int)$indexedFile['id']))) {
                $this->fileIndexService->markMetadataProcessed($userId,(int)$indexedFile['id'],$fingerprint,$revision);
                $indexedFile['previousMetadataExtractorRevision']=$revision;
            }
            // Adopt v6 only for unchanged sources whose saved proposals already satisfy v7 bounds.
            if ($revision==='metadata-pipeline-v7' && ($indexedFile['previousMetadataExtractorRevision']??null)==='metadata-pipeline-v6'
                && MetadataFastPathDecision::shouldSkip($force,(string)($indexedFile['changeStatus']??'unchanged'),$indexedFile['previousScanStatus']??null,
                    $fingerprint,$indexedFile['previousMetadataInputFingerprint']??null,'metadata-pipeline-v6','metadata-pipeline-v6',
                    fn()=>$this->itemService->canReuseV6ScannerMetadata($userId,(int)$indexedFile['id']))) {
                $this->fileIndexService->markMetadataProcessed($userId,(int)$indexedFile['id'],$fingerprint,$revision);
                $indexedFile['previousMetadataExtractorRevision']=$revision;
            }
            if (MetadataFastPathDecision::shouldSkipWarning($force,(string)($indexedFile['changeStatus']??'unchanged'),
                $indexedFile['previousScanStatus']??null,$indexedFile['previousScanError']??null,$fingerprint,
                $indexedFile['previousMetadataInputFingerprint']??null,$warningRevision,$indexedFile['previousMetadataExtractorRevision']??null,
                fn()=>$this->itemService->hasItemForLibraryFile($userId,(int)$indexedFile['id']))) {
                $this->fileIndexService->markScanError($userId,(int)$indexedFile['id'],$indexedFile['previousScanError'],$fingerprint,$warningRevision);
                if ($summary!==null) $this->recordMetadataError($summary, $node);
                $this->metrics['fingerprintSkips']++;
                $this->metrics['cachedWarningSkips']++;
                return true;
            }
            if (MetadataFastPathDecision::shouldSkip(
                $force,
                (string)($indexedFile['changeStatus'] ?? 'unchanged'),
                $indexedFile['previousScanStatus'] ?? null,
                $fingerprint,
                $indexedFile['previousMetadataInputFingerprint'] ?? null,
                $revision,
                $indexedFile['previousMetadataExtractorRevision'] ?? null,
                fn () => $this->itemService->hasItemForLibraryFile($userId, (int)$indexedFile['id']),
            )) {
                $this->metrics['fingerprintSkips']++;
                return true;
            }

            $this->metrics['metadataExtractions']++;
            $metadataStarted = $this->clock->now();
            try {
                if ($embeddedOnly) $metadata = $this->metadataService->scannerMetadata($node,true);
                else $metadata = $this->metadataService->extractWithSidecar($node);
            }
            finally { $this->metrics['metadataExtractionDurationMs'] += $this->clock->elapsedMs($metadataStarted); }
            $itemStarted = $this->clock->now();
            try { $this->itemService->ensureItemForFile($userId, $indexedFile, $metadata); }
            finally { $this->metrics['itemRefreshDurationMs'] += $this->clock->elapsedMs($itemStarted); }
            $this->metrics['itemRefreshes']++;
            if (($indexedFile['changeStatus'] ?? '') !== 'unchanged' || !empty($indexedFile['sourceChanged'])) {
                $this->namingRuns?->scanned($userId, (int)$indexedFile['id']);
            }

            $fingerprintStarted = $this->clock->now();
            try { $postExtractionFingerprint = $this->metadataService->metadataInputFingerprint($node, $rootId, $localObserver,
                $localObserver?->observe($node)['localRevision'] ?? null,$embeddedOnly); }
            finally { $this->metrics['fingerprintDurationMs'] += $this->clock->elapsedMs($fingerprintStarted); }
            $metadataError = $this->metadataService->getLastError();
            if ($metadataError !== null) {
                if ($summary !== null) {
                    $this->recordMetadataError($summary, $node);
                }
                $cacheable=MetadataFastPathDecision::deterministicWarning($metadataError)
                    && MetadataFastPathDecision::shouldMarkProcessed($fingerprint,$postExtractionFingerprint,null);
                $this->fileIndexService->markScanError($userId, (int)$indexedFile['id'], $metadataError,
                    $cacheable?$fingerprint:null,$cacheable?$warningRevision:null);
            } elseif (MetadataFastPathDecision::shouldMarkProcessed($fingerprint, $postExtractionFingerprint, $metadataError)) {
                $this->fileIndexService->markMetadataProcessed($userId, (int)$indexedFile['id'], $fingerprint, $revision);
            }
        } catch (ScanCancelledException|\OCP\DB\Exception|\Doctrine\DBAL\Exception|\PDOException|\OCP\Files\StorageNotAvailableException|\OCP\Files\ConnectionLostException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($summary !== null) {
                $this->recordMetadataError($summary, $node);
            }
            $diagnostic = SafeDiagnostics::fromThrowable(
                'metadata_extraction_failed',
                'Metadata extraction failed. Review the source file or retry later.',
                $e,
                ['userId' => $userId, 'fileId' => (int)$indexedFile['fileId'], 'path' => (string)$indexedFile['cachedPath'], 'extension' => (string)$indexedFile['extension']],
            );
            SafeDiagnostics::log($diagnostic);
            $this->fileIndexService->markScanError($userId, (int)$indexedFile['id'], SafeDiagnostics::publicText($diagnostic));
        }

        return true;
    }

    private function cleanupSuppressedOpfSidecar(string $userId, int $rootId, File $file): ?int {
        $canReconcile = $this->rootHadFilesAtStart($userId, $rootId);
        $indexedFile = $this->fileIndexService->upsertFile($userId, $rootId, [
            'fileId' => $file->getId(),
            'cachedPath' => $this->displayPath($file, $userId),
            'mimeType' => $file->getMimetype(),
            'extension' => strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)),
            'etag' => $file->getEtag(),
            'mtime' => $file->getMTime(),
            'size' => $file->getSize(),
        ], null, $canReconcile ? fn (int $oldFileId): bool => $this->oldFileIdUnavailable($userId, $file, $oldFileId) : null);

        if ($indexedFile['changeStatus'] === 'filing') return (int)$indexedFile['id'];
        if ($this->itemService->hasUserEditedItemForLibraryFile($userId, (int)$indexedFile['id'])) {
            return (int)$indexedFile['id'];
        }

        $this->fileIndexService->markAsSidecar($userId, (int)$indexedFile['id']);
        $this->itemService->deleteItemForLibraryFile($userId, (int)$indexedFile['id']);
        return null;
    }

    /** Never adopt a path while its former file ID still points to a live file. */
    private function oldFileIdUnavailable(string $userId, File $current, int $oldFileId): bool {
        if (!$current->isReadable() || !$current->getStorage()->file_exists($current->getInternalPath())) {
            throw new \RuntimeException('Source file became unavailable during identity reconciliation');
        }
        try {
            $nodes = $this->rootFolder->getUserFolder($userId)->getById($oldFileId);
        } catch (NotFoundException) {
            return true;
        }
        foreach ($nodes as $node) {
            if (!$node instanceof File) {
                return false;
            }
            try {
                if ($node->getStorage()->file_exists($node->getInternalPath())) {
                    return false;
                }
            } catch (Throwable) {
                // An inaccessible old storage is not proof that its ID vanished.
                return false;
            }
        }
        return true;
    }

    private function rootHadFilesAtStart(string $userId, int $rootId): bool {
        $key = $userId . "\0" . $rootId;
        if (!array_key_exists($key, $this->reconciliationRoots)) {
            $this->reconciliationRoots[$key] = $this->fileIndexService->hasFilesForRoot($userId, $rootId);
        }
        return $this->reconciliationRoots[$key];
    }

    private function recordMetadataError(array &$summary, File $file): void {
        $summary['metadataErrors']++;
        if (count($summary['errorSamples'] ?? []) < 10) {
            $summary['errorSamples'][] = ['fileId' => (int)$file->getId(), 'name' => $file->getName()];
        }
    }

    private function includeInTraversal(File $file,array &$summary,string $userId,array &$seenLibraryFileIds,?bool $indexed=null,?int $previousId=null): bool {
        if ($this->isSupported($file,$userId,$indexed)) return true;
        $extension = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
        if ($extension==='opf' && $indexed!==false) {
            // A legacy entry still on disk is available to the OPF migration.
            $legacyId=$previousId ?? ($this->fileIndexService->findByFileId($userId,$file->getId())['id'] ?? null);
            if ($legacyId!==null) $seenLibraryFileIds[]=(int)$legacyId;
        }
        if (isset($summary['unsupportedArchives']) && in_array($extension, ScanSearchQuery::ARCHIVE_EXTENSIONS, true)) {
            $summary['unsupportedArchives']++;
        }
        return false;
    }

    public function isStandalonePublication(string $uid, File $file): bool {
        return $this->isSupported($file, $uid) && !$this->isSuppressedOpfSidecar($file);
    }

    public function indexSelectedBook(string $uid, int $rootId, File $file): void {
        $this->beginMetrics();
        $seen = [];
        $this->scanFile($uid, $rootId, $file, $seen, false);
    }

    private function managedScope(string $uid,string $path): ?array {
        if (!array_key_exists($uid,$this->managedRootScopes)) {
            $roots=$this->rootService->listEnabledRoots($uid);
            $managed=array_filter($roots,static fn(array $r):bool=>!empty($r['filingConventionId']) || ($r['syncMode'] ?? 'legacy')!=='legacy');
            $this->managedRootScopes[$uid]=$managed ? $roots : [];
        }
        $shelf=null;
        foreach ($this->managedRootScopes[$uid] as $candidate) {
            if ($this->pathIsWithinRoot($path,$candidate['path']) && ($shelf===null || strlen($candidate['path'])>strlen($shelf['path']))) $shelf=$candidate;
        }
        return $shelf;
    }

    private function isSupported(File $file, string $userId, ?bool $indexed=null): bool {
        if (strtolower(pathinfo($file->getName(),PATHINFO_EXTENSION))==='opf'
            && ShelfDirection::embedded($this->managedScope($userId,$this->displayPath($file,$userId))['syncMode'] ?? 'legacy')) return false;
        $mimeType = $file->getMimetype();
        if (strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) === 'rar') {
            if (in_array($mimeType, ['application/vnd.comicbook-rar','application/x-cbr'], true)) return true;
            // Preserve a recognized comic when its reader is temporarily unavailable.
            if ($indexed ?? ($this->fileIndexService->findByFileId($userId,(int)$file->getId()) !== null)) return true;
            $comic = (new \OCA\Library\Metadata\CbzComicInfoMetadataExtractor())->extract($file);
            return ($comic['metadataSource'] ?? '') === 'cbr-comicinfo';
        }
        if (in_array($mimeType, self::SUPPORTED_MIME_TYPES, true)) {
            return true;
        }

        return in_array(strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)), ['epub', 'pdf', 'cbz', 'cbr', 'cb7', 'opf'], true);
    }

    private function isSuppressedOpfSidecar(File $file): bool {
        if (strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) !== 'opf') {
            return false;
        }

        $parent = $file->getParent();
        if (!$parent instanceof Folder) {
            return false;
        }

        if ($file->getName() === 'metadata.opf') {
            foreach ($parent->getDirectoryListing() as $node) {
                if (!$node instanceof File) {
                    continue;
                }

                $extension = strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION));
                if (in_array($extension, ['pdf', 'epub', 'cbz', 'cbr', 'cb7'], true)) {
                    return true;
                }
            }

            return false;
        }

        $basename = pathinfo($file->getName(), PATHINFO_FILENAME);
        if ($parent->nodeExists($basename . '.pdf') || $parent->nodeExists($basename . '.epub') || $parent->nodeExists($basename . '.cbz') || $parent->nodeExists($basename . '.cbr') || $parent->nodeExists($basename . '.cb7')) {
            return true;
        }

        return false;
    }

    private function displayPath(Node $node, string $userId): string {
        $prefix = '/' . $userId . '/files';
        $path = $node->getPath();
        if (str_starts_with($path, $prefix)) {
            return substr($path, strlen($prefix)) ?: '/';
        }
        return $path;
    }
}
