<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use OCA\Library\Service\JobSchedules;
use OCA\Library\Service\WorkerQueue;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

final class ReplacePollingWorkers implements IRepairStep {
    public function __construct(private IJobList $jobs, private WorkerQueue $queue) {}

    public function getName(): string { return 'Replace continuous Library polling with queued workers'; }

    public function run(IOutput $output): void {
        foreach (WorkerQueue::NAMES as $worker) $this->jobs->remove(JobSchedules::JOB_NAMESPACE . $worker);
        $this->queue->recover();
    }
}
