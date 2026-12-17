<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\ItemService;
use OCA\Library\Service\CataloguePhraseIndex;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;

final class SearchIndexBackfillJob extends TimedJob {
    public function __construct(ITimeFactory $time, private ItemService $items, JobSchedules $jobSchedules, private ?CataloguePhraseIndex $phrases = null) {
        parent::__construct($time);
        $this->setInterval($jobSchedules->interval(self::class));
        $this->setAllowParallelRuns(false);
    }
    public function run($argument): void { $this->runBatch(); }

    public function runBatch(): int {
        $this->phrases?->backfill();
        $total = 0;
        $deadline = microtime(true) + 5;
        do { $count = $this->items->backfillSearchIndex(50); $total += $count; }
        while ($count === 50 && microtime(true) < $deadline);
        return $total;
    }
}
