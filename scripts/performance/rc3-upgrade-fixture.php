<?php
declare(strict_types=1);

use OCA\Library\Reader\ReadingStateStore;
use OCA\Library\Service\{FileSyncRuns, ItemService, LibraryScanner, NamingRunService, PersonalListService, RootService};
use OCP\{IDBConnection, Server};
use OCP\Files\IRootFolder;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

$uid = 'library-matrix';
$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
$items = Server::get(ItemService::class);
$lists = Server::get(PersonalListService::class);
$db = Server::get(IDBConnection::class);
$statePath = '/tmp/rc3-upgrade-state.json';
$name = 'Journal 11-2006.epub';
if ($argv[1] === 'seed') {
    $shelf = $folder->newFolder('Upgrade samples');
    $file = $shelf->newFile($name, file_get_contents('/tmp/rc3-book.epub'));
    $root = Server::get(RootService::class)->saveRoot($uid, '/Upgrade samples', 'Upgrade samples', true);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $id = (int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=?', [$uid])->fetchOne();
    $book = $items->findItem($uid, $id);
    $book['description'] = 'Manual correction before upgrade';
    $items->updateItem($uid, $id, $book);
    $list = $lists->create($uid, 'Upgrade list', '');
    $lists->add($uid, $list['id'], $list['revision'], [$id]);
    $state = ['id' => $id, 'list' => $list['id'], 'source' => hash('sha256', $file->getContent())];
    if (class_exists(ReadingStateStore::class)) {
        $reader = Server::get(ReadingStateStore::class);
        $prior = $reader->read($uid, $id, ReadingStateStore::EPUB);
        $state['checkpoint'] = $reader->record($uid, $id, ReadingStateStore::EPUB, $prior['version'], $file->getId(),
            $file->getEtag(), ['chapter'=>1,'block'=>0,'fraction'=>0.5], 'fixture', 'fixture-event', null);
        if (!$state['checkpoint']) throw new RuntimeException('Checkpoint was not seeded');
    }
    if (class_exists(NamingRunService::class)) {
        $state['rule'] = Server::get(NamingRunService::class)->start($uid, ['folder'=>'/Upgrade samples'], ['filename'=>'journal','convention'=>'month']);
        $state['sync'] = Server::get(FileSyncRuns::class)->create($uid, [], ['ids'=>[$id], 'fields'=>['description']]);
    }
    file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
    echo "upgrade_fixture_seeded=true\n";
    exit;
}
if ($argv[1] !== 'verify') throw new InvalidArgumentException('Choose seed or verify');
$state = json_decode(file_get_contents($statePath), true, 16, JSON_THROW_ON_ERROR);
$id = $state['id'];
$memberships = array_column($lists->lists($uid, $id), 'containsItem', 'id');
if ($items->findItem($uid, $id)['description'] !== 'Manual correction before upgrade' || empty($memberships[$state['list']])
    || hash('sha256', $folder->get('Upgrade samples/'.$name)->getContent()) !== $state['source']) {
    throw new RuntimeException('Book, list membership or original changed during upgrade');
}
if (isset($state['checkpoint']) && Server::get(ReadingStateStore::class)->read($uid, $id, ReadingStateStore::EPUB)['version'] !== $state['checkpoint']) {
    throw new RuntimeException('Reading checkpoint changed');
}
if (isset($state['rule'])) {
    $rules = Server::get(NamingRunService::class);
    $sync = Server::get(FileSyncRuns::class);
    for ($i = 0; $i < 5; $i++) {
        $rules->advance($uid, $state['rule']);
        $sync->advance($uid, $state['sync']);
    }
    $preview = $rules->detail($uid, $state['rule'], 1, '');
    if ($preview['status'] !== 'review' || array_column($preview['rows'], 'id') !== [$id]) {
        throw new RuntimeException('Pending naming rule failed to preview its original book');
    }
    if ($sync->detail($uid, $state['sync'], 1)['phase'] !== 'review') throw new RuntimeException('Pending sync failed to reach review');
}
echo "upgrade_fixture_preserved=true\n";
