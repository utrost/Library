<?php
declare(strict_types=1);
// Run only on a disposable installation with a writable FilingExternal mount and a synthetic PDF.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR,$error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()."\n");
    exit(1);
});
use OCA\Library\Service\{FilingJobs,FilingTransfer,ItemService,LibraryScanner,PersonalListService,RootService};
function svc(string $class): object { return \OCP\Server::get($class); }
function check(bool $ok,string $description): void { if (!$ok) throw new RuntimeException($description); }
if (($argv[1] ?? '') === 'worker') { svc(FilingJobs::class)->background(); exit; }
$uid='library-smoke';
svc(\OCP\IUserSession::class)->setUser(svc(\OCP\IUserManager::class)->get($uid));
$home=svc(\OCP\Files\IRootFolder::class)->getUserFolder($uid);
$db=svc(\OCP\IDBConnection::class);
if (in_array($argv[1] ?? '', ['worker-confirm','worker-check'], true)) {
    $jobs = svc(FilingJobs::class);
    if ($argv[1] === 'worker-confirm') $jobs->control($uid, $argv[2], 'confirm', 0, 1);
    $check = $jobs->show($uid, $argv[2]);
    if ($argv[1] === 'worker-check' && $check['state'] === 'finished') {
        check($check['counts'] === ['moved'=>1], 'A worker did not move its book exactly once');
        $row = $check['rows'][0];
        check(!$home->nodeExists($row['source']) && hash('sha256', $home->get($row['target'])->getContent()) === hash_file('sha256', '/tmp/library-fixture.pdf'), 'Worker did not preserve the synthetic file');
    }
    echo json_encode(['state'=>$check['state'],'timing'=>$check['timing']], JSON_THROW_ON_ERROR), "\n";
    exit;
}
$folder=$home->newFolder('Filing-'.bin2hex(random_bytes(5)));
$external=$home->get('FilingExternal');
$local=$folder->newFolder('From');
$to=$folder->newFolder('To');
$pdf=file_get_contents('/tmp/library-fixture.pdf');
$local->newFile('Notebook.pdf',$pdf);
$local->newFile('Notebook.opf','<package><metadata/></package>');
$in=svc(RootService::class)->saveRoot($uid,$home->getRelativePath($local->getPath()),'Filing source',true);
$out=svc(RootService::class)->saveRoot($uid,$home->getRelativePath($to->getPath()),'Filing destination',true);
$ext=svc(RootService::class)->saveRoot($uid,'/FilingExternal','External filing shelf',true);
svc(LibraryScanner::class)->scan($uid,$in['id']);
$id=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND f.extension=?',[$in['id'],'pdf'])->fetchOne();
check($id>0,'Missing fixture');
if (($argv[1] ?? '') === 'worker-prepare') {
    $jobs = svc(FilingJobs::class);
    $preview = $jobs->preview($uid, fn()=>[$id], $ext['id'], $ext['path'], 'Worker-'.bin2hex(random_bytes(5)));
    $preview = $jobs->control($uid, $preview['id'], 'advance', 0, 1);
    check(($preview['counts']['ready'] ?? 0) === 1, 'Expected one approved-worker fixture ready for review');
    echo $preview['id'], "\n";
    exit;
}
$items=svc(ItemService::class);
$item=$items->findItem($uid,$id);
$items->updateItem($uid,$id,['title'=>'Reviewed filing test'],$item['metadataRevision']);
$list=svc(PersonalListService::class)->create($uid,'Filing '.bin2hex(random_bytes(3)),'');
svc(PersonalListService::class)->add($uid,$list['id'],$list['revision'],[$id]);
if (in_array(($argv[1] ?? ''), ['browser', 'browser-author'], true)) {
    $label = 'Filing search ' . bin2hex(random_bytes(5));
    $items->updateItem($uid,$id,['title'=>$label.' A'],$items->findItem($uid,$id)['metadataRevision']);
    $local->newFile('Other.pdf',$pdf);
    svc(LibraryScanner::class)->scan($uid,$in['id']);
    $other=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND f.extension=? AND i.id<>?',[$in['id'],'pdf',$id])->fetchOne();
    $items->updateItem($uid,$other,['title'=>$label.' B'],$items->findItem($uid,$other)['metadataRevision']);
    if ($argv[1] === 'browser-author') {
        $to->newFolder('A');
        $to->newFolder('B')->newFolder('Bell, Sam');
        $items->updateItem($uid,$id,['authors'=>['Rowan Ash']],$items->findItem($uid,$id)['metadataRevision']);
        $items->updateItem($uid,$other,['authors'=>['Sam Bell']],$items->findItem($uid,$other)['metadataRevision']);
        svc(\OCA\Library\Service\AuthorStorageService::class)->advance($uid,500);
    }
    echo json_encode(['query'=>$label,'out'=>$out['id'],'outPath'=>$out['path'],'ext'=>$ext['id']],JSON_THROW_ON_ERROR);
    exit;
}
$jobs=svc(FilingJobs::class); $transfer=svc(FilingTransfer::class);
function step(array $job,string $action,int $item=0): array {
    global $uid,$jobs;
    return $jobs->control($uid,$job['id'],$action,$item,1);
}
function advance(array $job): array {
    global $jobs,$uid;
    for ($i=0;$i<30 && in_array($job['status'],['preparing','moving'],true);$i++) {
        $jobs->background();
        $job=$jobs->show($uid,$job['id']);
    }
    return $job;
}
function preview(array $root,string $name): array {
    global $uid,$id,$transfer,$jobs;
    return advance($jobs->create($uid,[$id],$transfer->destination($uid,$root['id'],$root['path'],$name)));
}
function moved(array $job): array {
    check(($job['counts']['ready']??0)===1,'Expected ready: '.json_encode($job));
    $queued = step($job,'confirm');
    check($queued['state'] === 'queued' && isset($queued['timing']->queuedAt) && !isset($queued['timing']->startedAt), 'Confirmation did not return a queued move');
    $result = advance($queued);
    check(($result['counts']['moved']??0)===1,'Expected moved: '.json_encode($result));
    $timing = $result['timing'];
    check($result['state'] === 'finished' && $timing->queuedAt <= $timing->startedAt && $timing->startedAt <= $timing->finishedAt, 'Missing queue and transfer timing');
    return $result;
}
function verifyBook(array $root,string $path): void {
    global $uid,$id,$items,$home,$pdf,$db;
    svc(LibraryScanner::class)->scan($uid,$root['id']);
    $book=$items->findItem($uid,$id);
    check($book['cachedPath']===$path && $book['title']==='Reviewed filing test','Lost catalogue identity or edits');
    $file=$home->get($path);
    check($file->getContent()===$pdf && $file->getId()===(int)$book['fileId'],'Changed bytes or stale identity');
    check((int)$db->executeQuery('SELECT file_id FROM *PREFIX*library_list_entries WHERE item_id=?',[$id])->fetchOne()===$file->getId(),'Stale list link');
    check((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_files WHERE user_id=? AND cached_path=?',[$uid,$path])->fetchOne()===1,'Duplicate file');
}
if ($home->nodeExists('FilingReadOnly')) {
    $ro=svc(RootService::class)->saveRoot($uid,'/FilingReadOnly','Read-only filing shelf',true);
    try {
        $transfer->destination($uid,$ro['id'],$ro['path'],'');
        throw new RuntimeException('Accepted a read-only destination');
    } catch (DomainException $error) { check($error->getMessage()==='Read-only destination','Unexpected destination failure'); }
    svc(LibraryScanner::class)->scan($uid,$ro['id']);
    $readId=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND f.extension=?',[$ro['id'],'pdf'])->fetchOne();
    check($readId>0,'Missing read-only source fixture');
    $job=advance($jobs->create($uid,[$readId],$transfer->destination($uid,$out['id'],$out['path'],'')));
    check($job['rows'][0]['error']==='Read-only source','Accepted a read-only source');
    echo "filing_readonly=source_and_destination\n";
}
$cancel=preview($out,'Cancelled');
step($cancel,'cancel');
check(!$to->nodeExists('Cancelled'),'Cancellation created a folder');
$collision=preview($out,'Race');
$to->newFolder('Race');
check(advance(step($collision,'confirm'))['status']==='paused','Reused colliding directory');
check($local->nodeExists('Notebook.pdf'),'Lost source on collision');
try { $jobs->show('other',$collision['id']); throw new RuntimeException('Leaked another account job'); } catch (OutOfBoundsException) {}
$first=moved(preview($out,'New'));
verifyBook($out,$out['path'].'/New/Notebook.pdf');
check(!$local->nodeExists('Notebook.opf') && $to->nodeExists('New/Notebook.opf'),'Sidecar move failed');
$sub='Batch-'.bin2hex(random_bytes(4));
$cross=preview($ext,$sub);
check($cross['rows'][0]['crossMount'],'Test requires two different mounts');
$second=moved($cross);
verifyBook($ext,'/FilingExternal/'.$sub.'/Notebook.pdf');
check(!$to->nodeExists('New/Notebook.pdf') && !$to->nodeExists('New/Notebook.opf'),'Source cleanup pending');
$undo=moved(advance(step($second,'undo',$id)));
verifyBook($out,$out['path'].'/New/Notebook.pdf');
check(!$external->nodeExists($sub.'/Notebook.pdf'),'Undo left destination behind');
echo "filing_cases=cancel,new_folder,folder_race,ownership,same_mount,cross_mount,opf,list_identity,rescan,undo\n";

// Exercise the real worker and scanner while a verified cross-mount copy is waiting for source cleanup.
$retryName='Retry-'.bin2hex(random_bytes(5));
$retry=preview($ext,$retryName);
$ownerFile=$to->get('New/Notebook.pdf');
$mount=$ownerFile->getMountPoint(); $original=$mount->getStorage(); $internal=$ownerFile->getInternalPath();
$mount->wrapStorage(fn($unused,$storage)=>new class($storage,$internal) extends \OC\Files\Storage\Wrapper\Wrapper {
    public function __construct($storage,private string $blocked) { parent::__construct(['storage'=>$storage]); }
    public function unlink(string $path): bool {
        if ($path===$this->blocked) throw new \OCP\Files\NotPermittedException();
        return parent::unlink($path);
    }
});
try { $retry=advance(step($retry,'confirm')); }
finally { $mount->wrapStorage(fn()=>$original); }
check(($retry['counts']['cleanup']??0)===1,'Missing source cleanup receipt: '.json_encode($retry));
check($external->nodeExists($retryName.'/Notebook.pdf') && $to->nodeExists('New/Notebook.pdf'),'Partial move lost files');
svc(LibraryScanner::class)->scan($uid,$out['id']);
verifyBook($ext,'/FilingExternal/'.$retryName.'/Notebook.pdf');
check((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_files WHERE user_id=? AND cached_path=?',[$uid,$out['path'].'/New/Notebook.pdf'])->fetchOne()===0,'Rescan recreated source during cleanup');
$retry=advance(step($retry,'retry'));
check(($retry['counts']['moved']??0)===1 && !$to->nodeExists('New/Notebook.pdf'),'Retry failed');
$external->get($retryName.'/Notebook.pdf')->putContent($pdf.' changed');
$blocked=advance(step($retry,'undo',$id));
check(($blocked['counts']['blocked']??0)===1,'Undo accepted a changed destination');
$plan=preview($out,'Stale');
$external->get($retryName.'/Notebook.pdf')->putContent($pdf.' revision two');
check((advance(step($plan,'confirm'))['counts']['attention']??0)===1,'Accepted a stale preview');
check(!$to->nodeExists('Stale/Notebook.pdf'),'Stale move wrote a file');

$shared=$external->get($retryName);
$shared->get('Notebook.opf')->move($shared->getPath().'/metadata.opf');
$shared->newFile('Other.pdf',$pdf);
check((preview($out,'Shared')['counts']['blocked']??0)===1,'Accepted a shared OPF');
$shared->get('Other.pdf')->delete();
$withFallback=moved(preview($out,'Sidecar'));
check($to->nodeExists('Sidecar/Notebook.opf'),'Missing exclusive sidecar');
moved(advance(step($withFallback,'undo',$id)));
check($external->nodeExists($retryName.'/metadata.opf'),'Undo lost original OPF filename');
echo "filing_recovery=cleanup_pending,rescan_during_cleanup,retry,stale_undo,stale_preview,shared_opf,fallback_opf_undo\n";

// A short write or quota failure may leave a temporary copy. It can never become the book.
$damaged=preview($out,'Verified');
$mount=$to->getMountPoint(); $original=$mount->getStorage();
$mount->wrapStorage(fn($unused,$storage)=>new class($storage) extends \OC\Files\Storage\Wrapper\Wrapper {
    public function __construct($storage) { parent::__construct(['storage'=>$storage]); }
    public function copyFromStorage(\OCP\Files\Storage\IStorage $sourceStorage,string $sourceInternalPath,string $targetInternalPath): bool {
        $ok=parent::copyFromStorage($sourceStorage,$sourceInternalPath,$targetInternalPath);
        if ($ok && str_starts_with(basename($targetInternalPath),'.library-filing-')) $this->file_put_contents($targetInternalPath,'short');
        return $ok;
    }
});
try { $damaged=advance(step($damaged,'confirm')); }
finally { $mount->wrapStorage(fn()=>$original); }
check(($damaged['counts']['attention']??0)===1,'Corrupt copy missed');
check(!$to->nodeExists('Verified/Notebook.pdf') && $external->nodeExists($retryName.'/Notebook.pdf'),'Published unverified data');
check((advance(step($damaged,'retry'))['counts']['moved']??0)===1,'Could not retry after short copy');
foreach (['..','bad/name','bad\\name'] as $name) {
    try { $transfer->destination($uid,$out['id'],$out['path'],$name); throw new RuntimeException('Invalid folder accepted'); } catch (DomainException) {}
}
echo "filing_faults=short_write,retained_source,retry_verified,invalid_folder_names\n";

// Simulate worker exit after the native rename, before its destination receipt commits.
function interruptRename(array $destination): array {
    global $transfer,$uid,$id;
    $plan=$transfer->plan($uid,$id,$destination);
    $last=$plan;
    try {
        $transfer->execute($uid,$id,$destination,$plan,static function($next) use (&$last) {
            if (isset($next['parts']['book']['dest'])) throw new RuntimeException('worker interrupted');
            $last=$next;
        });
    } catch (RuntimeException $error) { check($error->getMessage()==='worker interrupted','Unexpected interruption'); }
    check(!isset($last['parts']['book']['dest']) && !empty($last['started']),'Unexpected checkpoint');
    return $last;
}
$destination=$transfer->destination($uid,$in['id'],$in['path'],'');
$checkpoint=interruptRename($destination);
$transfer->execute($uid,$id,$destination,$checkpoint,static fn()=>null);
check($items->findItem($uid,$id)['cachedPath']===$in['path'].'/Notebook.pdf','Native rename did not resume');
$destination=$transfer->destination($uid,$out['id'],$out['path'],'');
$checkpoint=interruptRename($destination);
$to->get('Notebook.pdf')->putContent('A later edit');
try {
    $transfer->execute($uid,$id,$destination,$checkpoint,static fn()=>null);
    throw new RuntimeException('Claimed an edited destination after interrupted rename');
} catch (DomainException $error) { check($error->getMessage()==='Moved file changed','Unexpected recovery reason'); }
echo "filing_checkpoint=resumed_native_rename,protected_edited_destination\n";

// One reviewed selection can reuse or create different author folders on another mount.
$authorSource = $folder->newFolder('Author books');
$authorHome = $external->newFolder('ByAuthor-' . bin2hex(random_bytes(5)));
foreach (['A', 'B', 'C', 'D'] as $letter) $authorHome->newFolder($letter);
$authorHome->get('B')->newFolder('Bell, Sam');
$catalogueAuthors = [
    'First.pdf' => ['Rowan Ash', 'Jordan Reed'],
    'Second.pdf' => ['Rowan Ash'],
    'Existing.pdf' => ['Sam Bell'],
    'Collision.pdf' => ['Casey Cook'],
    'Changed.pdf' => ['Devin Dean'],
    'Missing.pdf' => [],
    'Invalid.pdf' => ['Alpha/Beta'],
    'MissingInitial.pdf' => ['January Yates'],
    'Linking.pdf' => ['Tari Arden'],
];
foreach ($catalogueAuthors as $filename => $authors) $authorSource->newFile($filename, $pdf);
$authorRoot = svc(RootService::class)->saveRoot($uid, $home->getRelativePath($authorSource->getPath()), 'Author source', true);
svc(LibraryScanner::class)->scan($uid, $authorRoot['id']);
$authorIds = [];
foreach ($catalogueAuthors as $filename => $authors) {
    $fileId = $authorSource->get($filename)->getId();
    $bookId = (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.file_id=? AND i.user_id=?', [$fileId, $uid])->fetchOne();
    check($bookId > 0, 'Missing author filing fixture');
    $items->updateItem($uid, $bookId, ['authors'=>$authors], $items->findItem($uid,$bookId)['metadataRevision']);
    $authorIds[$filename] = $bookId;
}
$authorPath = '/' . ltrim($home->getRelativePath($authorHome->getPath()), '/');
$linkingId = $authorIds['Linking.pdf'];
check(empty($items->findItem($uid, $linkingId)['canonicalAuthors']), 'Author already linked before the regression preview');
$linkingJob = advance($jobs->preview($uid, fn()=>[$linkingId], $ext['id'], $authorPath, '', 'initial'));
check($linkingJob['rows'][0]['target'] === $authorPath.'/A/Arden, Tari/Linking.pdf', 'Unlinked author preview has the wrong destination');
svc(\OCA\Library\Service\AuthorStorageService::class)->advance($uid, 500);
check(!empty($items->findItem($uid, $linkingId)['canonicalAuthors']), 'Background author linking did not run');
moved($linkingJob);
check($authorHome->get('A/Arden, Tari/Linking.pdf')->getContent() === $pdf && !$authorSource->nodeExists('Linking.pdf'), 'Linking alone invalidated the reviewed author folder');
unset($authorIds['Linking.pdf']);
$plain = advance($jobs->preview($uid, fn()=>[$authorIds['Existing.pdf']], $ext['id'], $authorPath, '', 'name'));
check($plain['rows'][0]['target'] === $authorPath.'/Sam Bell/Existing.pdf' && $plain['rows'][0]['newFolder'], 'Plain author-folder layout');
step($plain, 'cancel');
check(!$authorHome->nodeExists('Sam Bell'), 'Cancelling an author preview created a folder');
$authorJob = advance($jobs->preview($uid, fn()=>array_values($authorIds), $ext['id'], $authorPath, '', 'initial'));
$authorRows = array_column($authorJob['rows'], null, 'id');
check(($authorJob['counts']['ready'] ?? 0) === 5 && ($authorJob['counts']['blocked'] ?? 0) === 3, 'Author preview did not isolate unavailable routes: '.json_encode($authorJob['counts']));
check($authorRows[$authorIds['First.pdf']]['target'] === $authorPath.'/A/Ash, Rowan/First.pdf' && $authorRows[$authorIds['First.pdf']]['newFolder'], 'Preview uses first author and shows new folder');
check($authorRows[$authorIds['Second.pdf']]['destination'] === $authorRows[$authorIds['First.pdf']]['destination'], 'Same author gets one folder');
check(!$authorRows[$authorIds['Existing.pdf']]['newFolder'], 'Existing author folder not reused');
check($authorRows[$authorIds['Missing.pdf']]['error'] === 'Author required for filing', 'Missing author was not explained');
check($authorRows[$authorIds['Invalid.pdf']]['error'] === 'Invalid folder name', 'An author name introduced a path component');
check($authorRows[$authorIds['MissingInitial.pdf']]['error'] === 'Author initial folder unavailable', 'Missing letter folder was not explained');
check(!$authorHome->nodeExists('A/Ash, Rowan'), 'Preview created an author folder');
$authorHome->get('C')->newFolder('Cook, Casey');
$changedId = $authorIds['Changed.pdf'];
$items->updateItem($uid, $changedId, ['authors'=>['Darcy Drake']], $items->findItem($uid,$changedId)['metadataRevision']);
svc(\OCA\Library\Service\AuthorStorageService::class)->advance($uid, 500);
$authorJob = advance(step($authorJob, 'confirm'));
$authorRows = array_column($authorJob['rows'], null, 'id');
check(($authorJob['counts']['moved'] ?? 0) === 3, 'Expected three author moves: '.json_encode($authorJob));
check($authorRows[$authorIds['Collision.pdf']]['error'] === 'Destination already exists' && $authorSource->nodeExists('Collision.pdf'), 'Claimed a newly occupied author folder');
check($authorRows[$changedId]['error'] === 'Author changed after preview' && !$authorHome->nodeExists('D/Dean, Devin') && $authorSource->nodeExists('Changed.pdf'), 'Used stale author metadata');
foreach (['First.pdf'=>'A/Ash, Rowan', 'Second.pdf'=>'A/Ash, Rowan', 'Existing.pdf'=>'B/Bell, Sam'] as $filename=>$destination) {
    $moved = $authorHome->get($destination.'/'.$filename);
    check($moved->getContent() === $pdf && !$authorSource->nodeExists($filename), 'Author move did not transfer exact source bytes');
    check($items->findItem($uid,$authorIds[$filename])['cachedPath'] === $authorPath.'/'.$destination.'/'.$filename, 'Author move lost catalogue identity');
}
$removed = advance(step($authorJob, 'undo', $authorIds['First.pdf']));
check(moved($removed)['counts']['moved'] === 1 && $authorSource->get('First.pdf')->getContent() === $pdf, 'Author move could not be undone');
check($authorHome->nodeExists('A/Ash, Rowan/Second.pdf'), 'Undo removed another book in the same author folder');
echo "filing_author_folders=preview,cancel,existing,new,reuse,cross_mount,missing_author,invalid_name,missing_initial,race,changed_author,background_author_link,undo\n";
