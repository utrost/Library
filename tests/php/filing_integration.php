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
if (($argv[1] ?? '') === 'browser-conflict') {
    check(preg_match('~^/Filing-[a-f0-9]{10}/To$~D', $argv[2] ?? '') === 1, 'Expected a disposable destination');
    $home->get($argv[2])->newFile('Other.pdf', 'target appeared after confirmation');
    exit;
}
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
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$in['id']]);
$out=svc(RootService::class)->saveRoot($uid,$home->getRelativePath($to->getPath()),'Filing destination',true);
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$out['id']]);
$ext=svc(RootService::class)->saveRoot($uid,'/FilingExternal','External filing shelf',true);
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$ext['id']]);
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
if (($argv[1] ?? '') === 'browser-saved-rule') {
    $items->updateItem($uid,$id,['title'=>'Family Names','authors'=>['Patrick Hanks'],'publicationDate'=>'2016'],$items->findItem($uid,$id)['metadataRevision']);
    $jobs = svc(FilingJobs::class);
    $job = $jobs->authorChangePreview($uid, [$id], ['Previous Author'], '');
    $job = $jobs->control($uid, $job['id'], 'advance', 0, 1);
    check($job['rows'][0]['renameSkipped'] === 'pattern', 'Expected a persisted missing-rule preview');
    echo $job['id'];
    exit;
}
// Nextcloud can dispatch a native operation through its storage-to-storage API.
$guardSource = $local->get('Notebook.pdf');
$storage = $guardSource->getStorage();
$sourcePath = $guardSource->getInternalPath();
$targetPath = $to->getInternalPath().'/guard-test.pdf';
$guard = new \OCA\Library\Service\FilingStorageGuard($storage, $targetPath, static function () {
    throw new DomainException('guard reached');
});
foreach ([fn() => $guard->copy($sourcePath, $targetPath),
          fn() => $guard->moveFromStorage($storage, $sourcePath, $targetPath),
          fn() => $guard->copyFromStorage($guard, $sourcePath, $targetPath)] as $write) {
    try { $write(); throw new RuntimeException('Storage bypassed the destination check'); }
    catch (DomainException $error) { check($error->getMessage() === 'guard reached', 'Unexpected destination check'); }
}
check(!$to->nodeExists('guard-test.pdf') && $guardSource->getContent() === $pdf, 'A refused operation changed the fixture');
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
        $items->updateItem($uid,$id,['authors'=>['Rowan Ash'],'publicationDate'=>'1984'],$items->findItem($uid,$id)['metadataRevision']);
        $items->updateItem($uid,$other,['authors'=>['Sam Bell'],'publicationDate'=>'2001'],$items->findItem($uid,$other)['metadataRevision']);
        svc(\OCA\Library\Service\AuthorStorageService::class)->advance($uid,500);
    }
    echo json_encode(['query'=>$label,'out'=>$out['id'],'outPath'=>$out['path'],'inPath'=>$in['path'],'ext'=>$ext['id']],JSON_THROW_ON_ERROR);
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
function interruptSourceCleanup(\OCP\Files\File $file,callable $operation): array {
    $mount=$file->getMountPoint(); $original=$mount->getStorage(); $internal=$file->getInternalPath();
    $mount->wrapStorage(fn($unused,$storage)=>new class($storage,$internal) extends \OC\Files\Storage\Wrapper\Wrapper {
        public function __construct($storage,private string $blocked) { parent::__construct(['storage'=>$storage]); }
        public function unlink(string $path): bool {
            if ($path===$this->blocked) throw new \OCP\Files\NotPermittedException();
            return parent::unlink($path);
        }
    });
    try { return $operation(); }
    finally { $mount->wrapStorage(fn()=>$original); }
}
$retry=interruptSourceCleanup($ownerFile,fn()=>advance(step($retry,'confirm')));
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

// Rename through the approved move and check both the file and sidecar identities on undo.
$renameSource = $authorSource->newFolder('Rename same folder');
$plainSource = $renameSource->newFile('Unsorted.PDF', $pdf);
$renameSource->newFile('metadata.opf', '<package><metadata/></package>');
svc(LibraryScanner::class)->scan($uid, $authorRoot['id']);
function catalogueId(string $uid, int $fileId): int {
    global $db;
    return (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.file_id=? AND i.user_id=?', [$fileId, $uid])->fetchOne();
}
$renamedId = catalogueId($uid, $plainSource->getId());
$items->updateItem($uid, $renamedId, ['title'=>'Pride and Prejudice', 'authors'=>['Jane Austen'], 'publicationDate'=>'1813'], $items->findItem($uid, $renamedId)['metadataRevision']);
$renamedFile = 'Austen, Jane - Pride and Prejudice (1813).PDF';
$renamePath = '/' . ltrim($home->getRelativePath($renameSource->getPath()), '/');
$renamePreview = static fn () => advance($jobs->preview($uid, fn () => [$renamedId], $authorRoot['id'], $renamePath, '', '', 'author-title-year'));
$rename = $renamePreview();
check($rename['rows'][0]['target'] === $renamePath.'/'.$renamedFile, 'Incorrect same-folder rename or changed extension');
$duplicatePreview = $renamePreview();
$queued = step($rename, 'confirm');
check($jobs->itemStatus($uid, [$renamedId]) === [['item'=>$renamedId, 'state'=>'queued', 'job'=>$rename['id']]], 'Catalogue move queue did not return the approved book');
check($jobs->itemStatus($uid, [$renamedId, ...range(1_000_000, 1_000_498)])[0]['state'] === 'queued', 'Filing status does not support a full 500-item catalogue page');
check($jobs->itemStatus('someone-else', [$renamedId]) === [], 'Filing status leaked to another account');
try { step($duplicatePreview, 'confirm'); throw new RuntimeException('An overlapping preview was approved'); }
catch (DomainException $error) { check($error->getMessage() === 'Another move is in progress', 'Unexpected overlapping-preview response'); }
try { $renamePreview(); throw new RuntimeException('An already queued book was previewed again'); }
catch (DomainException $error) { check($error->getMessage() === 'Another move is in progress', 'Unexpected already-queued response'); }
$rename = advance($queued);
check($rename['counts'] === ['moved'=>1], 'Same-folder rename with exclusive OPF failed: '.json_encode($rename));
check($jobs->itemStatus($uid, [$renamedId])[0]['state'] === 'moved', 'Completed move unavailable to catalogue polling');
check($renameSource->get($renamedFile)->getContent() === $pdf && $renameSource->nodeExists(pathinfo($renamedFile, PATHINFO_FILENAME).'.opf'), 'Renamed PDF or OPF missing');
$undo = advance(step($rename, 'undo', $renamedId));
check($undo['rows'][0]['target'] === $renamePath.'/Unsorted.PDF', 'Undo preview does not show the original filename');
moved($undo);
check($renameSource->nodeExists('metadata.opf') && $renameSource->nodeExists('Unsorted.PDF') && !$renameSource->nodeExists($renamedFile), 'Undo did not restore original names');

// A draft can be previewed repeatedly without creating a move. The saved
// metadata, source and destination must still match the approved proposal.
$countJobs = fn() => (int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_filing_jobs WHERE user_id=?', [$uid])->fetchOne();
$beforeJobs = $countJobs();
$draftTitle = ['title'=>'Inline preview'];
$mode = 'author-title-year';
$inline = fn(array $draft, string $rule) => $transfer->inlinePreview($uid, $renamedId, $draft, true, $rule);
check($inline($draftTitle, 'current-shelf')['reason'] === 'pattern', 'Missing shelf rule was not explained');
check($inline($draftTitle + ['publicationDate'=>''], $mode)['reason'] === 'year', 'Missing year was not explained');
$proposal = $inline($draftTitle, $mode);
check($proposal['state'] === 'ready' && basename($proposal['target']) === 'Austen, Jane - Inline preview (1813).PDF', 'Draft title missing from proposed filename');
check($countJobs() === $beforeJobs && $renameSource->nodeExists('Unsorted.PDF'), 'Preview persisted a job or moved the book');
$otherFile = $renameSource->newFolder(basename($proposal['target']));
check($inline($draftTitle, $mode)['reason'] === 'Destination filename or OPF conflict', 'Existing filename collision omitted');
$otherFile->delete();
$stale = $jobs->queueInline($uid, $renamedId, [], true, $mode, $proposal['approval'], immediate:true);
check($stale['rows'][0]['status'] === 'blocked' && $stale['rows'][0]['error'] === 'Destination changed', 'Unapproved filename was queued');
$items->updateItem($uid, $renamedId, $draftTitle, $items->findItem($uid,$renamedId)['metadataRevision']);
$ready = $jobs->queueInline($uid, $renamedId, [], true, $mode, $proposal['approval']);
check($ready['status'] === 'moving', 'Approved inline change was not queued: '.json_encode($ready));
$done = advance($ready);
check($done['counts'] === ['moved'=>1] && $inline([], $mode)['state'] === 'already', 'Worker failed to apply inline filename');
moved(advance(step($done, 'undo', $renamedId)));
check($renameSource->get('Unsorted.PDF')->getContent() === $pdf && $renameSource->nodeExists('metadata.opf'), 'Undo did not restore the book and its OPF');
// Keep a private sidecar for this book while two unrelated filenames are occupied.
$renameSource->get('metadata.opf')->move($renameSource->getPath().'/Unsorted.opf');
$occupied = $renameSource->newFile(basename($proposal['target']), 'first edition');
$second = $renameSource->newFile('Austen, Jane - Inline preview (1813) (2).PDF', 'second edition');
$automatic = $transfer->inlinePreview($uid, $renamedId, [], true, $mode, numberCollisions:false);
check($automatic['state'] === 'blocked', 'Unattended filing changed the shelf convention to resolve a collision');
$numbered = $inline([], $mode);
check(!empty($numbered['numbered']) && str_ends_with($numbered['target'], ' (3).PDF'), 'Expected the next free filename');
$move = advance($jobs->queueInline($uid, $renamedId, [], true, $mode, $numbered['approval']));
check($move['counts'] === ['moved'=>1] && $move['rows'][0]['numbered'] && $inline([], $mode)['state'] === 'already', 'Numbered move did not settle: '.json_encode([$move,$inline([], $mode)]));
check($occupied->getContent() === 'first edition' && $second->getContent() === 'second edition', 'Occupied files changed');
check($renameSource->nodeExists(pathinfo($numbered['target'], PATHINFO_FILENAME).'.opf'), 'Numbered sidecar missing');
moved(advance(step($move, 'undo', $renamedId)));
$occupied->delete();
$second->delete();
$renameSource->get('Unsorted.opf')->move($renameSource->getPath().'/metadata.opf');
$items->updateItem($uid, $renamedId, ['title'=>'Pride and Prejudice'], $items->findItem($uid,$renamedId)['metadataRevision']);
echo "inline_filename=missing_rule,missing_year,collision,stale,queue,already,undo\n";

// A review saved before per-book convention selection keeps its job ID and
// original selection. Retrying one blocked book never approves the batch.
$legacy = advance($jobs->authorChangePreview($uid, [$renamedId,$changedId], [], ''));
$before = array_column($legacy['rows'],null,'id');
check($before[$renamedId]['canPreviewStandardName'], 'Stored blocked review lacks its recovery action');
try { $jobs->control('other-reader', $legacy['id'], 'previewStandardName', $renamedId, 1); throw new RuntimeException('Another reader changed the review'); }
catch (OutOfBoundsException) {}
$replanned = step($legacy, 'previewStandardName', $renamedId);
$after = array_column($replanned['rows'],null,'id');
check($replanned['id']===$legacy['id'] && $replanned['status']==='review' && $after[$renamedId]['status']==='ready'
    && $after[$renamedId]['target']===$renamePath.'/'.$renamedFile && $before[$changedId]===$after[$changedId]
    && $renameSource->nodeExists('Unsorted.PDF'), 'Changing convention changed another row, moved a file or approved the job');
$resolved = moved($replanned);
check($resolved['counts']['moved']===1 && $renameSource->get($renamedFile)->getContent()===$pdf, 'Worker ignored the reviewed convention');
moved(advance(step($resolved,'undo',$renamedId)));
check($renameSource->nodeExists('metadata.opf') && $renameSource->get('Unsorted.PDF')->getContent()===$pdf, 'Restoring resolved review failed');
echo "saved_review_rule=existing_job,owner_scope,one_row,explicit_queue,worker,undo\n";

// A configured filename template can omit the year. With the explicit preset, missing values keep the reviewed name.
$withoutYear = $authorSource->newFile('NoYear.pdf', $pdf);
svc(LibraryScanner::class)->scan($uid, $authorRoot['id']);
$noYearId = catalogueId($uid, $withoutYear->getId());
$items->updateItem($uid, $noYearId, ['title'=>'Emma / A Novel', 'authors'=>['Jane Austen'], 'publicationDate'=>null], $items->findItem($uid,$noYearId)['metadataRevision']);
$savedPattern = svc(\OCA\Library\Service\InferenceFolderRuleStore::class);
$savedPattern->save($uid, ['version'=>1,'rootId'=>$ext['id'],'folderFileId'=>$authorHome->getId(),'rootFileId'=>$external->getId(),
    'folder'=>basename($authorPath),'recursive'=>true,'definition'=>['kind'=>'pattern','name'=>'Fixture filename','pattern'=>'%folders%/%title% -- %author%.pdf']]);
$missingYear = advance($jobs->preview($uid, fn()=>[$noYearId], $ext['id'], $authorPath, '', '', 'author-title-year'));
check($missingYear['rows'][0]['renameSkipped'] === 'year' && $missingYear['rows'][0]['target'] === $authorPath.'/NoYear.pdf', 'Missing year did not retain the filename');
step($missingYear, 'cancel');
$templated = advance($jobs->preview($uid, fn()=>[$noYearId], $ext['id'], $authorPath, '', 'initial', 'destination'));
$resolvedName = 'Emma - A Novel -- Jane Austen.pdf';
check($templated['rows'][0]['target'] === $authorPath.'/A/Austen, Jane/'.$resolvedName, 'Saved destination rule or filename sanitization failed: '.json_encode($templated));
moved($templated);
check($authorHome->get('A/Austen, Jane/'.$resolvedName)->getContent() === $pdf && !$authorSource->nodeExists('NoYear.pdf'), 'Cross-mount rename verification failed');
check($items->findItem($uid,$noYearId)['cachedPath'] === $authorPath.'/A/Austen, Jane/'.$resolvedName, 'Cross-mount rename lost catalogue identity');

// A saved name correction selects the exact linked books across shelves and uses each shelf's own convention.
svc(\OCA\Library\Service\AuthorStorageService::class)->advance($uid,500);
$directory = svc(\OCA\Library\Service\AuthorDirectoryService::class);
$janeId = (int)$items->findItem($uid,$noYearId)['canonicalAuthors'][0]['id'];
$jane = $directory->profile($uid,$janeId);
$selection = $directory->update($uid,$janeId,(int)$jane['revision'],['display_name'=>'Jane Bell','sort_name'=>'Bell, Jane']);
check(in_array($renamedId,$selection['ids'],true) && in_array($noYearId,$selection['ids'],true),'rename omitted linked book');
$savedPattern->save($uid,['version'=>1,'rootId'=>$authorRoot['id'],'folderFileId'=>$authorSource->getId(),'rootFileId'=>$authorSource->getId(),
    'folder'=>'','recursive'=>true,'definition'=>['kind'=>'pattern','name'=>'Filename only','pattern'=>'%folders%/%author% - %title%.pdf']]);
$refile = advance($jobs->authorChangePreview($uid,$selection['ids'],$selection['previous'],''));
$refiled = array_column($refile['rows'],null,'id');
check($refiled[$noYearId]['target'] === $authorPath.'/B/Bell, Jane/Emma - A Novel -- Jane Bell.pdf','initial and filename did not follow corrected author: '.json_encode($refile));
check($refiled[$renamedId]['target'] === $renamePath.'/Jane Bell - Pride and Prejudice.PDF','filename-only shelf convention failed: '.json_encode($refile));
$sameFolder = advance($jobs->authorChangePreview($uid, [$noYearId], [], '', true));
check($sameFolder['rows'][0]['target'] === $authorPath.'/A/Austen, Jane/Emma - A Novel -- Jane Bell.pdf', 'filename-only preview changed the folder');
step($sameFolder,'cancel');
$refile = step($refile,'exclude',$renamedId);
$completed = moved($refile);
check($completed['rows'] && $items->findItem($uid,$noYearId)['cachedPath'] === $refiled[$noYearId]['target'],'confirmed refile failed');
$already = advance($jobs->authorChangePreview($uid,[$noYearId],['Jane Austen'],''));
check(($already['counts']['already'] ?? 0) === 1,'unchanged refile should be reported separately');
$targetId = (int)$items->findItem($uid,$authorIds['Existing.pdf'])['canonicalAuthors'][0]['id'];
$assignments = svc(\OCA\Library\Service\AuthorAssignmentService::class);
$merge = $assignments->preview($uid,$janeId,$targetId,[]);
$operation = $assignments->apply($uid,$janeId,$targetId,[],$merge['token']);
$afterMerge = advance($jobs->authorChangePreview($uid,[],[],$operation['id']));
check(!in_array($authorIds['Existing.pdf'],array_column($afterMerge['rows'],'id'),true) && count($afterMerge['rows']) === count($selection['ids']),'merge refile included target-only assignments');
$ready = array_filter($afterMerge['rows'], static fn($row) => $row['status'] === 'ready');
check(count($ready) > 0, 'Expected at least one approved author move');
$queuedMove = step($afterMerge,'confirm');
$assignments->undo($uid,$operation['id']);
$finished = advance($queuedMove);
$finishedRows = array_column($finished['rows'], null, 'id');
foreach ($ready as $row) {
    check($finishedRows[$row['id']]['error'] === 'assignment_changed', 'Worker must reject an undone author assignment');
    check($items->findItem($uid,$row['id'])['cachedPath'] === $row['source'], 'Stale author move changed the file path');
}
$directory->update($uid,$janeId,(int)$directory->profile($uid,$janeId)['revision'],['display_name'=>$jane['display_name'],'sort_name'=>$jane['sort_name']]);
echo "author_change_refile=initial,filename_only,multiple_shelves,explicit_queue,already,merge_snapshot\n";

// Restore an interrupted native move from its receipt, with a name distinct from the original.
$source = $renameSource->get('Unsorted.PDF');
$localRenameFolder = $to->newFolder('Rename resume');
$d = $transfer->destination($uid, $out['id'], '/' . ltrim($home->getRelativePath($localRenameFolder->getPath()), '/'), '') + ['rename'=>'author-title-year'];
$plan = $transfer->plan($uid, $renamedId, $d);
$checkpoint = $plan;
try {
    $transfer->execute($uid, $renamedId, $d, $plan, static function ($next) use (&$checkpoint) {
        if (isset($next['parts']['book']['dest'])) throw new RuntimeException('rename interrupted');
        $checkpoint = $next;
    });
    throw new RuntimeException('Expected to interrupt the renamed file');
} catch (RuntimeException $error) { check($error->getMessage() === 'rename interrupted', 'Unexpected native rename failure: '.$error->getMessage()); }
$transfer->execute($uid, $renamedId, $d, $checkpoint, static fn()=>null);
check($localRenameFolder->get($renamedFile)->getId() === $source->getId() && $localRenameFolder->get($renamedFile)->getContent() === $pdf, 'Rename did not resume with the original identity');

// Two inputs producing the same reviewed filename are flagged before any file is moved.
foreach (['One.pdf','Two.pdf'] as $name) $authorSource->newFile($name, $pdf);
svc(LibraryScanner::class)->scan($uid, $authorRoot['id']);
$collisionIds = [];
foreach (['One.pdf','Two.pdf'] as $name) {
    $collisionIds[] = $duplicate = catalogueId($uid, $authorSource->get($name)->getId());
    $items->updateItem($uid, $duplicate, ['title'=>'Same name','authors'=>['Jane Austen'],'publicationDate'=>'1813'], $items->findItem($uid,$duplicate)['metadataRevision']);
}
$collision = advance($jobs->preview($uid, fn()=> $collisionIds, $out['id'], $out['path'], '', '', 'author-title-year'));
check($collision['counts'] === ['collision'=>2], 'The preview did not catch duplicate generated filenames');
echo "filing_rename=admission,status,original_opf_undo,stored_template,missing_year,cross_mount,checkpoint,collision\n";

// The filename approval binds the pre-write etag. Only this verified write can advance it.
$sync=svc(\OCA\Library\Service\FileSyncRuns::class);
$renameSource=$authorSource->newFolder('Combined changes');
$combinedBook=$renameSource->newFile('Unsorted.PDF',$pdf);
svc(LibraryScanner::class)->scan($uid,$authorRoot['id']);
$renamedId=catalogueId($uid,$combinedBook->getId());
$items->updateItem($uid,$renamedId,['title'=>'Previous','authors'=>['Jane Austen'],'publicationDate'=>'2020'],$items->findItem($uid,$renamedId)['metadataRevision']);
$inline=fn(array $draft,string $rule)=>$transfer->inlinePreview($uid,$renamedId,$draft,true,$rule);
$renameSource->newFile('metadata.opf','<package xmlns="http://www.idpf.org/2007/opf" version="2.0"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Fixture</dc:title></metadata><manifest/><spine/></package>');
foreach (['direct','saved','move','collision','external'] as $case) {
    $draft=['title'=>'Combined '.$case,'publicationDate'=>'2021'];
    $proposal=$inline($draft,$mode);
    check($proposal['state']==='ready','combined inline preview '.json_encode($proposal));
    $before=$items->findItem($uid,$renamedId);
    $items->updateItem($uid,$renamedId,$draft,$before['metadataRevision']);
    $after=$items->findItem($uid,$renamedId);
    $run=bin2hex(random_bytes(16));
    $sync->queueOrganisation($uid,$run,$renamedId,$before,$after,'title');
    if ($case === 'saved') {
        $service=svc(\OCA\Library\Service\SavedBookFiling::class);
        $offer=$service->offer($uid,$before,$after,$run);
        for ($i=0;$i<4;$i++) $sync->advance($uid,$run);
        check($renameSource->nodeExists('Unsorted.PDF'),'Saving the metadata ran a move');
        $savedPreview=$service->preview($uid,$renamedId,$offer['token'],$mode);
        $done=$service->refile($uid,$renamedId,$offer['token'],$mode,$savedPreview['approval']);
        check($done['counts']===['moved'=>1], 'Refile now rejected the completed file write: '.json_encode($done));
        moved(advance(step($done,'undo',$renamedId)));
        continue;
    }
    if ($case === 'direct') {
        $done=$jobs->queueInline($uid,$renamedId,[],true,$mode,$proposal['approval'],$run,immediate:true);
        check($done['counts']===['moved'=>1] && $renameSource->nodeExists(basename($proposal['target'])), 'Direct refile did not finish in the save request');
        check($sync->detail($uid,$run,1)['counts']===['applied'=>1], 'Direct refile skipped the metadata write');
        moved(advance(step($done,'undo',$renamedId)));
        continue;
    }
    $job=$jobs->queueInline($uid,$renamedId,[],true,$mode,$proposal['approval'],$run);
    check($job['status']==='moving','move queued before write');
    $jobs->background();
    check($renameSource->nodeExists('Unsorted.PDF'),'filing waits for exact write');
    for ($i=0;$i<4;$i++) $sync->advance($uid,$run);
    $result=$sync->detail($uid,$run,1);
    check($result['counts']===['applied'=>1],'combined write '.json_encode($result));
    if ($case==='collision') $blocker=$renameSource->newFile(basename($proposal['target']),'Occupied');
    if ($case==='external') $renameSource->get('Unsorted.PDF')->putContent($pdf);
    $done=advance($job);
    if ($case==='move') {
        check($done['counts']===['moved'=>1],'move after write '.json_encode($done));
        moved(advance(step($done,'undo',$renamedId)));
    } else {
        check(($done['counts']['attention'] ?? 0)===1,'changed or occupied filing target retained '.json_encode($done));
        $attention=$sync->detail($uid,$run,1,'attention');
        check($attention['counts']===['applied'=>1] && $attention['filing']['status']==='attention'
            && $attention['exceptions']===1 && array_column($attention['rows'],'item')===[$renamedId],
            'filing exception remains actionable independently of the verified write');
        if ($case==='collision') { check($blocker->getContent()==='Occupied','collision preserved');$blocker->delete(); }
    }
}
echo "combined_filing=wait,verified_write,move,undo,collision,external_change\n";

// Exercise the assigned convention on the same pair of independently writable storage mounts.
$ruleStore=svc(\OCA\Library\Service\FilingConventions::class);
$convention=$ruleStore->save(0,0,'Cross-mount fixture',['folder'=>'Convention/%language%','filename'=>'%title%','missing'=>'fallback','fallback'=>'und']);
$ruleStore->assign((int)$ext['id'],0,$convention,1);
$crossFolder=$folder->newFolder('ConventionSource');
$crossRoot=svc(RootService::class)->saveRoot($uid,$home->getRelativePath($crossFolder->getPath()));
$crossBook=$crossFolder->newFile('source.pdf',$pdf);
$sidecar='<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Cross fixture</dc:title><dc:language>en</dc:language></metadata></package>';
$crossFolder->newFile('source.opf',$sidecar);
svc(LibraryScanner::class)->scan($uid,(int)$crossRoot['id']);
$crossId=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.file_id=? AND i.user_id=?',[$crossBook->getId(),$uid])->fetchOne();
$before=$items->findItem($uid,$crossId);
$items->updateItem($uid,$crossId,['title'=>'Mapped book','language'=>'en'],$before['metadataRevision']);
$dest=svc(FilingTransfer::class)->browse($uid,(int)$ext['id'],$ext['path']);
$job=$jobs->preview($uid,fn()=>[$crossId],(int)$ext['id'],$ext['path'],'','','',$dest['convention']['stamp']);
$partial=interruptSourceCleanup($crossBook,fn()=>advance($job));
check(($partial['counts']['cleanup'] ?? 0)===1,'assigned cross-mount operation retains its cleanup checkpoint');
check($crossFolder->nodeExists('source.pdf') && $external->nodeExists('Convention/en/Mapped book.pdf'),'both copies survive an interrupted cleanup');
$done=advance(step($partial,'retry'));
check(($done['counts']['moved'] ?? 0)===1,'convention cross-mount move: '.json_encode($done['rows']));
check($external->get('Convention/en/Mapped book.pdf')->getContent()===$pdf && $external->get('Convention/en/Mapped book.opf')->getContent()===$sidecar,'convention keeps both verified files');
check($items->findItem($uid,$crossId)['cachedPath']===$ext['path'].'/Convention/en/Mapped book.pdf','catalogue identity after assigned cross-mount move');
$ruleStore->assign((int)$ext['id'],1,0,0);
$ruleStore->remove($convention,1);
echo "convention_cross_mount=verified_book_and_companion\n";
