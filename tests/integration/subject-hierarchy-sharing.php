<?php
declare(strict_types=1);

use OCA\Library\Service\{ItemService, LibraryScanner, PersonalListService, RootService, RootShareService, SharedCatalogue, SubjectTopics};
use OCP\{Files\IRootFolder, IDBConnection, IUserManager, IUserSession, Server};

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n"); exit(1); });

$reader = 'subject-shares-'.bin2hex(random_bytes(5));
$users = Server::get(IUserManager::class);
$users->createUser($reader,bin2hex(random_bytes(20)));
$db = Server::get(IDBConnection::class);
$topics = Server::get(SubjectTopics::class);
$sharing = Server::get(RootShareService::class);
$shared = Server::get(SharedCatalogue::class);
$bytes = file_get_contents('/tmp/library-subject-fixture.pdf');
$ids = $grants = [];
foreach (['Drawing','Photography'] as $index => $parent) {
    $owner = $reader.'-'.$index;
    $users->createUser($owner,bin2hex(random_bytes(20)));
    Server::get(IUserSession::class)->setUser($users->get($owner));
    $folder = Server::get(IRootFolder::class)->getUserFolder($owner)->newFolder('Subjects');
    $folder->newFile('Public.pdf',$bytes);
    $folder->newFile('Private.pdf',$bytes);
    $root = Server::get(RootService::class)->saveRoot($owner,'/Subjects','Topics',true);
    Server::get(LibraryScanner::class)->scan($owner,$root['id']);
    $items = Server::get(ItemService::class);
    foreach ($db->executeQuery('SELECT i.id,f.cached_path FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=?',[$owner])->fetchAllAssociative() as $row) {
        $id = (int)$row['id'];
        $public = basename($row['cached_path']) === 'Public.pdf';
        if ($public) $ids[$parent] = $id;
        $book = $items->findItem($owner,$id);
        $items->updateItem($owner,$id,['subjects'=>[$public ? 'Composition' : 'Restricted topic']],$book['metadataRevision']);
    }
    $topics->edit($owner,'Composition',$parent,false);
    $topics->edit($owner,'Composition','Art',false);
    $topics->edit($owner,$parent,'Art',false);
    $topics->edit($owner,'Restricted topic','Restricted branch',false);
    $lists = Server::get(PersonalListService::class);
    $list = $lists->create($owner,'Visible','');
    $lists->add($owner,$list['id'],$list['revision'],[$ids[$parent]]);
    $preview = $sharing->previewGrant($owner,$root['id'],$reader,'library_only',$list['id']);
    $grant = $sharing->grant($owner,$root['id'],$reader,$preview['rootFileId'],'library_only',$list['id'],$preview['selectionHash']);
    $grants[$parent] = [$owner,(int)$grant['id']];
}
Server::get(IUserSession::class)->setUser($users->get($reader));
$read = static fn() => $shared->subjectWindow($reader,$sharing->activeGrants($reader),[],$topics,'');
$before = $read();
if (count($before['matches']) !== 2) throw new RuntimeException('Unexpected number of visible publications');
foreach ($before['matches'] as $match) {
    $parent = array_search($match['id'],$ids);
    $labels = $match['labels'];
    sort($labels);
    $expected = ['Art','Composition',$parent];
    sort($expected);
    if ($labels !== $expected || isset($match['edges'])) throw new RuntimeException('Overlapping grants or branches revealed other owner data');
}
$granted = $sharing->activeGrants($reader);
if ($before['relations'] !== [['kind'=>'root','label'=>'Art']]) throw new RuntimeException('Unexpected visible roots');
$expanded = $shared->subjectWindow($reader,$granted,[],$topics,'','Art');
if (array_column($expanded['relations'],'label') !== ['Composition','Drawing','Photography']) throw new RuntimeException('Unexpected visible children');
[$wideOwner] = $grants['Drawing'];
for ($i=0;$i<42;$i++) $topics->edit($wideOwner,'Composition',sprintf('Wide %02d',$i),false);
$first = $shared->subjectWindow($reader,$granted,[],$topics,'','Composition');
$second = $shared->subjectWindow($reader,$granted,[],$topics,'','Composition',$first['nextRelations']);
if (count($first['relations']) !== 40 || count($second['relations']) !== 5 || $second['matches'] || $second['nextRelations'] !== null) throw new RuntimeException('Unbounded or incomplete shared branch');
[$owner,$grant] = $grants['Drawing'];
$sharing->revoke($owner,$grant);
$after = $read();
if (array_column($after['matches'],'id') !== [$ids['Photography']] || $after['grantScope'] === $before['grantScope']) throw new RuntimeException('Revocation did not invalidate the directory');
echo "overlapping subject paths, differing owner taxonomies, private branches and revocation verified\n";
