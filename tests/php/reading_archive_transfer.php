<?php
declare(strict_types=1);
// Called only by the two-instance disposable transfer harness.
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') exit(2);
set_exception_handler(static function(Throwable $e) { fwrite(STDERR,$e::class . ' ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n"); exit(1); });

use OCA\Library\Reader\{KoreaderSync,ReadingArchive,ReadingStateStore,ReaderConnections,ReaderPositions};
use OCA\Library\Service\{AuthorStorageService,CurationPortabilityService,LibraryScanner,RootService,SeriesStorageService};
use OCP\{IDBConnection,IUserManager,IUserSession,Server};
use OCP\Files\IRootFolder;

function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS ' . $label . "\n";
}
function settle(CurationPortabilityService $jobs,string $uid,array $job,string $from,string $to): array {
    for ($i=0;$i<1500 && $job['status']===$from;$i++) {
        $jobs->advance();
        $job=$jobs->show($uid,$job['id']);
    }
    check($job['status']===$to,'archive reached ' . $to);
    return $job;
}
function import(CurationPortabilityService $jobs,string $uid,array $rows): array {
    $job=$jobs->create($uid,'restore');
    foreach (array_chunk($rows,20) as $page) $jobs->upload($uid,$job['id'],$page);
    $jobs->control($uid,$job['id'],'finish',count($rows));
    $review=settle($jobs,$uid,$jobs->show($uid,$job['id']),'validating','review');
    $jobs->control($uid,$job['id'],'approve');
    $done=settle($jobs,$uid,$jobs->show($uid,$job['id']),'applying','complete');
    $jobs->control($uid,$job['id'],'delete');
    for ($i=0;$i<5;$i++) $jobs->expire();
    return $done['rows'];
}
$mode=$argv[1] ?? '';
if (!in_array($mode,['export','restore'],true)) exit(2);
$uid='reader-'.$mode.'-'.bin2hex(random_bytes(5));
$user=Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(24)));
Server::get(IUserSession::class)->setUser($user);
$folder=Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('ArchiveBooks');
$bytes=file_get_contents('/tmp/reading-archive-fixture.epub');
$book=$folder->newFile('passage.epub',$bytes);
$legacyFile=$folder->newFile('previous.epub',$bytes);
$root=Server::get(RootService::class)->saveRoot($uid,'/ArchiveBooks','Archive test',true);
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
Server::get(AuthorStorageService::class)->advance($uid,200,5);
Server::get(SeriesStorageService::class)->advance($uid,200,5);
$db=Server::get(IDBConnection::class);
function publication(IDBConnection $db,string $uid,int $fid): int {
    $r=$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND f.file_id=?',[$uid,$fid]);
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
}
$id=publication($db,$uid,$book->getId());$legacyId=publication($db,$uid,$legacyFile->getId());
$state=Server::get(ReadingStateStore::class);$sync=Server::get(KoreaderSync::class);
$connections=Server::get(ReaderConnections::class);$jobs=Server::get(CurationPortabilityService::class);
$legacy=Server::get(ReaderPositions::class);$archive=Server::get(ReadingArchive::class);
$device=$connections->create($uid,'Synthetic reader',ReaderConnections::KOREADER,'');
$credential=$connections->koreader($device['login'],md5($device['password']));
$revision=hash('sha256',$book->getId().':'.$book->getEtag());
$point=['chapter'=>1,'block'=>42,'fraction'=>500,'total'=>2,'resource'=>hash('sha256','Book/Text/two.xhtml'),
    'textBlock'=>42,'character'=>21,'inset'=>3];
$adapter=\OCA\Library\Reader\ReaderAnnotations::ADAPTER;
$mark=['id'=>str_repeat('c',32),'kind'=>'note','revision'=>$revision,'section'=>1,'start'=>6,'end'=>14,
    'quote'=>'河 · النهر','note'=>'Étude 🐟'];
if ($mode==='export') {
    $base=$state->read($uid,$id,$adapter)['version'];
    $state->record($uid,$id,$adapter,$base,$book->getId(),$revision,['entries'=>[$mark]],'',bin2hex(random_bytes(16)),null,0);
    $lost=$state->record($uid,$id,$adapter,$base,$book->getId(),$revision,['entries'=>[]],'',bin2hex(random_bytes(16)),null,0);
    check($lost===null,'stale annotation edit rejected');
    $digest=$sync->bind($uid,$id,0);
    $sync->exchange($credential,$digest,['progress'=>'/body/DocFragment[2]/body/p[11].4','percentage'=>0.61,'device'=>'Fixture','device_id'=>'fixture']);
    $generation=$state->read($uid,$id,ReadingStateStore::EPUB)['version'];
    foreach ([24,21] as $character) {
        $point['character']=$character;
        $generation=$state->record($uid,$id,ReadingStateStore::EPUB,$generation,$book->getId(),$revision,
            $point,str_repeat('1',32),bin2hex(random_bytes(16)),1700000000);
    }
    $legacyPoint=['chapter'=>0,'block'=>3,'fraction'=>444,'revision'=>hash('sha256',$legacyFile->getId().':'.$legacyFile->getEtag())];
    check($legacy->save($uid,$legacyId,hash('sha256',''),json_encode($legacyPoint)),'legacy position fixture');
    $job=settle($jobs,$uid,$jobs->create($uid,'export'),'exporting','complete');
    $text=implode('',iterator_to_array($jobs->download($uid,$job['id'])));
    check(!str_contains($text,$device['login']) && !str_contains($text,$device['password']) && !str_contains($text,$uid),'no device login, secret or source account');
    file_put_contents('/tmp/reading-archive-transfer.jsonl',$text);
    check(substr_count($text,'"kind":"reader_epub"')===2 && substr_count($text,'"kind":"reader_koreader"')===1,'sparse and legacy positions exported');
    exit;
}
$records=array_map(fn($line)=>json_decode($line,true,32,JSON_THROW_ON_ERROR),file('/tmp/reading-archive-transfer.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES));
$manifest=array_shift($records);
check($manifest['version']===3 && count($records)===$manifest['records'] && $manifest['readingActivity']['maximumCheckpoints']===13,'coverage manifest and record count');
$read=array_values(array_filter($records,fn($row)=>str_starts_with($row['kind'],'reader_')));
$restored=import($jobs,$uid,$records);
foreach ($restored as $row) if (str_starts_with($row['kind'],'reader_')) check($row['status']==='applied','reading archive record applied');
$events=$state->read($uid,$id,ReadingStateStore::EPUB)['events'];
check(count($events)===2 && $events[0]['locator']===$point && $events[1]['locator']['character']===24,'precise passage and previous position restored in order');
check($events[0]['fileId']===$book->getId() && $events[0]['revision']===$revision && $events[0]['clientTime']===1700000000,'file ID and revision remapped, original time preserved');
check($state->read($uid,$legacyId,ReadingStateStore::EPUB)['events'][0]['locator']['fraction']===444,'legacy reading place restored independently');
$again=import($jobs,$uid,$read);
check(count(array_filter($again,fn($r)=>$r['status']==='applied'))===4 && $state->read($uid,$id,ReadingStateStore::EPUB)['events']===$events,'identical re-import preserves history');
$digest=$sync->bind($uid,$id,0);
check(!isset($sync->exchange($credential,$digest,null)['progress']),'imported position kept off devices');
$annotations=$state->read($uid,$id,$adapter)['events'][0]['locator']['entries'];
check($annotations===[$mark],'Unicode quotation, personal note and anchor restored once on destination edition');
$row=array_values(array_filter($read,fn($r)=>$r['kind']==='reader_annotations'))[0];
$row['data']['match']['path']='/ArchiveBooks/never-present.epub';
$missing=import($jobs,$uid,[$row]);
check($missing[0]['review']['error']==='file_not_found','missing destination cannot acquire an annotation');
$proposal=$sync->restoredPlace($uid,$digest,null);
check($proposal['percentage']===0.61,'explicit reconciliation preview');
$sync->restoredPlace($uid,$digest,$proposal['version']);
check($sync->exchange($credential,$digest,null)['progress']==='/body/DocFragment[2]/body/p[11].4','explicit publication enables native KOReader pull');
$r=$read[0];$r['data']['schema']=99;
$errors=import($jobs,$uid,[$r]);
check($errors[0]['status']==='conflict' && $errors[0]['review']['error']==='unsupported_reader_version','unknown schema retained for review');
$r=$read[0];$r['data']['match']['sha256']=str_repeat('a',64);
$errors=import($jobs,$uid,[$r]);
check($errors[0]['status']==='conflict' && $errors[0]['review']['error']==='reading_edition_changed','different bytes rejected despite identical file path and size');
$r=$read[0];$r['data']['match']=['scope'=>'shared','digest'=>str_repeat('e',32),'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
$errors=import($jobs,$uid,[$r]);
check($errors[0]['status']==='conflict' && $errors[0]['review']['error']==='shared_source_unavailable','absent shared binding rejected');
$r=array_values(array_filter($read,fn($row)=>$row['kind']==='reader_epub' && str_ends_with($row['data']['match']['path'],'/previous.epub')))[0];
$db->beginTransaction();
try {
    // A vanished legacy copy can leave a second catalogue row pointing at the same path.
    $db->executeStatement('UPDATE *PREFIX*library_files SET cached_path=? WHERE user_id=? AND file_id=?',[$r['data']['match']['path'],$uid,$book->getId()]);
    try { $archive->review($uid,$r['kind'],$r['data']); throw new RuntimeException('ambiguous file accepted'); }
    catch (DomainException $e) { check($e->getMessage()==='ambiguous_file','ambiguous copies require manual review'); }
} finally { $db->rollBack(); }
$job=$jobs->create($uid,'restore');$jobs->upload($uid,$job['id'],[$r]);$jobs->control($uid,$job['id'],'finish',1);
$review=settle($jobs,$uid,$jobs->show($uid,$job['id']),'validating','review');
check($review['rows'][0]['status']==='ready','matching legacy copy reviewed');
$legacyFile->putContent(substr($bytes,0,-1).chr(ord(substr($bytes,-1))^1));
$jobs->control($uid,$job['id'],'approve');
$result=settle($jobs,$uid,$jobs->show($uid,$job['id']),'applying','complete');
check($result['rows'][0]['status']==='conflict','replacement after review preserved as a conflict');
$archive->clear($uid);
check($state->read($uid,$id,$adapter)['events'][0]['locator']['entries']===[$mark],'clearing reading positions preserves annotations');
check(!$state->read($uid,$id,ReadingStateStore::EPUB)['events'] && !$state->read($uid,$id,ReaderConnections::KOREADER)['events']
    && !$sync->bindings($uid) && $connections->koreader($device['login'],md5($device['password']))!==null,'clear removes positions and pairings while preserving device registration');
check(hash('sha256',$bytes)===hash('sha256',$book->getContent()),'book bytes unchanged');

// Change only the disposable publication after the read-only transfer assertions.
$book->putContent($bytes."\n");
$changed=hash('sha256',$book->getId().':'.$book->getEtag());
check($changed!==$revision,'replacement changed the edition');
$tools=Server::get(\OCA\Library\Controller\ReaderToolsController::class);
check($tools->marks($id,$revision)->getStatus()===409,'request for a stale edition rejected');
$loaded=$tools->marks($id,$changed)->getData();
check($loaded['entries'][0]===$mark && $loaded['entries'][0]['revision']!==$changed,'earlier-edition quotation retained as an orphan');
$book->delete();
$missing=$archive->next($uid,'reader_annotations',0)[1];
check(isset($missing['unavailable']) && $missing['detachedEntries']===[$mark],'account export retains private prose after source removal');
