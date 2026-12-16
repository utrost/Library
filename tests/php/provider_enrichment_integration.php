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
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$items=Server::get(ItemService::class);
$svc=new MetadataBatchService($db,$items,Server::get(InferenceBatchService::class),$open,$google,$config,Server::get(ILockingProvider::class),null,$dnb,$loc);
$queue=Server::get(ProviderFileQueue::class); $history=Server::get(ProviderHistory::class);
$ids=$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? ORDER BY id',[$uid])->fetchAll(\PDO::FETCH_COLUMN);
check(count($ids)===2,'two scanner records');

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
    check($queue->recent($uid,$id)[0]['status']==='pending' && $node->getContent()===$bytes,'catalogue and file intent saved together');
    check($queue->advance(),'worker found intent');
    $file=$queue->recent($uid,$id)[0];
    check($file['status']==='verified','worker verified file: '.$file['reason']);
    $parsed=Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)->extract($node);
    check(($parsed['publisher'] ?? '')==='Fixture Press' && !array_diff(['DDC: 401','LCC: P132'],$parsed['classifications'] ?? []),'production reader reopened '.pathinfo($node->getName(),PATHINFO_EXTENSION));
    check($node->getContent()!==$bytes && $calls===$client->calls,'file write consumed no calls');
    check(!$queue->recent('another-user',$id) && !$history->recent('another-user',$id),'history isolation');
    $written=$node->getContent();
    $db->executeStatement("UPDATE *PREFIX*library_writeback_jobs SET status='writing' WHERE user_id=? AND id=?",[$uid,$file['id']]);
    $recovered=Server::get(WriteBackService::class)->apply($uid,$file['id']);
    check($recovered['status']==='applied' && $node->getContent()===$written,'interrupted completion reconciled by digest');
    Server::get(WriteBackService::class)->apply($uid,$file['id'],true);
    check($node->getContent()===$bytes && $queue->recent($uid,$id)[0]['status']==='restored','conditional restore and status');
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
check($done['job']['rows'][0]['fileWrite']['status']==='pending','bulk exposes pending file');
$item=$items->findItem($uid,$book);
$items->updateItem($uid,$book,['publisher'=>'Later manual edit'],$item['metadataRevision']);
$calls=$client->calls;
$node=$home->getById((int)$item['fileId'])[0];$original=$node->getContent();
check($queue->advance(),'stale write examined');
$file=$svc->get($uid,$job['id'])['rows'][0]['fileWrite'];
check($file['status']==='failed' && $file['reason']==='source_changed','stale catalogue protected');
check($queue->retry($uid,$book,$file['id']) && $queue->advance(),'retry consumed reviewed intent');
check($client->calls===$calls && $original===$node->getContent(),'retry preserves bytes and uses zero requests');
$other=(int)$ids[1];$item=$items->findItem($uid,$other);
$reset('googlebooks','FixtureOnlyReplacement');$client->responses=[[200,json_encode($volume),[]]];
$edition=$svc->prepareEditor($uid,$other,'googlebooks','fixtureBulk');
$svc->saveEditor($uid,$other,$edition['lookup']+['fields'=>['publisher'],'writeFile'=>true],['publisher'=>'Bulk Press'],$item['metadataRevision'],null);
check($queue->advance() && $queue->recent($uid,$other)[0]['status']==='verified','Google edition saved to file');
$node=$home->getById((int)$item['fileId'])[0];
check(Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)->extract($node)['publisher']==='Bulk Press','Google publisher reopened by scanner');
foreach (['2026-03-08T12:00:00Z'=>23,'2026-11-01T12:00:00Z'=>25] as $at=>$hours) {
    [$start,$end]=ProviderUsage::window('googlebooks',strtotime($at));
    check($end-$start===$hours*3600,'Pacific DST budget window');
}
echo "provider_enrichment=passed catalogues=2 verified_files=3 restored_files=2 public_network_requests=0\n";
