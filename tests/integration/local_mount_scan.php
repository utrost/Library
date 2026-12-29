<?php
declare(strict_types=1);

// Run in a disposable Nextcloud/MariaDB installation with a writable Local
// mount named Fixture at /recovery/fixture. Set LIBRARY_SCAN_FIXTURE_USER to its owner.
// Every run creates its own subfolder.
if (getenv('LIBRARY_DISPOSABLE_SCAN_TEST') !== '1') exit(77);
define('OC_CONSOLE', 1);
require '/var/www/html/lib/base.php';

use OCA\Library\Exception\ScanCancelledException;
use OCA\Library\Service\LibraryScanner;
use OCA\Library\Service\RootService;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
check(Server::get(IConfig::class)->getSystemValue('dbname') === 'librarytest', 'Disposable database required');
$user = getenv('LIBRARY_SCAN_FIXTURE_USER') ?: 'scan-fixture';
$parent = Server::get(IRootFolder::class)->getUserFolder($user)->get('Fixture');
check($parent->getStorage()->getId() === 'local::/recovery/fixture/', 'Disposable external mount required');
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
});
$name = $argv[1] ?? 'scan-test-' . bin2hex(random_bytes(5));
check((bool)preg_match('/^scan-test-[a-f0-9]{10}$/D', $name), 'Disposable fixture name required');
$xml = '<package><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Fixture</dc:title></metadata></package>';
$parentPath = '/recovery/fixture/' . $name;
if (!isset($argv[1])) {
    $parent->newFolder($name);
    $nestedPath = sys_get_temp_dir() . '/' . $name . '-nested';
    check(mkdir($nestedPath, 0700), 'Create second external fixture');
    file_put_contents($nestedPath . '/nested.opf', $xml);
    $mount = proc_open([PHP_BINARY, '/var/www/html/occ', 'files_external:create', "--user=$user", "Fixture/$name/nested", 'local', 'null::null', '-c', "datadir=$nestedPath"], [], $pipes);
    check(is_resource($mount) && proc_close($mount) === 0, 'Created nested external mount');
    for ($i = 0; $i < 600; ++$i) file_put_contents($parentPath . "/sample-$i.opf", $xml);
    file_put_contents($parentPath . '/malformed.epub', 'bad archive');
    $register = proc_open([PHP_BINARY, '/var/www/html/occ', 'files:scan', "--path=/$user/files/Fixture/$name"], [], $pipes);
    check(is_resource($register) && proc_close($register) === 0, 'Registered external fixture');
    // Mounts are cached per process. Exercise the scanner in a fresh worker.
    $worker = proc_open([PHP_BINARY, __FILE__, $name], [], $pipes);
    exit(is_resource($worker) ? proc_close($worker) : 1);
}
$folder = $parent->get($name);
$root = Server::get(RootService::class)->saveRoot($user, '/Fixture/' . $name);
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$user,$root['id']]);
$db = Server::get(IDBConnection::class);
$scan = fn (?callable $progress = null) => Server::get(LibraryScanner::class)->scan($user, $root['id'], $progress);
$rows = function () use ($db, $user, $root): array {
    $result = $db->executeQuery('SELECT f.file_id,f.scan_status,i.id FROM *PREFIX*library_files f LEFT JOIN *PREFIX*library_items i ON i.library_file_id=f.id WHERE f.user_id=? AND f.root_id=? ORDER BY f.file_id', [$user,$root['id']]);
    return $result->fetchAllAssociative();
};
$first = $scan();
check($first['indexed'] === 602 && $first['metadataErrors'] === 1 && !$first['errors'], 'Multi-page import and file warning');
$original = $rows();
check(in_array((int)$folder->get('nested/nested.opf')->getId(), array_map('intval', array_column($original, 'file_id')), true), 'Nested mount included');
check(count($original) === 602 && count(array_unique(array_column($original, 'id'))) === 602, 'Unique publications');
$onPageTwo = function (callable $action) {
    $done = false;
    return function ($progress) use ($action, &$done): void {
        if (!$done && $progress['indexed'] === 201) { $done = true; $action(); }
    };
};
$same = $scan($onPageTwo(function () use ($folder) {
    $folder->getStorage()->getCache()->update($folder->getId(), ['etag' => bin2hex(random_bytes(16))]);
}));
check(!$same['errors'] && $same['indexed'] === 602 && $rows() === $original, 'Cache-only ETag change kept all identities');
check(chmod($parentPath . '/sample-28.opf', 0000), 'Make one fixture unreadable');
try {
    $result = $scan();
    check(!$result['errors'] && $result['indexed'] === 601 && $result['filesSkipped'] === 1 && $rows() === $original, 'Unreadable file protected while later pages finish');
} finally { chmod($parentPath . '/sample-28.opf', 0644); }
try {
    $scan($onPageTwo(static function () { throw new ScanCancelledException(); }));
    throw new RuntimeException('Scan ignored cancellation');
} catch (ScanCancelledException) {}
check($rows() === $original, 'Cancellation preserved publications');
$result = $scan($onPageTwo(fn () => $folder->get('sample-0.opf')->delete()));
check(count($result['errors']) === 1 && $result['filesMissing'] === 0 && $rows() === $original, 'Deletion before page boundary suppressed sweep');
$retry = $scan();
check(!$retry['errors'] && $retry['filesMissing'] === 1 && $retry['fingerprintSkips'] >= 600, 'Verified absence and unchanged fast path on retry');
$result = $scan($onPageTwo(fn () => $folder->newFile('added.opf', $xml)));
check(count($result['errors']) === 1 && $result['filesMissing'] === 0, 'Concurrent addition suppressed sweep');
$result = $scan($onPageTwo(fn () => $folder->get('sample-1.opf')->move($folder->getPath() . '/renamed.opf')));
check(count($result['errors']) === 1 && $result['filesMissing'] === 0, 'Rename suppressed sweep');
$result = $scan($onPageTwo(function () use ($folder, $xml) {
    $folder->get('sample-400.opf')->delete();
    $folder->newFile('sample-400.opf', $xml);
}));
check(count($result['errors']) === 1 && $result['filesMissing'] === 0, 'Replacement rejected');
$retry = $scan();
check(!$retry['errors'] && $retry['fingerprintSkips'] >= 599, 'Changed tree converged');
$faultFile = $folder->newFile('database-error.opf', $xml);
$faultId = (int)$faultFile->getId();
// The disposable database has no other jobs. Inject a real write failure in
// item publication (after the Library file row has already been created).
$trigger = 'scan_test_' . bin2hex(random_bytes(5));
$table = Server::get(IConfig::class)->getSystemValue('dbtableprefix', 'oc_') . 'library_items';
$db->executeStatement("CREATE TRIGGER $trigger BEFORE INSERT ON $table FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM *PREFIX*library_files WHERE id=NEW.library_file_id AND file_id=$faultId) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic publication failure'; END IF; END");
try {
    $failed = $scan();
    check(count($failed['errors']) === 1 && $failed['filesMissing'] === 0, 'Database failure reached root');
} finally { $db->executeStatement("DROP TRIGGER $trigger"); }
$retry = $scan();
check(!$retry['errors'] && $retry['indexed'] === 603, 'Retry resumed partial database write');
$registered = array_filter($rows(), fn ($r) => $r['scan_status'] !== 'missing');
check(count($registered) === 603 && count(array_unique(array_column($registered, 'id'))) === 603, 'Retry retained unique item identities');
$hidden = $folder->get('sample-25.opf');
$hidden->getStorage()->getCache()->remove($hidden->getInternalPath());
$result = $scan();
check(count($result['errors']) === 1 && !$result['filesMissing'], 'A live but unregistered source cannot be swept missing');
echo "Local external mount scan integration passed\n";
