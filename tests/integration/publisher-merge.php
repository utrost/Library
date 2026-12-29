<?php
declare(strict_types=1);

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{CatalogueQueryService, CurationJobService, ItemService, LibraryScanner, ManagedShelfEvents, ManagedShelfSync, MetadataValueMappingService, RootService, SavedCollectionService};
use OCP\{IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error . "\n");
    exit(1);
});

function check(bool $valid, string $message): void {
    if (!$valid) throw new RuntimeException($message);
}

$owner = 'library-publisher-owner';
$other = 'library-publisher-other';
$users = Server::get(IUserManager::class);
$session = Server::get(IUserSession::class);
$rootFolder = Server::get(IRootFolder::class);
$db = Server::get(IDBConnection::class);
$items = Server::get(ItemService::class);
$mapping = Server::get(MetadataValueMappingService::class);
$sync = Server::get(ManagedShelfSync::class);
$statePath = '/tmp/library-publisher-merge-fixture.json';
$action = $argv[1] ?? '';

if ($action === 'seed') {
    $target = 'Fiction Press';
    $primary = 'Fiction Press, Ltd.';
    $mapped = 'FICTION PRESS';
    $long = 'Fiction Long ' . str_repeat('catalogue publisher ', 15) . 'Ltd.';
    $imprint = 'Fiction Press Children';
    $publishers = [$owner => [$primary, $mapped, $long, $target, $imprint], $other => [$primary]];
    $books = [];
    $hashes = [];
    $bytes = file_get_contents('/tmp/library-subject-fixture.pdf');
    foreach ($publishers as $uid => $credits) {
        $session->setUser($users->createUser($uid, 'Publisher-merge-fixture-2026'));
        $home = $rootFolder->getUserFolder($uid);
        $folder = $home->newFolder('Publisher merge fixture');
        foreach ($credits as $index => $credit) $folder->newFile('Test publisher book ' . $index . '.pdf', $bytes);
        $root = Server::get(RootService::class)->saveRoot($uid, '/Publisher merge fixture', 'Publisher merge fixture', true);
        // Exercise an existing shelf created before embedded destinations became the default.
        \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
        Server::get(LibraryScanner::class)->scan($uid, $root['id']);
        $ids = array_map('intval', $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.root_id=? ORDER BY f.cached_path',
            [$uid, $root['id']])->fetchFirstColumn());
        check(count($ids) === count($credits), 'Publisher fixture books missing');
        if ($uid === $owner) {
            $sync->configure($uid, (int)$root['id'], 'two-way', 'keep');
            while ($sync->discover($uid, (int)$root['id'], 30)) {}
            foreach ($ids as $id) $sync->process($uid, $id);
        }
        foreach ($ids as $index => $id) {
            $book = $items->findItem($uid, $id);
            $saved = $items->updateItem($uid, $id, ['publisher'=>$credits[$index], 'subjects'=>['Fiction'], 'classifications'=>['DDC: 800']], $book['metadataRevision']);
            if ($uid === $owner) ManagedShelfEvents::localOnly($db, $uid, $id, $book, $saved);
            $books[$uid][] = $id;
            $hashes[$uid][] = hash('sha256', $home->getById((int)$book['fileId'])[0]->getContent());
        }
    }
    $session->setUser($users->get($owner));
    $mapping->save($owner, 'publisher', $mapped, $target);
    $state = ['target'=>$target, 'sources'=>[$primary, $mapped, $long], 'imprint'=>$imprint, 'books'=>$books[$owner],
        'other'=>$books[$other][0], 'hashes'=>$hashes[$owner]];
    file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
    echo json_encode($state, JSON_THROW_ON_ERROR), "\n";
    exit;
}

$session->setUser($users->get($owner));
$state = json_decode(file_get_contents($statePath), true, 12, JSON_THROW_ON_ERROR);
[$first, $mappedBook, $longBook, $targetBook, $imprintBook] = $state['books'];
[$primary, $alias, $long] = $state['sources'];
$target = $state['target'];

if ($action === 'advance') {
    $jobs = Server::get(CurationJobService::class);
    for ($i = 0; $i < 25; ++$i) {
        $job = $jobs->show($owner, $argv[2]);
        if ($job['status'] === $argv[3]) {
            echo json_encode($job, JSON_THROW_ON_ERROR), "\n";
            exit;
        }
        check($job['status'] !== 'failed' && $jobs->advance(), 'Curation worker stopped unexpectedly');
    }
    throw new RuntimeException('Curation worker exceeded fixture bound');
}
if (in_array($action, ['drift', 'reset', 'later-edit'], true)) {
    $id = $action === 'later-edit' ? $mappedBook : $imprintBook;
    $book = $items->findItem($owner, $id);
    $name = match ($action) { 'drift'=>$primary, 'reset'=>$state['imprint'], 'later-edit'=>'A later publisher edit' };
    $items->updateItem($owner, $id, ['publisher'=>$name], $book['metadataRevision']);
    exit;
}
if ($action === 'verify') {
    $undone = ($argv[2] ?? '') === 'undone';
    $credits = $undone ? [$primary, 'A later publisher edit', $long, $target, $state['imprint']]
        : [$target, $target, $target, $target, $state['imprint']];
    $catalogue = Server::get(CatalogueQueryService::class);
    $saved = array_column(Server::get(SavedCollectionService::class)->listCollections($owner), 'filters', 'name');
    $filter = $saved['Original publisher filter'] ?? [];
    check($filter === ['publisher'=>$primary], 'The saved search lost its publisher filter');
    check($catalogue->countCatalogue($owner, $filter) === ($undone ? 1 : 0), 'The saved source filter returned unexpected books');
    check($catalogue->countCatalogue($owner, ['publisher'=>$alias]) === ($undone ? 1 : 4), 'The existing publisher mapping was lost');
    check(in_array($target, $catalogue->publisherSuggestions($owner, [], $target), true), 'The surviving publisher is absent from suggestions');
    $export = array_column($items->exportCorrectedMetadata($owner)['items'], 'publisher', 'id');
    $files = $rootFolder->getUserFolder($owner);
    foreach ($state['books'] as $index => $id) {
        if ($id === $first || $id === $longBook || (!$undone && $id === $mappedBook)) {
            $local = $db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id = ? AND item_id = ?', [$owner, $id])->fetchOne();
            check((json_decode($local ?: '{}', true, 12, JSON_THROW_ON_ERROR)['publisher'] ?? null) === [$credits[$index]], 'The two-way shelf lost the local-only publisher');
            $sync->process($owner, $id);
        }
        $book = $items->findItem($owner, $id);
        check($book['publisher'] === $credits[$index] && $export[$id] === $credits[$index], 'Catalogue or export publisher differs');
        check($book['subjects'] === ['Fiction'] && $book['classifications'] === ['DDC: 800'], 'An unrelated field changed');
        check(hash('sha256', $files->getById((int)$book['fileId'])[0]->getContent()) === $state['hashes'][$index], 'Source bytes changed');
    }
    check($items->findItem($other, $state['other'])['publisher'] === $primary, 'A different owner’s publisher changed');
    echo "publisher assignments, saved filters, mappings, exports, owner scope and managed source files verified\n";
    exit;
}
throw new RuntimeException('Unknown publisher merge fixture action');
