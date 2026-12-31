<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\LccIndex;

/** Invoked by the existing serialized on-demand worker. */
final class LccIndexJob {
    public function __construct(private LccIndex $index) {}
    public function runBatch(): int {
        $deadline = microtime(true) + 4;
        $total = 0;
        do {
            $count = $this->index->backfill();
            $total += $count;
        } while ($count === 250 && microtime(true) < $deadline);
        return $total;
    }
}
