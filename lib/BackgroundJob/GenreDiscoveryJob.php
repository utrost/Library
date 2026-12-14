<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\GenreService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;

/** Bounded discovery and application; resumable after each book or link. */
final class GenreDiscoveryJob extends TimedJob {
    public function __construct(ITimeFactory $time, private GenreService $genres, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void { $this->runBatch(); }

    public function runBatch(): int {
        $total = 0;
        $deadline = microtime(true) + 5;
        do { $processed = $this->genres->discover(null, 500); $total += $processed; }
        while ($processed === 500 && microtime(true) < $deadline);
        do { $applied = $this->genres->applyMapped(null, 500); $total += $applied; }
        while ($applied === 500 && microtime(true) < $deadline);
        return $total;
    }
}
