<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\ManagedShelfSync;
use OCA\Library\Service\QualityFiling;
use OCA\Library\Service\ShelfWorkQueue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class ManagedShelfJob extends TimedJob {
    public const INTERVAL = 60;
    private const DRAIN_SECONDS = 150;

    public function __construct(ITimeFactory $time, private ManagedShelfSync $sync, private QualityFiling $quality, private ShelfWorkQueue $queue) {
        parent::__construct($time);
        $this->setInterval(self::INTERVAL);
        $this->setAllowParallelRuns(false);
    }
    public function getInterval(): int {
        // Nextcloud calls getInterval before TimedJob::start, including in a long-lived worker.
        $recent=$this->time->getTime()-$this->getLastRun()<=self::INTERVAL;
        $this->setInterval($recent && $this->queue->hasImmediate() ? 0 : self::INTERVAL);
        return parent::getInterval();
    }

    protected function run($argument): void {
        $this->sync->background(drainSeconds: self::DRAIN_SECONDS);
        $this->quality->background();
    }
}
