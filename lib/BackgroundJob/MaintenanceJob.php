<?php
declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\ChangeHistoryService;
use OCA\Library\Service\CoverThumbnailService;
use OCA\Library\Service\CurationJobService;
use OCA\Library\Service\CurationPortabilityService;
use OCA\Library\Service\JobSchedules;
use OCA\Library\Service\LibraryCleanupService;
use OCA\Library\Service\MetadataBatchService;
use OCA\Library\Service\ProviderUsage;
use OCA\Library\Service\WorkerMeasurements;
use OCA\Library\Service\WriteBackService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class MaintenanceJob extends TimedJob {
    public function __construct(ITimeFactory $time, JobSchedules $schedules, private WorkerMeasurements $measurements,
        private LibraryCleanupService $cleanup, private CoverThumbnailService $covers, private CurationJobService $curation,
        private CurationPortabilityService $archives, private ChangeHistoryService $history, private WriteBackService $writeBack,
        private MetadataBatchService $lookup, private ProviderUsage $providers) {
        parent::__construct($time);
        $this->setInterval($schedules->interval(self::class));
        $this->setAllowParallelRuns(false);
        $this->setTimeSensitivity(self::TIME_INSENSITIVE);
    }

    protected function run($argument): void {
        $this->measurements->run('maintenance', function (): int {
            return $this->runSteps();
        });
    }

    private function runSteps(): int {
        \OCA\Library\Service\OperationRetention::finishReviews(\OCP\Server::get(\OCP\IDBConnection::class));
        $processed = 0;
        $steps = [
            'inference-history' => $this->cleanup->expireHistory(...),
            'filename-analyses' => $this->cleanup->expireAnalyses(...),
            'duplicate-snapshots' => $this->cleanup->expireDuplicates(...),
            'cover-cache' => $this->covers->cleanupExpired(...),
            'organisation-retention' => $this->curation->expire(...),
            'archive-retention' => $this->archives->expire(...),
            'change-history' => $this->history->expire(...),
            'write-back-retention' => $this->writeBack->expire(...),
            'lookup-retention' => $this->lookup->expire(...),
            'provider-usage' => $this->providers->prune(...),
        ];
        foreach ($steps as $name => $cleanup) {
            $processed += $this->measurements->run($name, $cleanup);
        }
        return $processed;
    }
}
