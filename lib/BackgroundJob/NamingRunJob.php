<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\NamingRunService;

final class NamingRunJob extends TimedJob {
    public function __construct(ITimeFactory $time,private NamingRunService $runs) {
        parent::__construct($time);
        $this->setInterval(30);
        $this->setAllowParallelRuns(false);
    }
    protected function run($argument): void { $this->runs->background(); }
}
