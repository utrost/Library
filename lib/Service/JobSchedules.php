<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\BackgroundJob\ManagedShelfJob;
use OCP\IAppConfig;
use OCP\IDBConnection;

final class JobSchedules {
    public const JOB_NAMESPACE = 'OCA\\Library\\BackgroundJob\\';
    /** Minimum seconds between runs. On-demand jobs have no polling interval. */
    private const FORMER_DEFAULTS = [
        'FileSyncJob' => 30, 'AuthorBackfillJob' => 60, 'AuthorOperationJob' => 60,
        'SeriesBackfillJob' => 60, 'MetadataLookupJob' => 30, 'OcrJob' => 30,
        'FilingJob' => 30, 'NamingRunJob' => 30, 'CurationJob' => 30,
        'LanguageReviewJob' => 60, 'SearchIndexBackfillJob' => 60,
    ];
    public const DEFAULTS = ['ScheduledScanJob' => 300, 'WorkerSweepJob' => 900, 'MaintenanceJob' => 21600];

    public const INTERVALS = [30, 60, 300, 900, 3600, 21600, 86400];

    public function __construct(private IAppConfig $config, private IDBConnection $db) {}

    public function interval(string $class): int {
        $job = substr($class, strlen(self::JOB_NAMESPACE));
        $value = $this->config->getValueInt('library', 'interval_' . $job, self::DEFAULTS[$job] ?? self::FORMER_DEFAULTS[$job]);
        return $job === 'MaintenanceJob' || $job === 'WorkerSweepJob' ? max(900, $value) : $value;
    }

    public function configure(string $job, int $seconds): void {
        if (!isset(self::DEFAULTS[$job]) || !in_array($seconds, self::INTERVALS, true)
            || ($job !== 'ScheduledScanJob' && $seconds < 900)) {
            throw new \InvalidArgumentException('invalid_job_interval');
        }
        $this->config->setValueInt('library', 'interval_' . $job, $seconds);
        // Nextcloud caches a timed job's next eligibility check. Wake a deferred check
        // without erasing its last run, unlocking a running job, or executing it here.
        $now = time();
        $this->db->executeStatement(
            'UPDATE *PREFIX*jobs SET last_checked=? WHERE class=? AND last_checked>? AND reserved_at=0',
            [$now, self::JOB_NAMESPACE . $job, $now]
        );
    }

    public function inventory(string $uid, string $scanStatus): array {
        $classes = array_map(static fn(string $job): string => self::JOB_NAMESPACE . $job, [...array_keys(self::DEFAULTS), 'ManagedShelfJob']);
        $marks = implode(',', array_fill(0, count($classes), '?'));
        $rows = $this->db->executeQuery(
            "SELECT class,last_run,reserved_at FROM *PREFIX*jobs WHERE class IN ($marks)", $classes
        )->fetchAllAssociative();
        $registered = array_column($rows, null, 'class');
        $inventory = [];
        foreach ($classes as $class) {
            $worker = $registered[$class] ?? null;
            $job = substr($class, strlen(self::JOB_NAMESPACE));
            $inventory[$job] = [
                'status' => $worker === null ? 'unregistered' :
                    ((int)$worker['reserved_at'] > time() - 12 * 3600 ? 'reserved' : 'scheduled'),
                'lastRun' => (int)($worker['last_run'] ?? 0) ?: null,
                'seconds' => $job === 'ManagedShelfJob' ? ManagedShelfJob::INTERVAL : $this->interval($class),
            ];
        }
        foreach (WorkerQueue::NAMES as $job) $inventory[$job] = ['status' => 'onDemand'];
        $inventory['ScanRecoveryJob'] = ['status' => 'scheduled'];
        $inventory['ScanJob'] = ['status' => $scanStatus];
        foreach (['DuplicateJob' => 'library_dup_jobs', 'InferenceAnalysisJob' => 'library_infer_jobs'] as $job => $table) {
            $inventory[$job] = ['status' => 'onDemand', 'counts' => $this->counts($table, $uid, true)];
        }
        foreach ([
            'FilingJob' => 'library_filing_jobs',
            'NamingRunJob' => 'library_naming_runs',
            'AuthorOperationJob' => 'library_author_tasks',
            'OcrJob' => 'library_ocr_tasks',
            'CurationJob' => 'library_curation_jobs',
        ] as $job => $table) {
            $inventory[$job]['counts'] = $this->counts($table, $uid);
        }
        $inventory['MetadataLookupJob']['counts'] = array_count_values(array_column(MetadataBatchService::logicalRuns($this->db,$uid),'status'));
        $inventory['CurationJob']['archives'] = $this->counts('library_portable_jobs', $uid);
        $state = $this->db->executeQuery('SELECT status FROM *PREFIX*library_dup_state WHERE user_id=?', [$uid])->fetchOne();
        $inventory['DuplicateIndexJob'] = ['status' => $state ?: 'disabled'];

        $runs = $this->db->executeQuery(
            "SELECT CASE WHEN paused=1 THEN 'paused' ELSE phase END AS state, COUNT(*) AS n
             FROM *PREFIX*library_file_sync WHERE user_id=? GROUP BY CASE WHEN paused=1 THEN 'paused' ELSE phase END",
            [$uid]
        )->fetchAllAssociative();
        $inventory['FileSyncJob']['counts'] = array_map('intval', array_column($runs, 'n', 'state'));
        $inventory['FileSyncJob']['failedBooks'] = (int)$this->db->executeQuery(
            "SELECT COUNT(*) FROM *PREFIX*library_file_sync_rows s JOIN *PREFIX*library_file_sync r ON r.id=s.run_id
             WHERE r.user_id=? AND s.status IN ('failed','restore_failed','recovery_required')", [$uid]
        )->fetchOne();
        $inventory['MetadataLookupJob']['providerFiles'] = $this->counts('library_provider_files', $uid);
        $records = $this->db->executeQuery(
            'SELECT w.status,COUNT(*) AS n FROM *PREFIX*library_writeback_jobs w WHERE w.user_id=? AND w.sync_run_id IS NULL
             AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_provider_files f WHERE f.user_id=w.user_id AND f.id=w.id) GROUP BY w.status',
            [$uid]
        )->fetchAllAssociative();
        $inventory['singleWrite'] = ['status' => 'manual', 'counts' => array_map('intval', array_column($records, 'n', 'status'))];
        return $inventory;
    }

    /** Table names come from the inventory above. Only group this account's workflow headers. */
    private function counts(string $table, string $uid, bool $unexpired = false): array {
        $filter = $unexpired ? ' AND expires_at>?' : '';
        $params = $unexpired ? [$uid, time()] : [$uid];
        $rows = $this->db->executeQuery(
            "SELECT status,COUNT(*) AS n FROM *PREFIX*$table WHERE user_id=?$filter GROUP BY status", $params
        )->fetchAllAssociative();
        return array_map('intval', array_column($rows, 'n', 'status'));
    }
}
