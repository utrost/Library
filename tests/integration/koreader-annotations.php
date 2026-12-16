<?php
declare(strict_types=1);
// Seed a disposable Nextcloud shelf using the same EPUB bytes as the two device profiles.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';

use OCA\Library\Reader\{KoreaderSync, ReaderConnections};
use OCA\Library\Service\{LibraryScanner, RootService};
use OCP\{IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

$uid = 'library-smoke';
$users = Server::get(IUserManager::class);
Server::get(IUserSession::class)->setUser($users->get($uid));
$title = 'KOReader EPUB fixture ' . bin2hex(random_bytes(5));
$folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder($title);
$folder->newFile('annotations.epub', file_get_contents('/tmp/library-koreader-fixture.epub'));
$root = Server::get(RootService::class)->saveRoot($uid, '/'.$title);
$result = Server::get(LibraryScanner::class)->scan($uid, $root['id']);
if ($result['errors']) throw new RuntimeException('Scan failed');
$id = (int)Server::get(IDBConnection::class)->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE f.root_id=? AND i.user_id=?',
    [$root['id'], $uid])->fetchOne();
$digest = Server::get(KoreaderSync::class)->bind($uid, $id, 0);
$devices = Server::get(ReaderConnections::class);
$logins = [];
foreach (['A','B'] as $label) {
    $credential = $devices->create($uid, 'Annotation profile '.$label, ReaderConnections::KOREADER, '');
    $logins[$label] = ['username'=>$credential['login'],'userkey'=>md5($credential['password'])];
}
echo json_encode(['item'=>$id, 'digest'=>$digest,'devices'=>$logins], JSON_THROW_ON_ERROR), "\n";
