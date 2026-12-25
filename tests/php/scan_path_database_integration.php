<?php
/** Exercise the real Nextcloud query builder with the installed database. */
declare(strict_types=1);

use OCA\Library\Service\ScanJobService;
use OCP\IDBConnection;
use OCP\Server;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

$db = Server::get(IDBConnection::class);
$db->beginTransaction();
try {
    $jobs = Server::get(ScanJobService::class);
    $uid = 'scan-path-' . bin2hex(random_bytes(6));
    $job = $jobs->startJob($uid);
    $jobs->updateProgress($uid, $job['id'], ['currentPath' => '/Shelf/book.epub']);
    if ($jobs->getJob($uid, $job['id'])['currentPath'] !== '/Shelf/book.epub') {
        throw new RuntimeException('Scan progress path did not round-trip');
    }
    echo "scan_progress_path_verified=true\n";
} finally {
    $db->rollBack();
}
