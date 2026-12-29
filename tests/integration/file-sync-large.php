<?php
declare(strict_types=1);
// Run on disposable Nextcloud with LIBRARY_FIXTURE_USER. The Python fixture creates an exact-size PDF outside timed operations.
use OCP\{Server,IDBConnection};
use OCP\Files\IRootFolder;
use OCA\Library\Service\{FileSyncRuns,RootService,LibraryScanner,ItemService};
use OCA\Library\Metadata\PublicationMetadataService;
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
$uid=getenv('LIBRARY_FIXTURE_USER') ?: throw new RuntimeException('fixture user required');
// This fixture also exercises optional post-verification restore.
Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','keep_verified_sync_originals','1');
$mib=(int)($argv[1]??128);
if (!in_array($mib,[128,512,1024,2048],true)) throw new RuntimeException('invalid fixture size');
$path=tempnam(sys_get_temp_dir(),'large-fixture-');
$code="import sys;from pathlib import Path;sys.path.insert(0,sys.argv[1]);from pdf_sync_benchmark import fixture;fixture(Path(sys.argv[2]),int(sys.argv[3])<<20)";
$process=proc_open(['python3','-I','-B','-c',$code,__DIR__,$path,(string)$mib],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>STDERR],$pipes);
if (proc_close($process)!==0) throw new RuntimeException('fixture generation failed');
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$folder=$home->newFolder('Large sync fixture '.bin2hex(random_bytes(5)));
$fixture=fopen($path,'rb');$hash=hash_file('sha256',$path);
try { $file=$folder->newFile('benchmark.pdf',$fixture); } finally {if(is_resource($fixture)) fclose($fixture);unlink($path);}
$root=Server::get(RootService::class)->saveRoot($uid,'/'.$folder->getName());
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$db=Server::get(IDBConnection::class);
$id=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?',[$uid,$root['id']])->fetchOne();
$items=Server::get(ItemService::class);
$item=$items->findItem($uid,$id);
$items->updateItem($uid,$id,array_merge($item,['printedIssue'=>'No. 064','publicationDate'=>'2017-03']));
$runs=Server::get(FileSyncRuns::class);$sel=['ids'=>[$id],'fields'=>['printedIssue','publicationDate']];
function finish(string $run): array {
    global $runs,$uid;
    for($i=0;$i<8;$i++){
        $runs->advance($uid,$run);$d=$runs->detail($uid,$run,1);
        if ($d['paused']) throw new RuntimeException($d['reason']);
        if(in_array($d['phase'],['review','complete','restored'],true)) return $d;
    }
    throw new RuntimeException('unexpected worker state');
}
$t=microtime(true);$run=$runs->create($uid,[],$sel);$review=finish($run);$t1=microtime(true);
if (($review['counts']['ready']??0)!==1) throw new RuntimeException('preview: '.json_encode($review['rows']));
$runs->command($uid,$run,'approve');$done=finish($run);$t2=microtime(true);
if (($done['counts']['applied']??0)!==1) throw new RuntimeException('apply: '.json_encode($done['rows']));
$embedded=Server::get(PublicationMetadataService::class)->extractWithSidecar($folder->get('benchmark.pdf'));
if (($embedded['printedIssue']??'')!=='No. 064' || ($embedded['publicationDate']??'')!=='2017-03') throw new RuntimeException('large-file reimport');
$repeat=finish($runs->create($uid,[],$sel));
if (($repeat['counts']['unchanged']??0)!==1) throw new RuntimeException('repeat: '.json_encode($repeat['rows']));
$receipt=$db->executeQuery('SELECT retained_bytes,payload FROM *PREFIX*library_writeback_jobs WHERE sync_run_id=?',[$run])->fetchAssociative();
$staged=$folder->get('benchmark.pdf')->getSize()+$mib*1048576;
$t3=microtime(true);$runs->command($uid,$run,'restore');$d=finish($run);$t4=microtime(true);
if (($d['counts']['restored']??0)!==1) throw new RuntimeException('restore: '.json_encode($d['rows']));
$stream=$folder->get('benchmark.pdf')->fopen('rb');$h=hash_init('sha256');hash_update_stream($h,$stream);fclose($stream);
if(hash_final($h)!==$hash) throw new RuntimeException('restored bytes changed');
echo json_encode(['inputMiB'=>$mib,'previewSeconds'=>round($t1-$t,3),'writeAndVerifySeconds'=>round($t2-$t1,3),
    'restoreSeconds'=>round($t4-$t3,3),'phpPeakMiB'=>memory_get_peak_usage(true)/1048576,'stagedFileBytes'=>$staged,
    'backupBytes'=>(int)$receipt['retained_bytes']]),PHP_EOL;
