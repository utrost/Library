<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IConfig;
use Psr\Log\LoggerInterface;

/** A fixed set of anonymous latest samples. Workflow records remain the source of queue state. */
final class WorkerMeasurements {
    public function __construct(private IConfig $config, private LoggerInterface $logger) {}

    public function last(string $name): array {
        try { return json_decode($this->config->getAppValue('library', 'measurement_' . $name, '{}'), true) ?: []; }
        catch (\Throwable) { return []; }
    }

    public function run(string $name, callable $work, ?int $enqueuedAt = null): int {
        $startedAt = time();
        $start = hrtime(true);
        $this->save($name, ['state' => 'running', 'startedAt' => $startedAt, 'lastFinished' => $this->last($name)['lastFinished'] ?? null]);
        $processed = 0;
        $state = 'failed';
        try {
            $processed = max(0, (int)$work());
            $state = $processed ? 'productive' : 'empty';
        } catch (\Throwable $error) {
            $this->logger->warning('Library worker failed', ['worker' => $name, 'exception_class' => get_class($error)]);
        } finally {
            $sample = ['state' => $state, 'startedAt' => $startedAt, 'lastFinished' => time(),
                'elapsedMs' => (int)((hrtime(true) - $start) / 1e6), 'processed' => $processed,
                'queueWaitSeconds' => $processed && $enqueuedAt ? max(0, $startedAt - $enqueuedAt) : null];
            $this->save($name, $sample);
            if ($state !== 'empty' || $sample['elapsedMs'] >= 1000) $this->logger->info('library.worker.sample', ['worker' => $name, ...$sample]);
        }
        return $processed;
    }

    private function save(string $name, array $sample): void {
        try { $this->config->setAppValue('library', 'measurement_' . $name, json_encode($sample, JSON_THROW_ON_ERROR)); }
        catch (\Throwable) { /* Operational telemetry must not interrupt queued work. */ }
    }
}
