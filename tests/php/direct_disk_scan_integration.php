<?php
declare(strict_types=1);

use OCA\Library\BackgroundJob\ScanJob;
use OCA\Library\Service\{CatalogueQueryService, ItemService, RootService, ScanChangeJournal, ScanJobService, ScheduledScanService};
use OCP\{IConfig, IDBConnection, IUserManager, IUserSession, Server};
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable Nextcloud required');
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

function checkDisk(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function diskOpf(string $title): string {
    return '<package xmlns="http://www.idpf.org/2007/opf" version="3.0"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>' . $title . '</dc:title></metadata></package>';
}
function diskWrite(string $path, string $bytes, int $mtime): void {
    checkDisk(file_put_contents($path, $bytes) === strlen($bytes) && touch($path, $mtime), 'Write synthetic file');
    clearstatcache(true, $path);
}

set_exception_handler(static function (Throwable $e): void { fwrite(STDERR, $e . "\n"); exit(1); });
$disk = '/tmp/library-direct-disk';
$uid = 'library-smoke';
$mount = 'DiskReconciliation';
$pdf = file_get_contents('/tmp/library-direct-fixture.pdf');
checkDisk(str_starts_with($pdf, '%PDF') && is_dir($disk), 'Missing fixture PDF or external storage path');
$user = Server::get(IUserManager::class)->get($uid);
Server::get(IUserSession::class)->setUser($user);
$home = Server::get(IRootFolder::class)->getUserFolder($uid);
$config = Server::get(IConfig::class);
$db = Server::get(IDBConnection::class);
$catalogue = Server::get(CatalogueQueryService::class);
$items = Server::get(ItemService::class);
$schedules = Server::get(ScheduledScanService::class);
$scans = Server::get(ScanJobService::class);
$journal = Server::get(ScanChangeJournal::class);
$roots = Server::get(RootService::class);
$rootId = (int)$roots->saveRoot($uid, '/' . $mount, $mount, true)['id'];
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$rootId]);
$config->setAppValue('library', 'direct_disk_root_ids', (string)$rootId);
$schedules->configureShelf($uid, $rootId, 21600);
$run = static function () use ($db, $uid, $rootId, $mount, $schedules, $scans): array {
    $db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=? WHERE user_id=? AND id=?', [time() - 1, $uid, $rootId]);
    checkDisk($schedules->runDue()['queued'] === 1, 'Expected one due scheduled scan');
    $shelf = $db->executeQuery('SELECT scan_job_id,scan_full_at,scan_full_revision FROM *PREFIX*library_roots WHERE user_id=? AND id=?',[$uid,$rootId])->fetchAssociative();
    $id = (int)$shelf['scan_job_id'];
    $full = $shelf['scan_full_revision'] !== ScheduledScanService::currentRevision() || (int)$shelf['scan_full_at'] <= time()-ScheduledScanService::FULL_RECONCILIATION_SECONDS;
    $args = ['userId' => $uid, 'jobId' => $id, 'scheduled' => true, 'shelfFull'=>$full, 'shelfPath'=>'/'.$mount];
    Server::get(ScanJob::class)->run($args);
    Server::get(IJobList::class)->remove(ScanJob::class, $args);
    return $scans->getJob($uid, $id) + ['full'=>$full];
};
$find = static function (string $file) use ($db, $uid, $rootId, $mount): array {
    return $db->executeQuery('SELECT i.id,i.title,i.field_values,f.file_id,f.etag,f.scan_status FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND f.root_id=? AND f.cached_path=?',
        [$uid, $rootId, '/' . $mount . '/' . $file])->fetchAssociative() ?: [];
};
$time = time() - 120;
mkdir($disk . '/removed');
foreach (['changed.pdf', 'stable.pdf', 'removed/vanished.pdf'] as $name) diskWrite($disk . '/' . $name, $pdf, $time);
diskWrite($disk . '/changed.opf', diskOpf('Earlier sidecar title'), $time);
$first = $run();
checkDisk($first['scopeType'] === 'root' && $first['full'] && $first['errorCount'] === 0 && $first['filesIndexed'] >= 3, 'Initial schedule discovers raw files');
$changed = $find('changed.pdf');
$stable = $find('stable.pdf');
$removed = $find('removed/vanished.pdf');
checkDisk($changed['title'] === 'Earlier sidecar title' && $removed['scan_status'] === 'indexed', 'Initial source context');
$changedId = (int)$changed['id'];
$removedId = (int)$removed['id'];
$items->updateItem($uid, $changedId, ['title' => 'My saved correction'], $items->findItem($uid, $changedId)['metadataRevision']);
$journal->acknowledge($uid, $journal->snapshot($uid));
$newPdf = $pdf . "\n% revised PDF bytes\n";
diskWrite($disk . '/changed.pdf', $newPdf, $time + 60);
diskWrite($disk . '/changed.opf', diskOpf('New candidate from disk'), $time + 60);
diskWrite($disk . '/added.pdf', $pdf, $time + 60);
// Keep the original inode outside the mount until this file is restored.
// A newly created copy can have a different identity even with identical bytes.
$parked = $disk . '-parked.pdf';
rename($disk . '/removed/vanished.pdf', $parked);
rmdir($disk . '/removed');
checkDisk($journal->snapshot($uid) === [], 'Disk changes bypass Nextcloud node events');
$updated = $run();
checkDisk($updated['scopeType'] === 'root' && !$updated['full'] && $updated['errorCount'] === 0 && $updated['filesMissing'] === 1, 'Due incremental run reconciles the opted-in shelf');
$after = $find('changed.pdf');
checkDisk((int)$after['id'] === $changedId && $after['file_id'] === $changed['file_id'] && $after['etag'] !== $changed['etag'], 'File revision changes while item identity remains');
checkDisk($after['title'] === 'My saved correction' && str_contains($after['field_values'], 'New candidate from disk'), 'Rescan preserves correction and presents the new sidecar evidence');
checkDisk($find('stable.pdf')['etag'] === $stable['etag'] && $find('added.pdf')['scan_status'] === 'indexed', 'Unchanged source revision is stable and new publication appears');
checkDisk($find('removed/vanished.pdf')['scan_status'] === 'missing', 'Deleted folder contents are retained as missing');
checkDisk(!in_array($removedId, array_map('intval', array_column($catalogue->listItems($uid), 'id')), true), 'Confirmed absent item is hidden from normal catalogue');
$review = $catalogue->queryCatalogue($uid, ['status' => 'missing'], ['page' => 1, 'limit' => 30])['items'];
checkDisk(in_array($removedId, array_map('intval', array_column($review, 'id')), true), 'Missing-file review retains the item');
$shelf = $catalogue->shelfTree($uid)[0];
checkDisk($shelf['itemCount'] === 3 && !$shelf['hasChildren'], 'Shelf totals and child markers exclude confirmed missing items');
checkDisk($catalogue->shelfChildren($uid, $rootId, '/' . $mount)['nodes'] === [], 'Removed folder is absent from shelf navigation');
checkDisk(hash_file('sha256', $disk . '/changed.pdf') === hash('sha256', $newPdf), 'Scan does not change file content');

rename($disk, $disk . '-offline');
try {
    $offline = $run();
    checkDisk($offline['errorCount'] > 0 && $offline['filesMissing'] === 0 && $find('stable.pdf')['scan_status'] === 'indexed', 'Unavailable mount preserves active catalogue');
} finally {
    rename($disk . '-offline', $disk);
}
mkdir($disk . '/removed');
rename($parked, $disk . '/removed/vanished.pdf');
touch($disk . '/removed/vanished.pdf', $time + 80);
clearstatcache();
$restored = $run();
$restoredBook = $find('removed/vanished.pdf');
checkDisk($restored['errorCount'] === 0 && (int)$restoredBook['id'] === $removedId && $restoredBook['scan_status'] === 'indexed', 'Restored source reactivates the original Library record');
$unchanged = $run();
checkDisk($unchanged['errorCount'] === 0 && $unchanged['itemRefreshes'] === 0, 'Unchanged rescan leaves the catalogue alone');

diskWrite($disk . '/changed.opf', diskOpf('Raw candidate from disk'), $time + 60);
checkDisk(filesize($disk . '/changed.opf') === strlen(diskOpf('New candidate from disk')), 'Fixture preserves OPF size');
$sidecarOnly = $run();
checkDisk($sidecarOnly['errorCount'] === 0 && str_contains($find('changed.pdf')['field_values'], 'Raw candidate from disk'), 'Same-size same-mtime OPF edit is discovered');
$before = $find('changed.pdf');
$rewritten = str_replace('revised PDF bytes', 'changed PDF bytes', $newPdf);
checkDisk(strlen($rewritten) === strlen($newPdf) && $rewritten !== $newPdf, 'Fixture preserves PDF size');
diskWrite($disk . '/changed.pdf', $rewritten, $time + 60);
$modified = $run();
checkDisk($modified['errorCount'] === 0 && $find('changed.pdf')['etag'] !== $before['etag'], 'Same-size same-mtime PDF edit receives a new ETag');
checkDisk($find('changed.pdf')['title'] === 'My saved correction', 'Physical edit preserves protected Library fields');
checkDisk(hash_file('sha256', $disk . '/changed.pdf') === hash('sha256', $rewritten), 'Scan preserves replacement bytes');

mkdir($disk . '/moved');
rename($disk . '/stable.pdf', $disk . '/moved/renamed.pdf');
diskWrite($disk . '/duplicate.pdf', $pdf, $time);
$renamed = $run();
$newLocation = $find('moved/renamed.pdf');
checkDisk($renamed['errorCount'] === 0 && $newLocation['id'] === $stable['id'], 'Direct rename preserves Library identity');
checkDisk($newLocation['file_id'] !== $stable['file_id'], 'Direct rename exercised a different Nextcloud ID');
checkDisk($find('duplicate.pdf')['id'] !== $stable['id'], 'Identical bytes in a different inode do not adopt the renamed item');
$replay = $run();
checkDisk($replay['errorCount'] === 0 && $find('moved/renamed.pdf') === $newLocation, 'Rename replay is idempotent');
echo "direct_disk_reconciliation=passed\n";
