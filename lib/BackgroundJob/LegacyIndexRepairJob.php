<?php
declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\ItemService;
use OCA\Library\Service\LibraryCleanupService;
use OCA\Library\Service\WorkerMeasurements;
use OCA\Library\Service\WorkerQueue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;

final class LegacyIndexRepairJob extends QueuedJob {
    public function __construct(ITimeFactory $time, private IJobList $jobs,
        private LibraryCleanupService $cleanup, private ItemService $items,
        private WorkerMeasurements $measurements, private WorkerQueue $queue) {
        parent::__construct($time);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        if ($this->cleanup->orphanRepairPending()) {
            $this->measurements->run('orphan-indexes', function (): int {
                $deadline = microtime(true) + 5;
                $processed = 0;
                do {
                    $processed += $this->cleanup->repairOrphanIndexes();
                } while ($this->cleanup->orphanRepairPending() && microtime(true) < $deadline);
                return $processed;
            });
        }
        if ($this->cleanup->legacyAuthorBackfillPending()) {
            $processed = $this->measurements->run('legacy-author-backfill', function (): int {
                $deadline = microtime(true) + 5;
                $count = 0;
                do {
                    $count += $this->cleanup->backfillLegacyAuthorPage($this->items);
                } while ($this->cleanup->legacyAuthorBackfillPending() && microtime(true) < $deadline);
                return $count;
            });
            if ($processed > 0) $this->queue->wake('AuthorBackfillJob');
        }
        if ($this->cleanup->orphanRepairPending() || $this->cleanup->legacyAuthorBackfillPending()) {
            $this->jobs->scheduleAfter(self::class, time() + 60);
        }
    }
}
