<?php
declare(strict_types=1);
// Isolated installed Nextcloud only. Reuse deterministic provider transports.
require __DIR__.'/metadata_provider_faults.php';

use OCA\Library\Service\{RootService,LibraryScanner,ItemService,InferenceBatchService,MetadataBatchService,ProviderHistory,ProviderUsage,ProviderFileQueue,WriteBackService};
use OCP\{Server,IUserManager,IUserSession,IAppConfig};
use OCP\Files\IRootFolder;
use OCP\Lock\ILockingProvider;

$uid='provider-'.bin2hex(random_bytes(5));
$user=Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(16)));
Server::get(IUserSession::class)->setUser($user);
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$folder=$home->newFolder('Books');

function examplePdf(): string {
    $out="%PDF-1.4\n"; $offsets=[0];
    foreach (['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Count 1 /Kids [3 0 R] >>','<< /Type /Page /Parent 2 0 R /MediaBox [0 0 80 90] >>'] as $i=>$object) {
        $offsets[]=strlen($out); $out.=($i+1)." 0 obj\n".$object."\nendobj\n";
    }
    $xref=strlen($out); $out.="xref\n0 4\n0000000000 65535 f \n";
    foreach (array_slice($offsets,1) as $offset) $out.=sprintf("%010d 00000 n \n",$offset);
    return $out."trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
}
$tmp=tempnam(sys_get_temp_dir(),'provider-fixture-');
$zip=new ZipArchive(); $zip->open($tmp,ZipArchive::OVERWRITE);
$zip->addFromString('mimetype','application/epub+zip');
$zip->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf"/></rootfiles></container>');
$zip->addFromString('package.opf','<package version="3.0" xmlns="http://www.idpf.org/2007/opf" unique-identifier="primary"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Fixture</dc:title><dc:identifier id="primary">fixture-id</dc:identifier><meta name="ebooksorter:bibliography" content="{&quot;custom&quot;:null}"/></metadata><manifest/><spine/></package>');
$zip->addFromString('art.bin',random_bytes(80)); $zip->close();
$folder->newFile('Test.epub',file_get_contents($tmp)); unlink($tmp);
$folder->newFile('Test.pdf',examplePdf());
$root=Server::get(RootService::class)->saveRoot($uid,'/Books','Books',true);
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$items=Server::get(ItemService::class);
$svc=new MetadataBatchService($db,$items,Server::get(InferenceBatchService::class),$open,$google,$config,Server::get(ILockingProvider::class),null,$dnb,$loc);
$queue=Server::get(ProviderFileQueue::class); $history=Server::get(ProviderHistory::class);
$ids=$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? ORDER BY id',[$uid])->fetchAll(\PDO::FETCH_COLUMN);
check(count($ids)===2,'two scanner records');

$runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
function drainIndividual($runs,string $uid,string $run): array {
    for ($i=0;$i<6;$i++) {
        $state=$runs->detail($uid,$run,1);
        if ($state['paused'] || $state['phase']==='complete' || $state['phase']==='restored') return $state;
        $runs->advance($uid,$run);
    }
    throw new RuntimeException('Individual sync did not finish');
}
foreach ($ids as $id) {
    $id=(int)$id; $item=$items->findItem($uid,$id);
    $node=$home->getById((int)$item['fileId'])[0]; $bytes=$node->getContent();
    $query=ProviderHistory::queryForItem($item);
    check($history->include($uid,$id,'loc',$query,'never'),'never-checked filter');
    $reset('loc');$client->responses=[[200,file_get_contents(__DIR__.'/fixtures/loc-record.xml'),[]]];
    $results=$history->search($uid,$id,'loc',$query,$loc);
    $history->search($uid,$id,'loc',$query,$loc);
    check((int)$history->recent($uid,$id)[0]['cached']===1,'cache hit saved without dispatch');
    check(!$history->include($uid,$id,'loc',$query,'never') && !$history->include($uid,$id,'loc',$query,'changed'),'unchanged book excluded');
    $edition=$svc->prepareEditor($uid,$id,'loc',$results[0]['editionId']);
    $lookup=$edition['lookup'];check($lookup['fileEligible'],'writable fixture');
    check($edition['fields']['classifications']===['DDC: 401','LCC: P132'],'class portions only');
    $calls=$client->calls;
    $fields=['publisher','classifications'];$draft=array_intersect_key($edition['fields'],array_flip($fields));
    $svc->saveEditor($uid,$id,$lookup+['fields'=>$fields,'writeFile'=>true],$draft,$item['metadataRevision'],null);
    $run=$runs->latestForBook($uid,$id);
    check($run['status']==='pending' && $node->getContent()===$bytes,'catalogue and file intent saved together');
    $state=drainIndividual($runs,$uid,$run['id']);
    check($state['rows'][0]['status']==='applied','worker verified file '.json_encode($state['rows'][0]));
    $file=['id'=>$state['rows'][0]['destinations'][0]['receipt']];
    $parsed=Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)->extract($node);
    check(($parsed['publisher'] ?? '')==='Fixture Press' && !array_diff(['DDC: 401','LCC: P132'],$parsed['classifications'] ?? []),'production reader reopened '.pathinfo($node->getName(),PATHINFO_EXTENSION));
    check($node->getContent()!==$bytes && $calls===$client->calls,'file write consumed no calls');
    check(!$queue->recent('another-user',$id) && !$history->recent('another-user',$id),'history isolation');
    $written=$node->getContent();
    $db->executeStatement("UPDATE *PREFIX*library_writeback_jobs SET status='writing' WHERE user_id=? AND id=?",[$uid,$file['id']]);
    $recovered=Server::get(WriteBackService::class)->apply($uid,$file['id'],false,true);
    check($recovered['status']==='applied' && $node->getContent()===$written,'interrupted completion reconciled by digest');
    $runs->command($uid,$run['id'],'restore');
    check(drainIndividual($runs,$uid,$run['id'])['phase']==='restored' && $node->getContent()===$bytes,'conditional restore and status');
}
$usage=Server::get(ProviderUsage::class);
$baseline=$usage->report()['googlebooks']['today'];
$config->setAppValue('library','googlebooks_daily_budget',(string)($baseline+1));
$keys->change('google-books',$uid,'FixtureOnlyReplacement',false);
$reset('googlebooks','FixtureOnlyReplacement');$client->responses=[[200,'{"kind":"books#volumes","totalItems":0}',[]]];
$google->testConnection($uid);$calls=$client->calls;
$reset('googlebooks','FixtureOnlyReplacement');
try { $google->testConnection($uid); throw new LogicException('budget not enforced'); }
catch (\OCA\Library\Exception\MetadataProviderRetryException $limited) { check($limited->budgetExhausted && $limited->retryAfter>0,'reset available'); }
check($client->calls===$calls && $usage->report()['googlebooks']['today']===$baseline+1,'rotated key shares daily pool');
$config->deleteAppValue('library','googlebooks_daily_budget');
// A bulk worker defers its cursor when the account-wide budget is exhausted.
$book=(int)$ids[0];
$job=$svc->create($uid,[$book],'googlebooks',['publisher'],'review',null,'batch','never');
$config->setAppValue('library','googlebooks_daily_budget',(string)$usage->report()['googlebooks']['today']);
$reset('googlebooks','FixtureOnlyReplacement');$calls=$client->calls;
check($svc->advance(),'budget step');
$paused=$svc->get($uid,$job['id']);
check($paused['wakeAt']>time() && $paused['rows'][0]['status']==='queued' && $paused['rows'][0]['attempts']===0 && $client->calls===$calls,'batch cursor retained at reset');
$config->deleteAppValue('library','googlebooks_daily_budget');
// Move the disposable retry deadline forward instead of waiting for midnight.
$stored=json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE id=?',[$job['id']])->fetchOne(),true);
$stored['rows'][0]['retryAt']=0;
$db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET wake_at=0,payload=? WHERE id=?',[json_encode($stored),$job['id']]);
$volume=['kind'=>'books#volume','id'=>'fixtureBulk','volumeInfo'=>['title'=>'Fixture', 'publisher'=>'Bulk Press']];
$client->responses=[[200,json_encode(['kind'=>'books#volumes','totalItems'=>1,'items'=>[$volume]]),[]]];
$reset('googlebooks','FixtureOnlyReplacement');check($svc->advance(),'bulk resumed search');
$current=$svc->get($uid,$job['id'])['rows'][0];
$chosen=$svc->review($uid,$job['id'],$book,'choose',['editionId'=>'fixtureBulk','reviewVersion'=>$current['reviewVersion']]);
$client->responses=[[200,json_encode($volume),[]]];
$reset('googlebooks','FixtureOnlyReplacement');check($svc->advance(),'bulk edition ready');
$current=$svc->get($uid,$job['id'])['rows'][0];
$selected=$svc->review($uid,$job['id'],$book,'select',['fields'=>['publisher'],'reviewVersion'=>$current['reviewVersion']])['rows'][0];
$done=$svc->applySelected($uid,$job['id'],[['id'=>$book,'reviewVersion'=>$selected['reviewVersion']]],true);
$runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
$run=$done['job']['rows'][0]['syncRun'];
check(!isset($done['job']['rows'][0]['receipt']) && $runs->detail($uid,$run,1)['counts']===['pending'=>1],'bulk exposes pending file sync without an Undo receipt');
$item=$items->findItem($uid,$book);
$items->updateItem($uid,$book,['publisher'=>'Later manual edit'],$item['metadataRevision']);
$calls=$client->calls;
$node=$home->getById((int)$item['fileId'])[0];$original=$node->getContent();
$runs->advance($uid,$run);
$state=$runs->detail($uid,$run,1);
check($state['rows'][0]['status']==='changed' && $state['rows'][0]['reason']==='metadata_changed','stale catalogue protected');
check($client->calls===$calls && $original===$node->getContent(),'stale write preserves bytes and uses zero requests');
$other=(int)$ids[1];$item=$items->findItem($uid,$other);
$reset('googlebooks','FixtureOnlyReplacement');$client->responses=[[200,json_encode($volume),[]]];
$edition=$svc->prepareEditor($uid,$other,'googlebooks','fixtureBulk');
$svc->saveEditor($uid,$other,$edition['lookup']+['fields'=>['publisher'],'writeFile'=>true],['publisher'=>'Bulk Press'],$item['metadataRevision'],null);
check(drainIndividual($runs,$uid,$runs->latestForBook($uid,$other)['id'])['counts']===['applied'=>1],'Google edition saved to file');
$node=$home->getById((int)$item['fileId'])[0];
check(Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)->extract($node)['publisher']==='Bulk Press','Google publisher reopened by scanner');
// One approval can span HTTP chunks and exceed the legacy five-original limit.
$epub=$folder->get('Test.epub')->getContent();
for ($i=0;$i<10;$i++) $folder->newFile('Batch-'.$i.($i%2 ? '.pdf' : '.epub'),$i%2 ? examplePdf() : $epub);
$sidecar=$folder->newFile('Batch-0.opf','<package><metadata/></package>');
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$all=$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? ORDER BY id',[$uid])->fetchFirstColumn();
$batchIds=array_map('intval',array_values(array_diff($all,$ids)));
check(count($batchIds)===10,'ten synthetic sources');
$job=$svc->create($uid,$batchIds,'loc',['publisher','classifications'],'review');
$payload=json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE id=?',[$job['id']])->fetchOne(),true);
$originals=[];$selection=[];
foreach ($payload['rows'] as $i=>&$row) {
    $row['status']='ready';$row['editionId']='fixture-batch';
    $row['edition']=['fields'=>['publisher'=>'Reviewed batch publisher','classifications'=>['DDC: 401','LCC: P132']],'url'=>'https://www.loc.gov/item/fixture/'];
    $row['selected']=$i%2 ? ['classifications'] : ['publisher'];
    $selection[]=['id'=>$row['id'],'reviewVersion'=>0];
    $originals[$row['id']]=$home->getById($row['file']['id'])[0]->getContent();
}
unset($row);
$db->executeStatement("UPDATE *PREFIX*library_lookup_jobs SET status='review',payload=? WHERE id=?",[json_encode($payload),$job['id']]);
$group=bin2hex(random_bytes(16));
$first=$svc->applySelected($uid,$job['id'],array_slice($selection,0,3),true,$group);
$sync=$first['job']['rows'][0]['syncRun'];
$finish=static function(string $phase) use($runs,$uid,$sync): array {
    for ($step=0;$step<40;$step++) {
        $state=$runs->detail($uid,$sync,1);
        if ($state['phase']===$phase || $state['paused']) return $state;
        $runs->advance($uid,$sync);
    }
    throw new RuntimeException('worker did not finish');
};
$config->setAppValue('library','file_sync_backup_bytes','1');
check($finish('complete')['reason']==='backup_budget','space pressure pauses batch');
$config->deleteAppValue('library','file_sync_backup_bytes');
$runs->command($uid,$sync,'resume');
check($finish('complete')['counts']===['applied'=>3],'first chunk completes before next chunk arrives');
$parts=[$job['id']=>array_merge(array_slice($selection,3,5),[$selection[9]])];
check($svc->queueApprovals($uid,$job['id'],$parts,true,$group)===['queued'=>6,'skipped'=>0],'durable approval accepted');
check($svc->queueApprovals($uid,$job['id'],$parts,true,$group)['queued']===6,'repeat pending approval');
$later=$items->findItem($uid,$batchIds[9]);
$items->updateItem($uid,$batchIds[9],['publisher'=>'Newer publisher'],$later['metadataRevision']);
$callsBeforeApproval=$client->calls;
for ($i=0;$i<6;$i++) check($svc->advance(),'provider approval worker');
check($client->calls===$callsBeforeApproval,'approved rows never repeat provider lookup');
$second=['job'=>$svc->get($uid,$job['id'])];
check($second['job']['rows'][9]['applyError']==='stale_book' && !isset($second['job']['rows'][9]['receipt']),'stale provider approval isolated');
check($second['job']['rows'][7]['syncRun']===$sync,'same run across chunks');
$only=$svc->applySelected($uid,$job['id'],[$selection[8]],false);
check(!isset($only['job']['rows'][8]['syncRun']),'catalogue-only book has no file intent');
$source=$home->getById($payload['rows'][7]['file']['id'])[0];
$source->putContent($originals[$batchIds[7]]."\n% later edit\n");
$expectedChanged=$source->getContent();
$result=$finish('complete');
check(($result['counts']['applied'] ?? 0)===7 && ($result['counts']['changed'] ?? 0)===1,'seven writes and one changed file: '.json_encode($result['counts']));
$parser=Server::get(\OCA\Library\Metadata\PublicationMetadataService::class);
foreach (array_slice($payload['rows'],0,7) as $i=>$row) {
    $parsed=$parser->extract($home->getById($row['file']['id'])[0]);
    if ($i%2) check(in_array('LCC: P132',$parsed['classifications'] ?? [],true) && ($parsed['publisher'] ?? '')!=='Reviewed batch publisher','only approved classifications');
    else check($parsed['publisher']==='Reviewed batch publisher' && !in_array('LCC: P132',$parsed['classifications'] ?? [],true),'only approved publisher');
}
check($source->getContent()===$expectedChanged && $sidecar->getContent()==='<package><metadata/></package>','changed source and sidecar preserved');
check($home->getById($payload['rows'][8]['file']['id'])[0]->getContent()===$originals[$batchIds[8]],'catalogue-only file untouched');
try { $runs->detail('another-user',$sync,1); throw new LogicException('run visible across owners'); } catch (OutOfBoundsException) {}
// A repeat of the same approved file values needs no backup.
$repeatGroup=bin2hex(random_bytes(16));
foreach (array_slice($payload['rows'],0,2) as $row) {
    $row['file']=Server::get(InferenceBatchService::class)->snapshot($uid,$row['id'])['file'];
    $item=$items->findItem($uid,$row['id']);
    $field=$row['selected'][0];
    $approved=['provider'=>'loc','editionId'=>$row['editionId'],'url'=>$row['edition']['url'],
        'after'=>[$field=>$item[$field]],'afterRevision'=>$item['metadataRevision']];
    $db->beginTransaction();
    $repeat=$runs->queueProviderWrite($uid,$job['id'],$repeatGroup,['receipt'=>$approved]+$row);
    $db->commit();
}
for ($step=0;$step<3;$step++) $runs->advance($uid,$repeat);
check($runs->detail($uid,$repeat,1)['counts']===['unchanged'=>2],'matching EPUB and PDF skipped');
check(!(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_writeback_jobs WHERE sync_run_id=?',[$repeat])->fetchOne(),'no backup for unchanged documents');
$runs->command($uid,$sync,'restore');
check(($finish('restored')['counts']['restored'] ?? 0)===7,'batch restored');
foreach (array_slice($payload['rows'],0,7) as $row) check($home->getById($row['file']['id'])[0]->getContent()===$originals[$row['id']],'exact original bytes restored');
$manual=0;
foreach ($payload['rows'] as $row) {
    $id=$row['id'];$item=$items->findItem($uid,$id);
    if ($item['extension'] !== 'epub') continue;
    $items->updateItem($uid,$id,['title'=>'Direct title '.$id],$item['metadataRevision']);
    $revision=$items->findItem($uid,$id)['metadataRevision'];
    $run=$runs->queueManualEpub($uid,$id,['title'],$revision);
    check(drainIndividual($runs,$uid,$run)['counts']===['applied'=>1],'individual selected EPUB fields');
    $same=$runs->queueManualEpub($uid,$id,['title'],$revision);
    check(drainIndividual($runs,$uid,$same)['counts']===['unchanged'=>1],'unchanged single manual write');
    $manual++;
}
check($manual>=4 && $sidecar->getContent()==='<package><metadata/></package>','manual writes preserve sidecar');
foreach (['2026-03-08T12:00:00Z'=>23,'2026-11-01T12:00:00Z'=>25] as $at=>$hours) {
    [$start,$end]=ProviderUsage::window('googlebooks',strtotime($at));
    check($end-$start===$hours*3600,'Pacific DST budget window');
}
echo "provider_enrichment=passed bulk_verified=7 bulk_restored=7 bulk_source_changed=1 already_in_sync=2 catalogue_only=1 public_network_requests=0\n";
