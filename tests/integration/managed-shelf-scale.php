<?php
declare(strict_types=1);
// MariaDB sequence storage engine supplies synthetic catalogue rows without touching real user files.
use OCP\{Server,IDBConnection,IUserManager};
use OCP\Files\IRootFolder;
use OCA\Library\Service\{ManagedShelfSync,RootService,ShelfFieldMerge};
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('Disposable instance required');
$db=Server::get(IDBConnection::class);
if ($db->getDatabaseProvider()!=='mysql') throw new RuntimeException('MariaDB fixture required');
$uid='sync-scale-'.bin2hex(random_bytes(5));
Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(16)));
Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Books');
$root=Server::get(RootService::class)->saveRoot($uid,'/Books')['id'];
$db->executeStatement("INSERT INTO *PREFIX*library_files (user_id,root_id,file_id,cached_path,extension,mime_type,last_scanned_at,created_at,updated_at) SELECT ?,?,1000000000+seq,CONCAT('/Books/',seq,'.epub'),'epub','application/epub+zip',1,1,1 FROM seq_1_to_100000",[$uid,$root]);
$db->executeStatement('INSERT INTO *PREFIX*library_items (user_id,library_file_id,title,created_at,updated_at) SELECT user_id,id,cached_path,1,1 FROM *PREFIX*library_files WHERE user_id=?',[$uid]);
$s=Server::get(ManagedShelfSync::class);
$t=hrtime(true); $s->configure($uid,$root,'two-way','keep'); $enable=hrtime(true);
$n=0;while ($batch=$s->discover($uid,$root,512)) $n+=$batch;
$count=(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_shelf_sync WHERE user_id=? AND evidence IS NULL',[$uid])->fetchOne();
if ($n!==100000 || $count!==100000 || $s->discover($uid,$root)!==0) throw new RuntimeException('Incomplete discovery');
$queued=hrtime(true);
foreach (range(1,$n) as $i) foreach (ShelfFieldMerge::FIELDS as $field) {
    $value=$field==='title' ? ["Title $i"] : [];
    if (ShelfFieldMerge::decide(null,$value,$value,'two-way',null)!=='agree') throw new RuntimeException();
}
echo json_encode(['discovered'=>$n,'enableMs'=>($enable-$t)/1e6,'discoverySeconds'=>($queued-$enable)/1e9,'fieldComparisonSeconds'=>(hrtime(true)-$queued)/1e9])."\n";
$s->configure($uid,$root,'legacy','keep');
