<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\SeriesStorageService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\WorkerActivity;

final class SeriesBackfillJob extends TimedJob {
    public function __construct(ITimeFactory $time, private SeriesStorageService $series, private WorkerActivity $activity, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void {
        $this->runBatch();
    }
    public function runBatch(): int {
        return $this->activity->link('series', $this->series);
    }
}
