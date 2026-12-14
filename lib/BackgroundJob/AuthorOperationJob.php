<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\AuthorAssignmentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Poll persisted work; a stale running task is retried after a worker crash. */
final class AuthorOperationJob extends TimedJob {
    public function __construct(ITimeFactory $time, private AuthorAssignmentService $assignments, private LoggerInterface $logger, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void { $this->runBatch(); }

    public function runBatch(): int {
        $total = 0;
        try { $total = (int)$this->assignments->advanceTask(); }
        catch (\Throwable $error) { $this->logger->error('Library author operation worker failed', ['exception' => $error]); throw $error; }
        return $total;
    }
}
