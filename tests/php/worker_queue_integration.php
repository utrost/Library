<?php
declare(strict_types=1);

use OCA\Library\BackgroundJob\{LegacyIndexRepairJob, MaintenanceJob, QueuedWorkerJob, ScanRecoveryJob};
use OCA\Library\Service\{CoverThumbnailService, OcrWorkflow, ScanJobService, WorkerMeasurements, WorkerQueue};
use OCP\{IConfig, IDBConnection, Server};
use OCP\BackgroundJob\IJobList;
use OCP\Files\AppData\IAppDataFactory;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable Nextcloud required');
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $e): void { fwrite(STDERR, $e . "\n"); exit(1); });

function checkQueue(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$uid = 'library-smoke';
$db = Server::get(IDBConnection::class);
$config = Server::get(IConfig::class);
$jobs = Server::get(IJobList::class);
$queue = Server::get(WorkerQueue::class);
$measurements = Server::get(WorkerMeasurements::class);
$scans = Server::get(ScanJobService::class);
$ocr = Server::get(OcrWorkflow::class);
$args = ['worker' => 'OcrJob', 'delayed' => false];
$start = static function (string $worker, bool $delayed = false) use ($jobs): void {
    $expected = ['worker' => $worker, 'delayed' => $delayed];
    foreach ($jobs->getJobsIterator(QueuedWorkerJob::class, null, 0) as $job) {
        if ($job->getArgument() !== $expected) continue;
        $job->start($jobs);
        return;
    }
    throw new RuntimeException('Expected wake for ' . $worker);
};

checkQueue(!$jobs->has(QueuedWorkerJob::class, $args), 'An empty OCR queue has no wake-up');
$item = (int)$db->executeQuery("SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id
    WHERE i.user_id=? AND f.extension='pdf' AND f.scan_status='indexed' ORDER BY i.id LIMIT 1", [$uid])->fetchOne();
checkQueue($item > 0, 'Scan fixtures supplied a PDF');
checkQueue($jobs->has(QueuedWorkerJob::class, ['worker'=>'SearchIndexBackfillJob','delayed'=>false]), 'A scan wakes catalogue indexing');
$ocr->start($uid, [$item], 'assess', '', '');
$ocr->start($uid, [$item], 'assess', '', '');
checkQueue($queue->state('OcrJob')['ready'] === 2, 'Requests are saved and immediately ready');
$ocrWakes = 0;
foreach ($jobs->getJobsIterator(QueuedWorkerJob::class, null, 0) as $job) if ($job->getArgument() === $args) $ocrWakes++;
checkQueue($ocrWakes === 1, 'Multiple requests coalesce into one wake-up');
$jobs->remove(QueuedWorkerJob::class, $args);
$queue->recover();
checkQueue($jobs->has(QueuedWorkerJob::class, $args), 'Sweep restores a lost wake-up');
$start('OcrJob');
$sample = $measurements->last('OcrJob');
checkQueue($sample['state'] === 'productive' && $sample['processed'] === 2 && $sample['queueWaitSeconds'] !== null, 'OCR records progress and queue delay');
checkQueue(!$jobs->has(QueuedWorkerJob::class, $args) && $queue->state('OcrJob')['ready'] === 0, 'Drained OCR queue stays idle');
$queue->wake('OcrJob');
$start('OcrJob');
checkQueue($measurements->last('OcrJob')['state'] === 'empty', 'A duplicate empty wake records an empty batch');
$measurements->run('fixture-failure', static fn () => throw new RuntimeException('private fixture detail'));
checkQueue($measurements->last('fixture-failure')['state'] === 'failed'
    && !str_contains(json_encode($measurements->last('fixture-failure')), 'private fixture detail'), 'Failure sample records outcome without exception details');

$stale = $scans->startJob($uid);
$healthy = $scans->startJob($uid);
$scans->updateProgress($uid, $stale['id'], ['indexed' => 17]);
$db->executeStatement('UPDATE *PREFIX*library_scan_jobs SET last_progress_at=? WHERE id=?', [time() - 901, $stale['id']]);
Server::get(ScanRecoveryJob::class)->start($jobs);
$abandoned = $scans->getJob($uid, $stale['id']);
checkQueue($abandoned['status'] === 'failed' && $abandoned['filesIndexed'] === 17, 'Recovery preserves interrupted scan evidence');
checkQueue($scans->getJob($uid, $healthy['id'])['status'] === 'running', 'Recovery leaves a healthy scan alone');
$scans->cancelJob($uid, $healthy['id']);

$covers = Server::get(CoverThumbnailService::class);
$appData = Server::get(IAppDataFactory::class)->get("library");
$coverName = static fn (int $id): string => 'cover-v1-' . hash('sha256', $uid) . '-' . substr(hash('sha256', (string)$id), 0, 2);
foreach (range(1, 120) as $id) {
    $covers->put($uid, $id, 'fixture', ['content' => 'cover', 'status' => 'ready']);
}
foreach (range(1, 119) as $id) {
    $node = $appData->getFolder($coverName($id))->getFile($id . '.json');
    $body = json_decode($node->getContent(), true);
    $body['expires'] = time() - 1;
    $node->putContent(json_encode($body));
}
$config->setAppValue('library', 'thumbnail_cleanup_user', '');
$config->setAppValue('library', 'thumbnail_cleanup_shard', '0');
Server::get(MaintenanceJob::class)->start($jobs);
checkQueue($measurements->last('cover-cache')['processed'] === 119 && $measurements->last('maintenance')['elapsedMs'] >= 0,
    'Maintenance cleared expired entries spread across the actual cover shards');
checkQueue($covers->get($uid, 120, 'fixture')['content'] === 'cover', 'Maintenance preserves fresh cache entries');
$start('AuthorBackfillJob');
checkQueue($queue->state('AuthorBackfillJob')['ready'] === 0, 'Initial canonical author queue drains');
$db->executeStatement('UPDATE *PREFIX*library_items SET authors_json=NULL WHERE user_id=? AND id=?', [$uid, $item]);
checkQueue($queue->state('AuthorBackfillJob')['ready'] === 0, 'Ordinary polling depends only on the indexed pending flag');
$config->setAppValue('library', 'legacy_author_json_done', '0');
$config->setAppValue('library', 'legacy_author_json_cursor', '0');
$queue->recover();
foreach ($jobs->getJobsIterator(LegacyIndexRepairJob::class, null, 0) as $job) {
    $job->start($jobs);
    break;
}
checkQueue($config->getAppValue('library', 'legacy_author_json_done', '0') === '1', 'One-time author repair checkpoints completion');
checkQueue($measurements->last('legacy-author-backfill')['processed'] === 1, 'Legacy author row was repaired');
checkQueue($queue->state('AuthorBackfillJob')['ready'] === 1, 'Repair queues canonical linking for the migrated item');
$start('AuthorBackfillJob');
$queue->recover();
checkQueue(!$jobs->has(LegacyIndexRepairJob::class, null), 'Completed one-time repair stays idle');
echo json_encode(['ocr' => $sample, 'maintenance' => $measurements->last('maintenance'),
    'covers' => $measurements->last('cover-cache'), 'staleScans' => $measurements->last('stale-scans')], JSON_THROW_ON_ERROR), "\n";
