<?php
declare(strict_types=1);
// Only for the labelled disposable instance created by dev-lists-instance.sh.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') exit(2);
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';

use OCA\Library\Reader\{KoreaderSync, ReaderConnections};
use OCA\Library\Service\{LibraryScanner, PersonalListService, RootService, RootShareService, SeriesStorageService};
use OCP\{Constants, IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;
use OCP\Share\{IManager, IShare};

set_exception_handler(static function(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); });
$owner='library-smoke';
$db=Server::get(IDBConnection::class);
$users=Server::get(IUserManager::class);
Server::get(IUserSession::class)->setUser($users->get($owner));
$service=Server::get(RootShareService::class);
$shares=Server::get(IManager::class);
$stateFile='/tmp/library-reader-access-fixture.json';
$mode=$argv[1] ?? '';
if ($mode==='seed') {
    if (file_exists($stateFile)) throw new RuntimeException('Fixture already exists');
    foreach (['reader-visitor','reader-files'] as $name) {
        if (!$users->userExists($name)) $users->createUser($name,'Disposable-reader-fixture');
    }
    $root=Server::get(RootService::class)->saveRoot($owner,'/ReadOnlyReader','Reader mount',true);
    $scan=Server::get(LibraryScanner::class)->scan($owner,(int)$root['id']);
    $books=$db->executeQuery('SELECT f.cached_path,i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?',[$owner,$root['id']])->fetchAll();
    $state=[];
    foreach ($books as $row) {
        $state[pathinfo($row['cached_path'],PATHINFO_FILENAME)]=(int)$row['id'];
    }
    Server::get(SeriesStorageService::class)->advance($owner);
    $optionBooks = ['Reader Columns.epub','Reader Atlas.pdf','Reader Panels 1.cbz','Reader Panels 2.cbz'];
    foreach ($optionBooks as $name) {
        $id = $state[pathinfo($name,PATHINFO_FILENAME)] ?? null;
        if ($id !== null) $state['options'][$name] = $id;
    }
    foreach (['Reader-2','Reader-3','Protected','Fixed','Mixed','Damaged'] as $key) {
        if (empty($state[$key])) throw new RuntimeException('Missing synthetic fixture '.$key);
    }
    $rootId=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_roots WHERE user_id=? AND path=?',[$owner,'/LibraryLists'])->fetchOne();
    $homeBooks=$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=? ORDER BY i.id LIMIT 2',[$owner,$rootId])->fetchAll();
    if (count($homeBooks)!==2) throw new RuntimeException('Expected two shareable synthetic home books');
    $state['selectedBook']=(int)$homeBooks[0]['id'];
    $state['excludedBook']=(int)$homeBooks[1]['id'];
    $lists=Server::get(PersonalListService::class);
    $list=$lists->create($owner,'Reader selection '.bin2hex(random_bytes(3)),'');
    $lists->add($owner,$list['id'],$list['revision'],[$state['selectedBook']]);
    $review=$service->previewGrant($owner,$rootId,'reader-visitor','library_only',(int)$list['id']);
    $state['selectedGrant']=$service->grant($owner,$rootId,'reader-visitor',(int)$review['rootFileId'],
        'library_only',(int)$list['id'],$review['selectionHash'])['id'];
    // Ordinary Files sharing on a home shelf is independently revocable. The external fixture stays read-only.
    $files=Server::get(IRootFolder::class)->getUserFolder($owner);
    $home=$files->get('LibraryLists');
    $share=$shares->newShare()->setShareType(IShare::TYPE_USER)->setSharedBy($owner)->setShareOwner($owner)
        ->setSharedWith('reader-files')->setNode($home)->setPermissions(Constants::PERMISSION_READ);
    $created=$shares->createShare($share);
    $shares->acceptShare($created,'reader-files');
    $review=$service->previewGrant($owner,$rootId,'reader-files');
    $state['filesGrant']=$service->grant($owner,$rootId,'reader-files',$review['rootFileId'],$review['filesMode'])['id'];
    $state['filesBook']=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND i.user_id=? ORDER BY i.id LIMIT 1',[$rootId,$owner])->fetchOne();
    // Seed received activity for visibility tests. The stock-client and settings suites
    // exercise protocol login with the device's separate credential.
    $recipient = 'reader-visitor';
    $devices = Server::get(ReaderConnections::class);
    $sync = Server::get(KoreaderSync::class);
    $device = $devices->create($recipient, 'Recipient fixture', ReaderConnections::KOREADER, '');
    try {
        $digest = $sync->bind($recipient, $state['selectedBook'], $state['selectedGrant']);
        $sync->exchange(['user_id'=>$recipient, 'login'=>$device['login']], $digest, [
            'progress'=>'/body/DocFragment[1]/body/p[2].2', 'percentage'=>0.37,
            'device'=>'Recipient device', 'device_id'=>'fixture',
        ]);
    } finally { $devices->revoke($recipient, $device['login']); }
    $state['fileShare']=$created->getFullId();
    file_put_contents($stateFile,json_encode($state,JSON_THROW_ON_ERROR)); chmod($stateFile,0600);
} elseif ($mode==='revoke') {
    $state=json_decode(file_get_contents($stateFile),true,16,JSON_THROW_ON_ERROR);
    $shares->deleteShare($shares->getShareById($state['fileShare']));
    if (!$service->revoke($owner,$state['selectedGrant']) || $service->visibleGrant('reader-files',$state['filesGrant'])) throw new RuntimeException('Revocation failed');
} elseif ($mode==='inspect') {
    $state=json_decode(file_get_contents($stateFile),true,16,JSON_THROW_ON_ERROR);
} else exit(2);
$state['jobs']=(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_scan_jobs')->fetchOne();
echo json_encode($state,JSON_THROW_ON_ERROR),"\n";
