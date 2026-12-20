<?php
declare(strict_types=1);

use OCA\Library\Service\{AuthorStorageService, BookAccessService, CurationPortabilityService, DuplicateService, EditionService, ItemDeletionService, LibraryScanner, RootService, SeriesStorageService};
use OCP\Files\IRootFolder;
use OCP\{IDBConnection, IUserManager, IUserSession, Server};

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR, (string)$e."\n"); exit(1); });

function expectRelationship(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function rejectedRelationship(callable $action, string $message): void {
    try { $action(); }
    catch (DomainException|OutOfBoundsException $e) {
        expectRelationship($e->getMessage() === $message, 'Unexpected failure '.$e->getMessage());
        return;
    }
    throw new RuntimeException('Expected '.$message);
}

$uid = 'edition-test-'.bin2hex(random_bytes(6));
$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(20)));
try {
    Server::get(IUserSession::class)->setUser($user);
    $folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Formats');
    $source = getenv('LIBRARY_READER_FIXTURE_DIR');
    $nodes = [];
    foreach (['First.epub','Second.epub','Third.epub','Other.pdf'] as $name) {
        $bytes = file_get_contents($source.'/'.(str_ends_with($name, '.pdf') ? 'fixture.pdf' : 'Reader-2.epub'));
        if ($bytes === false) throw new RuntimeException('Missing reading identity fixtures');
        $nodes[] = $folder->newFile($name, $bytes);
    }
    $root = Server::get(RootService::class)->saveRoot($uid, '/Formats', 'Formats', true);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $db = Server::get(IDBConnection::class);
    $ids = array_map(fn($node) => (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f
        ON i.library_file_id=f.id AND i.user_id=f.user_id WHERE i.user_id=? AND f.file_id=?', [$uid,$node->getId()])->fetchOne(), $nodes);
    [$first,$second,$third,$pdf] = $ids;
    $access = Server::get(BookAccessService::class);
    $editions = Server::get(EditionService::class);
    $before = $editions->details($uid, $first);
    expectRelationship($before['edition'] === null && count($before['members']) === 1, 'Implicit edition created');
    expectRelationship(array_column($editions->candidates($uid,$first,'Other.pdf'),'id') === [$pdf], 'PDF candidate missing');
    rejectedRelationship(fn() => $editions->details($uid.'-other',$first), 'not_found');
    $editions->change($uid,$first,$before['version'],'link',$pdf,$access->require($uid,$pdf)['metadataRevision']);
    rejectedRelationship(fn() => $editions->change($uid,$first,$before['version'],'unlink',$pdf), 'edition_changed');
    $group = $editions->details($uid,$pdf);
    expectRelationship(count($group['members']) === 2 && isset($group['members'][$first]), 'Reciprocal group missing');
    $hashes = array_map(fn($node) => hash('sha256',$node->getContent()), $nodes);
    $editions->change($uid,$first,$group['version'],'correct',field:'publisher',value:'Shared Press');
    $updated = $editions->details($uid,$pdf);
    expectRelationship(array_unique(array_column($updated['members'],'publisher')) === ['Shared Press'], 'Correction failed');
    expectRelationship($access->require($uid,$third)['publisher'] !== 'Shared Press', 'Independent book changed');
    expectRelationship($hashes === array_map(fn($node) => hash('sha256',$node->getContent()), $nodes), 'Source bytes changed');
    $editions->change($uid,$first,$updated['version'],'unlink',$pdf);
    expectRelationship($editions->details($uid,$pdf)['edition'] === null && $access->require($uid,$pdf)['publisher'] === 'Shared Press', 'Unlink lost metadata');

    $archives = Server::get(CurationPortabilityService::class);
    $setStates = fn(int $author,int $series) => $db->executeStatement(
        'UPDATE *PREFIX*library_items SET author_sync_status=?,series_sync_status=? WHERE user_id=?', [$author,$series,$uid]);
    foreach ([[AuthorStorageService::PENDING,0],[AuthorStorageService::FAILED,0],[0,SeriesStorageService::PENDING],[0,SeriesStorageService::FAILED]] as [$a,$s]) {
        $setStates($a,$s);
        rejectedRelationship(fn() => $archives->create($uid,'export'), 'catalogue_indexing');
    }
    foreach ([[AuthorStorageService::CONFLICT,SeriesStorageService::CONFLICT],[AuthorStorageService::SYNCED,SeriesStorageService::SYNCED]] as [$a,$s]) {
        $setStates($a,$s);
        expectRelationship($archives->create($uid,'export')['status'] === 'exporting','Export gate refused completed projections');
    }

    $dups = Server::get(DuplicateService::class);
    $job = $dups->start($uid,$root['id'],true);
    for ($i=0; $job['status'] === 'running' && $i<100; $i++) {
        $dups->advance($uid,$job['id']);
        $job = $dups->get($uid,$job['id'],1,'all');
    }
    expectRelationship(count($job['pairs']) >= 3, 'Expected matches among three EPUB copies');
    $running = $dups->start($uid,$root['id'],true);
    $dups->advance($uid,$running['id'],count($ids));
    expectRelationship($dups->get($uid,$running['id'])['status'] === 'running', 'Expected a partially processed job');
    $deletion = Server::get(ItemDeletionService::class);
    expectRelationship($deletion->deleteItem($uid,$first), 'Item deletion failed');
    expectRelationship((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_editions WHERE user_id=?',[$uid])->fetchOne() === 0,'Empty edition retained');
    $after = $dups->get($uid,$job['id'],1,'all');
    expectRelationship(count($after['pairs']) === count($job['pairs']), 'Snapshot pairs were lost');
    $available = $unavailable = 0;
    foreach ($after['pairs'] as $pair) {
        if ($pair['unavailable'] ?? false) {
            $unavailable++;
            expectRelationship($pair['books'] === [], 'Unavailable snapshot exposed metadata');
            rejectedRelationship(fn() => $dups->decide($uid,$job['id'],$pair['id'],'','keep',0), 'stale_comparison');
        } else {
            $available++;
            $dups->decide($uid,$job['id'],$pair['id'],$pair['signature'],'keep',0);
        }
    }
    expectRelationship($available > 0 && $unavailable > 0, 'Unrelated reviews should survive deletion');
    for ($i=0; $running['status'] === 'running' && $i<100; $i++) {
        $dups->advance($uid,$running['id']);
        $running = $dups->get($uid,$running['id'],1,'all');
    }
    expectRelationship($running['status'] === 'completed' && $running['matches'] > 0, 'Running scan lost unaffected matches');
    echo "Edition membership, corrections, archive gates and duplicate retention verified.\n";
} finally {
    $user->delete();
}
