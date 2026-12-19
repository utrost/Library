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
$db->executeStatement('UPDATE *PREFIX*library_items SET subjects_json=? WHERE user_id=?',['["Old","New"]',$uid]);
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
for ($i=0;$i<2*$total+4;$i++) $runs->advance($uid,$j['id']);
$sync=$runs->detail($uid,$j['id'],1);
expect(($sync['counts']['applied'] ?? 0)===$total-$readonly,'write counts '.json_encode($sync['counts']));
$attention=$runs->detail($uid,$j['id'],1,'attention');
expect($attention['exceptions']===$readonly && count($attention['rows'])===$readonly,'read-only exception filter '.json_encode($sync['counts']));
expect($attention['catalogueApplied']===$total,'independent catalogue count');
$db->executeStatement('UPDATE *PREFIX*library_items SET search_index_version=0 WHERE user_id=? AND id=?',[$uid,$ids[0]]);
expect($runs->detail($uid,$j['id'],1)['pendingIndex']>0,'delayed indexing');
$elapsed=(hrtime(true)-$start)/1e9;
for ($i=0;$i<$total;$i++) {
    $bytes=$folder->get("book-$i.epub")->getContent();
    if ($i<$readonly) { expect($bytes===$epub,'read-only bytes'); continue; }
    $tmp=tempnam(sys_get_temp_dir(),'verify');file_put_contents($tmp,$bytes);$zip->open($tmp);
    $actual=$zip->getFromName('package.opf');$zip->close();unlink($tmp);
    expect(str_contains($actual,'>Embedded only<') && str_contains($actual,'>New<') && !str_contains($actual,'>Old<'),'exact embedded delta');
}
printf("catalogue=%d writes=%d read_only=%d acceptance_seconds=%.3f elapsed_seconds=%.3f\n",$total,$total-$readonly,$readonly,($accepted-$start)/1e9,$elapsed);
