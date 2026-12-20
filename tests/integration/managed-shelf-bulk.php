<?php
declare(strict_types=1);
// Only run against a disposable Nextcloud. All files belong to a new fixture user.
use OCP\{Server,IDBConnection,IUserManager,IUserSession};
use OCP\Files\IRootFolder;
use OCA\Library\Service\{CurationJobService,RootService,LibraryScanner,FileSyncRuns,ItemService};

define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('disposable opt-in required');
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e."\n");exit(1);});
function expect(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); }
$total=(int)(getenv('LIBRARY_BATCH_SIZE') ?: 16);
$readonly=$total===800 ? 12 : 2;
$uid='subjects-'.bin2hex(random_bytes(5));
$user=Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(16)));
Server::get(IUserSession::class)->setUser($user);
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$folder=$home->newFolder('Books');
$db=Server::get(IDBConnection::class);
$items=Server::get(ItemService::class);
$jobs=Server::get(CurationJobService::class);
$runs=Server::get(FileSyncRuns::class);
$opf='<package xmlns="http://www.idpf.org/2007/opf" version="2.0"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Fixture</dc:title><dc:language>en</dc:language><dc:subject>Old</dc:subject><dc:subject>Embedded only</dc:subject></metadata><manifest/><spine/></package>';
$tmp=tempnam(sys_get_temp_dir(),'subjects');
$zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);
$zip->addFromString('mimetype','application/epub+zip');
$zip->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf"/></rootfiles></container>');
$zip->addFromString('package.opf',$opf);$zip->close();$epub=file_get_contents($tmp);unlink($tmp);
for ($i=0;$i<$total;$i++) $folder->newFile("book-$i.epub",$epub);
$root=Server::get(RootService::class)->saveRoot($uid,'/Books');
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$ids=array_map('intval',$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? ORDER BY id',[$uid])->fetchFirstColumn());
expect(count($ids)===$total,'scan count');
$shelf=Server::get(\OCA\Library\Service\ManagedShelfSync::class);
$startBaseline=hrtime(true);
$shelf->configure($uid,$root['id'],'two-way','keep');
while ($shelf->discover($uid,$root['id'],128)) {}
foreach ($ids as $id) $shelf->process($uid,$id);
$baseline=round((hrtime(true)-$startBaseline)/1e9,3);
for ($i=0;$i<$readonly;$i++) {
    $file=$folder->get("book-$i.epub");
    $db->executeStatement('UPDATE *PREFIX*filecache SET permissions=1 WHERE fileid=?',[$file->getId()]);
    chmod($file->getStorage()->getLocalFile($file->getInternalPath()),0444);
}
$request=bin2hex(random_bytes(16));
$spec=['field'=>'subjects','mode'=>'replace','value'=>['Old','New'],'directApply'=>true,'writeFiles'=>true];
$start=hrtime(true);
$j=$jobs->create($uid,$ids,$spec,$request);
$accepted=hrtime(true);
expect($jobs->create($uid,$ids,$spec,$request)['id']===$j['id'],'duplicate request');
for ($i=0;$i<2*$total+3;$i++) $jobs->advance();
$state=$jobs->show($uid,$j['id']);
expect(array_column($state['counts'],'n','status')==['applied'=>$total],'catalogue '.json_encode($state['counts']));
$workerStart=hrtime(true);
foreach ($ids as $id) $shelf->process($uid,$id);
$counts=$shelf->status($uid,$root['id'],'all')['counts'];
$byState=array_column($counts,'books','status');
expect((int)($byState['attention'] ?? 0)===$readonly && (int)($byState['synced'] ?? 0)===$total-$readonly,'mixed file outcomes '.json_encode($counts));
$verified=0;
foreach ($ids as $id) {
    $book=$items->findItem($uid,$id);
    $node=$home->get(ltrim($book['cachedPath'],'/'));
    $fileSubjects=Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)->extract($node)['subjects'];
    expect(in_array('New',$book['subjects'],true) && in_array('Embedded only',$book['subjects'],true),'catalogue values');
    if (in_array('New',$fileSubjects,true)) $verified++;
    expect(in_array('Embedded only',$fileSubjects,true),'unrelated field survives');
}
expect($verified===$total-$readonly,'verified document contents');
echo json_encode(['books'=>$total,'baselineSeconds'=>$baseline,'ackSeconds'=>($accepted-$start)/1e9,'workerAndVerificationSeconds'=>(hrtime(true)-$workerStart)/1e9,'verified'=>$verified,'exceptions'=>$readonly],JSON_THROW_ON_ERROR)."\n";
