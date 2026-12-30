<?php
declare(strict_types=1);
use OCP\{Server,IDBConnection,IUserManager,IUserSession};
use OCP\Files\IRootFolder;
use OCA\Library\Service\{ManagedShelfSync,ManagedShelfEvents,ItemService,RootService,LibraryScanner};
use OCA\Library\Metadata\PublicationMetadataService;
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('Disposable instance required');
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e."\n");exit(1);});
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
if (($argv[1] ?? '')==='hold-staging') {
    $source=Server::get(\OCP\ITempManager::class)->getTemporaryFile('.reservation');
    try {
        $release=Server::get(\OCA\Library\Service\SyncStaging::class)->reserve($source,1024,true);
        echo "reserved\n"; flush();
        stream_set_timeout(STDIN,20); fgets(STDIN);
    } finally { if (isset($release)) $release(); if (is_file($source)) unlink($source); }
    exit;
}
function epub(string $title,string $pub='',string $extra='',int $padding=0): string {
    $opf='<package version="2.0" xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>'.$title.'</dc:title><dc:language>en</dc:language>'.($pub===''?'':'<dc:publisher>'.$pub.'</dc:publisher>').'<dc:subject>One</dc:subject><meta name="fixture:opaque" content="preserve"/>'.$extra.'</metadata><manifest/><spine/></package>';
    $tmp=tempnam(sys_get_temp_dir(),'shelf'); $z=new ZipArchive(); $z->open($tmp,ZipArchive::OVERWRITE);
    if ($padding > 0) $z->setArchiveComment(str_repeat('x',$padding));
    $z->addFromString('mimetype','application/epub+zip');
    $z->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf"/></rootfiles></container>');
    $z->addFromString('package.opf',$opf);$z->close();$bytes=file_get_contents($tmp);unlink($tmp);return $bytes;
}
function paper(string $xmpTitle=''): string {
    $packet='<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:dc="http://purl.org/dc/elements/1.1/"><rdf:Description rdf:about=""><dc:title><rdf:Alt><rdf:li xml:lang="x-default">'.$xmpTitle.'</rdf:li></rdf:Alt></dc:title></rdf:Description></rdf:RDF>';
    $objects=['<< /Type /Catalog /Pages 2 0 R '.($xmpTitle!=='' ? '/Metadata 5 0 R':'').' >>','<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 150 200] /Resources << >> >>','<< /Title (Paper) /EBX_PUBLISHER (Original) >>'];
    if ($xmpTitle!=='') $objects[]="<< /Type /Metadata /Subtype /XML /Length ".strlen($packet)." >>\nstream\n".$packet."\nendstream";
    $pdf="%PDF-1.6\n";$offsets=[];
    foreach ($objects as $i=>$obj) { $offsets[]=strlen($pdf); $pdf.=($i+1)." 0 obj\n".$obj."\nendobj\n"; }
    $xref=strlen($pdf);$size=count($objects)+1;
    $pdf.="xref\n0 $size\n0000000000 65535 f \n";
    foreach ($offsets as $off) $pdf.=sprintf("%010d 00000 n \n",$off);
    return $pdf."trailer\n<< /Size $size /Root 1 0 R /Info 4 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
if (($argv[1] ?? '')==='verified-external') {
    $uid=getenv('LIBRARY_FIXTURE_USER');
    $suffix=$argv[2] ?? '';
    if (!preg_match('/^[a-f0-9]{6}$/D',$suffix)) throw new RuntimeException('fixture suffix required');
    Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
    $folder=Server::get(IRootFolder::class)->getUserFolder($uid)->get('SyncMount-'.$suffix);
    $file=$folder->newFile('sample.pdf',paper('Start'));
    $roots=Server::get(RootService::class);
    $root=(int)$roots->saveRoot($uid,'/SyncMount-'.$suffix)['id'];
    $scan=Server::get(LibraryScanner::class);
    $disk=Server::get(\OCA\Library\Service\DirectDiskScan::class);
    $disk->configure($root,true,Server::get(\OCP\Lock\ILockingProvider::class));
    $scan->scan($uid,$root);
    $db=Server::get(IDBConnection::class);
    $item=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?',[$uid,$root])->fetchOne();
    $items=Server::get(ItemService::class);$runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
    $items->updateItem($uid,$item,['publisher'=>'New publisher']);
    $run=$runs->compareEdited($uid,[],[$item],true);
    for ($i=0;$i<4;$i++) $runs->advance($uid,$run);
    $runs->command($uid,$run,'approve');
    for ($i=0;$i<3;$i++) $runs->advance($uid,$run);
    check(isset($runs->detail($uid,$run,1)['counts']['applied']),'external PDF write verified');
    $journal=Server::get(\OCA\Library\Service\ScanChangeJournal::class);
    $journal->recordNodePath($file->getPath(),false,$file->getMimetype());
    check($scan->scanIncremental($uid,null,'',$root)['metadataExtractions']===0,'external Local notification consumed without extraction');
    $journal->recordNodePath($file->getPath(),false,$file->getMimetype());
    check($scan->scan($uid,$root)['metadataExtractions']===0,'external Local full scan reuses committed verification');
    file_put_contents('/tmp/library-managed-external-'.$suffix.'/sample.pdf',paper('Independent'));
    check($scan->scanIncremental($uid,null,'',$root)['metadataExtractions']===1,'immediate independent direct-disk edit wins over a delayed write notification');
    $disk->configure($root,false,Server::get(\OCP\Lock\ILockingProvider::class));
    exit;
}
if (($argv[1] ?? '')==='mount-incident') {
    [$script,$mode,$phase,$suffix,$count]=$argv;
    if (!preg_match('/^[a-f0-9]{6}$/D',$suffix) || (int)$count<1 || (int)$count>800) throw new RuntimeException('invalid fixture');
    $uid=getenv('LIBRARY_FIXTURE_USER');
    $user=Server::get(IUserManager::class)->get($uid) ?? throw new RuntimeException('fixture user missing');
    Server::get(IUserSession::class)->setUser($user);
    $home=Server::get(IRootFolder::class)->getUserFolder($uid);
    $folder=$home->get('SyncMount-'.$suffix);
    $sync=Server::get(ManagedShelfSync::class);
    $db=Server::get(IDBConnection::class);
    if ($phase==='setup') {
        for ($i=0;$i<(int)$count;$i++) $folder->newFile("book-$i.epub",epub("Book $i",'Original'));
        $root=Server::get(RootService::class)->saveRoot($uid,'/SyncMount-'.$suffix)['id'];
        $sync->configure($uid,$root,'export','keep');
        Server::get(LibraryScanner::class)->scan($uid,$root);
        while ($sync->discover($uid,$root,512)) {}
    }
    $root=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_roots WHERE user_id=? AND path=?',[$uid,'/SyncMount-'.$suffix])->fetchOne();
    $ids=$db->executeQuery('SELECT item_id FROM *PREFIX*library_shelf_sync WHERE user_id=? AND root_id=?',[$uid,$root])->fetchFirstColumn();
    check(count($ids)===(int)$count,'all fixture books discovered');
    $items=Server::get(ItemService::class);
    $access=Server::get(\OCA\Library\Service\ShelfMountAccess::class);
    if ($phase==='setup') {
        foreach ($ids as $id) {
            $sync->process($uid,(int)$id);
            $items->updateItem($uid,(int)$id,['publisher'=>'After recovery']);
        }
    } elseif ($phase==='blocked') {
        foreach ($ids as $id) $sync->process($uid,(int)$id);
        $page=$sync->status($uid,$root);
        check($page['attentionCounts']['mount']===(int)$count && !$page['books'],'one mount incident replaces individual book prompts');
        check(array_sum(array_column($page['counts'],'writes'))===0,'zero book writes while read-only');
        $db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET due_at=1 WHERE user_id=? AND root_id=?",[$uid,$root]);
        $access->probe($uid,$root,true);
        check((int)$db->executeQuery('SELECT MIN(due_at) FROM *PREFIX*library_shelf_sync WHERE user_id=? AND root_id=?',[$uid,$root])->fetchOne()>time(),'one unsuccessful probe defers the whole group');
    } elseif ($phase==='recovered') {
        $access->probe($uid,$root);
        $pending=$db->executeQuery("SELECT COUNT(*) FROM *PREFIX*library_shelf_sync WHERE user_id=? AND root_id=? AND status='pending' AND due_at=0",[$uid,$root])->fetchOne();
        check((int)$pending===(int)$count,'all affected books resume after write access returns');
        foreach ($ids as $id) $sync->process($uid,(int)$id);
        $reader=Server::get(PublicationMetadataService::class);
        foreach ($folder->getDirectoryListing() as $book) {
            if ($reader->extract($book)['publisher']!=='After recovery') throw new RuntimeException('recovery lost a catalogue edit');
        }
        check(!$sync->status($uid,$root)['attentionCounts']['mount'],'all embedded publishers verified after reopening the mount');
    } else throw new RuntimeException('unknown fixture phase');
    exit;
}
if (($argv[1] ?? '')==='external') {
    // Requires a read-only local Nextcloud mount /SyncMount on a disposable instance.
    $uid=getenv('LIBRARY_FIXTURE_USER');
    $user=Server::get(IUserManager::class)->get($uid);
    if (!$user) throw new RuntimeException('fixture user missing');
    Server::get(IUserSession::class)->setUser($user);
    $suffix=$argv[2] ?? '';
    if (!preg_match('/^[a-f0-9]{6}$/D',$suffix)) throw new RuntimeException('fixture suffix required');
    $local='/tmp/library-managed-external-'.$suffix;
    if (!is_dir($local) || file_exists($local.'/sample.epub') || file_exists($local.'-offline')) throw new RuntimeException('fresh fixture required');
    $original=epub('External original');
    file_put_contents($local.'/sample.epub',$original);
    $root=Server::get(RootService::class)->saveRoot($uid,'/SyncMount-'.$suffix)['id'];
    $scan=Server::get(LibraryScanner::class);
    $scan->scan($uid,$root);
    $db=Server::get(IDBConnection::class);
    $id=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND i.user_id=?',[$root,$uid])->fetchOne();
    check($id>0,'external book indexed');
    $svc=Server::get(ManagedShelfSync::class);
    $disk=Server::get(\OCA\Library\Service\DirectDiskScan::class);
    $ctrl=Server::get(\OCA\Library\Controller\ShelfSyncController::class);
    check(Server::get(\OCP\IGroupManager::class)->isAdmin($uid),'fixture administrator');
    $ctrl->update($root,'disk-configure',choice:'enabled');
    check(in_array($root,$disk->rootIds(),true),'shelf setting enables disk refresh');
    $ctrl->update($root,'disk-scan');
    $job=Server::get(\OCA\Library\Service\ScanJobService::class)->latestJob($uid);
    check($job['scopeType']==='folder' && (int)$job['rootId']===$root,'scan now queues the selected local shelf');
    $scan->scan($uid,$root);
    check($disk->lastRefresh($root)>0,'successful disk refresh recorded');
    $ctrl->update($root,'disk-configure');
    check(!in_array($root,$disk->rootIds(),true),'shelf setting disables disk refresh');
    check(!$svc->status($uid,$root)['writable'],'Nextcloud read-only mount detected');
    try { $svc->configure($uid,$root,'two-way','keep'); throw new RuntimeException('allowed write policy'); } catch (DomainException) {}
    $store=Server::get(\OCA\Library\Service\FilingConventions::class);
    $rule=$store->save(0,0,'Read-only fixture '.$suffix,['filename'=>'%title%']);
    $store->assign($root,0,$rule,1);
    try { $svc->applyConvention($uid,$root,bin2hex(random_bytes(16)),1); throw new RuntimeException('read-only rollout allowed'); } catch (DomainException) {}
    $svc->configure($uid,$root,'import','keep');$svc->discover($uid,$root);$svc->process($uid,$id);
    $items=Server::get(ItemService::class);
    $items->updateItem($uid,$id,['publisher'=>'Private catalogue value']);
    $svc->process($uid,$id);
    check(file_get_contents($local.'/sample.epub')===$original,'catalogue correction leaves read-only source untouched');
    rename($local,$local.'-offline');
    try {
        $svc->process($uid,$id);
        $failure=$svc->status($uid,$root,'attention')['books'][0] ?? [];
        check(!empty($failure['error']) && $failure['last_ok']>0,'mount outage leaves a dated exception');
    } finally { rename($local.'-offline',$local); }
    $start=hrtime(true);
    file_put_contents($local.'/sample.epub',epub('New external title after reconnect'));
    $svc->process($uid,$id);
    check($items->findItem($uid,$id)['title']==='New external title after reconnect','disk edit imports on reconciliation without a file event');
    echo 'reconciliation_ms='.round((hrtime(true)-$start)/1e6,2)."\n";
    $other=Server::get(IUserManager::class)->createUser('recipient-'.bin2hex(random_bytes(5)),bin2hex(random_bytes(16)));
    Server::get(IUserSession::class)->setUser($other);
    try { $svc->status($other->getUID(),$root); throw new RuntimeException('disclosed owner queue'); } catch (OutOfBoundsException) {}
    try { $svc->decide($other->getUID(),$root,$id,'','retry',''); throw new RuntimeException('allowed foreign resolution'); } catch (OutOfBoundsException) {}
    check($ctrl->update($root,'disk-configure',choice:'enabled')->getStatus()===403,'direct disk configuration restricted to administrators');
    check($ctrl->update($root,'disk-scan')->getStatus()===404,'other accounts cannot queue a shelf disk scan');
    check($items->findItem($other->getUID(),$id)===null,'another account cannot read owner details or control the owner queue');
    exit;
}
if (($argv[1] ?? '')==='browser') {
    $uid=getenv('LIBRARY_FIXTURE_USER');
    if ($argv[2]==='moved-books') {
        // This scenario needs a complete inventory without unrelated malformed/offline test shelves.
        $uid='relink-'.bin2hex(random_bytes(6));
        $password=getenv('LIBRARY_FIXTURE_PASSWORD');
        if (!$password) throw new RuntimeException('fixture password missing');
        $user=Server::get(IUserManager::class)->createUser($uid,$password);
    } else $user=Server::get(IUserManager::class)->get($uid);
    if (!$user) throw new RuntimeException('fixture user missing');
    Server::get(IUserSession::class)->setUser($user);
    $svc=Server::get(ManagedShelfSync::class);
    $roots=Server::get(RootService::class);$items=Server::get(ItemService::class);
    $home=Server::get(IRootFolder::class)->getUserFolder($uid);
    if ($argv[2]==='moved-books') {
        $path='Batch-'.bin2hex(random_bytes(6));
        $folder=$home->newFolder($path);
        $root=$roots->saveRoot($uid,'/'.$path)['id'];
        $svc->configure($uid,$root,'export','keep');
        $scanner=Server::get(LibraryScanner::class);
        $db=Server::get(IDBConnection::class);
        $nodes=[]; $content=[];
        foreach (['short','longer'] as $name) {
            // Relinking deliberately rejects any same-sized candidate without verified evidence.
            // Isolate this pair from other browser projects sharing the disposable account.
            do {
                $length = $name === 'short' ? random_int(2048,4095) : random_int(8192,12287);
                $content[$name] = epub($name.' '.$path,'Fixture publisher','',$length);
                $size = strlen($content[$name]);
            } while ($db->executeQuery('SELECT 1 FROM *PREFIX*library_files WHERE user_id=? AND size=? LIMIT 1',[$uid,$size])->fetchOne());
            $nodes[$name]=$folder->newFile($name.'.epub',$content[$name]);
        }
        $index=static function() use ($scanner,$uid,$root,$svc,$db):void {
            $scanner->scan($uid,$root); $svc->discover($uid,$root);
            foreach ($db->executeQuery("SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=? AND f.scan_status='indexed'",[$uid,$root])->fetchFirstColumn() as $id) $svc->process($uid,(int)$id);
        };
        $index();
        $bookIds=$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?',[$uid,$root])->fetchFirstColumn();
        foreach ($bookIds as $id) $items->updateItem($uid,(int)$id,['publisher'=>'Pending correction']);
        foreach ($nodes as $old) $old->delete();
        $scanner->scan($uid);
        foreach ($bookIds as $id) $svc->process($uid,(int)$id);
        // Replacements arrive after complete discovery confirmed absence. An owner can explicitly
        // relink the pending books from a scoped inventory before the next complete discovery.
        foreach ($content as $name=>$bytes) $folder->newFile('moved-'.$name.'.epub',$bytes);
        $index();
        $missing=array_filter($svc->status($uid,$root,'all')['books'],static fn($book)=>$book['locate']);
        if (count($missing)!==2) throw new RuntimeException('Expected two outstanding writes with confirmed missing sources');
        echo json_encode(['root'=>$root,'owner'=>$uid]); exit;
    }
    if ($argv[2] === 'review-queue') {
        $path = 'Review-' . bin2hex(random_bytes(5));
        $folder = $home->newFolder($path);
        $root = $roots->saveRoot($uid, '/'.$path)['id'];
        $timestamp = '2011-10-08T22:00:00+00:00';
        for ($i = 1; $i <= 10; ++$i) {
            $folder->newFile("book-$i.epub", epub("Review book $i", '', "<dc:date>$timestamp</dc:date>"));
        }
        Server::get(LibraryScanner::class)->scan($uid, $root);
        $db = Server::get(IDBConnection::class);
        $ids = array_map('intval', $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND i.user_id=? ORDER BY i.id',
            [$root, $uid])->fetchFirstColumn());
        foreach (array_slice($ids, 0, 8) as $id) $items->updateItem($uid, $id, ['publicationDate' => '2011-10-09']);
        $items->updateItem($uid, $ids[9], ['title' => 'Catalogue title still needs review']);
        $svc->configure($uid, $root, 'two-way', 'keep');
        $svc->discover($uid, $root);
        foreach ($ids as $id) $svc->process($uid, $id);
        if (($argv[3] ?? '') !== 'before-upgrade') {
            $books = array_column($svc->status($uid, $root, 'all')['books'], null, 'item_id');
            if ($books[$ids[0]]['fields']['publicationDate']['file'] !== [$timestamp]
                || $books[$ids[0]]['fields']['publicationDate']['catalogue'] !== ['2011-10-09']
                || $books[$ids[8]]['status'] !== 'synced' || $books[$ids[8]]['fields'] !== []
                || array_keys($books[$ids[9]]['fields']) !== ['title']) {
                throw new RuntimeException('Same-day publication dates should agree while a different day and a different title still require review');
            }
        }
        echo json_encode(['root' => $root, 'dateOnly' => $ids[8], 'dateAndTitle' => $ids[9], 'differentDate' => $ids[0]], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($argv[2]==='create') {
        $path='Managed-'.bin2hex(random_bytes(5));
        $folder=$home->newFolder($path);
        $folder->newFile('source.epub',epub('File title'));
        $root=$roots->saveRoot($uid,'/'.$path)['id'];
        Server::get(LibraryScanner::class)->scan($uid,$root);
        $db=Server::get(IDBConnection::class);
        $id=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?',[$uid,$root])->fetchOne();
        $items->updateItem($uid,$id,['title'=>'Catalogue title']);
        echo json_encode(['root'=>$root,'id'=>$id]);
    } else {
        $root=(int)$argv[3];$id=(int)$argv[4];$p=$roots->findRoot($uid,$root);
        if (!$p || !preg_match('~^/Managed-[a-f0-9]{10}$~D',$p['path'])) throw new RuntimeException('fixture scope');
        $item=$items->findItem($uid,$id);
        if (!str_starts_with($item['cachedPath'],$p['path'].'/')) throw new RuntimeException('book scope');
        if ($argv[2]==='move') {
            $home->get(ltrim($item['cachedPath'],'/'))->move($home->getPath().$p['path'].'/custom.epub');
            Server::get(LibraryScanner::class)->scan($uid,$root);
        }
        $svc->discover($uid,$root);$svc->process($uid,$id);
    }
    exit;
}
$uid='managed-'.bin2hex(random_bytes(5));
$user=Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(16)));
Server::get(IUserSession::class)->setUser($user);
$db=Server::get(IDBConnection::class);$sync=Server::get(ManagedShelfSync::class);
$items=Server::get(ItemService::class);$roots=Server::get(RootService::class);$scanner=Server::get(LibraryScanner::class);
$metadata=Server::get(PublicationMetadataService::class);
$home=Server::get(IRootFolder::class)->getUserFolder($uid);$folder=$home->newFolder('Books');
$file=$folder->newFile('book.epub',epub('Start','Original'));
$root=$roots->saveRoot($uid,'/Books')['id'];
// Historical fixtures exercise the sidecar-era reader, writer and upgrade contracts.
if (in_array($argv[1] ?? '', ['', 'migrate-provenance','migrate-opf','migrate-interrupted','migrate-baselines','migrate-paired-baselines','migrate-conflict','migrate-missing','directions','review-formatting'],true)) {
    $db->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root]);
}

$scan=fn()=>$scanner->scan($uid,$root);
$scan();
$id=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne();
$item=fn()=>$items->findItem($uid,$id);
$read=fn()=>$metadata->extract($folder->get('book.epub'));
$row=fn()=>$sync->status($uid,$root,'all')['books'][0];
$process=fn()=>$sync->process($uid,$id);
$edit=fn($v)=>$items->updateItem($uid,$id,$v,$item()['metadataRevision']);
if (($argv[1] ?? '')==='working-only') {
    $config=Server::get(\OCP\IConfig::class);
    $prior=$config->getAppValue('library','working_data_only','0');
    try {
        $config->setAppValue('library','working_data_only','1');
        $config->setUserValue($uid,'library','sync_manual_edits','1');
        check(!ManagedShelfEvents::eligibleEdits($db,$uid,$id),'changing the old personal preference cannot enable a new shelf');
        $db->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy',shelf_edit_write=1 WHERE user_id=? AND id=?",[$uid,$root]);
        $config->setUserValue($uid,'library','sync_manual_edits','0');
        check(ManagedShelfEvents::eligibleEdits($db,$uid,$id),'compatibility write permission belongs to this shelf');
        $sync->configure($uid,$root,'export','keep');
        $sync->discover($uid,$root);
        $process();
        $edit(['publisher'=>'First publisher']); $process();
        $edit(['publisher'=>'Second publisher']); $process();
        check($read()['publisher']==='Second publisher','normal shelf edits reach the publication');
        $history=$db->executeQuery('SELECT kind,payload FROM *PREFIX*library_change_history WHERE user_id=? AND item_id=?',[$uid,$id])->fetchAllAssociative();
        check(count($history)===1 && $history[0]['kind']==='sync_state' && !str_contains($history[0]['payload'],'First publisher'),'one current record replaces the undo timeline');
        check(Server::get(\OCA\Library\Service\ChangeHistoryService::class)->page($uid,$id)['rows']===[],'current sync state is private to the worker');
        check(!(int)$db->executeQuery('SELECT SUM(retained_bytes) FROM *PREFIX*library_writeback_jobs WHERE user_id=?',[$uid])->fetchOne(),'verified writes leave zero recovery bytes');
        \OCA\Library\Service\OperationRetention::finishReviews($db);
        $emptyReceipt=bin2hex(random_bytes(16));
        $db->executeStatement('INSERT INTO *PREFIX*library_writeback_jobs (id,user_id,item_id,status,payload,created_at,expires_at,retained_bytes,sync_run_id) VALUES (?,?,?,?,?,?,?,?,?)',
            [$emptyReceipt,$uid,$id,'applied','{"releaseVerified":true}',time(),time()+604800,0,null]);
        Server::get(\OCA\Library\Service\WriteBackService::class)->expire($uid);
        check(!$db->executeQuery('SELECT id FROM *PREFIX*library_writeback_jobs WHERE id=?',[$emptyReceipt])->fetchOne(),'old verified receipts clear without waiting for the former undo window');
        $writer=Server::get(\OCA\Library\Service\WriteBackService::class);
        $run=bin2hex(random_bytes(16));
        $receipts=[bin2hex(random_bytes(16)),bin2hex(random_bytes(16))];
        $original=tempnam(sys_get_temp_dir(),'obsolete-preview');
        $candidate=tempnam(sys_get_temp_dir(),'obsolete-preview');
        try {
            file_put_contents($original,'original');file_put_contents($candidate,'candidate');
            foreach ($receipts as $receipt) {
                $writer->retainSync($uid,$id,$receipt,['managed'=>true,'operation'=>'update_metadata','syncRun'=>$run,'limit'=>1024],$original,$candidate,4096);
            }
        } finally { unlink($original);unlink($candidate); }
        $intent=json_encode(['intent'=>['run'=>$run],'keep'=>'unrelated evidence'],JSON_THROW_ON_ERROR);
        $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=? WHERE user_id=? AND item_id=?',[$intent,$uid,$id]);
        check($writer->expire($uid)===0,'the current shelf keeps both staged destinations');
        $db->executeStatement("UPDATE *PREFIX*library_writeback_jobs SET status='writing' WHERE id=?",[$receipts[1]]);
        $db->executeStatement('UPDATE *PREFIX*library_roots SET sync_epoch=sync_epoch+1 WHERE id=?',[$root]);
        check($writer->expire($uid)===0,'an interrupted installation protects its entire group across a policy change');
        $db->executeStatement("UPDATE *PREFIX*library_writeback_jobs SET status='preview' WHERE id=?",[$receipts[1]]);
        $sourceHash=hash('sha256',$file->getContent());
        check($writer->expire($uid)===2 && $writer->expire($uid)===0,'ordinary maintenance discards obsolete previews exactly once');
        $store=Server::get(\OCP\Files\AppData\IAppDataFactory::class)->get('library')->getFolder('writeback-'.hash('sha256',$uid));
        foreach ($receipts as $receipt) {
            check(!$store->fileExists($receipt.'-original.epub') && !$store->fileExists($receipt.'-candidate.epub'),'both staged files are removed');
        }
        $after=$db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$id])->fetchOne();
        check(json_decode($after,true)===['keep'=>'unrelated evidence'] && hash('sha256',$file->getContent())===$sourceHash,'the obsolete intent is cleared and the publication is untouched');
    } finally { $config->setAppValue('library','working_data_only',$prior); }
    exit;
}
if (($argv[1] ?? '')==='catchup-outcomes') {
    $runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
    $finish=function(string $run) use ($runs,$uid):array {
        for ($i=0;$i<18;$i++) {
            $runs->advance($uid,$run);
            $result=$runs->detail($uid,$run,1);
            if (in_array($result['phase'],['review','complete'],true)) return $result;
        }
        throw new RuntimeException('Run did not reach review or completion');
    };
    $edit(['publisher'=>'','genre'=>'History','subtitle'=>'An edition']);
    $db->executeStatement('UPDATE *PREFIX*library_items SET protected_fields_json=? WHERE id=?',[json_encode(['publisher','genre','subtitle','publicationType']),$id]);
    $controller=Server::get(\OCA\Library\Controller\PageController::class);
    $run=$controller->fileSync('compareEdited',selection:['ids'=>[$id],'catalogueWins'=>true])->getData()['id'];
    $preview=$finish($run);
    check(($preview['counts']['ready'] ?? 0)===1 && $preview['catalogueWins'],'intentional clear and replacement are ready with one-way authority');
    $runs->command($uid,$run,'approve');
    $done=$finish($run);
    check($done['outcomes']===['partial_applied'=>1] && $done['rows'][0]['unsupportedFields']===['publicationType'],'partially written fields are reported separately');
    $observed=$read();
    check(($observed['publisher'] ?? '')==='' && ($observed['subtitle'] ?? '')==='An edition','existing publisher cleared and subtitle written');
    check(($scan()['metadataExtractions'] ?? -1)===0 && ($scan()['metadataExtractions'] ?? -1)===0,'replayed verified revisions skip extraction');
    $repeat=$runs->compareEdited($uid,[],[$id],true);
    check($finish($repeat)['outcomes']===['partial_unchanged'=>1],'repeat compares embedded genre and subtitle with no second write');
    $groupPdf=$folder->newFile('blocked.pdf',paper()."\n% /ByteRange fixture\n");
    $other=$folder->newFile('other.pdf',paper());
    $scan();
    $pdfId=function($node) use ($db,$uid):int {
        return (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.file_id=?',[$uid,$node->getId()])->fetchOne();
    };
    $blocked=$pdfId($groupPdf);$otherId=$pdfId($other);
    foreach ([$blocked,$otherId] as $book) $items->updateItem($uid,$book,['publisher'=>'Current']);
    $run=$runs->compareEdited($uid,[],[$blocked,$otherId],true);
    $finish($run);
    $groups=$controller->fileSync('outcomes',$run)->getData();
    check($groups['groups'][0]['reason']==='pdf_signature' && $groups['groups'][0]['count']===1,'PDF signature group has one selected member');
    check($groups['io']['compared']===1 && $groups['io']['sourceBytes']>0 && $groups['io']['stagedBytes']===0,'local PDF comparison uses the read-only descriptor without staging');
    $retry=$controller->fileSync('compareGroup',$run,['reason'=>'pdf_signature'])->getData()['id'];
    check(array_column($finish($retry)['rows'],'item')===[$blocked],'retry refreezes only the selected failure group');
    $db->executeStatement('UPDATE *PREFIX*library_items SET protected_fields_json=NULL WHERE id=?',[$otherId]);
    $items->updateItem($uid,$otherId,['publisher'=>'Legacy correction']);
    $legacy=$runs->compareEdited($uid,[],[$otherId],true);
    $held=$finish($legacy);
    check($held['rows'][0]['knownEdits']===['publisher'] && isset($held['counts']['fields_needed']),'a new edit on a legacy record preserves both known fields and older unknown history');
    $runs->chooseFields($uid,$legacy,['item'=>'unknownGroup','fields'=>['description']]);
    $fresh=$finish($legacy);
    check(isset($fresh['counts']['ready']) && $fresh['rows'][0]['values']['publisher']===['Legacy correction'],'group choice keeps later known edits');
    $other->putContent(paper('External change'));
    $runs->command($uid,$legacy,'approve');
    check(isset($finish($legacy)['counts']['changed']),'an external edit after the comparison survives approval');
    check(($scan()['metadataExtractions'] ?? 0)>0,'independent external revisions still reach the scanner');
    exit;
}
if (($argv[1] ?? '')==='verified-recovery') {
    $runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
    $writer=Server::get(\OCA\Library\Service\WriteBackService::class);
    $config=Server::get(\OCP\IConfig::class);
    $oldBudget=$config->getAppValue('library','file_sync_backup_bytes','');
    try {
        $config->setAppValue('library','file_sync_backup_bytes',(string)(3*$file->getSize()+1000));
        foreach (['First catch-up','Second catch-up'] as $publisher) {
            $edit(['publisher'=>$publisher]);
            $run=$runs->compareEdited($uid,[],[$id]);
            for ($n=0;$n<4;$n++) $runs->advance($uid,$run);
            $runs->command($uid,$run,'approve',[$id.':epub']);
            // Simulate process exit after bytes verify, before the run commits its book checkpoint.
            $plan=json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND item_id=?',[$run,$id])->fetchOne(),true,flags:JSON_THROW_ON_ERROR);
            Server::get(\OCA\Library\Service\FileSyncDocuments::class)->execute($uid,$run,$id,$plan,false);
            $job=$db->executeQuery('SELECT id,retained_bytes FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND sync_run_id=?',[$uid,$run])->fetchAssociative();
            $db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET expires_at=? WHERE id=?',[time()-2,$job['id']]);
            $writer->expire($uid);
            check($job['retained_bytes']>0 && $writer->backup($uid,$job['id'])->getSize()>0,'interrupted acknowledgement keeps the original beyond expiry');
            if ($publisher==='Second catch-up') {
                $receipt=$writer->syncReceipt($uid,$job['id']);
                $pending=$receipt['data'];$pending['reconciliationPending']=true;
                $db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET payload=? WHERE id=?',[json_encode($pending,JSON_THROW_ON_ERROR),$job['id']]);
            }
            if ($publisher==='First catch-up') {
                $db->insertIfNotExist('*PREFIX*library_shelf_sync',['user_id'=>$uid,'item_id'=>$id,'root_id'=>$root,'epoch'=>0],['item_id']);
                $setIntent=function(string $owner) use ($db,$uid,$id): void {
                    $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=? WHERE user_id=? AND item_id=?',
                        [json_encode(['intent'=>['run'=>$owner]],JSON_THROW_ON_ERROR),$uid,$id]);
                };
                $setIntent($run);
            }
            for ($n=0;$n<3;$n++) $runs->advance($uid,$run);
            if ($publisher==='First catch-up') {
                check($writer->backup($uid,$job['id'])->getSize()>0,'matching unfinished intent keeps its own recovery copy');
                $setIntent(str_repeat('b',32));
                $writer->expire($uid);
                check($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$id])->fetchOne()===json_encode(['intent'=>['run'=>str_repeat('b',32)]]),'an unrelated intent survives catch-up cleanup');
                $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=NULL WHERE user_id=? AND item_id=?',[$uid,$id]);
            }
            $d=$runs->detail($uid,$run,1);
            if ($publisher==='Second catch-up') {
                check($writer->backup($uid,$job['id'])->getSize()>0,'uncertain Files notification keeps recovery data');
                $writer->expire($uid);
            }
            $receipt=$db->executeQuery('SELECT id,retained_bytes FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND sync_run_id=?',[$uid,$run])->fetchAssociative();
            check($d['phase']==='complete' && $d['counts']===['applied'=>1] && $read()['publisher']===$publisher,'catch-up verified the actual stored publisher');
            check($receipt && (int)$receipt['retained_bytes']===0 && !$d['rows'][0]['destinations'][0]['receipt'] && !($d['canRestore'] ?? in_array('restore',$d['allowedActions'] ?? [],true)),'verified metadata leaves no backup charge, download or restore action');
            try { $writer->backup($uid,$receipt['id']); throw new RuntimeException('Original still exists'); } catch (\OCP\Files\NotFoundException) {}
            try { $runs->command($uid,$run,'restore'); throw new RuntimeException('Restore accepted a released original'); } catch (\DomainException $error) { check($error->getMessage()==='nothing_to_restore','correct restore rejection'); }
        }
        $sync->configure($uid,$root,'export','keep');
        $sync->discover($uid,$root);$process();
        $scan();
        $edit(['publisher'=>'Shelf write']);$process();
        check($scan()['metadataExtractions']===0,'a managed export also consumes its verified scanner revision');
        check($read()['publisher']==='Shelf write','managed publication reached the stored file');
        check((int)$db->executeQuery('SELECT SUM(retained_bytes) FROM *PREFIX*library_writeback_jobs WHERE user_id=?',[$uid])->fetchOne()===0,'managed acknowledgement also releases its working files');
    } finally {
        if ($oldBudget==='') $config->deleteAppValue('library','file_sync_backup_bytes');
        else $config->setAppValue('library','file_sync_backup_bytes',$oldBudget);
    }
    echo "Two verified catch-ups and one shelf export, zero retained bytes.\n";
    exit;
}
if (($argv[1] ?? '')==='migrate-provenance') {
    $opf='<package version="2.0"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:publisher>Archive press</dc:publisher><dc:identifier>urn:isbn:9780306406157</dc:identifier><dc:subject>Archive collection</dc:subject></metadata><manifest/><spine/></package>';
    $side=$folder->newFile('book.opf',$opf);
    $scan();
    $before=$item();
    check($before['publisher']==='Archive press' && $before['fieldSources']['publisher']==='sidecar-opf' && count($before['identifiers'])===1,'legacy inventory established catalogue provenance from an external OPF');
    $sync->migrateEmbedded($uid,$root,true);
    $scan();$after=$item();
    check($after['publisher']==='Archive press' && $after['fieldSources']['publisher']==='sidecar-opf' && $after['subjects']===$before['subjects'] && $after['identifiers'][0]['source']==='sidecar-opf','first embedded scan retains unique sidecar values and their sources');
    $file->putContent(epub('Independent revision','Original'));$side->putContent(str_replace('Archive press','Untrusted replacement',$opf));$scan();
    check($item()['title']==='Independent revision' && $item()['publisher']==='Archive press' && count($item()['identifiers'])===1,'later scans accept independent embedded changes and retain unmatched catalogue fields');
    $file->putContent(epub('Independent revision','Archive press'));$scan();
    check($item()['fieldSources']['publisher']==='epub-opf','an independently matching publication releases the old source for this field');
    $file->putContent(epub('Independent revision','New embedded press'));$scan();
    check($item()['publisher']==='New embedded press','a later embedded change follows normal inherited scanning after agreement');
    exit;
}
if (in_array($argv[1] ?? '', ['migrate-baselines','migrate-paired-baselines','migrate-conflict','migrate-missing'],true)) {
    $side=null;
    if ($argv[1]==='migrate-paired-baselines') {
        $raw='<package version="2.0"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Start</dc:title><dc:language>en</dc:language><dc:publisher>Original</dc:publisher></metadata><manifest/><spine/></package>';
        $side=$folder->newFile('book.opf',$raw);
    }
    $sync->configure($uid,$root,'two-way','keep');$sync->discover($uid,$root);$process();
    $edit(['publisher'=>'Waiting press']);
    $sync->migrateEmbedded($uid,$root,true);
    if ($argv[1]==='migrate-conflict') {
        $file->putContent(epub('Start','External press'));$scan();$process();
        check(($row()['fields']['publisher']['state'] ?? '')==='conflict' && $read()['publisher']==='External press' && $item()['publisher']==='Waiting press','competing edits to the embedded publisher survive migration for a decision');
        exit;
    }
    if ($argv[1]==='migrate-missing') {
        $file->delete();$scanner->scan($uid);$process();
        check($row()['locate'] && $row()['error']==='locate_source','an outstanding pre-upgrade edit needs a source after verified absence');
        $edit(['publisher'=>'Original']);$process();
        check($row()['status']==='missing' && !$row()['locate'],'reverting the pre-upgrade edit withdraws the locate prompt');
        exit;
    }
    $process();
    check($read()['publisher']==='Waiting press' && (!$side || $side->getContent()===$raw),'a pending authorized two-way edit uses its last verified embedded baseline after cutover');
    $scope=$roots->findRoot($uid,$root)['syncMode'];
    check($scope==='books-two-way' && !\OCA\Library\Service\ShelfDirection::supports($scope,'cbz') && \OCA\Library\Service\ShelfDirection::supports($scope,'epub'),'managed write permission still covers only its previous publication formats');
    exit;
}
if (($argv[1] ?? '')==='fresh-shelf') {
    $raw='<package><metadata/></package>';
    $side=$folder->newFile('metadata.opf',$raw);
    $loose=$folder->newFile('standalone.opf',$raw);
    $scan();
    $stored=$roots->findRoot($uid,$root);
    check($stored['syncMode']==='catalogue' && $stored['scanInterval']===0,'new shelf uses catalogue-only metadata and manual scans');
    check(!(int)$db->executeQuery("SELECT COUNT(*) FROM *PREFIX*library_files WHERE user_id=? AND root_id=? AND extension='opf'",[$uid,$root])->fetchOne(),'neither a standalone nor shared OPF is indexed');
    $edit(['publisher'=>'Edited in catalogue']);
    $sync->discover($uid,$root); $process();
    check($read()['publisher']==='Original' && $side->getContent()===$raw && $loose->getContent()===$raw,'a new shelf keeps ordinary corrections in the catalogue');
    $sync->configure($uid,$root,'two-way','keep');
    check($roots->findRoot($uid,$root)['syncMode']==='books-two-way','historical clients keep EPUB and PDF write scope');
    $sync->configure($uid,$root,'legacy','keep');
    check($roots->findRoot($uid,$root)['syncMode']==='books-legacy','historical client policy names preserve publication-only destinations');
    exit;
}
if (($argv[1] ?? '')==='format-local') {
    $tmp=tempnam(sys_get_temp_dir(),'shelf-comic');
    $zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);
    $zip->addFromString('001.jpg','first page');
    $zip->addFromString('ComicInfo.xml','<ComicInfo><Title>Panel</Title><Publisher>First</Publisher></ComicInfo>');
    $zip->close();
    $comic=$folder->newFile('comic.cbz',file_get_contents($tmp));unlink($tmp);
    $sync->configure($uid,$root,'export','keep');$scan();$sync->discover($uid,$root);
    $book=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$comic->getId()])->fetchOne();
    $sync->process($uid,$book);
    $original=$comic->getContent();
    $count=fn()=>(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND item_id=?',[$uid,$book])->fetchOne();
    $view=fn()=>\OCA\Library\Service\ShelfBookActivity::forBook($db,$uid,$items->findItem($uid,$book),ManagedShelfEvents::savePolicy($db,$uid,$book));
    $items->updateItem($uid,$book,['subjects'=>['Catalogue subject']]);
    check($view()['fields']['subjects']==='catalogue_only','an unmapped comic field shows a catalogue-only outcome immediately');
    $sync->process($uid,$book);
    check($view()['status']==='synced' && $count()===0 && $comic->getContent()===$original,'unsupported-only edit produces no conflict, backup or file replacement');
    $items->updateItem($uid,$book,['publisher'=>'Book press','subjects'=>['Revised catalogue subject']]);
    $sync->process($uid,$book);
    check($view()['fields']['subjects']==='catalogue_only' && $view()['fields']['publisher']==='matching'
        && $count()===1 && $metadata->extract($comic)['publisher']==='Book press','mixed comic edits verify supported fields in one write and keep the unmapped fields local');
    $comic->delete();$scanner->scan($uid);
    $items->updateItem($uid,$book,['subjects'=>['Catalogue subject after move']]);
    $sync->process($uid,$book);
    $missing=fn()=>array_values(array_filter($sync->status($uid,$root,'all')['books'],static fn($r)=>(int)$r['item_id']===$book))[0];
    check($missing()['status']==='missing' && !$missing()['locate'] && $count()===1,'an unmapped edit to a confirmed missing comic stays local without a locate request');
    $items->updateItem($uid,$book,['publisher'=>'Waiting press']);$sync->process($uid,$book);
    check($missing()['locate'] && $missing()['error']==='locate_source','a pending mapped comic field can request the missing source');
    $items->updateItem($uid,$book,['publisher'=>'Book press']);$sync->process($uid,$book);
    check(!$missing()['locate'] && $count()===1,'reverting the mapped edit leaves only catalogue fields and withdraws the request');
    exit;
}
if (($argv[1] ?? '')==='retain-recovery') {
    // Exercise expiry of a deliberately retained original, independent of default working-copy cleanup.
    Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','keep_verified_sync_originals','1');
    $sync->configure($uid,$root,'export','keep');$sync->discover($uid,$root);$process();
    $edit(['publisher'=>'Verified press']); $process();
    $writer=Server::get(\OCA\Library\Service\WriteBackService::class);
    $receipt=$db->executeQuery('SELECT id FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND item_id=?',[$uid,$id])->fetchOne();
    check(is_string($receipt) && $read()['publisher']==='Verified press','verified receipt exists');
    $expire=fn()=>$db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET expires_at=? WHERE id=? AND user_id=?',[time()-2,$receipt,$uid]);
    $evidence=$db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$id])->fetchOne();
    $setEvidence=fn($json)=>$db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=? WHERE user_id=? AND item_id=?',[$json,$uid,$id]);
    $setEvidence(json_encode(['intent'=>['run'=>'interrupted']]+json_decode($evidence,true),JSON_THROW_ON_ERROR));$expire();
    check($writer->expire($uid)===0 && !$writer->delete($uid,$receipt,true) && $writer->backup($uid,$receipt)->getSize()>0,'aged recovery originals survive both the sweep and a stale candidate');
    $setEvidence($evidence);
    $job=$writer->syncReceipt($uid,$receipt);$data=$job['data'];$data['reconciliationPending']=true;
    $db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET payload=? WHERE id=? AND user_id=?',[json_encode($data,JSON_THROW_ON_ERROR),$receipt,$uid]);
    check($writer->expire($uid)===0 && empty($writer->syncReceipt($uid,$receipt)['data']['reconciliationPending']),'verified installed bytes resume a missed Files notification and retain the original');
    check(!$writer->delete($uid,$receipt,true),'a refreshed expiry is checked again inside the owner lock');
    $expire();
    check($writer->expire($uid)===1 && !$writer->syncReceipt($uid,$receipt) && $read()['publisher']==='Verified press','only an expired unreferenced original is released');
    exit;
}
if (($argv[1] ?? '')==='pending-age') {
    $sync->configure($uid,$root,'export','keep');
    $sync->discover($uid,$root);$process();
    $activity=fn()=>\OCA\Library\Service\ShelfBookActivity::forBook($db,$uid,$item(),ManagedShelfEvents::savePolicy($db,$uid,$id));
    check($activity()['processedAt']>0 && $activity()['pendingSince']===0,'baseline records worker progress without outstanding work');
    $edit(['publisher'=>'First edit']);
    check($activity()['pendingSince']>0,'catalogue transaction records when the book began waiting');
    $first=time()-600;
    $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET pending_since=? WHERE item_id=? AND user_id=?',[$first,$id,$uid]);
    $edit(['publisher'=>'Final edit']);
    $waiting=$sync->status($uid,$root,'pending');
    check($activity()['pendingSince']===$first && (int)$waiting['books'][0]['pending_since']===$first && (int)$waiting['counts'][0]['oldest']===$first,
        'coalesced edits retain the same waiting time in book details, shelf rows and shelf totals');
    $process();
    $a=$activity();
    check($a['pendingSince']===0 && $a['processedAt']>=$first && $a['lastWrite']['revision']===$item()['metadataRevision']
        && $a['fields']['publisher']==='matching' && $read()['publisher']==='Final edit','verified writes settle the age and advance the last processed revision');
    exit;
}
if (in_array($argv[1] ?? '', ['migrate-opf','migrate-interrupted'],true)) {
    // This migration scenario explicitly exercises post-verification restore.
    Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','keep_verified_sync_originals','1');
    $sideBytes='<package version="2.0" xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Start</dc:title><dc:publisher>Original</dc:publisher></metadata><manifest/><spine/></package>';
    $side=$folder->newFile('book.opf',$sideBytes);
    $prior=$item();
    $next=$edit(['publisher'=>'Local press']);
    $runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
    check($runs->queueEdit($uid,$id,$prior,$next,$run),'queued an authorized legacy publisher correction');
    $runs->advance($uid,$run);
    $payload=fn()=>json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND item_id=?',[$run,$id])->fetchOne(),true,64,JSON_THROW_ON_ERROR);
    check(array_keys($payload()['destinations'])===['epub','opf'],'legacy approval includes the publication and its OPF');
    if ($argv[1]==='migrate-interrupted') {
        // Physical installation succeeded, but the worker stopped before recording completion on the run row.
        Server::get(\OCA\Library\Service\FileSyncDocuments::class)->execute($uid,$run,$id,$payload(),false);
        check(($sync->migrateEmbedded($uid,$root)['blocked'] ?? '')==='recovery_required','an interrupted group blocks cutover');
        try { $sync->migrateEmbedded($uid,$root,true); throw new RuntimeException('partial group accepted'); }
        catch (DomainException $e) { check($e->getMessage()==='recovery_required','apply holds until its original worker checkpoints'); }
        for ($i=0;$i<3;$i++) $runs->advance($uid,$run);
        check($sync->migrateEmbedded($uid,$root,true)['changed'],'a checkpointed legacy write permits cutover');
        $runs->command($uid,$run,'restore');
        for ($i=0;$i<3;$i++) $runs->advance($uid,$run);
        check($metadata->extract($file)['publisher']==='Original' && $side->getContent()===$sideBytes,'legacy receipts restore the complete original group after switching');
        exit;
    }
    $preview=$sync->migrateEmbedded($uid,$root);
    check(!$preview['changed'] && $preview['from']==='legacy' && $preview['to']==='books-legacy','dry run shows exactly the preserved scope');
    $cut=$sync->migrateEmbedded($uid,$root,true);
    check($cut['changed'] && $cut['epoch']===$preview['epoch']+1 && !$sync->migrateEmbedded($uid,$root,true)['changed'],'cutover is atomic and repeatable');
    check(!ManagedShelfEvents::savePolicy($db,$uid,$id),'the personal workflow still controls whether an edit may write');
    for ($i=0;$i<3;$i++) $runs->advance($uid,$run);
    check(array_keys($payload()['destinations'])===['epub'] && $payload()['destinations']['epub']['comparison']==='conflict','a pre-cutover combined approval needs a fresh publication-only decision');
    check($metadata->extract($file)['publisher']==='Original' && $side->getContent()===$sideBytes,'comparison writes neither destination');
    $runs->command($uid,$run,'approve',[$id.':epub']);
    for ($i=0;$i<3;$i++) $runs->advance($uid,$run);
    check($metadata->extract($file)['publisher']==='Local press' && $side->getContent()===$sideBytes,'only the reviewed publication receives the existing correction');
    $runs->command($uid,$run,'restore');
    for ($i=0;$i<3;$i++) $runs->advance($uid,$run);
    check($metadata->extract($file)['publisher']==='Original' && $side->getContent()===$sideBytes,'restoring an embedded write keeps the original adjacent file');
    $scan(); $scan();
    check($item()['publisher']==='Local press','scanning preserves the catalogue correction');
    exit;
}
if (($argv[1] ?? '') === 'embedded-modes') {
    $sideBytes='<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:publisher>Conflicting folder OPF</dc:publisher></metadata></package>';
    $side=$folder->newFile('metadata.opf',$sideBytes);
    $edit(['publisher'=>'Historical correction']);
    $sync->configure($uid,$root,'embedded-import','keep');
    $sync->discover($uid,$root);$process();
    $baseline=$row()['fields']['publisher'];
    check($baseline['state']==='initial' && $baseline['file']===['Original'],'the import activation compares only the book and keeps an earlier correction');
    $sync->decide($uid,$root,$id,'publisher','keep',$baseline['token']);$process();$scan();$process();
    check($item()['publisher']==='Historical correction' && $read()['publisher']==='Original','an accepted import override survives a scan');
    $file->putContent(epub('External title','Original'));$scan();$process();
    check($item()['title']==='External title' && $item()['publisher']==='Historical correction','an independent embedded edit is imported');
    $sync->configure($uid,$root,'embedded-two-way','keep');$sync->discover($uid,$root);$process();
    $issue=$row()['fields']['publisher'];
    $sync->decide($uid,$root,$id,'publisher','file',$issue['token']);$process();
    $edit(['title'=>'Saved both ways']);
    $file->putContent(epub('External title','Independent external publisher'));
    $scan();$process();
    check($item()['publisher']==='Independent external publisher' && $read()['title']==='Saved both ways','two-way merges edits to separate fields in embedded metadata');
    $edit(['publisher'=>'Competing publisher']);
    $file->putContent(epub('Saved both ways','Another publisher'));$scan();$process();
    $issue=$row()['fields']['publisher'];
    check($issue['state']==='conflict','simultaneous publisher edits require a decision');
    $sync->decide($uid,$root,$id,'publisher','catalogue',$issue['token']);
    $file->putContent(epub('Later title','Another publisher'));$scan();$process();
    check($read()['publisher']==='Another publisher' && $item()['title']==='Later title','a resolution for an earlier source revision expires');
    $sync->setConflictPolicy($uid,$root,'catalogue');$process();
    check($read()['publisher']==='Competing publisher' && $side->getContent()===$sideBytes,'the configured winner resolves the field in the publication and keeps the external OPF untouched');
    $activity=fn()=>\OCA\Library\Service\ShelfBookActivity::forBook($db,$uid,$item(),ManagedShelfEvents::savePolicy($db,$uid,$id));
    $state=$activity();
    check($state['fields']['publisher']==='matching' && $state['lastWrite']['fields']===['publisher'=>true]
        && $state['lastWrite']['format']==='epub' && $state['checkedAt']>0,'book activity exposes the field and time of the verified embedded write');
    $edit(['publisher'=>'Waiting again']);
    check($activity()['fields']['publisher']==='pending' && $activity()['status']==='pending','a later save shows pending alongside the previous receipt');
    exit;
}
if (($argv[1] ?? '') === 'capacity-recovery') {
    $runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
    $config=Server::get(\OCP\IConfig::class);
    $holders=[];
    $temp=Server::get(\OCP\ITempManager::class)->getTemporaryFile('.reservation');
    $gate=Server::get(\OCA\Library\Service\SyncStaging::class);
    try {
        for ($i=0;$i<2;$i++) {
            $worker=proc_open([PHP_BINARY,__FILE__,'hold-staging'],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
            if (!is_resource($worker)) throw new RuntimeException('worker startup failed');
            $holders[]=[$worker,$pipes];
            stream_set_timeout($pipes[1],15);
            check(fgets($pipes[1])==="reserved\n",'a separate worker reserves its staging lane');
        }
        try {
            $release=$gate->reserve($temp,1024,true); $release();
            throw new RuntimeException('third staging copy admitted');
        } catch (\OCP\Lock\LockedException) {
            check(true,'two concurrent reservations defer a third worker before copying bytes');
        }
    } finally {
        foreach ($holders as [$worker,$pipes]) fwrite($pipes[0],"release\n");
        foreach ($holders as [$worker,$pipes]) {
            fclose($pipes[0]); fclose($pipes[1]); proc_close($worker);
        }
        if (is_file($temp)) unlink($temp);
    }
    $priorBudget=$config->getAppValue('library','file_sync_backup_bytes','');
    $priorFloor=$config->getAppValue('library','file_sync_min_free_bytes','');
    $edit(['publisher'=>'Waiting for space']);
    $prepare=static function() use($uid,$id,$runs): string {
        $run=$runs->compareEdited($uid,[],[$id]);
        for ($i=0;$i<6 && $runs->detail($uid,$run,1)['phase']!=='review';$i++) $runs->advance($uid,$run);
        $detail=$runs->detail($uid,$run,1);
        $runs->command($uid,$run,'approve',!empty($detail['counts']['conflict']) ? [$id.':epub'] : []);
        return $run;
    };
    $receipts=fn()=>(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_writeback_jobs WHERE user_id=?',[$uid])->fetchOne();
    try {
        $one=$prepare(); $two=$prepare();
        $config->setAppValue('library','file_sync_backup_bytes','1');
        foreach ([$one,$two] as $run) $runs->advance($uid,$run);
        check($runs->detail($uid,$one,1)['capacityWait'] && $runs->detail($uid,$two,1)['reason']==='backup_budget','insufficient retained bytes park both approved runs');
        $runs->recoverCapacity();
        check($runs->detail($uid,$one,1)['paused'] && $receipts()===0 && $read()['publisher']==='Original','an unsuccessful capacity probe performs no replacement or backup');
        $runs->command($uid,$one,'pause');
        $config->setAppValue('library','file_sync_backup_bytes','10000000');
        $runs->recoverCapacity();
        check(!$runs->detail($uid,$two,1)['paused'] && $runs->detail($uid,$one,1)['paused'] && !$runs->detail($uid,$one,1)['capacityWait'],
            'available capacity resumes only the automatic wait and preserves an owner pause');
        $config->setAppValue('library','file_sync_min_free_bytes',(string)(PHP_INT_MAX-100000000));
        $runs->advance($uid,$two);
        check($runs->detail($uid,$two,1)['reason']==='insufficient_space','temp or backup volume shortfall also defers the run');
        $runs->recoverCapacity();
        check($runs->detail($uid,$two,1)['paused'] && $receipts()===0,'persistent space pressure leaves the file and recovery storage untouched');
        $config->setAppValue('library','file_sync_min_free_bytes','0');
        $runs->recoverCapacity();
        for ($i=0;$i<4 && $runs->detail($uid,$two,1)['phase']!=='complete';$i++) $runs->advance($uid,$two);
        check($runs->detail($uid,$two,1)['counts']===['applied'=>1] && $receipts()===1 && $read()['publisher']==='Waiting for space',
            'restored space permits exactly one verified write');
    } finally {
        foreach (['file_sync_backup_bytes'=>$priorBudget,'file_sync_min_free_bytes'=>$priorFloor] as $key=>$value) {
            if ($value==='') $config->deleteAppValue('library',$key); else $config->setAppValue('library',$key,$value);
        }
    }
    exit;
}
if (($argv[1] ?? '') === 'overlapping-scans') {
    $index=Server::get(\OCA\Library\Service\FileIndexService::class);
    $identity=hash('sha256','disposable-shared-local-identity');
    $observe=static fn($node)=>['fileId'=>$node->getId(),'cachedPath'=>'/Books/'.$node->getName(),'mimeType'=>$node->getMimeType(),
        'extension'=>'epub','etag'=>$node->getEtag(),'size'=>$node->getSize(),'mtime'=>$node->getMTime(),
        'localRevision'=>$identity,'localIdentity'=>$identity,'localSample'=>$identity];
    $index->upsertFile($uid,$root,$observe($file));
    $new=$folder->newFile('overlap.epub',epub('Two observers','Original'));
    $observation=$observe($new);
    $winner=null;
    $second=$index->upsertFile($uid,$root,$observation,null,
        static function() use($uid,$root,$observation,$index,&$winner): bool {
            // Complete the competing scan after the first observed absence and before its insert.
            $winner=$index->upsertFile($uid,$root,$observation);
            return false;
        });
    check($winner['changeStatus']==='added' && $second['changeStatus']==='unchanged' && $second['id']===$winner['id'],
        'overlapping discoveries share one catalogue file identity');
    $observed=$index->findByFileId($uid,$new->getId());
    $same=$index->upsertFile($uid,$root,$observation,$observed);
    check($same['id']===$winner['id'],'an owner-scoped single-file observation can be reused by the scanner');
    $summary=$scan();
    $count=$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$new->getId()])->fetchOne();
    check(!$summary['errors'] && (int)$count===1,'subsequent full scan finishes and creates one publication');
    exit;
}
if (($argv[1] ?? '') === 'mixed-saves') {
    $sync->configure($uid,$root,'export','keep');
    $sync->discover($uid,$root); $process();
    $state=fn()=>$db->executeQuery('SELECT generation,status,writes FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$id])->fetchAssociative();
    $prior=$state();
    $worker=\OCA\Library\BackgroundJob\ManagedShelfJob::class;
    $jobsList=Server::get(\OCP\BackgroundJob\IJobList::class);
    if (!$jobsList->has($worker,null)) $jobsList->add($worker);
    $sleepUntil=time()+55;
    $db->executeStatement('UPDATE *PREFIX*jobs SET last_run=?,last_checked=? WHERE class=?',[time()-5,$sleepUntil,$worker]);
    $nextCheck=fn()=>(int)$db->executeQuery('SELECT last_checked FROM *PREFIX*jobs WHERE class=?',[$worker])->fetchOne();
    $edit(['personalRating'=>4]);
    check($state()===$prior,'a private reader edit leaves the publication queue alone');
    try {
        $items->updateItem($uid,$id,['publisher'=>'Uncommitted'],$item()['metadataRevision'],afterSave:static fn()=>throw new DomainException('fixture_rollback'));
        throw new RuntimeException('save should have rolled back');
    } catch (DomainException $error) {
        if ($error->getMessage()!=='fixture_rollback') throw $error;
    }
    check($item()['publisher']==='Original' && $state()===$prior,'failed transaction rolls back both catalogue and pending generation');
    check($nextCheck()===$sleepUntil,'a rolled-back edit and a reader-only change leave the sleeping job alone');
    $edit(['description'=>'Wake shelf worker']);
    $edit(['description'=>'Coalesced while waiting']);
    $ready=$jobsList->getNext(false,[$worker]);
    check($ready instanceof $worker && $ready->getInterval()===0,'two committed edits make the existing shelf job ready before its periodic interval');
    $jobsList->unlockJob($ready);
    $process();
    check($read()['description']==='Coalesced while waiting' && (int)$state()['writes']===(int)$prior['writes']+1,'the worker installs the newest committed edit once');
    $fixture=[$id=>[$root,$file,'export']];
    foreach (['embedded-import','legacy'] as $mode) {
        $other=$home->newFolder($mode);
        $node=$other->newFile('book.epub',epub('Selection '.$mode,'Original'));
        $shelf=$roots->saveRoot($uid,'/'.$mode)['id'];
        $scanner->scan($uid,$shelf);
        $book=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$node->getId()])->fetchOne();
        if ($mode!=='legacy') {
            $sync->configure($uid,$shelf,$mode,'keep'); $sync->discover($uid,$shelf); $sync->process($uid,$book);
        }
        $fixture[$book]=[$shelf,$node,$mode];
    }
    $jobs=Server::get(\OCA\Library\Service\CurationJobService::class);
    $bulk=static function(string $publisher,bool $inherit) use($uid,$jobs,$fixture): void {
        $job=$jobs->create($uid,array_keys($fixture),['field'=>'publisher','mode'=>'set','value'=>$publisher,
            'inheritShelf'=>$inherit,'writeFiles'=>false,'directApply'=>true],bin2hex(random_bytes(16)));
        for ($i=0;$i<80 && $jobs->show($uid,$job['id'])['status']!=='complete';$i++) $jobs->advance();
        check($jobs->show($uid,$job['id'])['status']==='complete','mixed-shelf curation job finished');
    };
    $verify=static function(string $catalogue,string $exported) use($uid,$fixture,$items,$sync,$metadata,$home): void {
        foreach ($fixture as $book=>[$shelf,$node,$mode]) {
            if ($mode!=='legacy') $sync->process($uid,$book);
            $fresh=$home->getById($node->getId())[0];
            check($items->findItem($uid,$book)['publisher']===$catalogue && $metadata->extract($fresh)['publisher']===($mode==='export' ? $exported : 'Original'),
                "$mode has the expected catalogue and embedded publisher");
        }
    };
    $bulk('Bulk publisher',true); $verify('Bulk publisher','Bulk publisher');
    $bulk('Private correction',false); $verify('Private correction','Bulk publisher');
    $scanner->scan($uid); $verify('Private correction','Bulk publisher');

    $provider=Server::get(\OCA\Library\Service\MetadataBatchService::class);
    $job=$provider->create($uid,array_keys($fixture),'loc',['publisher'],'review');
    $payload=json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE id=?',[$job['id']])->fetchOne(),true,flags:JSON_THROW_ON_ERROR);
    $selection=[];
    foreach ($payload['rows'] as &$candidate) {
        $candidate['status']='ready'; $candidate['editionId']='disposable-edition';
        $candidate['edition']=['fields'=>['publisher'=>'Reviewed publisher'],'url'=>'https://www.loc.gov/item/fixture/'];
        $candidate['selected']=['publisher'];
        $selection[]=['id'=>$candidate['id'],'reviewVersion'=>0];
    }
    unset($candidate);
    $db->executeStatement("UPDATE *PREFIX*library_lookup_jobs SET status='review',payload=? WHERE id=?",[json_encode($payload,JSON_THROW_ON_ERROR),$job['id']]);
    $provider->applySelected($uid,$job['id'],$selection,false,bin2hex(random_bytes(16)),true);
    $verify('Reviewed publisher','Reviewed publisher');
    exit;
}
if (($argv[1] ?? '') === 'missing-attention') {
    $sync->configure($uid,$root,'export','keep'); $sync->discover($uid,$root); $process();
    $file->delete(); $scan(); $process();
    check($row()['status']==='missing' && !$row()['locate'] && !$sync->status($uid,$root)['books'],'ordinary missing book has no replacement prompt');
    $scanner->scan($uid); $process();
    check($row()['status']==='missing' && !$row()['locate'],'confirmed absence alone does not require the owner');
    $edit(['publisher'=>'Waiting for the book']); $process();
    check($row()['error']==='locate_source' && $row()['locate'],'an outstanding edit needs a source after complete discovery');
    $edit(['publisher'=>'Original']); $process();
    check($row()['status']==='missing' && !$row()['locate'],'reverting the edit withdraws the prompt');
    $new=$folder->newFile('before-baseline.epub',epub('Other','Before'));
    $scan(); $sync->discover($uid,$root);
    $second=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$new->getId()])->fetchOne();
    $new->delete(); $scan();
    $items->updateItem($uid,$second,['publisher'=>'After']);
    $sync->process($uid,$second);
    check(!$sync->status($uid,$root)['books'],'a partial scan holds a pre-baseline edit for discovery');
    $scanner->scan($uid); $sync->process($uid,$second);
    $attention=$sync->status($uid,$root)['books'];
    check(count($attention)===1 && (int)$attention[0]['item_id']===$second && $attention[0]['locate'],'a pending edit before first comparison also survives the missing file');
    exit;
}
if (($argv[1] ?? '') === 'stable-moves') {
    $target=$home->newFolder('Destination'); $other=$roots->saveRoot($uid,'/Destination')['id'];
    $outside=$home->newFolder('Outside library');
    $sync->configure($uid,$root,'export','keep'); $sync->configure($uid,$other,'export','keep');
    $sync->discover($uid,$root); $process();
    $before=$item(); $edit(['title'=>'Private title']); ManagedShelfEvents::localOnly($db,$uid,$id,$before,$item());
    $edit(['publisher'=>'Pending across shelves']);
    $fileId=$file->getId();
    $file->move($target->getPath().'/same.epub'); $scanner->scan($uid); $process();
    $node=$target->get('same.epub'); $meta=$metadata->extract($node);
    check($item()['fileId']===$fileId && $item()['cachedPath']==='/Destination/same.epub','stable Files identity keeps the catalogue record across shelves');
    check($meta['publisher']==='Pending across shelves' && $meta['title']==='Start' && $item()['title']==='Private title',
        'destination export verifies the pending field and preserves the catalogue-only correction');
    $sync->configure($uid,$root,'embedded-import','keep');
    $edit(['publisher'=>'Catalogue correction at arrival']);
    $node->move($folder->getPath().'/returned.epub'); $scanner->scan($uid); $process();
    $node=$folder->get('returned.epub');
    check($metadata->extract($node)['publisher']==='Pending across shelves' && $item()['publisher']==='Catalogue correction at arrival',
        'moving the same ID into an import shelf honours its narrower permission');
    $sync->configure($uid,$root,'export','keep'); $sync->discover($uid,$root); $process();
    $edit(['description'=>'No write outside library']);
    $node->move($outside->getPath().'/outside.epub'); $discovery=$scanner->scan($uid); $process();
    $protected=$outside->get('outside.epub');
    check(!$discovery['errors'] && $protected->getId()===$fileId && empty($metadata->extract($protected)['description']) && $item()['scanStatus']==='missing' && $row()['locate'],
        'a move outside every enabled shelf preserves the file and holds the catalogue edit');
    exit;
}
if (($argv[1] ?? '') === 'automatic-relink') {
    $targetFolder=$home->newFolder('New location');
    $dest=$roots->saveRoot($uid,'/New location')['id'];
    $sync->configure($uid,$root,'export','keep');
    $sync->configure($uid,$dest,'export','keep');
    $sync->discover($uid,$root);$process();
    $bytes=$file->getContent();
    $edit(['publisher'=>'Waiting for the move']);
    $file->delete();
    $target=$targetFolder->newFile('moved.epub',$bytes);
    $duplicate=$targetFolder->newFile('another.epub',$bytes);
    $scan();$scanner->scan($uid,$dest);
    check($item()['scanStatus']==='missing','separate shelf scans leave a missing identity available for all-shelf discovery');
    $complete=$scanner->scan($uid);
    check(!$complete['errors'] && $item()['scanStatus']==='missing','two identical replacements remain unresolved');
    $duplicate->delete();
    $scanner->scan($uid);
    // The vanished duplicate is itself an unresolved identity until its catalogue record is retired.
    check($item()['scanStatus']==='missing','a second missing same-size identity prevents automatic relinking');
    $unneeded=$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND f.cached_path=?',[$uid,'/New location/another.epub'])->fetchOne();
    Server::get(\OCA\Library\Service\ItemDeletionService::class)->deleteItem($uid,(int)$unneeded,'missing',true,true);
    $badDir=$home->newFolder('Temporarily offline');
    $roots->saveRoot($uid,'/Temporarily offline');
    $badDir->delete();
    $partial=$scanner->scan($uid);
    check((bool)$partial['errors'] && $item()['scanStatus']==='missing','an incomplete inventory cannot choose a replacement');
    $home->newFolder('Temporarily offline');
    $complete=$scanner->scan($uid);
    check(!$complete['errors'] && $item()['fileId']===$target->getId() && $item()['publisher']==='Waiting for the move','complete discovery reconnects a unique unused replacement and preserves the catalogue correction');
    $process();
    check($metadata->extract($target)['publisher']==='Waiting for the move','the pending field is published once under the destination direction');
    exit;
}
if (($argv[1] ?? '') === 'directions') {
    $evidence=fn()=>json_decode($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$id])->fetchOne() ?: '{}',true);
    $items->updateItem($uid,$id,['publisher'=>'Historical correction']);
    $oldSide='<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:publisher>External OPF</dc:publisher></metadata></package>';
    $legacyDir=$folder->newFolder('Legacy');
    $archived=$legacyDir->newFile('previous.opf',$oldSide);
    $scan();
    $side=$folder->newFile('metadata.opf',$oldSide);
    $folder->newFile('standalone.opf',$oldSide);
    $documents=Server::get(\OCA\Library\Service\FileSyncDocuments::class);
    $prior=$documents->captureManualEpub($uid,$id,['publisher'],$item()['metadataRevision']);
    $sync->configure($uid,$root,'catalogue','keep');
    try {
        $documents->inspect($uid,$id,['publisher'],$prior);
        throw new RuntimeException('An approval from the previous shelf direction was accepted');
    } catch (DomainException $error) {
        check($error->getMessage()==='review_changed','a change of shelf direction invalidates earlier file approvals');
    }
    $current=$documents->captureManualEpub($uid,$id,['publisher'],$item()['metadataRevision']);
    check(array_keys($documents->inspect($uid,$id,['publisher'],$current)['destinations'])===['epub'],'fresh manual comparison targets only the embedded EPUB');
    $fresh=$folder->newFile('fresh.epub',epub('New book','Embedded press'));
    $scanned=$scan();
    check($scanned['errors']===[] && $archived->getContent()===$oldSide,'a pre-existing standalone OPF preserves its bytes and does not obstruct full discovery');
    $sync->discover($uid,$root); $sync->process($uid,$id);
    $freshId=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND f.file_id=?',[$uid,$fresh->getId()])->fetchOne();
    check($items->findItem($uid,$freshId)['publisher']==='Embedded press' && $item()['publisher']==='Historical correction' && $read()['publisher']==='Original','catalogue-only seeds new books from embedded metadata and preserves previous corrections');
    check(!(bool)$db->executeQuery("SELECT 1 FROM *PREFIX*library_files WHERE user_id=? AND extension='opf' AND file_id<>?",[$uid,$archived->getId()])->fetchOne(),'external OPFs are excluded from catalogue-only shelf inventory');
    $items->updateItem($uid,$id,['publisher'=>'Local press']);$sync->process($uid,$id);
    check($read()['publisher']==='Original','catalogue-only save leaves publication untouched');

    $sync->configure($uid,$root,'export','keep');
    $sync->discover($uid,$root);$sync->process($uid,$id);
    check($read()['publisher']==='Original' && isset($evidence()['issues']['publisher']),'activating export preserves historical differences');
    $e=$evidence();
    $sync->decide($uid,$root,$id,'publisher','catalogue',$e['issues']['publisher']['token']);
    $sync->process($uid,$id);
    check($read()['publisher']==='Local press' && $side->getContent()===$oldSide,'reviewed export updates only the publication');
    $file->putContent(epub('Start','External press'));$scan();$sync->process($uid,$id);
    check($item()['publisher']==='Local press' && $read()['publisher']==='External press','destination-only change remains in the book');
    $items->updateItem($uid,$id,['title'=>'New catalogue title']);$sync->process($uid,$id);
    check($read()['title']==='New catalogue title' && $read()['publisher']==='External press','ordinary export writes its edited field and preserves an unrelated external change');
    $items->updateItem($uid,$id,['publisher'=>'New catalogue press']);$sync->process($uid,$id);
    $conflict=$evidence()['issues']['publisher'] ?? [];
    check(($conflict['state'] ?? '')==='conflict' && $read()['publisher']==='External press','an outbound edit that would overwrite a diverged field needs a decision');
    $sync->decide($uid,$root,$id,'publisher','file',$conflict['token']);$sync->process($uid,$id);
    check($item()['publisher']==='External press','the owner can accept an external value on an export shelf');
    exit;
}
if (($argv[1] ?? '') === 'direction-comics') {
    $archive=file_get_contents($argv[2] ?? __DIR__.'/../fixtures/comic-archives/Fixture4.cbr');
    if ($archive===false) throw new RuntimeException('RAR4 fixture required');
    $tmp=tempnam(sys_get_temp_dir(),'shelf-comic');
    $zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);
    $zip->addFromString('page.jpg','test page');
    $zip->addFromString('ComicInfo.xml','<ComicInfo><Title>Panel</Title><Publisher>First</Publisher></ComicInfo>');
    $zip->close();
    $comics=[$folder->newFile('comic.cbz',file_get_contents($tmp)),$folder->newFile('other.cbr',$archive)];
    unlink($tmp);
    $sync->configure($uid,$root,'catalogue','keep');$scan();
    $lookup=fn($node)=>(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND f.file_id=?',[$uid,$node->getId()])->fetchOne();
    $other=$folder->newFile('metadata.opf','<package><metadata/></package>');
    $sync->configure($uid,$root,'export','keep');$sync->discover($uid,$root);
    foreach ($comics as $comic) {
        $book=$lookup($comic);check($book>0,'comic indexed on embedded shelf');
        $sync->process($uid,$book);
        $items->updateItem($uid,$book,['publisher'=>'Comic exporter']);
        $sync->process($uid,$book);
        check(($metadata->extract($comic)['publisher'] ?? null)==='Comic exporter','verified embedded publisher in '.$comic->getName());
    }
    $sync->configure($uid,$root,'import','keep');
    $runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
    foreach ($comics as $comic) {
        $book=$lookup($comic);
        $before=$items->findItem($uid,$book);
        $after=$items->updateItem($uid,$book,['publisher'=>'Only in catalogue']);
        check(!$runs->queueEdit($uid,$book,$before,$after) && \OCA\Library\Service\ShelfDirection::flow(ManagedShelfEvents::savePolicy($db,$uid,$book)['sync_mode'])==='import','an import shelf prevents a fallback comic write');
    }
    check($other->getContent()==='<package><metadata/></package>','comic edits preserve adjacent external OPF bytes');
    exit;
}
if (($argv[1] ?? '') === 'review-formatting') {
    $merge = \OCA\Library\Service\ShelfFieldMerge::class;
    check($merge::sameValues('identifiers',['ISBN:9783649612438','ASIN:ABCD'],['ASIN:abcd','ISBN:urn:isbn:978-3-649-61243-8','ISBN:9783649612438']), 'stored and fresh ISBN sets compare by identity');
    check(!$merge::sameValues('identifiers',['ISBN:9783649610267'],['ISBN:9783649612438'])
        && !$merge::sameValues('identifiers',['GGKEY:AbC'],['GGKEY:abc']), 'distinct identifiers stay distinct');
    check($merge::sameValues('description',['<p>First &amp; second</p><p>Third</p>'],["First & second\nThird"])
        && !$merge::sameValues('description',['<p>First word</p>'],['Other word']), 'description compares visible words');
    check($merge::decide('title',['catalogue'=>['A'],'file'=>['B'],'state'=>'initial'],['C'],['D'],'two-way',null)==='conflict', 'unknown field edit order still requires review');
    check($merge::decide('publisher',['catalogue'=>['Old catalogue'],'file'=>['Old file'],'state'=>'initial'],['New catalogue'],['Old file'],'two-way',null)==='write'
        && $merge::decide('publisher',['catalogue'=>['Old catalogue'],'file'=>['Old file'],'state'=>'conflict'],['Old catalogue'],['New file'],'two-way',null)==='import', 'a later one-sided edit resolves an earlier material disagreement');
    $original = epub('Start','Original','<dc:identifier xmlns:opf="http://www.idpf.org/2007/opf" opf:scheme="ISBN">978-3-649-61243-8</dc:identifier><dc:description>One &amp;amp; two</dc:description>');
    $file->putContent($original); $scan();
    $edit(['description'=>'<p>One &amp; two</p>','identifiers'=>[['scheme'=>'isbn','displayValue'=>'9783649612438']]]);
    $sync->configure($uid,$root,'two-way','keep'); $sync->discover($uid,$root); $process();
    check(!$row()['fields'] && $row()['status']==='synced' && $folder->get('book.epub')->getContent()===$original
        && $item()['description']==='<p>One &amp; two</p>', 'formatting differences preserve file bytes and catalogue presentation');
    // Simulate a retained failed resolution from an older release.
    $e = json_decode($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$id])->fetchOne(),true);
    $token = str_repeat('a',64);
    $e['issues']['identifiers']=['state'=>'unrepresentable_field','catalogue'=>['ISBN:9783649612438'],'file'=>['ISBN:978-3-649-61243-8'],'token'=>$token];
    $e['decisions']['identifiers']=['catalogue',$token];
    $db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET status='attention',evidence=? WHERE item_id=?",[json_encode($e),$id]);
    check(isset($row()['fields']['identifiers']), 'a failed choice remains visible with its reason and alternatives');
    $controller=Server::get(\OCA\Library\Controller\ShelfSyncController::class);
    $page=$controller->index($root);
    $page->renderAs(\OCP\AppFramework\Http\TemplateResponse::RENDER_AS_BLANK);
    $html=$page->render();
    $html=substr($html, strpos($html, '<article class="library-shelf-sync-book"'));
    check(str_contains($html,'The file format cannot store this catalogue value exactly.') && str_contains($html,'Keep both values')
        && str_contains($html,'value="retry"') && isset($page->getParams()['catalogue'])
        && !str_contains($html,'value="catalogue"') && !str_contains($html,'value="layout"'), 'failed write shows usable choices without an unrelated move action');
    $output = new \OC\Migration\SimpleOutput(Server::get(\Psr\Log\LoggerInterface::class),'library');
    (new \OCA\Library\Migration\Version000605Date20261225203000($db))->postSchemaChange($output,fn()=>null,[]);
    check((int)$db->executeQuery('SELECT due_at FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$id])->fetchOne()===-1
        && $row()['status']==='attention', 'upgrade prioritizes the old review until a live check completes');
    $process();
    check($row()['status']==='synced' && !$row()['fields'], 'existing equivalent review clears on reconciliation');
    exit;
}
if (in_array($argv[1] ?? '', ['fill-empty', 'fill-empty-seed'], true)) {
    $mode = ($argv[2] ?? '') === 'import' ? 'import' : 'two-way';
    $fileTitle = ($argv[2] ?? '') === 'mixed' ? 'Different file title' : 'Start';
    $genre = '<meta name="ebooksorter:bibliography" content="{&quot;genre&quot;:[&quot;Fantasy&quot;]}"/>';
    $bytes = epub($fileTitle, '', $genre);
    $file->putContent($bytes);
    $edit(['publisher' => 'Catalogue press']);
    $sync->configure($uid, $root, $mode, 'keep');
    $sync->discover($uid, $root);
    $process();
    if ($argv[1] === 'fill-empty-seed') {
        $fields = $row()['fields'];
        if (!isset($fields['genres'], $fields['publisher']) || $row()['status'] !== 'attention') {
            throw new RuntimeException('Expected an older release to flag the empty fields for review');
        }
        echo json_encode(['uid' => $uid, 'root' => $root, 'id' => $id, 'bytes' => hash('sha256', $bytes)], JSON_THROW_ON_ERROR);
        exit;
    }

    check(array_column($item()['canonicalGenres'], 'name') === ['Fantasy'], 'file genre fills an empty catalogue field');
    check($row()['status'] === 'synced' && !$row()['fields'], 'a new value in an empty field needs no review');
    if ($mode === 'import') {
        check($item()['publisher'] === 'Catalogue press' && $folder->get('book.epub')->getContent() === $bytes,
            'import-only sync keeps catalogue-only values and leaves the file intact');
    } else {
        check($read()['publisher'] === 'Catalogue press', 'two-way sync fills an empty field in the file');
        $folder->get('book.epub')->putContent($bytes);
        $process();
        check(($row()['fields']['publisher']['state'] ?? '') === 'conflict' && $item()['publisher'] === 'Catalogue press',
            'clearing a previously populated file field still requires review');
    }
    exit;
}
if (($argv[1] ?? '')==='external-edits') {
    $sync->configure($uid,$root,'two-way','keep');
    $sync->discover($uid,$root);
    Server::get(\OCA\Library\Service\SeriesStorageService::class)->synchronize($uid,$id);
    $process();
    $extra='<meta name="calibre:series" content="Cycle"/><meta name="calibre:series_index" content="3"/><meta name="calibre:subtitle" content="Another view"/><meta name="ebooksorter:bibliography" content="{&quot;genre&quot;:[&quot;Fiction&quot;,&quot;Humor&quot;]}"/>';
    $file->putContent(epub('Start','Original',$extra));
    $scan(); $process();
    $updated=$item();
    check($updated['series']==='Cycle' && $updated['seriesNumber']==='3' && $updated['subtitle']==='Another view','external Calibre fields import');
    check(array_column($updated['canonicalGenres'],'name')===['Fiction','Humor'],'all embedded genres assigned');
    $edit(['subtitle'=>'Inside Library']); $process();
    check($read()['subtitle']==='Inside Library','catalogue subtitle written into EPUB');
    $edit(['subtitle'=>'Catalogue edit']);
    $file->putContent(epub('Start','Original',str_replace('Another view','Outside edit',$extra))); $process();
    check($item()['subtitle']==='Outside edit' && !isset($row()['fields']['subtitle']),'later external subtitle wins');

    $pdf=$folder->newFile('metadata.pdf',paper());
    $scan(); $sync->discover($uid,$root);
    $bookId=fn($node)=>(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$node->getId()])->fetchOne();
    $pdfId=$bookId($pdf); $sync->process($uid,$pdfId);
    $tmp=tempnam(sys_get_temp_dir(),'shelf-pdf');
    try {
        file_put_contents($tmp,$pdf->getContent());
        $values=['series'=>['PDF Cycle'],'seriesNumber'=>['2'],'genres'=>['Reference','Travel'],'subtitle'=>['PDF subtitle']];
        $patch=['catalogue'=>true,'values'=>$values,'classifications'=>[]];
        \OCA\Library\WriteBack\PdfMetadataWriter::prepare($tmp,$patch);
        check(!\OCA\Library\WriteBack\PdfMetadataWriter::prepare($tmp,$patch)['modified'],'repeated PDF field write leaves bytes unchanged');
        $pdf->putContent(file_get_contents($tmp));
    } finally { unlink($tmp); }
    $scan(); $sync->process($uid,$pdfId);
    $pdfBook=$items->findItem($uid,$pdfId);
    check($pdfBook['series']==='PDF Cycle' && $pdfBook['seriesNumber']==='2' && $pdfBook['subtitle']==='PDF subtitle' && array_column($pdfBook['canonicalGenres'],'name')===['Reference','Travel'],'PDF field and genre changes import from XMP');

    $destFolder=$home->newFolder('Arrivals');
    $dest=$roots->saveRoot($uid,'/Arrivals')['id'];
    $sync->configure($uid,$dest,'import','keep');
    $rules=Server::get(\OCA\Library\Service\FilingConventions::class);
    $rule=$rules->save(0,0,'Arrange '.$uid,['folder'=>'Sorted','filename'=>'%title%']);
    $rules->assign($dest,0,$rule,1);
    $original=$folder->newFile('before.epub',epub('Relocated fixture with unique size 324987'));
    $scan(); $sync->discover($uid,$root);
    $old=$bookId($original);
    $sync->process($uid,$old);
    $items->setStarred($uid,$old,true);
    Server::get(\OCA\Library\Service\PersonalListService::class)->createWithBook($uid,'Reading queue','',$old);
    $positions=Server::get(\OCA\Library\Reader\ReaderPositions::class);
    $position='{"page":4}';
    check($positions->save($uid,$old,hash('sha256',$positions->get($uid,$old)),$position),'fixture reading position saved');
    $bytes=$original->getContent();
    $original->delete();
    $copy=$destFolder->newFile('after.epub',$bytes);
    $duplicate=$destFolder->newFile('duplicate.epub',$bytes);
    $scan(); $scanner->scan($uid,$dest); $sync->discover($uid,$dest);
    $sync->process($uid,$bookId($copy)); $sync->process($uid,$bookId($duplicate));
    $relink=Server::get(\OCA\Library\Service\ShelfRelink::class);
    check(!$relink->batch($uid,$root,[$old=>''],false)['matches'],'identical live copies are ambiguous');
    $duplicate->putContent(epub('Different document with a different size!'));
    $scanner->scan($uid,$dest);
    $match=$relink->batch($uid,$root,[$old=>''],false)['matches'];
    check(count($match)===1 && $match[0]['path']==='/Arrivals/after.epub','batch locates unique byte-identical copy');
    $copy->putContent(epub('An independent replacement'));
    check($relink->batch($uid,$root,[$old=>$match[0]['token']],true)['skipped']===1,'changed candidate rejected without scan');
    $copy->putContent($bytes); $scanner->scan($uid,$dest); $sync->process($uid,$bookId($copy));
    $match=$relink->batch($uid,$root,[$old=>''],false)['matches'];
    check(count($match)===1,'unique match available after source is restored');
    $applied=$relink->batch($uid,$root,[$old=>$match[0]['token'],0=>'invalid'],true);
    check($applied['applied']===1 && $applied['skipped']===1,'batch returns separate successful and unresolved counts');
    $sync->process($uid,$old);
    Server::get(\OCA\Library\Service\FilingJobs::class)->background();
    $now=$items->findItem($uid,$old);
    check(str_starts_with($now['cachedPath'],'/Arrivals/Sorted/') && $now['starred'],'destination rule applied to original book');
    check((int)$db->executeQuery('SELECT file_id FROM *PREFIX*library_list_entries WHERE item_id=?',[$old])->fetchOne()===$now['fileId'],'original list membership follows new file identity');
    check($positions->get($uid,$old)===$position,'original reading position survives relink');
    $rules->save($rule,1,'Arrange '.$uid,['folder'=>'%series%','filename'=>'%series_number% - %title%']);
    $volume=$destFolder->newFile('external-volume.epub',epub('Volume','Original',str_replace('content="3"','content="2"',$extra)));
    $scanner->scan($uid,$dest); $sync->discover($uid,$dest);
    $volumeId=$bookId($volume);
    Server::get(\OCA\Library\Service\SeriesStorageService::class)->synchronize($uid,$volumeId);
    $sync->process($uid,$volumeId);
    $jobs=Server::get(\OCA\Library\Service\FilingJobs::class);
    $jobs->background(); $sync->process($uid,$volumeId);
    $partTwo=$home->get('Arrivals/Cycle/2 - Volume.epub');
    $partTwo->putContent(epub('Volume','Original',$extra));
    $scanner->scan($uid,$dest); $sync->process($uid,$volumeId); $jobs->background();
    check($bookId($home->get('Arrivals/Cycle/3 - Volume.epub'))===$volumeId,'external Calibre series number refiles the original book');
    exit;
}
check($sync->status($uid,$root)['policy']['sync_mode']==='legacy','legacy default');
$edit(['title'=>'Earlier catalogue title']);
$hash=hash('sha256',$file->getContent());
$sync->configure($uid,$root,'two-way','keep');
$sync->discover($uid,$root);$process();
check(isset($row()['fields']['title']) && hash('sha256',$file->getContent())===$hash,'opt-in records pre-existing difference without writing');
$sync->decide($uid,$root,$id,'title','file',$row()['fields']['title']['token']);$process();
check($item()['title']==='Start','adopt file title once');
$file->putContent(epub('External title','Original'));
$edit(['publisher'=>'Catalogue press']);
$scan();$process();
check($item()['title']==='External title' && $read()['publisher']==='Catalogue press','independent edits converge in both directions');
$hash=hash('sha256',$file->getContent());$scan();$process();
check($hash===hash('sha256',$file->getContent()) && $row()['status']==='synced','own write is idempotent');
$writeCount=fn()=>(int)$db->executeQuery('SELECT writes FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$id])->fetchOne();
$beforeCount=$writeCount();
$edit(['title'=>'Two fields together','publisher'=>'Temporary press']);
$edit(['publisher'=>'Grouped press']);
$process();
check($read()['title']==='Two fields together' && $read()['publisher']==='Grouped press' && $writeCount()===$beforeCount+1,
    'coalesced edits to two fields use one verified write');
$scan();$process();
check($writeCount()===$beforeCount+1,'an unchanged rescan creates no additional write');
$file->putContent(epub('From file','Catalogue press'));
$edit(['title'=>'From catalogue']);
$scan();$process();
check($read()['title']==='From catalogue' && !isset($row()['fields']['title']),'later catalogue title wins over the observed external edit');
$before=$item();$after=$edit(['publisher'=>'Catalogue only']);ManagedShelfEvents::localOnly($db,$uid,$id,$before,$after);
$scan();$process();
check($read()['publisher']==='Catalogue press' && $item()['publisher']==='Catalogue only','catalogue-only exception survives rescan');
$file->putContent(epub('From catalogue','Externally revised press'));
$scan();$process();
check($read()['publisher']==='Externally revised press' && $item()['publisher']==='Catalogue only' && !isset($row()['fields']['publisher']),
    'a later file edit preserves the accepted local publisher without another conflict');
try {$sync->configure('another-user',$root,'two-way','keep');throw new RuntimeException('Owner check failed');} catch (OutOfBoundsException) {}
$edit(['title'=>'Pending title']);$sync->configure($uid,$root,'import','keep');$sync->discover($uid,$root);$process();
check($read()['title']==='From catalogue','policy switch stops pending file write');
$file->move($folder->getPath().'/renamed.epub');$scan();$process();
check($item()['cachedPath']==='/Books/renamed.epub' && $row()['custom'],'external rename preserves identity and pins custom location');
$folder->newFile('book.epub',epub('Another copy'));$scan();
check((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne()===2,'copy is an independent book');
$paper=$folder->newFile('paper.pdf',paper());
$sideXml='<package version="2.0" xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Standalone</dc:title><meta name="fixture:opaque" content="preserve"/></metadata></package>';
$standalone=$folder->newFile('separate.opf',$sideXml);
$scan();
$sync->configure($uid,$root,'two-way','keep');
$sync->discover($uid,$root);
foreach ([$paper,$standalone] as $node) {
    $book=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$node->getId()])->fetchOne();
    check($book>0,'catalogued '.$node->getName());
    $sync->process($uid,$book);
    $items->updateItem($uid,$book,['publisher'=>'Changed press','classifications'=>['DDC: 401','LCC: P132']]);
    $sync->process($uid,$book);
    $live=$metadata->extract($folder->get($node->getName()));
    check($live['publisher']==='Changed press' && in_array('LCC: P132',$live['classifications'] ?? [],true),'publisher and classifications round-trip for '.$node->getName());
}
check(str_contains($standalone->getContent(),'fixture:opaque'),'unknown OPF metadata survives');
$original=$folder->newFile('relocate.epub',epub('Relocated book'));$scan();
$bookId=fn($n)=>(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$n->getId()])->fetchOne();
$old=$bookId($original);$sync->discover($uid,$root);$sync->process($uid,$old);
$items->setStarred($uid,$old,true);
$original->delete();
$replacement=$folder->newFile('relocate.epub',epub('Independent replacement'));
$copy=$folder->newFile('new-path.epub',epub('Relocated book'));
$scan();
check($items->findItem($uid,$old)['scanStatus']==='missing' && $bookId($replacement)!==$old,'replacement at old path cannot take private state');
$relink=Server::get(\OCA\Library\Service\ShelfRelink::class);
$proposed=$relink->preview($uid,$root,$old,'/Books/new-path.epub');
$copy->putContent(epub('Revised copy'));
try { $relink->apply($uid,$root,$old,$proposed['path'],$proposed['token']);throw new RuntimeException('stale relink accepted'); } catch (DomainException) {}
$proposed=$relink->preview($uid,$root,$old,'/Books/new-path.epub');
$relink->apply($uid,$root,$old,$proposed['path'],$proposed['token']);
check($bookId($copy)===$old && $items->findItem($uid,$old)['starred'],'explicit relink keeps original book and private state');
check(json_decode($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$old])->fetchOne(),true)['custom']===true,'same-shelf relink keeps chosen location');
$source=$folder->newFile('pending-original.epub',epub('Pending original','First press'));$scan();
$pendingId=$bookId($source);$sync->discover($uid,$root);$sync->process($uid,$pendingId);
$bytes=$source->getContent();
$beforePending=$items->findItem($uid,$pendingId);
$afterLocal=$items->updateItem($uid,$pendingId,['title'=>'Keep local title']);
ManagedShelfEvents::localOnly($db,$uid,$pendingId,$beforePending,$afterLocal);
$items->updateItem($uid,$pendingId,['publisher'=>'Pending press']);
$source->delete();$newNode=$folder->newFile('pending-relocated.epub',$bytes);$scan();
$match=$relink->preview($uid,$root,$pendingId,'/Books/pending-relocated.epub');
$relink->apply($uid,$root,$pendingId,$match['path'],$match['token']);
$sync->process($uid,$pendingId);
$newMetadata=$metadata->extract($newNode);
check($bookId($newNode)===$pendingId && $newMetadata['publisher']==='Pending press' && $newMetadata['title']==='Pending original'
    && $items->findItem($uid,$pendingId)['title']==='Keep local title','identical relocated bytes retain pending fields and local-only corrections');
$ambiguous=$folder->newFile('different.pdf',paper('XMP title'));
$paired=$folder->newFile('pair.epub',epub('Embedded title','Publisher'));
$side=$folder->newFile('pair.opf',str_replace('Standalone','Sidecar title',$sideXml));
$scan(); $sync->discover($uid,$root);
foreach ([[$ambiguous,'pdf_sources_disagree'],[$paired,'sidecar_disagrees']] as [$node,$reason]) {
    $book=$bookId($node);$sync->process($uid,$book);
    $rows=$sync->status($uid,$root,'attention',$book-1)['books'];
    check(($rows[0]['fields']['title']['state'] ?? '')===$reason,'show divergent '.$reason.' evidence');
}
$pairedId=$bookId($paired);
$items->updateItem($uid,$pairedId,['publisher'=>'New house']);$sync->process($uid,$pairedId);
check($metadata->extract($paired)['publisher']==='New house' && $metadata->extract($side)['publisher']==='New house','exclusive OPF and embedded publisher converge despite title conflict');
$pairedIssues=fn()=>json_decode($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$pairedId])->fetchOne(),true)['issues'];
$queueEdit=fn(array $before,array $after)=>Server::get(\OCA\Library\Service\FileSyncRuns::class)->queueEdit($uid,$pairedId,$before,$after);
$items->updateItem($uid,$pairedId,['title'=>'Reviewed title'],afterSave:$queueEdit);
$sync->process($uid,$pairedId);
check($metadata->extract($paired)['title']==='Reviewed title' && $metadata->extract($side)['title']==='Reviewed title','explicit field edit converges divergent EPUB and OPF');
$side->putContent(str_replace('Reviewed title','Other editor',$side->getContent()));
$items->updateItem($uid,$pairedId,['title'=>'My correction'],afterSave:$queueEdit);
$side->putContent(str_replace('Other editor','Later external correction',$side->getContent()));
$sync->process($uid,$pairedId);
check(($pairedIssues()['title']['state'] ?? '')==='sidecar_disagrees' && $metadata->extract($side)['title']==='Later external correction','external OPF edit after request remains in review');
$sync->decide($uid,$root,$pairedId,'title','catalogue',$pairedIssues()['title']['token']);
$side->putContent(str_replace('Later external correction','Third external correction',$side->getContent()));
$sync->process($uid,$pairedId);
check($metadata->extract($side)['title']==='Third external correction','stale review choice cannot overwrite a later edit');
$sync->decide($uid,$root,$pairedId,'title','catalogue',$pairedIssues()['title']['token']);
$sync->process($uid,$pairedId);
check($metadata->extract($paired)['title']==='My correction' && $metadata->extract($side)['title']==='My correction' && !isset($pairedIssues()['title']),'reviewed catalogue value converges both destinations');
$pdfIssue=$folder->newFile('magazine.pdf',paper());
$opfIssue=$folder->newFile('magazine.opf',str_replace('Standalone','Outdated heading',$sideXml));
$scan(); $sync->discover($uid,$root);
$magazineId=$bookId($pdfIssue);
$sync->process($uid,$magazineId);
$pdfHash=hash('sha256',$pdfIssue->getContent());
$items->updateItem($uid,$magazineId,['title'=>'Paper'],afterSave:
    fn(array $before,array $after)=>Server::get(\OCA\Library\Service\FileSyncRuns::class)->queueEdit($uid,$magazineId,$before,$after));
$sync->process($uid,$magazineId);
check($metadata->extract($opfIssue)['title']==='Paper' && hash('sha256',$pdfIssue->getContent())===$pdfHash,
    'an explicit correction repairs only the stale companion of an already correct PDF');
$creditXml='<package xmlns="http://www.idpf.org/2007/opf" xmlns:opf="http://www.idpf.org/2007/opf" xmlns:dc="http://purl.org/dc/elements/1.1/" version="2.0"><metadata><dc:creator opf:role="aut" opf:file-as="2019, Nr.3">Nr.3 2019</dc:creator><dc:contributor opf:role="bkp">calibre</dc:contributor></metadata></package>';
$creditTmp=tempnam(sys_get_temp_dir(),'managed-credit');
try {
    $creditWriter=new \OCA\Library\WriteBack\EpubMetadataWriter();
    $creditItem=['_managedShelf'=>true,'title'=>'Issue','authors'=>['Audio Test']];
    file_put_contents($creditTmp,$creditXml);
    $creditWriter->prepareSidecar($creditTmp,$creditItem,['authors']);
    $xml=file_get_contents($creditTmp);
    check(str_contains($xml,'opf:role="aut">Audio Test<') && !str_contains($xml,'file-as') && str_contains($xml,'opf:role="bkp">calibre<'),
        'a single Calibre author can be replaced without inheriting the old sort name or losing a contributor');
    file_put_contents($creditTmp,str_replace('opf:role="aut"','opf:role="trl"',$creditXml));
    try { $creditWriter->prepareSidecar($creditTmp,$creditItem,['authors']); throw new RuntimeException('unexpected translator replacement'); }
    catch (\OCA\Library\WriteBack\ComplexMetadataException $expected) { check(true,'a translator is held for review'); }
} finally { unlink($creditTmp); }
$folder->newFile('pair.pdf',paper());$scan();$items->updateItem($uid,$pairedId,['publisher'=>'Next house']);$sync->process($uid,$pairedId);
check($metadata->extract($side)['publisher']==='New house','shared OPF retained');
$layoutFile=$folder->newFile('before.epub',epub('Layout book'));$scan();
$layoutId=$bookId($layoutFile);
$sync->configure($uid,$root,'two-way','author-title-year');
$sync->discover($uid,$root);$sync->process($uid,$layoutId);
$items->updateItem($uid,$layoutId,['authors'=>['Ada Example'],'title'=>'Changed title','publicationDate'=>'2020']);
Server::get(\OCA\Library\Service\AuthorStorageService::class)->synchronize($uid,$layoutId);
$sync->process($uid,$layoutId);
$jobs=Server::get(\OCA\Library\Service\FilingJobs::class);
for ($i=0;$i<6;$i++) $jobs->background();
$sync->process($uid,$layoutId);
$placed=$items->findItem($uid,$layoutId);
check(str_contains($placed['cachedPath'],'Changed title') && !str_ends_with($placed['cachedPath'],'before.epub'),'verified file write precedes automatic filing');

// The single-book editor defers only the move; the shelf can still sync the saved fields.
$savedFiling = Server::get(\OCA\Library\Service\SavedBookFiling::class);
$offer = null;
$items->updateItem($uid,$layoutId,['title'=>'Deferred title'],$placed['metadataRevision'],afterSave:
    function ($before, $after) use ($savedFiling, $uid, &$offer) { $offer = $savedFiling->offer($uid,$before,$after,null); });
$sync->process($uid,$layoutId);
$jobs->background();
$sync->process($uid,$layoutId);
check($items->findItem($uid,$layoutId)['cachedPath'] === $placed['cachedPath'], 'Save metadata unexpectedly refiled the book');
check($metadata->extract($home->get(ltrim($placed['cachedPath'],'/')))['title'] === 'Deferred title', 'Deferring filing blocked the metadata write');
try {
    $savedFiling->preview($uid, $layoutId+1, $offer['token'], 'author-title-year');
    throw new RuntimeException('Filing offer accepted for another item');
} catch (DomainException $error) { check($error->getMessage()==='Invalid selection','wrong saved offer error'); }
$proposal = $savedFiling->preview($uid, $layoutId, $offer['token'], 'author-title-year');
$job = $savedFiling->refile($uid, $layoutId, $offer['token'], 'author-title-year', $proposal['approval']);
$placed = $items->findItem($uid,$layoutId);
check($job['counts']===['moved'=>1] && $placed['cachedPath']===$proposal['target'], 'Refile now did not apply the saved destination');
try {
    $savedFiling->refile($uid, $layoutId, $offer['token'], 'author-title-year', $proposal['approval']);
    throw new RuntimeException('Filing offer reused after move');
} catch (DomainException $error) { check($error->getMessage()==='Book or sidecar changed','wrong replay error'); }

$originalPath=$placed['cachedPath'];
$source=$home->get(ltrim($originalPath,'/'));
$source->move($folder->getPath().'/custom-layout.epub');
$scan();$sync->process($uid,$layoutId);
$items->updateItem($uid,$layoutId,['title'=>'Independent revision']);
$sync->process($uid,$layoutId);$jobs->background();
check($folder->nodeExists('custom-layout.epub'),'another edit respects a custom location');
$live=$items->findItem($uid,$layoutId);
$transfer=Server::get(\OCA\Library\Service\FilingTransfer::class);
$proposal=$transfer->inlinePreview($uid,$layoutId,[],false,'author-title-year');
$target=$proposal['target'] ?? throw new RuntimeException('missing target');
$targetFolder=$home->get(trim(dirname($target),'/'));
$collision=$targetFolder->newFile(basename($target),'reserved destination');
$sync->decide($uid,$root,$layoutId,'','layout','');$sync->process($uid,$layoutId);
$result=$sync->status($uid,$root,'attention',$layoutId-1)['books'][0] ?? [];
check(($result['error'] ?? '')==='filing_blocked' && $collision->getContent()==='reserved destination' && $folder->nodeExists('custom-layout.epub'),'destination collision preserves both files and reports the failed move');
$collision->delete();
$sync->decide($uid,$root,$layoutId,'','retry','');$sync->process($uid,$layoutId);
$sync->configure($uid,$root,'legacy','keep');$jobs->background();
check($folder->nodeExists('custom-layout.epub'),'disabling managed sync cancels an unstarted move');

$sync->configure($uid,$root,'import','author-title-year');
check($sync->status($uid,$root)['policy']['sync_layout']==='author-title-year','writable import-only shelf can independently request automatic layout');
$sync->configure($uid,$root,'two-way','keep');
$sync->discover($uid,$root);$sync->process($uid,$layoutId);
$node=$folder->get('custom-layout.epub');
$items->updateItem($uid,$layoutId,['publisher'=>'Resumed publishing']);
$documents=Server::get(\OCA\Library\Service\FileSyncDocuments::class);
$plan=$documents->inspect($uid,$layoutId,['publisher'],managed:true);
$run=bin2hex(random_bytes(16));
$evidence=json_decode($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$layoutId])->fetchOne(),true,64,JSON_THROW_ON_ERROR);
$evidence['intent']=['field'=>'publisher','value'=>['Resumed publishing'],'plan'=>$plan,'run'=>$run];
$db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=? WHERE user_id=? AND item_id=?',[json_encode($evidence,JSON_THROW_ON_ERROR),$uid,$layoutId]);
$documents->execute($uid,$run,$layoutId,$plan,false);
$afterWrite=hash('sha256',$node->getContent());
$sync->process($uid,$layoutId);$sync->process($uid,$layoutId);
$writeCount=$db->executeQuery('SELECT writes FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$layoutId])->fetchOne();
check((int)$writeCount===1 && hash('sha256',$node->getContent())===$afterWrite && $metadata->extract($node)['publisher']==='Resumed publishing','restart after file replacement recognises the receipt without rewriting');
$items->updateItem($uid,$layoutId,['publisher'=>'First installed revision']);
$plan=$documents->inspect($uid,$layoutId,['publisher'],managed:true);
$run=bin2hex(random_bytes(16));
$evidence=json_decode($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$layoutId])->fetchOne(),true,64,JSON_THROW_ON_ERROR);
$evidence['intent']=['fields'=>['publisher'=>['value'=>['First installed revision']]],'plan'=>$plan,'run'=>$run];
$db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=? WHERE item_id=?',[json_encode($evidence,JSON_THROW_ON_ERROR),$layoutId]);
$documents->execute($uid,$run,$layoutId,$plan,false);
$items->updateItem($uid,$layoutId,['publisher'=>'Later catalogue edit']);
$sync->process($uid,$layoutId);
$recovered=$db->executeQuery('SELECT writes,evidence FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$layoutId])->fetchAssociative();
check((int)$recovered['writes']===3 && !isset(json_decode($recovered['evidence'],true)['intent']) && $metadata->extract($node)['publisher']==='Later catalogue edit',
    'restart verifies the installed revision before publishing a later catalogue edit');
$db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=? WHERE item_id=?',[json_encode($evidence,JSON_THROW_ON_ERROR),$layoutId]);
$known=$node->getContent();
$unexpected=epub('External replacement','Third party');
$node->putContent($unexpected);
$sync->process($uid,$layoutId);
$held=json_decode($db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$layoutId])->fetchOne(),true,64,JSON_THROW_ON_ERROR);
check(($held['error'] ?? null)==='recovery_required' && $held['intent']['run']===$run && $node->getContent()===$unexpected,
    'an unexpected replacement remains untouched and retains its recovery receipt');
$node->putContent($known);
$db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=? WHERE item_id=?',[$recovered['evidence'],$layoutId]);
$folder->move($home->getPath().'/Offline');
$sync->process($uid,$layoutId);
$offline=$sync->status($uid,$root,'attention',$layoutId-1)['books'][0] ?? [];
check(!empty($offline['error']) && $offline['last_ok']>0,'unavailable shelf retains the last successful reconciliation');
check($offline['attention_group']==='retry' && (int)$offline['due_at']>=time()+50 && (int)$offline['due_at']<=time()+70,
    'an unavailable publication has a persisted one-minute retry');
for ($failure=2;$failure<=6;$failure++) $sync->process($uid,$layoutId);
$parked=$sync->status($uid,$root,'blocked',$layoutId-1)['books'][0] ?? [];
check($parked['retryExhausted'] && (int)$parked['due_at']===-1,'repeated transient failures stop consuming worker time');
$sync->decide($uid,$root,$layoutId,'','retry','');
$sync->process($uid,$layoutId);
$restarted=$sync->status($uid,$root,'retry',$layoutId-1)['books'][0] ?? [];
check((int)$restarted['due_at']<=time()+70 && !$restarted['retryExhausted'],'explicit retry starts a fresh retry budget');
$home->get('Offline')->move($home->getPath().'/Books');
$sync->process($uid,$layoutId);
check($items->findItem($uid,$layoutId)['publisher']==='Later catalogue edit' && $home->get('Books/custom-layout.epub')->getContent()===$known,'returning shelf resumes without recreating the source');

$inner=$home->get('Books')->newFolder('Nested');
$nestedRoot=$roots->saveRoot($uid,'/Books/Nested')['id'];
$nestedFile=$inner->newFile('edition.epub',epub('Nested before'));
$scanner->scan($uid,$nestedRoot);
$nestedBook=$bookId($nestedFile);
$items->updateItem($uid,$nestedBook,['title'=>'Previous correction']);
$sync->configure($uid,$nestedRoot,'import','keep');
$scanner->scan($uid,$root);$scanner->scan($uid,$nestedRoot);
$sync->discover($uid,$nestedRoot);$sync->process($uid,$nestedBook);
check((int)ManagedShelfEvents::policy($db,$uid,$nestedBook)['id']===$nestedRoot,'nested shelf owns the effective policy after parent scan');
$sync->initialBatch($uid,$nestedRoot,'file');
$sync->background(1);$sync->process($uid,$nestedBook);
check($items->findItem($uid,$nestedBook)['title']==='Nested before','one-time import applies the observed initial difference');

$policyFolder=$home->newFolder('Conflict policy');
$policyRoot=$roots->saveRoot($uid,'/Conflict policy')['id'];
$primary=$policyFolder->newFile('issue.epub',epub('Policy issue','Embedded publisher'));
$companion=$policyFolder->newFile('issue.opf',str_replace('Standalone</dc:title>','Policy issue</dc:title><dc:publisher>Sidecar publisher</dc:publisher>',$sideXml));
$scanner->scan($uid,$policyRoot);
$policyBook=$bookId($primary);
$sync->configure($uid,$policyRoot,'two-way','keep');
$sync->discover($uid,$policyRoot);
$sync->process($uid,$policyBook);
$review=$sync->status($uid,$policyRoot,'decision');
check($review['policy']['conflict_policy']==='review' && (int)($review['attentionCounts']['decision'] ?? 0)===1 && (int)$review['books'][0]['item_id']===$policyBook,'new shelves ask for a decision on conflicting publishers');
$winner=$items->findItem($uid,$policyBook)['publisher'];
$sync->setConflictPolicy($uid,$policyRoot,'catalogue');
$sync->process($uid,$policyBook);
check($metadata->extract($primary)['publisher']===$winner && $metadata->extract($companion)['publisher']===$winner,'catalogue wins brings both representations into agreement');
check($sync->status($uid,$policyRoot,'decision')['policy']['sync_epoch']===$review['policy']['sync_epoch'],'changing the conflict rule preserves the shelf epoch');
$companion->putContent(str_replace($winner,'External correction',$companion->getContent()));
$sync->process($uid,$policyBook);
check($items->findItem($uid,$policyBook)['publisher']==='External correction' && $metadata->extract($primary)['publisher']==='External correction','a subsequent edit to the companion updates the catalogue and primary');
$items->updateItem($uid,$policyBook,['publisher'=>'']);
$sync->process($uid,$policyBook);
check(empty($metadata->extract($primary)['publisher']) && empty($metadata->extract($companion)['publisher']),'an empty catalogue publisher clears both representations');
$primary->putContent(epub('Policy issue','From embedded metadata'));
$sync->process($uid,$policyBook);
check($items->findItem($uid,$policyBook)['publisher']==='From embedded metadata' && $metadata->extract($companion)['publisher']==='From embedded metadata','an independent edit to the primary updates the catalogue and companion');
$writesBefore=array_sum(array_column($sync->status($uid,$policyRoot)['counts'],'writes'));
$sync->process($uid,$policyBook);
check(array_sum(array_column($sync->status($uid,$policyRoot)['counts'],'writes'))===$writesBefore,'an unchanged pair produces no additional verified writes');
check(\OCA\Library\Service\ShelfAttention::group(['error'=>'backup_budget'])==='retry' && \OCA\Library\Service\ShelfAttention::group(['issues'=>['title'=>['state'=>'protected_pdf']]])==='blocked','retryable and blocked books have distinct groups');
check($sync->status($uid,$root)['policy']['conflict_policy']==='review','the conflict policy applies only to the selected shelf');

$recipient=Server::get(IUserManager::class)->createUser('sync-reader-'.bin2hex(random_bytes(5)),bin2hex(random_bytes(16)));
$lists=Server::get(\OCA\Library\Service\PersonalListService::class);
$list=$lists->create($uid,'Reading selection','');
$lists->add($uid,$list['id'],$list['revision'],[$nestedBook]);
$sharing=Server::get(\OCA\Library\Service\RootShareService::class);
$reader=$recipient->getUID();
$preview=$sharing->previewGrant($uid,$nestedRoot,$reader,'library_only',$list['id']);
$grant=$sharing->grant($uid,$nestedRoot,$reader,(int)$preview['rootFileId'],'library_only',$list['id'],$preview['selectionHash']);
Server::get(IUserSession::class)->setUser($recipient);
check($sharing->book($reader,$grant['id'],$nestedBook)!==null,'recipient can browse the granted book');
try { $sync->status($reader,$nestedRoot); throw new RuntimeException('leaked sync status'); } catch (OutOfBoundsException) {}
try { $sync->configure($reader,$nestedRoot,'two-way','keep'); throw new RuntimeException('recipient changed policy'); } catch (OutOfBoundsException) {}
check($items->findItem($reader,$nestedBook)===null,'read-only grant does not expose owner reconciliation or editing');
