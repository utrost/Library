<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\FilingJobs;

final class FilingJob extends TimedJob {
    public function __construct(ITimeFactory $time,private FilingJobs $filing, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    protected function run($argument): void { $this->runBatch(); }
    public function runBatch(): int { return $this->filing->background(); }
}
