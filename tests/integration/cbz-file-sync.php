<?php
declare(strict_types=1);
// Run as the web user on the disposable Library test instance.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{FileSyncDocuments,FileSyncRuns,ItemService,LibraryScanner,RootService,WriteBackService};
use OCA\Library\WriteBack\FileWriteOperation;
use OCP\{IDBConnection,Server};
use OCP\Files\IRootFolder;

function verify(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function advance(FileSyncRuns $runs, string $uid, string $run): array {
    for ($i=0; $i<12; $i++) {
        $runs->advance($uid, $run);
        $review = $runs->detail($uid, $run, 1);
        if (!in_array($review['phase'], ['previewing','applying','restoring'], true)) return $review;
    }
    throw new RuntimeException('worker did not finish');
}
$uid = 'library-smoke';
// This fixture also exercises optional post-verification restore.
Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','keep_verified_sync_originals','1');
$db = Server::get(IDBConnection::class);
$runs = Server::get(FileSyncRuns::class);
$items = Server::get(ItemService::class);
$home = Server::get(IRootFolder::class)->getUserFolder($uid);
foreach ([false, true] as $hasXml) {
    $folder = $home->newFolder('Comic review '.bin2hex(random_bytes(5)));
    $path = tempnam(sys_get_temp_dir(), 'comic-test-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('02.png', 'second image bytes');
    if ($hasXml) $zip->addFromString('info/ComicInfo.xml', '<ComicInfo><Title>Original</Title><Penciller>A. Artist</Penciller><Pages><Page Image="0"/></Pages></ComicInfo>');
    $zip->addFromString('01.png', 'first image bytes');
    $zip->close();
    $original = file_get_contents($path);
    $file = $folder->newFile('book.cbz', $original);
    $root = Server::get(RootService::class)->saveRoot($uid, '/'.$folder->getName());
    // Exercise an existing shelf created before embedded destinations became the default.
    \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $id = (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE f.root_id=? AND i.user_id=?', [$root['id'],$uid])->fetchOne();
    $values = $items->findItem($uid,$id);
    $values['title'] = 'Reviewed & illustrated';
    $items->updateItem($uid,$id,$values);
    $selection = ['ids'=>[$id], 'fields'=>['title']];
    $run = $runs->create($uid, [], $selection);
    $review = advance($runs,$uid,$run);
    $dest = $review['rows'][0]['destinations'][0];
    verify($dest['format'] === 'cbz' && $dest['after']['title'] === [$values['title']], 'CBZ preview');
    verify($dest['before']['title'] === ($hasXml ? ['Original'] : []) && $file->getContent() === $original, 'preview preserves source');
    $runs->command($uid,$run,'approve',$hasXml ? [$id.':cbz'] : []);
    if ($hasXml) {
        // Simulate process loss after the destination write but before the run acknowledges it.
        $docs = Server::get(FileSyncDocuments::class);
        $row = json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND item_id=?',[$run,$id])->fetchOne(),true,64,JSON_THROW_ON_ERROR);
        [$item,$targets] = (new ReflectionMethod($docs,'layout'))->invoke($docs,$uid,$id);
        $receipt = substr(hash('sha256',$run.':'.$id.':cbz'),0,32);
        (new ReflectionMethod($docs,'stage'))->invoke($docs,$uid,$id,$item,$targets['cbz'],'cbz',$row['values'],$receipt,$row['destinations']['cbz'],$run,null,null,FileWriteOperation::Metadata);
        Server::get(WriteBackService::class)->apply($uid,$receipt,false,true);
        $db->executeStatement("UPDATE *PREFIX*library_writeback_jobs SET status='writing' WHERE user_id=? AND id=?",[$uid,$receipt]);
    }
    verify((advance($runs,$uid,$run)['counts']['applied'] ?? 0) === 1,'apply or recover');
    file_put_contents($path,$file->getContent());
    verify($zip->open($path) === true,'reopen archive');
    $names = [];
    for ($i=0;$i<$zip->numFiles;$i++) $names[] = $zip->getNameIndex($i);
    verify(array_values(array_filter($names, fn($n)=>str_ends_with($n,'.png'))) === ['02.png','01.png'], 'image order');
    verify($zip->getFromName('02.png') === 'second image bytes' && $zip->getFromName('01.png') === 'first image bytes','image bytes');
    $xml = simplexml_load_string($zip->getFromName($hasXml ? 'info/ComicInfo.xml' : 'ComicInfo.xml'));
    verify((string)$xml->Title === $values['title'], 'approved title persisted');
    if ($hasXml) verify((string)$xml->Penciller === 'A. Artist' && (string)$xml->Pages->Page['Image'] === '0','unrelated metadata preserved');
    $zip->close();
    $runs->command($uid,$run,'restore');
    verify((advance($runs,$uid,$run)['counts']['restored'] ?? 0) === 1 && $file->getContent() === $original,'byte-exact restore');
    $stale = $runs->create($uid,[],$selection);
    advance($runs,$uid,$stale);
    $runs->command($uid,$stale,'approve',$hasXml ? [$id.':cbz'] : []);
    $file->putContent($original.'revision');
    verify((advance($runs,$uid,$stale)['counts']['changed'] ?? 0) === 1 && $file->getContent() === $original.'revision','stale preview rejected');
    unlink($path);
}
$file->putContent($original);
$items->updateItem($uid, $id, ['subjects' => ['Reviewed comic subject']]);
$run = $runs->previewSubjectEdits($uid, [$id]);
$review = advance($runs, $uid, $run);
verify($review['rows'][0]['reason'] === 'no_writable_edits', 'ComicInfo does not accept a subject write');

$opf = '<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
    . '<dc:title>Original comic title</dc:title><dc:subject>Original comic subject</dc:subject></metadata></package>';
$side = $folder->newFile('book.opf', $opf);
$comicBytes = $file->getContent();
$run = $runs->previewSubjectEdits($uid, [$id]);
$review = advance($runs, $uid, $run);
$dest = $review['rows'][0]['destinations'];
verify(count($dest) === 1 && $dest[0]['format'] === 'opf' && $dest[0]['after'] === ['subjects' => ['Reviewed comic subject']],
    'Only the paired OPF participates in the comic subject review');
$runs->command($uid, $run, 'approve', [$id . ':opf']);
verify((advance($runs, $uid, $run)['counts']['applied'] ?? 0) === 1, 'Comic OPF subject write applied');
verify($file->getContent() === $comicBytes && str_contains($side->getContent(), 'Reviewed comic subject')
    && str_contains($side->getContent(), 'Original comic title'), 'OPF write preserved the archive and unrelated metadata');
$runs->command($uid, $run, 'restore');
verify((advance($runs, $uid, $run)['counts']['restored'] ?? 0) === 1 && $side->getContent() === $opf, 'Comic OPF restored byte for byte');

echo "CBZ preview, apply, interrupted write, restore, stale source and OPF subject write passed\n";
