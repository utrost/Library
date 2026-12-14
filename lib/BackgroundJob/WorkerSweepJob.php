<?php
declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\JobSchedules;
use OCA\Library\Service\WorkerMeasurements;
use OCA\Library\Service\WorkerQueue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class WorkerSweepJob extends TimedJob {
    public function __construct(ITimeFactory $time, JobSchedules $schedules, private WorkerQueue $queue,
        private WorkerMeasurements $measurements) {
        parent::__construct($time);
        $this->setInterval($schedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->measurements->run('queue-recovery', $this->queue->recover(...));
    }
}
