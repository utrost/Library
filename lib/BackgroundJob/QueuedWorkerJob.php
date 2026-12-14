<?php
declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\JobSchedules;
use OCA\Library\Service\WorkerMeasurements;
use OCA\Library\Service\WorkerQueue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Lock\ILockingProvider;
use OCP\Server;

final class QueuedWorkerJob extends QueuedJob {
    public function __construct(ITimeFactory $time, private WorkerQueue $queue,
        private WorkerMeasurements $measurements, private ILockingProvider $locks) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $worker = $argument['worker'] ?? '';
        if (!in_array($worker, WorkerQueue::NAMES, true)) return;
        $key = 'library-worker-' . $worker;
        try { $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE); }
        catch (\OCP\Lock\LockedException) {
            $this->queue->wake($worker, time() + 60);
            return;
        }
        try {
            $before = $this->queue->state($worker);
            $this->measurements->run($worker,
                fn (): int => $before['ready'] ? Server::get(JobSchedules::JOB_NAMESPACE . $worker)->runBatch() : 0,
                $before['oldest']);
            $after = $this->queue->state($worker);
            if ($after['ready'] || $after['next']) {
                $this->queue->wake($worker, max(time() + 60, $after['ready'] ? 0 : $after['next']));
            }
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }
}
