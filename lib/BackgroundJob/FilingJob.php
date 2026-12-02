<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\FilingJobs;

final class FilingJob extends TimedJob {
    public function __construct(ITimeFactory $time,private FilingJobs $filing) {
        parent::__construct($time);
        $this->setInterval(30);
        $this->setAllowParallelRuns(false);
    }
    protected function run($argument): void { $this->filing->background(); }
}
