<?php

declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\LibraryScanner;
use OCA\Library\Service\WorkerActivity;
use OCA\Library\Service\ScanJobService;
use OCA\Library\Service\SafeDiagnostics;
use OCA\Library\Exception\ScanCancelledException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Throwable;
use Psr\Log\LoggerInterface;
use OCA\Library\Instrumentation\MonotonicClock;
use OCA\Library\Instrumentation\ScanProgressPolicy;
use OCA\Library\Service\ScanChangeJournal;
use OCA\Library\Service\ScheduledScanService;
use OCA\Library\Service\ShelfCountSnapshot;

class ScanJob extends QueuedJob {
    private MonotonicClock $clock;
    public function __construct(
        ITimeFactory $time,
        private LibraryScanner $scanner,
        private ScanJobService $scanJobService,
        private LoggerInterface $logger,
        ?MonotonicClock $clock = null,
        private ?ScanChangeJournal $changeJournal = null,
        private ?ScheduledScanService $scheduledScans = null,
        private ?ShelfCountSnapshot $shelfCounts = null,
        private ?WorkerActivity $activity = null,
    ) {
        parent::__construct($time);
        $this->setAllowParallelRuns(false);
        $this->clock = $clock ?? new MonotonicClock();
    }

    #[\Override]
    public function run($argument): void {
        $run = $this->activity?->start('scans');
        $userId = (string)($argument['userId'] ?? '');
        $jobId = (int)($argument['jobId'] ?? 0);
        if ($userId === '' || $jobId <= 0) {
            return;
        }

        $cancelChecks = 0;
        $cancelChecks++;
        if ($this->scanJobService->isCancelled($userId, $jobId)) {
            return;
        }

        $queuedJob = $this->scanJobService->getJob($userId, $jobId);
        if ($queuedJob === null) {
            return;
        }
        $scopeType = (string)$queuedJob['scopeType'];
        $rootId = in_array($scopeType, ['root', 'folder'], true) ? (int)($queuedJob['rootId'] ?? 0) : null;
        $retryMetadataErrors = $scopeType === 'metadata_errors';
        $recheckMissingFiles = $scopeType === 'missing_files';
        $queueWaitMs = $queuedJob !== null ? max(0, (time() - (int)$queuedJob['startedAt']) * 1000) : 0;
        $startedAt = $this->clock->now();
        $policy = new ScanProgressPolicy($this->clock);
        $progressWrites = 0;
        $latestProgress = [];
        $reported = 0;
        $traversed = 0;
        $record = function (array $progress) use ($userId, $run, &$reported, &$traversed): void {
            $indexed = (int)($progress['indexed'] ?? 0);
            $units = (int)($progress['traversalUnits'] ?? 0);
            if ($run !== null && ($indexed > $reported || $units > $traversed)) {
                $this->activity->record('scans', $userId, $run, $indexed, true);
                $reported = $indexed;
                $traversed = max($traversed, $units);
            }
        };
        try {
            if (!$this->scanJobService->markRunning($userId, $jobId)) {
                return;
            }
            try {
                $this->logger->info('library.scan.started', [
                    'event_schema' => 1,
                    'job_id' => $jobId,
                    'user_id' => $userId,
                    'scope_type' => $scopeType,
                    'queue_wait_ms' => $queueWaitMs,
                ]);
            } catch (Throwable) {
                // Operational logging must not interrupt the scan.
            }
            if (!in_array($scopeType, ['all', 'root', 'folder', 'metadata_errors', 'missing_files', 'incremental'], true)
                || ($rootId !== null && $rootId <= 0)) {
                throw new \RuntimeException('Invalid persisted scan scope');
            }
            $progress = function (array $progress) use ($userId, $jobId, $policy, $record, &$progressWrites, &$cancelChecks, &$latestProgress): void {
                $latestProgress = $progress;
                if (!$policy->shouldPersist((int)($progress['traversalUnits'] ?? $progress['indexed'] ?? 0))) { return; }
                $cancelChecks++;
                if ($this->scanJobService->isCancelled($userId, $jobId)) {
                    throw new ScanCancelledException();
                }
                $this->scanJobService->updateProgress($userId, $jobId, $progress);
                $record($progress);
                $progressWrites++;
            };
            $shelfScheduled = $scopeType === 'root' && isset($argument['shelfFull']) && !empty($argument['scheduled']);
            $snapshot = null;
            if ($shelfScheduled) {
                $journal = $this->changeJournal ??= \OC::$server->get(ScanChangeJournal::class);
                $journal->partitionLegacy($userId);
                if ($argument['shelfFull']) $snapshot = $journal->page($userId,'',ScanChangeJournal::PAGE_SIZE,$rootId);
            }
            $result = match (true) {
                $shelfScheduled => $this->scanner->scanScheduledShelf($userId,$rootId,(bool)$argument['shelfFull'],$progress),
                $retryMetadataErrors => $this->scanner->retryMetadataErrors($userId, $progress),
                $recheckMissingFiles => $this->scanner->recheckMissingFiles($userId, $progress),
                $scopeType === 'incremental' => $this->scanner->scanIncremental(
                    $userId, $progress, is_string($argument['journalCursor'] ?? null) ? $argument['journalCursor'] : ''
                ),
                $scopeType === 'folder' => $this->scanner->scanDirectory($userId, $rootId, (string)$queuedJob['scopePath'], $progress),
                default => $this->scanner->scan($userId, $rootId, $progress),
            };
            if ($snapshot !== null) $result['journalSnapshot'] = $snapshot;
            $record($result);
            $result['scannerDurationMs'] = max((int)($result['scannerDurationMs'] ?? 0), $this->clock->elapsedMs($startedAt));
            $cancelChecks++;
            if ($this->scanJobService->isCancelled($userId, $jobId)) {
                return;
            }
            if ($rootId !== null && $result['errors'] !== []) {
                $metrics = [...$result, 'errors' => count($result['errors'])];
                if ($this->scanJobService->failJob($userId, $jobId, implode("\n", $result['errors']), $metrics)) {
                    $this->logTerminal('failed', $userId, $jobId, $scopeType, $metrics, $progressWrites, $cancelChecks, $queueWaitMs);
                }
                return;
            }
            if ($this->scanJobService->finishJob($userId, $jobId, $result)) {
                $acknowledged = true;
                if ($result['errors'] === [] && isset($result['journalSnapshot']) && is_array($result['journalSnapshot'])) {
                    try {
                        ($this->changeJournal ??= \OC::$server->get(ScanChangeJournal::class))->acknowledge($userId, $result['journalSnapshot']);
                    } catch (Throwable $e) {
                        $acknowledged = false;
                        $this->logger->warning('Library scan completed but change-journal acknowledgement failed; changes will be retried', ['exception' => $e]);
                    }
                }
                if ($shelfScheduled && $acknowledged && $result['errors'] === []) {
                    ($this->scheduledScans ??= \OC::$server->get(ScheduledScanService::class))->finishShelf($userId,$rootId,$jobId,(string)$argument['shelfPath'],(bool)$argument['shelfFull']);
                }
                $continued = false;
                if ($acknowledged && $result['errors'] === [] && !empty($argument['scheduled'])
                    && in_array($scopeType, ['all', 'incremental'], true)) {
                    try {
                        $continued = ($this->scheduledScans ??= \OC::$server->get(ScheduledScanService::class))->continuePending(
                            $userId, (string)($result['journalCursor'] ?? ''), (int)($argument['continuationDepth'] ?? 0)
                        );
                    } catch (Throwable $e) {
                        $this->logger->warning('Library scan completed but its next journal page could not be queued', ['exception' => $e]);
                    }
                }
                if (!$continued && $result['errors'] === []) {
                    try {
                        $this->shelfCounts?->refresh($userId);
                    } catch (Throwable $e) {
                        $this->logger->warning('Library scan finished but shelf totals could not be refreshed', ['exception_class' => get_class($e)]);
                    }
                }
                $this->logTerminal($result['errors'] === [] ? 'completed' : 'completed_with_errors', $userId, $jobId, $scopeType, $result, $progressWrites, $cancelChecks, $queueWaitMs);
            }
        } catch (ScanCancelledException) {
            return;
        } catch (Throwable $e) {
            $metrics = [...$latestProgress, 'scannerDurationMs' => $this->clock->elapsedMs($startedAt)];
            $diagnostic = SafeDiagnostics::fromThrowable(
                'scan_job_failed',
                'Library scan job failed. Check server logs with the diagnostic id.',
                $e,
                ['userId' => $userId, 'jobId' => $jobId],
            );
            try {
                $this->logger->error('library.scan.exception', ['event_schema' => 1, ...SafeDiagnostics::logContext($diagnostic)]);
            } catch (Throwable) {
                SafeDiagnostics::log($diagnostic);
            }
            if ($this->scanJobService->failJob($userId, $jobId, SafeDiagnostics::publicText($diagnostic), $metrics)) {
                $this->logTerminal('failed', $userId, $jobId, $scopeType, $metrics, $progressWrites, $cancelChecks, $queueWaitMs);
            }
        }
    }

    private function logTerminal(string $outcome, string $userId, int $jobId, string $scopeType, array $metrics, int $progressWrites, int $cancelChecks, int $queueWaitMs): void {
        $scope = in_array($scopeType, ['all', 'root', 'folder', 'metadata_errors', 'missing_files', 'incremental'], true) ? $scopeType : 'all';
        $context = ['event_schema' => 1, 'job_id' => $jobId, 'user_id' => $userId, 'scope_type' => $scope, 'outcome' => $outcome, 'worker_metrics_available' => true,
            'queue_wait_ms' => $queueWaitMs, 'progress_writes' => $progressWrites, 'cancel_checks' => $cancelChecks];
        $metricKeys = [
            'roots' => 'roots', 'indexed' => 'indexed', 'fingerprintSkips' => 'fingerprint_skips',
            'metadataExtractions' => 'metadata_extractions', 'itemRefreshes' => 'item_refreshes',
            'scannerDurationMs' => 'scanner_duration_ms', 'fileIndexDurationMs' => 'file_index_duration_ms',
            'fingerprintDurationMs' => 'fingerprint_duration_ms',
            'metadataExtractionDurationMs' => 'metadata_extraction_duration_ms',
            'itemRefreshDurationMs' => 'item_refresh_duration_ms',
            'missingUpdateDurationMs' => 'missing_update_duration_ms',
        ];
        foreach ($metricKeys as $sourceKey => $contextKey) {
            $context[$contextKey] = max(0, (int)($metrics[$sourceKey] ?? 0));
        }
        $event = match ($outcome) {
            'completed' => 'library.scan.completed',
            'completed_with_errors' => 'library.scan.completed_with_errors',
            default => 'library.scan.failed',
        };
        try {
            match ($outcome) {
                'completed' => $this->logger->info($event, $context),
                'completed_with_errors' => $this->logger->warning($event, $context),
                'failed' => $this->logger->error($event, $context),
                default => $this->logger->info($event, $context),
            };
        } catch (Throwable) {
            // Operational logging must not change terminal transition ownership.
        }
    }
}
