<?php
declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\ScanJobService;
use OCA\Library\Service\WorkerMeasurements;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class ScanRecoveryJob extends TimedJob {
    public function __construct(ITimeFactory $time, private ScanJobService $scans, private WorkerMeasurements $measurements) {
        parent::__construct($time);
        // Keep this check eligible during each Nextcloud cron pass.
        $this->setInterval(30);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->measurements->run('stale-scans', $this->scans->recoverStaleRunningJobs(...));
    }
}
