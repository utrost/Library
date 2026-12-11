<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\FileSyncRuns;

final class FileSyncJob extends TimedJob {
    public function __construct(ITimeFactory $time,private FileSyncRuns $runs) {
        parent::__construct($time);
        $this->setInterval(30);
        $this->setAllowParallelRuns(false);
    }
    protected function run($argument): void { $this->runs->background(); }
}
