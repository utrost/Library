<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\ItemService;
use OCA\Library\Service\LanguageReviewService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;

final class LanguageReviewJob extends TimedJob {
    public function __construct(ITimeFactory $time, private LanguageReviewService $review, private ItemService $items, JobSchedules $jobSchedules) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void { $this->runBatch(); }

    public function runBatch(): int {
        $total = 0;
        $deadline = microtime(true) + 5;
        do { $processed = $this->review->discover($this->items, null, 200); $total += $processed; }
        while ($processed === 200 && microtime(true) < $deadline);
        do { $applied = $this->review->applyMapped($this->items, null, 100); $total += $applied; }
        while ($applied === 100 && microtime(true) < $deadline);
        return $total;
    }
}
