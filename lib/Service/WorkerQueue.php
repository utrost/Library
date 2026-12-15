<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\BackgroundJob\QueuedWorkerJob;
use OCA\Library\BackgroundJob\LegacyIndexRepairJob;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/** Workflow tables hold the durable work. Nextcloud jobs only wake the appropriate worker. */
final class WorkerQueue {
    public const NAMES = [
        'FileSyncJob', 'MetadataLookupJob', 'AuthorOperationJob', 'OcrJob', 'FilingJob', 'NamingRunJob', 'CurationJob',
        'AuthorBackfillJob', 'SeriesBackfillJob', 'GenreDiscoveryJob', 'LanguageReviewJob', 'SearchIndexBackfillJob',
    ];

    private array $indexingSignalled = [];

    public function __construct(private IDBConnection $db, private IJobList $jobs,
        private ILockingProvider $locks, private LoggerInterface $logger, private LibraryCleanupService $cleanup) {}

    public function wake(string $worker, int $after = 0): void {
        if (!in_array($worker, self::NAMES, true)) throw new \InvalidArgumentException('Unknown worker');
        $key = 'library-wake-' . $worker;
        try {
            $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
            try {
                // A new request can wake a worker even when an earlier batch needs a delayed retry.
                $argument = ['worker' => $worker, 'delayed' => $after > time()];
                if (!$this->jobs->has(QueuedWorkerJob::class, $argument)) {
                    $this->jobs->scheduleAfter(QueuedWorkerJob::class, max(time(), $after), $argument);
                }
            } finally { $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE); }
        } catch (\OCP\Lock\LockedException) {
            // Another producer is registering the same wake-up. The recovery sweep also checks durable work.
        } catch (\Throwable $error) {
            $this->logger->warning('Library wake deferred to recovery', ['worker' => $worker, 'exception_class' => get_class($error)]);
        }
    }

    public function indexing(string $uid): void {
        if (isset($this->indexingSignalled[$uid])) return;
        $this->indexingSignalled[$uid] = true;
        foreach (array_slice(self::NAMES, 7) as $worker) $this->wake($worker);
    }

    public function recover(): int {
        $count = 0;
        if (($this->cleanup->orphanRepairPending() || $this->cleanup->legacyAuthorBackfillPending())
            && !$this->jobs->has(LegacyIndexRepairJob::class, null)) {
            $this->jobs->add(LegacyIndexRepairJob::class);
            $count++;
        }
        foreach (self::NAMES as $worker) {
            $work = $this->state($worker);
            if ($work['ready'] || $work['next']) {
                $this->wake($worker, $work['ready'] ? 0 : $work['next']);
                $count++;
            }
        }
        return $count;
    }

    /** Anonymous server-wide workload. Only the admin endpoint exposes this. */
    public function health(WorkerMeasurements $measurements): array {
        $summary = ['ready' => 0, 'running' => 0, 'stalled' => 0, 'oldest' => null, 'workers' => []];
        $now = time();
        foreach (self::NAMES as $worker) {
            $work = $this->state($worker);
            $last = $measurements->last($worker);
            $status = ($last['state'] ?? '') === 'failed' ? 'failed' : 'onDemand';
            if (($last['state'] ?? '') === 'running') {
                $status = $last['startedAt'] < $now - 900 ? 'stalled' : 'running';
                $summary[$status]++;
            } elseif ($work['ready']) {
                $status = 'queued';
            } elseif ($work['next']) {
                $status = 'waiting';
            }
            $summary['ready'] += $work['ready'];
            if ($work['oldest'] !== null) {
                $summary['oldest'] = min($summary['oldest'] ?? $work['oldest'], $work['oldest']);
            }
            $summary['workers'][$worker] = $work + $last + ['status' => $status];
        }
        foreach (['ScanRecoveryJob' => 'stale-scans', 'WorkerSweepJob' => 'queue-recovery', 'MaintenanceJob' => 'maintenance'] as $worker => $sample) {
            $summary['workers'][$worker] = $measurements->last($sample);
        }
        return $summary;
    }

    /** @return array{ready:int, oldest:?int, next:?int} */
    public function state(string $worker): array {
        $now = time();
        $query = match ($worker) {
            'FileSyncJob' => "SELECT created_at AS queued_at,0 AS ready_at FROM *PREFIX*library_file_sync WHERE paused=0 AND phase IN ('edit_queued','previewing','manual_compare','applying','restoring')",
            'MetadataLookupJob' => "SELECT created_at AS queued_at,CASE WHEN wake_at>lease_until THEN wake_at ELSE lease_until END AS ready_at FROM *PREFIX*library_lookup_jobs WHERE status='running' AND expires_at>$now UNION ALL SELECT created_at AS queued_at,wake_at AS ready_at FROM *PREFIX*library_provider_files WHERE status='pending'",
            'AuthorOperationJob' => "SELECT created_at AS queued_at,CASE WHEN status='running' THEN updated_at+901 ELSE 0 END AS ready_at FROM *PREFIX*library_author_tasks WHERE status IN ('queued','running')",
            'OcrJob' => "SELECT created AS queued_at,0 AS ready_at FROM *PREFIX*library_ocr_tasks WHERE status IN ('pending','keeping') UNION ALL SELECT created AS queued_at,check_after AS ready_at FROM *PREFIX*library_ocr_tasks WHERE status IN ('sent','replacing')",
            'FilingJob' => "SELECT created_at AS queued_at,0 AS ready_at FROM *PREFIX*library_filing_jobs WHERE status IN ('preparing','moving')",
            'NamingRunJob' => "SELECT created_at AS queued_at,0 AS ready_at FROM *PREFIX*library_naming_runs WHERE status IN ('previewing','applying','undoing') UNION ALL SELECT 0 AS queued_at,0 AS ready_at FROM *PREFIX*library_naming_events",
            'CurationJob' => "SELECT created_at AS queued_at,lease_until+1 AS ready_at FROM *PREFIX*library_curation_jobs WHERE status IN ('preparing','applying','undoing') AND expires_at>$now UNION ALL SELECT created_at AS queued_at,0 AS ready_at FROM *PREFIX*library_portable_jobs WHERE status IN ('exporting','validating','applying') AND expires_at>$now UNION ALL SELECT 0 AS queued_at,0 AS ready_at FROM *PREFIX*preferences WHERE appid='library' AND configkey='home_health_requested'",
            'AuthorBackfillJob' => 'SELECT updated_at AS queued_at,0 AS ready_at FROM *PREFIX*library_items WHERE author_sync_status=1',
            'SeriesBackfillJob' => 'SELECT updated_at AS queued_at,0 AS ready_at FROM *PREFIX*library_items WHERE series_sync_status=1',
            'SearchIndexBackfillJob' => 'SELECT updated_at AS queued_at,0 AS ready_at FROM *PREFIX*library_items WHERE search_index_version IS NULL OR search_index_version<>' . ItemDerivedIndex::SEARCH_INDEX_VERSION,
            'GenreDiscoveryJob' => 'SELECT updated_at AS queued_at,0 AS ready_at FROM *PREFIX*library_items WHERE genre_suggestion_hash IS NULL UNION ALL SELECT 0 AS queued_at,0 AS ready_at FROM *PREFIX*library_genre_candidates c JOIN *PREFIX*library_genre_mappings m ON m.user_id=c.user_id AND m.candidate_key=c.candidate_key WHERE m.genre_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_item_genres l WHERE l.user_id=c.user_id AND l.item_id=c.item_id AND l.genre_id=m.genre_id)',
            'LanguageReviewJob' => 'SELECT updated_at AS queued_at,0 AS ready_at FROM *PREFIX*library_items WHERE language_review_hash IS NULL UNION ALL SELECT 0 AS queued_at,0 AS ready_at FROM *PREFIX*library_language_candidates c JOIN *PREFIX*library_language_mappings m ON m.user_id=c.user_id AND m.source_key=c.source_key WHERE c.applied_code IS NULL AND m.language_codes IS NOT NULL',
        };
        $row = $this->db->executeQuery("SELECT COUNT(CASE WHEN ready_at<=$now THEN 1 END) AS ready,
            MIN(CASE WHEN ready_at<=$now AND queued_at>0 THEN CASE WHEN queued_at>1000000000000 THEN queued_at/1000000 ELSE queued_at END END) AS oldest,
            MIN(CASE WHEN ready_at>$now THEN ready_at END) AS next_at FROM ($query) work")->fetchAssociative();
        return ['ready' => (int)$row['ready'], 'oldest' => $row['oldest'] === null ? null : (int)$row['oldest'],
            'next' => $row['next_at'] === null ? null : (int)$row['next_at']];
    }
}
