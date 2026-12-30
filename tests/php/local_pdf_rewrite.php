<?php
declare(strict_types=1);

use OCA\Library\Reader\{FixedPageSource, ReadingStateStore};
use OCA\Library\Service\{BookNotesService, LibraryScanner, PersonalListService, RootService, ScheduledScanService};
use OCP\{IConfig, IDBConnection, IUserManager, IUserSession, Server};

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable Nextcloud required');
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

$uid = 'library-smoke';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$db = Server::get(IDBConnection::class);
$roots = Server::get(RootService::class);
$scanner = Server::get(LibraryScanner::class);
$lists = Server::get(PersonalListService::class);
$notes = Server::get(BookNotesService::class);
$state = Server::get(ReadingStateStore::class);
$adapter = ReadingStateStore::FIXED;
$seed = $argv[1] === 'seed';
if ($seed) {
    $root = $roots->saveRoot($uid, '/SSD', 'SSD', true);
    Server::get(IConfig::class)->setAppValue('library','direct_disk_root_ids',(string)$root['id']);
    $scanner->scan($uid, (int)$root['id']);
    Server::get(ScheduledScanService::class)->configureShelf($uid, (int)$root['id'], 21600);
} elseif ($argv[1] === 'scan') {
    $scanner->scan($uid);
} elseif ($argv[1] === 'due') {
    $db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=? WHERE user_id=? AND path=?',[time()-1,$uid,'/SSD']);
    exit;
}
$row = $db->executeQuery('SELECT i.id, f.file_id, f.etag, f.cached_path FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND f.cached_path=?',[$uid,'/SSD/issue.pdf'])->fetchAssociative();
if (!$row) throw new RuntimeException('Missing catalogue item');
$id = (int)$row['id'];
$reader = Server::get(FixedPageSource::class);
$lease = $reader->lease($uid,$id,0);
$file = $lease->file;
$revision = FixedPageSource::revision($file);
[$bytes] = $reader->range($file,'bytes=0-'.($file->getSize()-1));
$row += ['revision'=>$revision,'size'=>$file->getSize(),'mtime'=>$file->getMTime(),'sha256'=>hash('sha256',$bytes)];
$lease->close();
if ($seed) {
    $lists->createWithBook($uid,'Reading fixture','',$id);
    $notes->create($uid,$id);
    $state->record($uid,$id,$adapter,$state->read($uid,$id,$adapter)['version'],(int)$row['file_id'],$revision,['page'=>2],'fixture','checkpoint',null);
}
$row['list'] = $lists->lists($uid,$id)[0]['containsItem'] ?? false;
$row['note'] = $notes->list($uid,$id)[0]['id'] ?? null;
$row['position'] = $state->read($uid,$id,$adapter)['events'][0]['locator']['page'] ?? 0;
echo json_encode($row, JSON_THROW_ON_ERROR), "\n";
