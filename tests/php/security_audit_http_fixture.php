<?php
declare(strict_types=1);

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{ArchiveCoverService, LibraryScanner, RootService};
use OCP\{IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
$uid = 'library-smoke';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
Server::get(\OCP\IConfig::class)->setSystemValue('loglevel', 1);
$files = Server::get(IRootFolder::class)->getUserFolder($uid);
$label = 'Audit fixture '.bin2hex(random_bytes(5));
$folder = $files->newFolder($label);
$path = tempnam(sys_get_temp_dir(), 'library-audit-');
try {
    $archive = new ZipArchive();
    if ($archive->open($path, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot write fixture archive');
    for ($i = 0; $i <= ArchiveCoverService::MAX_ENTRY_COUNT; $i++) {
        $archive->addFromString('page-'.$i.'.txt', 'Disposable archive content');
    }
    $archive->close();
    $file = $folder->newFile('audit-private-filename.cbr', file_get_contents($path));
} finally {
    unlink($path);
}
$root = Server::get(RootService::class)->saveRoot($uid, '/'.$label, $label, true);
Server::get(LibraryScanner::class)->scan($uid, $root['id']);
$item = (int)Server::get(IDBConnection::class)->executeQuery(
    'SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',
    [$uid, $file->getId()],
)->fetchOne();
if ($item < 1) throw new RuntimeException('Audit archive not indexed');
echo json_encode(['item'=>$item, 'root'=>(int)$root['id']], JSON_THROW_ON_ERROR);
