<?php
declare(strict_types=1);
use OCA\Library\Metadata\PublicationMetadataService;
use OCA\Library\Service\{FileSyncRuns,ItemService,LibraryScanner,ManagedShelfSync,RootService,RootShareService,SubjectTopics};
use OCP\{IDBConnection,IUserManager,IUserSession,Server};
use OCP\Files\IRootFolder;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n"); exit(1); });
function verify(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$uid = 'file-subjects-'.bin2hex(random_bytes(5));
$recipient = $uid.'-reader';
$users = Server::get(IUserManager::class);
$users->createUser($uid,'Disposable-file-subjects-2026');
// This fixture also exercises optional post-verification restore.
Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','keep_verified_sync_originals','1');
if (!$users->get($recipient)) $users->createUser($recipient,'Disposable-subject-recipient-2026');
Server::get(IUserSession::class)->setUser($users->get($uid));
$db = Server::get(IDBConnection::class);
$items = Server::get(ItemService::class);
$runs = Server::get(FileSyncRuns::class);
$topics = Server::get(SubjectTopics::class);
$scanner = Server::get(LibraryScanner::class);
$metadata = Server::get(PublicationMetadataService::class);
$folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Inherited subjects '.bin2hex(random_bytes(5)));
$original = [];
foreach (['epub'=>'mixed-epub-0002.epub','pdf'=>'mixed-pdf-0001.pdf','cbz'=>'mixed-cbz-0003.cbz','cbr'=>'Fixture4.cbr'] as $ext=>$source) {
    $sub = $folder->newFolder($ext);
    $original[$ext] = file_get_contents('/tmp/library-subject-books/'.$source);
    $sub->newFile('book.'.$ext,$original[$ext]);
    if ($ext === 'epub') continue;
    $sub->newFile('book.opf', '<package xmlns="http://www.idpf.org/2007/opf" version="3.0">'
        .'<metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Legacy subject fixture</dc:title>'
        .'<dc:subject>Source only</dc:subject><dc:subject>Fiction</dc:subject></metadata></package>');
}
$root = Server::get(RootService::class)->saveRoot($uid,'/'.$folder->getName());
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
$scanner->scan($uid,$root['id']);
$ids = array_map('intval',array_column($db->executeQuery('SELECT f.extension,i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND i.user_id=?',[$root['id'],$uid])->fetchAllAssociative(),'id','extension'));
verify(count($ids)===4,'All four publication formats must be indexed');
$topics->edit($uid,'Space romance','Science fiction',false);
$topics->edit($uid,'Space romance','Romance',false);
$topics->edit($uid,'Science fiction','Fiction',false);
$topics->edit($uid,'Romance','Fiction',false);
$topics->edit($recipient,'Space romance','Private other root',false);
$topics->saveTopic($uid,'Fiction','Fiction');
foreach ($ids as $id) $items->updateItem($uid,$id,['subjects'=>['Space romance']]);
$finish = static function(string $run) use ($runs,$uid): array {
    for ($i=0;$i<32;$i++) {
        $runs->advance($uid,$run);
        $detail=$runs->detail($uid,$run,1);
        if (!in_array($detail['phase'],['previewing','applying','restoring'],true)) return $detail;
    }
    throw new RuntimeException('Run did not reach review or completion');
};
$preview = static fn(array $selection) => $runs->create($uid,[],['ids'=>$selection,'fields'=>['subjects'],'refreshParents'=>true]);
$all = array_values($ids);
$hashes = static function() use ($folder): array {
    $out=[];
    foreach ($folder->getDirectoryListing() as $sub) foreach ($sub->getDirectoryListing() as $file) $out[$file->getPath()]=hash('sha256',$file->getContent());
    return $out;
};
$before = $hashes();
$early=$preview($all);
verify(($runs->detail($uid,$early,1)['counts']['queued'] ?? 0)===4,'Initial book count disagrees with frozen selection');
$runs->command($uid,$early,'cancel');
verify(($runs->detail($uid,$early,1)['counts']['skipped'] ?? 0)===4 && $before===$hashes(),'Early cancellation changed a file or lost selected count');
$run = $preview($all);
$review = $finish($run);
verify(($review['counts']['ready'] ?? 0)===4,'Expected four writable books: '.json_encode($review['counts']));
verify($before===$hashes(),'Preview wrote a source');
$runs->command($uid,$run,'cancel');
verify($before===$hashes(),'Cancellation wrote a source');
$run=$preview($all); $finish($run);
$runs->command($uid,$run,'approve');
verify(($finish($run)['counts']['applied'] ?? 0)===4,'Approved writes must complete');
foreach (['cbz','cbr'] as $ext) verify($original[$ext]===$folder->get("$ext/book.$ext")->getContent(),'Comic archive bytes changed');
$again=$finish($preview($all));
verify(($again['counts']['unchanged'] ?? 0)===4,'Repeat preview should be unchanged: '.json_encode($again['counts']));
foreach ($again['rows'] as $row) foreach ($row['destinations'] as $dest) {
    $subjects = $dest['before']['subjects'];
    verify(count(array_keys($subjects,'Fiction',true))===1 && in_array('Romance',$subjects,true) && in_array('Science fiction',$subjects,true),'Reopened physical values missing or duplicated');
    verify(!in_array('Private other root',$subjects,true),'Other owner leaked');
    if ($dest['format']==='opf') verify(in_array('Source only',$subjects,true),'Unrelated embedded subject lost');
}
$scan = $metadata->extractWithSidecar($folder->get('epub/book.epub'));
verify($scan['subjects']===['Space romance'],'EPUB rescan promoted inherited values');
$plainPdf = $metadata->extract($folder->get('pdf/book.pdf'));
verify($plainPdf['subjects']===['Space romance'],'PDF rescan promoted inherited values');
verify($metadata->extractWithSidecar($folder->get('cbz/book.cbz'))['subjects']===['Source only','Fiction','Space romance'],'Sidecar lost direct source subjects');

$countRuns = static fn()=> (int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_file_sync WHERE user_id=?',[$uid])->fetchOne();
$filesBefore = $hashes(); $count = $countRuns();
$topics->saveTopic($uid,'Fiction','Fiction1');
verify($filesBefore===$hashes() && $count===$countRuns(),'Renaming a topic scheduled or wrote files');
$run=$preview([$ids['epub']]); $finish($run);
$topics->saveTopic($uid,'Fiction','Fiction2');
$runs->command($uid,$run,'approve');
verify(($finish($run)['counts']['changed'] ?? 0)===1 && $filesBefore===$hashes(),'Stale hierarchy review wrote a file');
$run=$preview([$ids['epub']]); $finish($run);
$file=$folder->get('epub/book.epub'); $file->putContent($file->getContent().' ');
$runs->command($uid,$run,'approve');
verify(($finish($run)['counts']['changed'] ?? 0)===1,'Changed source was overwritten');
$run=$preview($all); $finish($run); $runs->command($uid,$run,'approve');
verify(($finish($run)['counts']['applied'] ?? 0)===4,'Refresh after rename did not finish');
foreach ($finish($preview($all))['rows'] as $row) foreach ($row['destinations'] as $dest) {
    $labels = $dest['before']['subjects'];
    verify(in_array('Fiction2',$labels,true) && (in_array('Fiction',$labels,true)===($dest['format']==='opf')),'Refresh failed to distinguish written and pre-existing Fiction');
}
$runs->command($uid,$run,'restore'); verify(($finish($run)['counts']['restored'] ?? 0)===4,'Could not restore file group');
// Once a shelf has a baseline, a hierarchy-only edit must leave its next reconciliation quiet.
$managed=Server::get(ManagedShelfSync::class);
$managed->configure($uid,$root['id'],'two-way','keep');
$managed->discover($uid,$root['id']);
$epub=$ids['epub'];
$managed->process($uid,$epub);
$unchanged=$hashes();
$topics->saveTopic($uid,'Fiction','Fiction3');
$managed->process($uid,$epub);
verify($hashes()===$unchanged,'Two-way shelf rewrote a book after a hierarchy-only edit');
$topics->edit($uid,'Hard science fiction','Science fiction',false);
$items->updateItem($uid,$epub,['subjects'=>['Hard science fiction']]);
$managed->process($uid,$epub);
$live=$folder->get('epub/book.epub');
verify($metadata->extract($live)['subjects']===['Hard science fiction'],'Managed write or rescan disagreed with the explicit assignment');
$local=tempnam(sys_get_temp_dir(),'subjects');
try {
    file_put_contents($local,$live->getContent());
    $zip=new ZipArchive();
    verify($zip->open($local)===true,'Unreadable managed EPUB');
    $entry='OEBPS/content.opf';
    $xml=$zip->getFromName($entry);
    verify(is_string($xml) && str_contains($xml,'Fiction3') && str_contains($xml,'Science fiction') && !str_contains($xml,'Space romance'),'Managed EPUB does not contain its current ancestors');
    $zip->addFromString($entry,str_replace('</metadata>','<dc:subject>External addition</dc:subject></metadata>',$xml));
    $zip->close();
    $live->putContent(file_get_contents($local));
} finally { unlink($local); }
$managed->process($uid,$epub);
verify($items->findItem($uid,$epub)['subjects']===['External addition','Hard science fiction'] ||
    $items->findItem($uid,$epub)['subjects']===['Hard science fiction','External addition'],'Two-way import promoted ancestors or missed an external edit');

$sharing=Server::get(RootShareService::class);
$lists=Server::get(\OCA\Library\Service\PersonalListService::class);
$list=$lists->create($uid,'Inherited subjects '.bin2hex(random_bytes(5)),'');
$lists->add($uid,$list['id'],$list['revision'],[$epub]);
$grant=$sharing->previewGrant($uid,$root['id'],$recipient,'library_only',$list['id']);
$sharing->grant($uid,$root['id'],$recipient,$grant['rootFileId'],'library_only',$list['id'],$grant['selectionHash']);
try {
    $foreign=$runs->create($recipient,[],['ids'=>[$ids['epub']],'fields'=>['subjects'],'refreshParents'=>true]);
    throw new RuntimeException('Recipient could select another owner’s book for writing');
} catch (DomainException|OutOfBoundsException $expected) {}
echo "Inherited subject file preview, approval, physical values, rescans, stale sources, rename, restoration and recipient checks passed\n";
