<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\ScheduledScanService;
final class ScheduledScanJob extends TimedJob {
    public function __construct(ITimeFactory $time, private ScheduledScanService $schedules, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void { $this->schedules->runDue(); }
}
