<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\SeriesStorageService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\WorkerActivity;

final class SeriesBackfillJob extends TimedJob {
    public function __construct(ITimeFactory $time, private SeriesStorageService $series, private WorkerActivity $activity) {
        parent::__construct($time);
        $this->setInterval(60);
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void {
        $this->activity->link('series', $this->series);
    }
}
