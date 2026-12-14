<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IConfig;

/** One instance heartbeat and one small progress snapshot per participating account and job. */
final class WorkerActivity {
    public function __construct(private IConfig $config) {}

    public function link(string $job, AuthorStorageService|SeriesStorageService $storage): int {
        $run = $this->start($job);
        $totals = [];
        $deadline = microtime(true) + 5;
        do {
            $batch = [];
            $report = static function (string $uid, int $count, bool $advanced) use (&$batch, &$totals): void {
                $totals[$uid] = ($totals[$uid] ?? 0) + $count;
                $batch[$uid] = ($batch[$uid] ?? false) || $advanced;
            };
            try {
                $processed = $storage->advance(null, 500, max(0.1, $deadline - microtime(true)), $report);
            } finally {
                foreach ($batch as $uid => $advanced) $this->record($job, (string)$uid, $run, $totals[$uid], $advanced);
            }
        } while ($processed === 500 && microtime(true) < $deadline);
        return array_sum($totals);
    }

    public function start(string $job): string {
        $run = bin2hex(random_bytes(12));
        $this->config->setAppValue('library', 'worker_' . $job, json_encode(['id' => $run, 'at' => time()], JSON_THROW_ON_ERROR));
        return $run;
    }

    /** Counts are cumulative within this invocation. Empty runs preserve the account's last progress. */
    public function record(string $job, string $uid, string $run, int $processed, bool $advanced): void {
        $previous = $this->account($job, $uid);
        $snapshot = ['run' => $run, 'processed' => $processed,
            'progress' => $advanced ? time() : ($previous['progress'] ?? null)];
        $this->config->setUserValue($uid, 'library', 'worker_' . $job, json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public function recordManualAuthorProgress(string $uid): void {
        $this->config->setUserValue($uid, 'library', 'author_cli_progress', (string)time());
    }

    public function snapshot(string $job, string $uid): array {
        $worker = json_decode($this->config->getAppValue('library', 'worker_' . $job, '{}'), true);
        $account = $this->account($job, $uid);
        $processed = isset($worker['id']) && $worker['id'] === ($account['run'] ?? null) ? $account['processed'] : 0;
        $progress = (int)($account['progress'] ?? 0);
        if ($job === 'authors') {
            $progress = max($progress, (int)$this->config->getUserValue($uid, 'library', 'author_cli_progress', '0'));
        }
        return ['lastWorkerRun' => $worker['at'] ?? null, 'processed' => $processed, 'lastProgress' => $progress ?: null];
    }

    private function account(string $job, string $uid): array {
        return json_decode($this->config->getUserValue($uid, 'library', 'worker_' . $job, '{}'), true) ?: [];
    }
}
