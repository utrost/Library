<?php
declare(strict_types=1);

// Opt-in physical capacity test. Run through smoke-curation-transfer.sh.
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{AuthorStorageService, CurationPortabilityService, ItemService, LibraryScanner, RootService, SeriesStorageService};
use OCP\{IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') {
    throw new RuntimeException('Disposable fixture opt-in required');
}

const FILE_LIMIT = 1073741824;
const MANIFEST_BUDGET = 4096;
const RECORD_BUDGET = FILE_LIMIT - MANIFEST_BUDGET;
const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

function verify(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function settle(CurationPortabilityService $archives, string $uid, array $job, string $phase, string $expected): array {
    $start = microtime(true);
    for ($steps = 0; $job['status'] === $phase && $steps < 12000; $steps += 20) {
        for ($i = 0; $i < 20; $i++) {
            if (!$archives->advance()) {
                break;
            }
        }
        $job = $archives->show($uid, $job['id']);
    }
    verify($job['status'] === $expected, "$phase ended in " . $job['status']);
    printf("%s reached %s in %.1f seconds\n", $phase, $expected, microtime(true) - $start);
    return $job;
}

// Populate actual history records. The export and restore paths maintain their own byte counters.
function seedHistory(IDBConnection $db, string $uid, int $book, int $budget): array {
    $count = (int)ceil($budget / 490000);
    $hash = hash_init('sha256');
    $now = time();
    for ($i = 1; $i <= $count; $i++) {
        $length = intdiv($budget, $count - $i + 1);
        $db->executeStatement(
            'INSERT INTO *PREFIX*library_change_history (user_id,item_id,kind,created_at,expires_at,undone,payload) VALUES (?,?,?,?,?,?,?)',
            [$uid, $book, 'capacity_fixture', $now, $now + 86400, 0, '{}']
        );
        $id = (string)$db->lastInsertId('library_change_history');
        $data = $db->executeQuery('SELECT item_id,created_at,kind FROM *PREFIX*library_change_history WHERE id=? AND user_id=?', [$id, $uid])->fetchAssociative();
        $evidence = ['sequence' => $i, 'detail' => ''];
        $data['evidence'] = $evidence;
        $frame = json_encode(['kind' => 'history', 'key' => $id, 'data' => $data], JSON_FLAGS) . "\n";
        $evidence['detail'] = str_repeat(chr(65 + $i % 26), $length - strlen($frame));
        $payload = json_encode($evidence, JSON_FLAGS);
        $db->executeStatement('UPDATE *PREFIX*library_change_history SET payload=? WHERE id=? AND user_id=?', [$payload, $id, $uid]);
        hash_update($hash, $payload . "\n");
        $budget -= $length;
    }
    return ['historyRecords' => $count, 'historyDigest' => hash_final($hash)];
}

$mode = $argv[1] ?? '';
verify(in_array($mode, ['export', 'restore'], true), 'Expected export or restore');
$directory = $argv[2] ?? '';
verify(is_dir($directory) && realpath($directory) === $directory && str_starts_with($directory, '/tmp/library-capacity.'), 'Missing fixture directory');
$archivePath = $directory . '/capacity.jsonl';
$evidencePath = $directory . '/capacity.json';
$uid = 'capacity-' . bin2hex(random_bytes(6));
$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
Server::get(IUserSession::class)->setUser($user);
$home = Server::get(IRootFolder::class)->getUserFolder($uid);
$pdf = file_get_contents('/tmp/library-portability-transfer/portable.pdf');
verify(is_string($pdf) && str_starts_with($pdf, '%PDF'), 'Expected generated PDF');
$file = $home->newFolder('Capacity')->newFile('book.pdf', $pdf);
$root = Server::get(RootService::class)->saveRoot($uid, '/Capacity', 'Capacity fixture', true);
$scan = Server::get(LibraryScanner::class)->scan($uid, $root['id']);
verify(empty($scan['errors']), 'Generated fixture scan failed');
Server::get(AuthorStorageService::class)->advance($uid, 100, 5);
Server::get(SeriesStorageService::class)->advance($uid, 100, 5);
$db = Server::get(IDBConnection::class);
$item = (int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=?', [$uid])->fetchOne();
verify($item > 0, 'Generated book missing');
$archives = Server::get(CurationPortabilityService::class);
$items = Server::get(ItemService::class);
$title = 'Physical archive corrected title';

if ($mode === 'export') {
    $book = $items->findItem($uid, $item);
    $items->updateItem($uid, $item, ['title' => $title], $book['metadataRevision']);
    $base = settle($archives, $uid, $archives->create($uid, 'export'), 'exporting', 'complete');
    $evidence = seedHistory($db, $uid, $item, RECORD_BUDGET - $base['bytes']);
    $job = settle($archives, $uid, $archives->create($uid, 'export'), 'exporting', 'complete');
    verify($job['bytes'] === RECORD_BUDGET, 'Export did not reach the record budget');
    $out = fopen($archivePath, 'wb');
    $manifestBytes = 0;
    foreach ($archives->download($uid, $job['id']) as $line) {
        if ($manifestBytes === 0) {
            $manifestBytes = strlen($line);
            // Legal JSON whitespace fills the reserved manifest allowance for an exact 1 GiB file.
            $line = rtrim($line, "\n") . str_repeat(' ', MANIFEST_BUDGET - $manifestBytes) . "\n";
        }
        verify(fwrite($out, $line) === strlen($line), 'Incomplete archive write');
    }
    fclose($out);
    verify(filesize($archivePath) === FILE_LIMIT, 'Unexpected physical archive size');
    verify(filesize($archivePath) - (MANIFEST_BUDGET - $manifestBytes) === $job['bytes'] + $manifestBytes, 'Download accounting differs');
    $evidence['sha256'] = hash_file('sha256', $archivePath);
    file_put_contents($evidencePath, json_encode($evidence, JSON_THROW_ON_ERROR));
    printf("Exported %d bytes before padding the %d-byte manifest. Physical file %d bytes, PHP peak %d bytes.\n",
        $job['bytes'] + $manifestBytes, $manifestBytes, filesize($archivePath), memory_get_peak_usage(true));
    exit;
}

$evidence = json_decode(file_get_contents($evidencePath), true, 32, JSON_THROW_ON_ERROR);
verify(filesize($archivePath) === FILE_LIMIT && hash_file('sha256', $archivePath) === $evidence['sha256'], 'Transferred file differs');
$in = fopen($archivePath, 'rb');
$manifest = json_decode(fgets($in), true, 32, JSON_THROW_ON_ERROR);
verify($manifest['format'] === 'library-curation' && $manifest['version'] === 3, 'Unexpected manifest');
$job = $archives->create($uid, 'restore');
$id = $job['id'];
$records = 0;
while (($line = fgets($in)) !== false) {
    $record = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    $records++;
    if ($records === $manifest['records']) {
        $larger = $record;
        $larger['data']['evidence']['detail'] .= 'X';
        try {
            $archives->upload($uid, $id, [$larger]);
            throw new RuntimeException('Accepted a record one byte over quota');
        } catch (LengthException $error) {
            verify($error->getMessage() === 'archive_size_limit', 'Unexpected rejection');
        }
    }
    $job = $archives->upload($uid, $id, [$record]);
}
fclose($in);
verify($records === $manifest['records'] && $job['bytes'] === RECORD_BUDGET, 'Restore accounting differs');
$retry = $archives->upload($uid, $id, [$record]);
verify($retry['bytes'] === $job['bytes'] && $retry['counts'] === $job['counts'], 'Retry duplicated a record at quota');
$job = $archives->control($uid, $id, 'finish', $records);
$job = settle($archives, $uid, $job, 'validating', 'review');
verify($items->findItem($uid, $item)['title'] !== $title, 'Review wrote to catalogue');
$job = settle($archives, $uid, $archives->control($uid, $id, 'approve'), 'applying', 'complete');
$applied = 0;
foreach ($job['counts'] as $group) {
    verify($group['status'] === 'applied', 'Unexpected partial restore');
    $applied += (int)$group['n'];
}
verify($applied === $records && $items->findItem($uid, $item)['title'] === $title, 'Approved restore was incomplete');
$scan = Server::get(LibraryScanner::class)->scan($uid, $root['id']);
verify(empty($scan['errors']) && $items->findItem($uid, $item)['title'] === $title, 'Rescan lost the restored correction');
verify(hash('sha256', $file->getContent()) === hash('sha256', $pdf), 'Restore changed the PDF');
$hash = hash_init('sha256');
$count = $cursor = 0;
do {
    $rows = $db->executeQuery('SELECT id,payload FROM *PREFIX*library_change_history WHERE user_id=? AND item_id=? AND kind=? AND id>? ORDER BY id LIMIT 8',
        [$uid, $item, 'imported_evidence', $cursor])->fetchAllAssociative();
    foreach ($rows as $row) {
        $cursor = (int)$row['id'];
        $source = json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR)['source'];
        if ($source['originalKind'] === 'capacity_fixture') {
            $count++;
            hash_update($hash, json_encode($source['evidence'], JSON_FLAGS) . "\n");
        }
    }
} while ($rows);
verify($count === $evidence['historyRecords'] && hash_final($hash) === $evidence['historyDigest'], 'Restored history differs');
printf("Verified %d applied records, %d history receipts, preserved correction after rescan, unchanged PDF, one-byte overflow rejection and retry at quota. PHP peak %d bytes.\n",
    $applied, $count, memory_get_peak_usage(true));
