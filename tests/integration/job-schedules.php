<?php
declare(strict_types=1);

use OCA\Library\Service\JobSchedules;
use OCP\IDBConnection;
use OCP\Server;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

$db = Server::get(IDBConnection::class);
$schedules = Server::get(JobSchedules::class);
$owner = 'schedule-test-' . bin2hex(random_bytes(6));
$other = $owner . '-other';
$batch = bin2hex(random_bytes(16));
$provider = bin2hex(random_bytes(16));
$now = time();

function verify(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

foreach (JobSchedules::DEFAULTS as $name => $default) {
    $class = JobSchedules::JOB_NAMESPACE . $name;
    verify(Server::get($class)->getInterval() === $schedules->interval($class), $name . ' ignores configured interval');
}
foreach ([['ScanJob', 60], ['FileSyncJob', -1], ['singleWrite', 30]] as [$job, $seconds]) {
    try {
        $schedules->configure($job, $seconds);
        throw new RuntimeException('Unexpected schedule accepted');
    } catch (InvalidArgumentException $expected) {}
}

$db->beginTransaction();
try {
    $db->executeStatement(
        "INSERT INTO *PREFIX*library_file_sync (id,user_id,phase,created_at,paused,reason) VALUES (?,?,'applying',?,0,'')",
        [$batch, $owner, $now]
    );
    $db->executeStatement(
        "INSERT INTO *PREFIX*library_file_sync_rows (run_id,item_id,status,payload) VALUES (?,1,'failed','{}')", [$batch]
    );
    $db->executeStatement(
        "INSERT INTO *PREFIX*library_provider_files (id,user_id,item_id,provider,status,reason,wake_at,created_at,payload)
         VALUES (?,?,1,'loc','failed','',0,?,'{}')", [$provider, $owner, $now]
    );
    foreach ([[$provider, null], [bin2hex(random_bytes(16)), $batch], [bin2hex(random_bytes(16)), null]] as [$id, $run]) {
        $db->executeStatement(
            "INSERT INTO *PREFIX*library_writeback_jobs (id,user_id,item_id,status,payload,created_at,expires_at,sync_run_id)
             VALUES (?,?,1,'preview','{}',?,?,?)", [$id, $owner, $now, $now + 600, $run]
        );
    }
    $mine = $schedules->inventory($owner, 'idle');
    $theirs = $schedules->inventory($other, 'idle');
    foreach ([
        ['FileSyncJob', 'counts', 'applying'],
        ['MetadataLookupJob', 'providerFiles', 'failed'],
        ['singleWrite', 'counts', 'preview'],
    ] as [$job, $key, $status]) {
        verify(($mine[$job][$key][$status] ?? 0) === 1, 'Incorrect write count for ' . $job);
        verify($theirs[$job][$key] === [], 'Leaked write count for ' . $job);
    }
    verify($mine['FileSyncJob']['failedBooks'] === 1 && $theirs['FileSyncJob']['failedBooks'] === 0, 'Incorrect file failure count');
} finally {
    $db->rollBack();
}
echo "Library job schedules and write-back inventory passed\n";
