<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\ManagedShelfSync;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class ManagedShelfJob extends TimedJob {
    public const INTERVAL = 60;

    public function __construct(ITimeFactory $time, private ManagedShelfSync $sync) {
        parent::__construct($time);
        $this->setInterval(self::INTERVAL);
        $this->setAllowParallelRuns(false);
    }
    protected function run($argument): void { $this->sync->background(); }
}
