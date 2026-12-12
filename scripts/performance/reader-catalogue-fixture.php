<?php
declare(strict_types=1);
// Only on an explicit disposable MariaDB instance seeded with the two illustrated reader fixtures.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') exit(2);
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);});
$db=\OCP\Server::get(\OCP\IDBConnection::class);
$uid='library-smoke';
$target=(int)($argv[1] ?? 0);
if (!in_array($target,[200,250000],true) || $db->getDatabaseProvider()!=='mysql') throw new RuntimeException('Expected disposable MariaDB and a supported fixture size');
$folder=\OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->get('LibraryLists');
if (!$folder->nodeExists('Reader-2.epub') || !$folder->nodeExists('Reader-3.epub')) throw new RuntimeException('Expected disposable EPUB fixtures');
$data=$folder->get('Reader-2.epub')->getContent();
for($i=0;$i<30;$i++){
    $name=sprintf('Measured fixture %02d.epub',$i);
    if(!$folder->nodeExists($name)) $folder->newFile($name,$data);
}
$root=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_roots WHERE user_id=? AND path=?',[$uid,'/LibraryLists'])->fetchOne();
$count=(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne();
if ($count<32) {
    \OCP\Server::get(\OCA\Library\Service\LibraryScanner::class)->scan($uid,$root);
    $count=(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne();
}
if ($count<32 || $count>$target) throw new RuntimeException('Unexpected fixture baseline');
for ($start=$count;$start<$target;$start+=2500) {
    $quantity=min(2500,$target-$start);
    $db->beginTransaction();
    try {
        $db->executeStatement("INSERT INTO *PREFIX*library_files (user_id,root_id,file_id,cached_path,mime_type,extension,scan_status,last_scanned_at,created_at,updated_at)
            SELECT ?,?,900000000+?+seq,CONCAT('/LibraryLists/synthetic-',seq+?,'.epub'),'application/epub+zip','epub','indexed',1,1,1 FROM seq_1_to_".$quantity,[$uid,$root,$start,$start]);
        $db->executeStatement("INSERT INTO *PREFIX*library_items (user_id,library_file_id,publication_type,title,creators,metadata_source,created_at,updated_at)
            SELECT user_id,id,'book',concat('Synthetic catalogue ',file_id-900000000),'Synthetic Author','fixture',1,1 FROM *PREFIX*library_files WHERE user_id=? AND root_id=? AND file_id BETWEEN ? AND ?",
            [$uid,$root,900000001+$start,900000000+$start+$quantity]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
echo $db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne()," synthetic publications\n";

if (($argv[2] ?? '') === '--index-search') {
    $items = \OCP\Server::get(\OCA\Library\Service\ItemService::class);
    // Two readable editions match a rare word combined with a catalogue-wide word.
    foreach ([0, 1] as $i) {
        $file = $folder->get(sprintf('Measured fixture %02d.epub', $i));
        $result = $db->executeQuery('SELECT i.id, i.title FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id
            WHERE i.user_id=? AND f.file_id=?', [$uid, $file->getId()]);
        try { $row = $result->fetch(); } finally { $result->closeCursor(); }
        if (!$row) throw new RuntimeException('Search measurement edition missing');
        $title = 'Synthetic catalogue endneedle ' . $i;
        if ($row['title'] !== $title) $items->updateItem($uid, (int)$row['id'], ['title' => $title]);
    }
    $processed = 0;
    while (($count = $items->backfillSearchIndex(200)) > 0) {
        $processed += $count;
        if ($processed % 10000 < $count) echo "Indexed $processed pending publications\n";
    }
    $result = $db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_item_search_grams WHERE user_id=?', [$uid]);
    try { echo (int)$result->fetchOne(), " indexed search grams\n"; } finally { $result->closeCursor(); }
}
