<?php
declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\LibraryCleanupService;
use OCA\Library\Service\WorkerMeasurements;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;

final class LegacyIndexRepairJob extends QueuedJob {
    public function __construct(ITimeFactory $time, private IJobList $jobs,
        private LibraryCleanupService $cleanup, private WorkerMeasurements $measurements) {
        parent::__construct($time);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        if (!$this->cleanup->orphanRepairPending()) return;
        $this->measurements->run('orphan-indexes', function (): int {
            $deadline = microtime(true) + 5;
            $processed = 0;
            do {
                $processed += $this->cleanup->repairOrphanIndexes();
            } while ($this->cleanup->orphanRepairPending() && microtime(true) < $deadline);
            return $processed;
        });
        if ($this->cleanup->orphanRepairPending()) $this->jobs->scheduleAfter(self::class, time() + 60);
    }
}
