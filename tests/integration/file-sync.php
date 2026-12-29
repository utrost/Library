<?php
declare(strict_types=1);
// Only on a disposable Nextcloud. Creates two fixture roots and never selects other files.
use OCP\{Server,IDBConnection,IConfig};
use OCP\Files\IRootFolder;
use OCA\Library\Service\{FileSyncRuns,RootService,LibraryScanner,ItemService,AuthorStorageService,FileSyncDocuments};
use OCA\Library\WriteBack\EpubMetadataWriter;

define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);exit(1);});
$uid=getenv('LIBRARY_FIXTURE_USER') ?: throw new RuntimeException('fixture user required');
// This fixture also exercises optional post-verification restore.
Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','keep_verified_sync_originals','1');
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label);echo "PASS $label\n"; }
$files=Server::get(IRootFolder::class)->getUserFolder($uid);
$items=Server::get(ItemService::class);$db=Server::get(IDBConnection::class);$runs=Server::get(FileSyncRuns::class);
function finish(string $id): array {
    global $uid,$runs;
    for ($i=0;$i<15;$i++) {
        $runs->advance($uid,$id);$d=$runs->detail($uid,$id,1);
        if ($d['paused'] || !in_array($d['phase'],['edit_queued','manual_compare','previewing','applying','restoring'])) return $d;
    }
    throw new RuntimeException('Fixture run stuck');
}
function changedDestinations(array $review): array {
    $choices = [];
    foreach ($review['rows'] as $row) {
        if ($row['status'] !== 'conflict') continue;
        foreach ($row['destinations'] as $dest) {
            if ($dest['differs']) $choices[] = $row['item'].':'.$dest['format'];
        }
    }
    return $choices;
}
function scanRoot($folder): array {
    global $uid,$db;
    $root=Server::get(RootService::class)->saveRoot($uid,'/'.$folder->getName());
    // Exercise an existing shelf created before embedded destinations became the default.
    \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
    Server::get(LibraryScanner::class)->scan($uid,$root['id']);
    $rows=$db->executeQuery('SELECT i.id,f.extension FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.root_id=?',[$uid,$root['id']])->fetchAllAssociative();
    return array_map('intval',array_column($rows,'id','extension'));
}
$folder=$files->newFolder('Sync fixtures '.bin2hex(random_bytes(5)));
$meta='<package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uid"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="uid">urn:fixture:unique</dc:identifier><dc:title>Old title</dc:title><dc:language>en</dc:language><dc:creator>First Author</dc:creator><dc:creator>Second Author</dc:creator><dc:identifier>ISBN:9780306406157</dc:identifier><meta name="fixture:untouched" content="preserve"/></metadata><manifest><item id="c" href="c.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="c"/></spine></package>';
$tmp=tempnam(sys_get_temp_dir(),'sync-');
$zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);$zip->addFromString('mimetype','application/epub+zip');$zip->setCompressionName('mimetype',ZipArchive::CM_STORE);
$zip->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf"/></rootfiles></container>');
$zip->addFromString('package.opf',$meta);$zip->addFromString('c.xhtml','<html xmlns="http://www.w3.org/1999/xhtml"><body>Fixture</body></html>');$zip->close();
$folder->newFile('book.epub',file_get_contents($tmp));unlink($tmp);
$pdf="%PDF-1.4\n";$offsets=[];
foreach (['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Count 1 /Kids [3 0 R] >>','<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>'] as $i=>$obj) {
    $offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n$obj\nendobj\n";
}
$start=strlen($pdf);$pdf.="xref\n0 4\n0000000000 65535 f \n";foreach ($offsets as $off) $pdf.=sprintf("%010d 00000 n \n",$off);
$pdf.="trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n$start\n%%EOF\n";
$folder->newFile('journal.pdf',$pdf);$folder->newFile('journal.opf',$meta);
$ids=scanRoot($folder);
$fields=EpubMetadataWriter::syncFields();
$values=['title'=>'Reviewed title','publication'=>'Journal','publicationDate'=>'2017-03','printedIssue'=>'No. 064',
    'coverDateLabel'=>'März–April 2017','coverDateEnd'=>'2017-04','seriesNumber'=>'67','language'=>'en','publisher'=>'Publisher','description'=>'Review text','subjects'=>['Science','Art']];
foreach ($ids as $id) {
    $old=$items->findItem($uid,$id);
    $items->updateItem($uid,$id,array_merge($old,$values));
    Server::get(AuthorStorageService::class)->synchronize($uid,$id);
}
$selection=['ids'=>array_values($ids),'fields'=>$fields];
$before=[];foreach ($folder->getDirectoryListing() as $file) $before[$file->getName()]=hash('sha256',$file->getContent());
$run=$runs->create($uid,[],$selection);$review=finish($run);
check(($review['counts']['conflict']??0)===2,'two reviewed collisions '.json_encode(array_column($review['rows'],'reason')));
check(count(array_filter($review['rows'],fn($r)=>count($r['destinations'])===2))===1,'paired OPF appears in preview');
try { $runs->command($uid,$run,'approve'); throw new RuntimeException('implicit collision approval'); } catch (DomainException) {}
foreach ($before as $name=>$hash) check(hash('sha256',$folder->get($name)->getContent())===$hash,'preview preserved '.$name);
$runs->command($uid,$run,'approve',changedDestinations($runs->detail($uid,$run,1)));
$runs->command($uid,$run,'pause');check(finish($run)['paused'],'pause before writing');$runs->command($uid,$run,'resume');
$config=Server::get(IConfig::class);$config->setAppValue('library','file_sync_backup_bytes','1');
try { check(finish($run)['reason']==='backup_budget','low budget pauses work'); } finally { $config->deleteAppValue('library','file_sync_backup_bytes'); }
$runs->command($uid,$run,'resume');
$config->setAppValue('library','file_sync_min_free_bytes',(string)(PHP_INT_MAX-10737418240));
try { check(finish($run)['reason']==='insufficient_space','insufficient free disk pauses before source writes'); }
finally { $config->deleteAppValue('library','file_sync_min_free_bytes'); }
$runs->command($uid,$run,'resume');
$done=finish($run);
check(($done['counts']['applied']??0)===2,'paired apply '.json_encode(array_column($done['rows'],'reason')));
$changeHistory = Server::get(\OCA\Library\Service\ChangeHistoryService::class);
function eventsFor(string $run, int $item, string $kind, string $outcome): array {
    global $changeHistory, $uid;
    return array_values(array_filter($changeHistory->page($uid,$item)['rows'], static function(array $row) use ($run,$kind,$outcome): bool {
        $source = $row['changes']['source'];
        return $row['kind'] === $kind && ($source['runId'] ?? null) === $run && $source['outcome'] === $outcome;
    }));
}
$writes = eventsFor($run, $ids['pdf'], 'source_write', 'applied');
$formats = array_column(array_column(array_column($writes,'changes'),'source'),'format');
sort($formats);
check($formats === ['opf','pdf'], 'verified PDF and OPF writes have distinct receipts');
check(count(eventsFor($run,$ids['pdf'],'file_check','conflict')) >= 1, 'conflict retains observed and proposed values');
check($runs->detail($uid,$run,1,'',$ids['pdf'])['rows'][0]['item'] === $ids['pdf'], 'focused review opens the affected book');
check($changeHistory->page('other-history-owner',$ids['pdf'])['rows'] === [], 'other account cannot read file history');
check(str_contains($folder->get('journal.opf')->getContent(),'fixture:untouched'),'unrelated sidecar XML preserved');
$again=finish($runs->create($uid,[],$selection));
check(($again['counts']['unchanged']??0)===2,'second preview has zero file writes '.json_encode(array_column($again['rows'],'reason')));
$fresh=$files->newFolder('Sync fresh '.bin2hex(random_bytes(5)));
foreach ($folder->getDirectoryListing() as $file) $fresh->newFile($file->getName(),$file->getContent());
// Also import the PDF without its OPF so sidecar precedence cannot hide XMP defects.
$bare=$files->newFolder('Sync bare '.bin2hex(random_bytes(5)));$bare->newFile('bare.pdf',$folder->get('journal.pdf')->getContent());
foreach ([...array_values(scanRoot($fresh)),...array_values(scanRoot($bare))] as $id) {
    $got=$items->findItem($uid,$id);
    foreach ($values as $key=>$v) {
        if ($key==='subjects') { $v=$values[$key];sort($v);sort($got[$key]); }
        check($got[$key]===$v,'fresh '.$got['extension'].' import '.$key.' '.json_encode($got[$key]));
    }
    check($got['authors']===['First Author','Second Author'],'fresh author order');
    check(in_array('9780306406157',array_column($got['identifiers'],'normalizedValue'),true),'fresh ISBN');
}
$written=$folder->get('journal.opf')->getContent();
$folder->get('journal.opf')->putContent($written.'<!-- external edit -->');
$runs->command($uid,$run,'restore');
$mixed=finish($run);
check(($mixed['counts']['restored']??0)===1 && ($mixed['counts']['restore_failed']??0)===1,'mixed restore details');
$history=array_column($runs->recent($uid),null,'id')[$run];
check($history['counts']['restored']===1 && $history['counts']['restore_failed']===1,'mixed restore counts survive reopening');
$folder->get('journal.opf')->putContent($written);
$runs->command($uid,$run,'restore');$restored=finish($run);
check(($restored['counts']['restored']??0)===2,'retry restores only the remaining book');
foreach ($before as $name=>$hash) check(hash('sha256',$folder->get($name)->getContent())===$hash,'restored exact '.$name);
$partial = $runs->create($uid, [], $selection);
finish($partial);
try { $runs->command($uid, $partial, 'approve', ['123456789:epub']); throw new RuntimeException('invalid approval accepted'); } catch (DomainException) {}
$runs->command($uid, $partial, 'approve', [$ids['pdf'].':opf']);
$done = finish($partial);
check($done['counts']['applied'] === 1 && $done['counts']['skipped'] === 1, 'only selected destination applied');
foreach ($before as $name => $hash) check((hash('sha256', $folder->get($name)->getContent()) !== $hash) === ($name === 'journal.opf'), 'selection scope '.$name);
$runs->command($uid, $partial, 'restore');
finish($partial);
foreach ($before as $name => $hash) check(hash('sha256', $folder->get($name)->getContent()) === $hash, 'selective restore '.$name);

$run=$runs->create($uid,[],['ids'=>[$ids['pdf']],'fields'=>['title']]);
finish($run);$runs->command($uid,$run,'approve',changedDestinations($runs->detail($uid,$run,1)));$folder->get('journal.opf')->putContent(str_replace('Old title','External edit',$meta));
$d=finish($run);
check(($d['counts']['changed']??0)===1 && $folder->get('journal.pdf')->getContent()===$pdf,'stale companion prevents primary write');
$folder->get('journal.opf')->putContent($meta);
$id=$ids['pdf'];
$run=$runs->create($uid,[],['ids'=>[$id],'fields'=>['title']]);
finish($run);$runs->command($uid,$run,'approve',changedDestinations($runs->detail($uid,$run,1)));
$row=json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND item_id=?',[$run,$id])->fetchOne(),true,64,JSON_THROW_ON_ERROR);
$docs=Server::get(FileSyncDocuments::class);
[$item,$targets]=(new ReflectionMethod($docs,'layout'))->invoke($docs,$uid,$id);
foreach ($targets as $format=>$node) {
    $key=substr(hash('sha256',$run.':'.$id.':'.$format),0,32);
    (new ReflectionMethod($docs,'stage'))->invoke($docs,$uid,$id,$item,$node,$format,$row['values'],$key,$row['destinations'][$format],$run,null,null,\OCA\Library\WriteBack\FileWriteOperation::Metadata);
    if ($format==='pdf') $primary=$key;
}
$writer=Server::get(\OCA\Library\Service\WriteBackService::class);
$backup = $writer->backup($uid, $primary);
$bytes = $backup->getContent();
$backup->putContent('Disposable invalid backup');
check((finish($run)['counts']['failed'] ?? 0) === 1, 'pre-write verification rejects invalid backup');
check($folder->get('journal.pdf')->getContent() === $pdf, 'failed preflight leaves source intact');
$runs->command($uid,$run,'retry');
check((finish($run)['counts']['failed'] ?? 0) === 1, 'same failed preflight can retry');
$failures = eventsFor($run,$id,'file_check','failed');
check(count($failures) === 1 && $failures[0]['changes']['source']['format'] === 'pdf', 'repeated failure is recorded once for the failing destination');
$backup->putContent($bytes);
$runs->command($uid,$run,'retry');
$writer->apply($uid,$primary,false,true);
$interrupted=$folder->get('journal.pdf')->getContent();
check($interrupted!==$pdf && $folder->get('journal.opf')->getContent()===$meta,'interruption after document before companion');
check((finish($run)['counts']['applied']??0)===1 && $folder->get('journal.pdf')->getContent()===$interrupted && str_contains($folder->get('journal.opf')->getContent(),'Reviewed title'),'restart resumes and verifies both destinations');
$runs->command($uid,$run,'restore');check((finish($run)['counts']['restored']??0)===1,'restore resumed pair');
$folder->newFile('metadata.opf',$meta);
$d=finish($runs->create($uid,[],['ids'=>[$id],'fields'=>['title']]));
check(($d['counts']['unsupported']??0)===1 && $d['rows'][0]['reason']==='ambiguous_sidecar','ambiguous companion held');
$folder->get('metadata.opf')->delete();
$naming=bin2hex(random_bytes(16));
$db->executeStatement('INSERT INTO *PREFIX*library_naming_runs (id,user_id,status,spec,enabled,created_at) VALUES (?,?,?,?,0,?)',[$naming,$uid,'applied','{}',time()]);
$db->executeStatement('INSERT INTO *PREFIX*library_naming_rows (run_id,item_id,status,payload) VALUES (?,?,?,?)',[$naming,$ids['epub'],'applied',json_encode(['changes'=>['printedIssue'=>['before'=>'','after'=>'No. 064']]])]);
$d=finish($runs->create($uid,[],['namingRun'=>$naming]));
check(count($d['rows'])===1 && array_keys($d['rows'][0]['values'])===['printedIssue'],'completed naming run selects only changed fields');
$folder->get('journal.opf')->putContent(str_replace('</metadata>','<Signature xmlns="http://www.w3.org/2000/09/xmldsig#"/></metadata>',$meta));
$d=finish($runs->create($uid,[],['ids'=>[$ids['pdf']],'fields'=>['title']]));
check(($d['counts']['unsupported']??0)===1 && $d['rows'][0]['reason']==='protected_opf','signed companion holds document');

function queueSavedEdit(int $id, array $metadata): bool {
    global $uid, $items, $runs;
    $current = $items->findItem($uid, $id);
    $queued = false;
    $items->updateItem($uid, $id, $metadata, $current['metadataRevision'], afterSave: function (array $before, array $after) use ($uid, $id, $runs, &$queued): void {
        $queued = $runs->queueEdit($uid, $id, $before, $after);
    });
    return $queued;
}

function editRun(): array {
    global $uid, $runs;
    return array_values(array_filter($runs->recent($uid), static fn (array $run): bool => $run['phase'] === 'edit_queued'));
}

$epubId = $ids['epub'];
$source = $folder->get('book.epub');
$original = $source->getContent();
$items->updateItem($uid, $epubId, ['title' => 'Old title']);
check(!queueSavedEdit($epubId, ['personalRating' => 3]) && editRun() === [], 'personal metadata leaves the write-back queue empty');
check(queueSavedEdit($epubId, ['title' => 'First queued title']), 'saved title enters queue');
$editId = editRun()[0]['id'];
check(queueSavedEdit($epubId, ['title' => 'Latest queued title', 'publisher' => 'Queued Publisher']), 'second approved edit enters queue');
check(array_column(editRun(), 'id') === [$editId] && $source->getContent() === $original, 'pending edits coalesce without writing during save');
$latestEdit = $changeHistory->page($uid,$epubId)['rows'][0];
check($latestEdit['changes']['requestedRun'] === $editId, 'edit records its requested sync before the worker runs');
$older=[];
for ($n=1;$n<=9;$n++) {
    $old=$runs->compareEdited($uid,[],[$epubId]);
    $db->executeStatement('UPDATE *PREFIX*library_file_sync SET created_at=? WHERE id=?',[$n,$old]);
    $older[]=$old;
}
$db->executeStatement('UPDATE *PREFIX*library_file_sync SET created_at=10 WHERE id=?',[$editId]);
$runs->background(1);
$ordinary=$runs->detail($uid,$editId,1);
$oldest=$runs->detail($uid,$older[0],1);
check(($ordinary['counts']['applied'] ?? 0)===1 && empty($oldest['counts']['seed']) && !empty($oldest['rows']),
    'a new edit is installed and the oldest bulk comparison advances in the same worker round');
foreach ($older as $old) $runs->command($uid,$old,'cancel');
$queued = finish($editId);
check(($queued['counts']['applied'] ?? 0) === 1 && count($queued['rows'][0]['destinations']) === 1, 'matching catalogue and file baseline applies automatically '.json_encode(array_column($queued['rows'], 'reason')));
$writes = eventsFor($editId,$epubId,'source_write','applied');
check(count($writes) === 1,'one verified outcome for a coalesced edit');
$editEvent = $writes[0]['changes']['source']['catalogueEventId'];
$rows = array_column($changeHistory->page($uid,$epubId)['rows'],null,'id');
check($rows[$editEvent]['changes']['after']['title'] === 'Latest queued title'
    && $rows[$editEvent]['changes']['fileOutcomes']['epub']['eventId'] === $writes[0]['id'], 'verified file write links to exact committed edit');
$previousFileEvent = $rows[$editEvent]['changes']['fileOutcomes']['epub'];
check(in_array('title',$previousFileEvent['fields'],true), 'catalogue summary identifies which edited fields reached the file');
finish($runs->create($uid,[],['ids'=>[$epubId],'fields'=>['language']]));
$rows = array_column($changeHistory->page($uid,$epubId)['rows'],null,'id');
check($rows[$editEvent]['changes']['fileOutcomes']['epub'] === $previousFileEvent, 'unrelated comparison at the same revision cannot replace edit evidence');
$content = $folder->get('book.epub')->getContent();
check($content !== $original && $queued['rows'][0]['destinations'][0]['after']['title'] === ['Latest queued title'], 'worker writes the latest approved value');

check(queueSavedEdit($epubId, ['title' => 'Stale queued title']), 'another edit enters queue');
$stale = editRun()[0]['id'];
$folder->get('book.epub')->putContent($original);
$result = finish($stale);
check(($result['counts']['changed'] ?? 0) === 1 && $result['rows'][0]['reason'] === 'source_changed' && $folder->get('book.epub')->getContent() === $original, 'external edit after queueing keeps its bytes');

check(queueSavedEdit($epubId, ['title' => 'Conflicting queued title']), 'different embedded value is eligible for comparison');
$conflict = finish(editRun()[0]['id']);
check(in_array('approve', $conflict['allowedActions'], true) && in_array('cancel', $conflict['allowedActions'], true)
    && !in_array('restore', $conflict['allowedActions'], true), 'conflict offers review actions only');
try {
    $runs->command($uid, $conflict['id'], 'pause');
    throw new RuntimeException('Stale pause was accepted after preview finished');
} catch (DomainException $error) {
    check($error->getMessage() === 'invalid_transition', 'stale preview command is rejected');
}
check($conflict['phase'] === 'review' && ($conflict['counts']['conflict'] ?? 0) === 1 && $folder->get('book.epub')->getContent() === $original, 'different embedded value requires explicit replacement review');
check(queueSavedEdit($epubId, ['title' => 'Pending catalogue title']), 'catalogue-stale test enters queue');
$stale = editRun()[0]['id'];
$items->updateItem($uid, $epubId, ['title' => 'Later catalogue edit']);
$result = finish($stale);
check(($result['counts']['changed'] ?? 0) === 1 && $result['rows'][0]['reason'] === 'metadata_changed' && $folder->get('book.epub')->getContent() === $original, 'later catalogue edit remains outside the approval');

// Earlier catalogue-only edits on separate books must never share field selections.
$historyFolder = $files->newFolder('Manual sync '.bin2hex(random_bytes(5)));
$tmp = tempnam(sys_get_temp_dir(), 'manual-sync-');
file_put_contents($tmp, $original);
$zip = new ZipArchive();
$zip->open($tmp);
$zip->addFromString('package.opf', str_replace('</metadata>', '<dc:description> </dc:description></metadata>', $meta));
$zip->close();
$historyFolder->newFile('manual.epub', file_get_contents($tmp));
unlink($tmp);
$historyFolder->newFile('manual.pdf', $pdf);
$history = scanRoot($historyFolder);
$items->updateItem($uid, $history['pdf'], ['publisher' => 'Manual PDF Publisher']);
$items->updateItem($uid, $history['epub'], ['description' => 'Manual EPUB Description']);
$filters = ['manuallyEdited'=>'1', 'shelf'=>'/' . $historyFolder->getName()];
$sidecar = $historyFolder->newFile('manual.opf', $meta);
$previewId = $runs->compareEdited($uid, $filters, null);
$preview = finish($previewId);
check($preview['phase']==='review' && ($preview['counts']['ready'] ?? 0)===2 && $preview['backupBytes']>0,
    'historical comparison stops for approval and estimates recovery bytes');
foreach ($preview['rows'] as $candidate) check(count($candidate['destinations'])===1 && $candidate['destinations'][0]['format']!=='opf',
    'each compared book has exactly one embedded destination');
check($historyFolder->get('manual.pdf')->getContent()===$pdf && $sidecar->getContent()===$meta,'comparison preserves book and OPF bytes');
$savedFields=$db->executeQuery('SELECT protected_fields_json FROM *PREFIX*library_items WHERE id=?',[$history['pdf']])->fetchOne();
foreach ([['publisher','publicationType'],['publicationType']] as $fields) {
    $db->executeStatement('UPDATE *PREFIX*library_items SET protected_fields_json=? WHERE id=?',[json_encode($fields,JSON_THROW_ON_ERROR),$history['pdf']]);
    $partial=finish($runs->compareEdited($uid,[],[$history['pdf']]));
    $result=$partial['rows'][0];
    check($result['unsupportedFields']===['publicationType'] && ($result['status']===(count($fields)===2 ? 'ready':'unsupported')),
        'an unmapped historical field stays visible independently of other approved fields');
    if ($result['status']==='unsupported') check($partial['backupBytes']===0 && !$result['destinations'],'an unmapped-only selection stages no book or backup');
}
$db->executeStatement('UPDATE *PREFIX*library_items SET protected_fields_json=? WHERE id=?',[$savedFields,$history['pdf']]);
$staleId=$runs->compareEdited($uid, [], [$history['pdf']]);
$items->updateItem($uid,$history['pdf'],['publisher'=>'Edited after selection']);
check((finish($staleId)['counts']['changed'] ?? 0)===1,'an edit after selection requires a new comparison');
$runs->command($uid,$previewId,'approve');
$applied=finish($previewId);
check(($applied['counts']['changed'] ?? 0)===1 && ($applied['counts']['applied'] ?? 0)===1 && $sidecar->getContent()===$meta,
    'apply revalidates the frozen revision and leaves the external OPF untouched');
$runs->command($uid,$previewId,'restore');
finish($previewId);
$sidecar->delete();
$items->updateItem($uid,$history['pdf'],['publisher'=>'Manual PDF Publisher']);
$manualId = $runs->syncManualEdits($uid, $filters, null);
$other = $historyFolder->newFile('later.pdf', $pdf);
$laterIds = scanRootExisting($historyFolder);
$items->updateItem($uid, $laterIds['later.pdf'], ['publisher'=>'Outside frozen selection']);
$done = finish($manualId);
check(($done['counts']['applied'] ?? 0) === 2, 'filtered selection freezes both edited books');
foreach ($done['rows'] as $row) {
    $expectedField = $row['item'] === $history['pdf'] ? 'publisher' : 'description';
    check(array_keys($row['values']) === [$expectedField], 'only recorded fields reach each file');
}
check($other->getContent() === $pdf, 'later match remains byte identical');
$done = finish($runs->syncManualEdits($uid, [], array_values($history)));
check(($done['counts']['unchanged'] ?? 0) === 2, 'already-synced edited books remain selectable');
$items->updateItem($uid, $history['epub'], ['title'=>'Conflicting title']);
$legacy = $history['pdf'];
$db->executeStatement('UPDATE *PREFIX*library_items SET protected_fields_json=NULL WHERE user_id=? AND id=?', [$uid,$legacy]);
$runId = $runs->syncManualEdits($uid, [], array_values($history));
$review = finish($runId);
check($review['phase'] === 'review' && $review['counts']['conflict'] === 1 && $review['counts']['fields_needed'] === 1, 'conflicts and unknown fields require decisions');
$runs->chooseFields($uid, $runId, ['item'=>$legacy,'fields'=>['publisher']]);
$review = finish($runId);
check($review['counts']['unchanged'] === 1 && $review['counts']['conflict'] === 1, 'legacy field selection reviews only requested fields');
try {
    $runs->syncManualEdits($uid.'-other-account', [], [$legacy]);
    throw new RuntimeException('foreign book unexpectedly selected');
} catch (DomainException $e) { check($e->getMessage()==='empty_selection','foreign account cannot select an owned book'); }

// The PDF starts with an empty embedded bibliography. Its sidecar carries a file-only LCC.
$books = $files->newFolder('Classification sync '.bin2hex(random_bytes(5)));
$sideMeta = str_replace('</metadata>', '<dc:subject>Photography</dc:subject><meta name="ebooksorter:bibliography" content="{&quot;lc_classifications&quot;:[&quot;TR145&quot;],&quot;extra&quot;:&quot;keep&quot;}"/></metadata>', $meta);
$books->newFile('camera.pdf', $pdf);
$sidecar = $books->newFile('camera.opf', $sideMeta);
$books->newFile('another.epub', $original);
$classIds = scanRoot($books);
$targetIds = [$classIds['pdf'], $classIds['epub']];
$items->updateItem($uid,$classIds['pdf'],['classifications'=>['LCC: TR145','DDC: 771']],null,null,['classifications'=>'fixture'],'provider');
$items->updateItem($uid,$classIds['epub'],['classifications'=>['LCC: TR250']]);
$classRun = finish($runs->syncManualEdits($uid, [], $targetIds));
check(($classRun['counts']['applied'] ?? 0) === 2, 'imported DDC and manually edited LCC reach the files');
foreach ($classRun['rows'] as $row) {
    $expectedScheme = $row['item'] === $classIds['pdf'] ? 'DDC' : 'LCC';
    check(array_keys($row['values']) === [$expectedScheme], 'only the historically edited scheme is selected');
    foreach ($row['destinations'] as $destination) {
        check(array_keys($destination['after']) === [$expectedScheme], 'each destination reports its own scheme diff');
    }
}
check(str_contains($sidecar->getContent(),'TR145') && str_contains($sidecar->getContent(),'Photography')
    && str_contains($sidecar->getContent(),'keep'), 'OPF keeps its other scheme, subjects and other bibliography keys');
$repeat = finish($runs->syncManualEdits($uid, [], $targetIds));
check(($repeat['counts']['unchanged'] ?? 0) === 2, 'both scheme-specific syncs are idempotent');
$books->newFile('both.pdf', $pdf);
$idsByName = scanRootExisting($books);
$items->updateItem($uid,$idsByName['both.pdf'],['classifications'=>['DDC: 771','LCC: TR145']]);
$bothRun = finish($runs->syncManualEdits($uid, [], [$idsByName['both.pdf']]));
check(($bothRun['counts']['applied'] ?? 0) === 1 && count($bothRun['rows'][0]['values']) === 2, 'both schemes verify across separate PDF preview and apply processes');
$beforeConflict = $books->get('another.epub')->getContent();
$items->updateItem($uid,$classIds['epub'],['classifications'=>[]]);
$clear = finish($runs->syncManualEdits($uid, [], [$classIds['epub']]));
check(($clear['counts']['conflict'] ?? 0) === 1 && $books->get('another.epub')->getContent() === $beforeConflict, 'removing an existing scheme requires review');
$db->executeStatement("DELETE FROM *PREFIX*library_change_history WHERE user_id=? AND item_id=? AND kind='manual'",[$uid,$classIds['epub']]);
$unknown = finish($runs->syncManualEdits($uid, [], [$classIds['epub']]));
check(($unknown['counts']['fields_needed'] ?? 0) === 1, 'a protected classification with no scheme history needs an explicit choice');

function scanRootExisting($folder): array {
    global $uid, $db;
    $root = Server::get(RootService::class)->saveRoot($uid, '/'.$folder->getName());
    // Exercise an existing shelf created before embedded destinations became the default.
    \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $rows = $db->executeQuery('SELECT i.id,f.cached_path FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.root_id=?',[$uid,$root['id']])->fetchAllAssociative();
    $result = [];
    foreach ($rows as $row) $result[basename($row['cached_path'])] = (int)$row['id'];
    return $result;
}
// Keep cursors, expiry and restored evidence independent of file action authority.
for ($i=0;$i<32;$i++) $changeHistory->record($uid,$epubId,'manual',['title'=>'Earlier'],['title'=>"Revision $i"]);
$firstPage=$changeHistory->page($uid,$epubId);
$secondPage=$changeHistory->page($uid,$epubId,$firstPage['next']);
check(count($firstPage['rows'])===30 && $secondPage['rows'] && !array_intersect(array_column($firstPage['rows'],'id'), array_column($secondPage['rows'],'id')), '30-entry history cursor has no overlap');
$expired=$firstPage['rows'][0]['id'];
$db->executeStatement('UPDATE *PREFIX*library_change_history SET expires_at=? WHERE user_id=? AND id=?',[time()-1,$uid,$expired]);
check(!in_array($expired,array_column($changeHistory->page($uid,$epubId)['rows'],'id'),true), 'expired history is hidden before cleanup');
echo "file_sync_fixture_passed\n";
