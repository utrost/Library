<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\WorkerActivity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\AuthorStorageService;

final class AuthorBackfillJob extends TimedJob {
    public function __construct(ITimeFactory $time, private AuthorStorageService $authors, private WorkerActivity $activity, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void {
        $this->runBatch();
    }
    public function runBatch(): int {
        return $this->activity->link('authors', $this->authors);
    }
}
