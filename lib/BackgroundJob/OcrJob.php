<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\OcrWorkflow;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;

final class OcrJob extends TimedJob {
    public function __construct(ITimeFactory $time, private OcrWorkflow $ocr, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    protected function run($argument): void { $this->runBatch(); }

    public function runBatch(): int {
        $total = 0;
        $until = time()+20;
        while (time() < $until && $this->ocr->advance()) $total++;
        return $total;
    }
}
