<?php
declare(strict_types=1);
// Only use a temporary ocrcheck account created for this test. The caller removes it.
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{ItemService,LibraryScanner,OcrWorkflow,RootService};
use OCP\{IUserManager,IUserSession,Server};
use OCP\Files\IRootFolder;

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR,$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);
    exit(1);
});
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
[$script,$uid,$samples]=$argv;
check((bool)preg_match('/^ocrcheck[a-f0-9]{10}$/D',$uid),'temporary OCR account required');
$user=Server::get(IUserManager::class)->get($uid);
Server::get(IUserSession::class)->setUser($user);
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$shelf=$home->newFolder('OCR test shelf');
$work=$home->newFolder('OCR workspace');
$original=file_get_contents($samples.'/english-scan.pdf');
$searchable=file_get_contents($samples.'/review/searchable.pdf');
$files=[];
foreach (['A','B','C','D','E'] as $name) $files[]=$shelf->newFile($name.'.pdf',$original);
$root=Server::get(RootService::class)->saveRoot($uid,'/OCR test shelf','OCR test shelf',true);
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$items=Server::get(ItemService::class);
$ocr=Server::get(OcrWorkflow::class);
$ids=$items->filingSelection($uid,['shelf'=>'OCR test shelf']);
sort($ids);
check(count($ids)===5,'five fixture books indexed');
foreach ($ids as $id) $ocr->mark($uid,$id,$ocr->detail($uid,$id)['etag'],'needs_ocr');
$filters=['shelf'=>'OCR test shelf','ocrQuality'=>'needs_ocr','ocrDispatch'=>'new_export'];
check(count($items->filingSelection($uid,$filters))===5,'count eligible revisions');
$job=$ocr->start($uid,array_slice($ids,0,4),'export-needed','OCR workspace','English');
check(count($items->filingSelection($uid,$filters))===1,'exclude queued dispatches');
check($ocr->preferences($uid)===['path'=>'OCR workspace','language'=>'English'],'personal defaults retained');
check($ocr->preferences($uid.'other')['path']==='','other account defaults isolated');
$rows=$job['rows'];
foreach ($rows as $row) check($ocr->advanceTask($uid,$row['id']),'dispatch own task');
$result=$work->get('OCR-'.$job['batch'])->get('Results');
$nested=$result->newFolder('FineReader outputs');
$nested->newFile($rows[0]['id'].'.pdf',$searchable);
$changing=$result->newFile($rows[1]['id'].'.pdf',$searchable);
$result->newFile($rows[2]['id'].'.pdf',file_get_contents($samples.'/review/short.pdf'));
foreach ($rows as $row) $ocr->advanceTask($uid,$row['id']);
$summary=$ocr->show($uid,$job['batch']);
check((int)($summary['counts']['ready']??0)===2 && (int)($summary['counts']['review']??0)===1 && (int)($summary['counts']['sent']??0)===1,'partial results: '.json_encode($summary['counts']));
check(!$ocr->advanceTask($uid,$rows[3]['id']),'missing result scheduled for later');
check($ocr->show($uid.'other',$job['batch'])['ready']===[],'batch privacy');
$ocr->keepReady($uid.'other',$job['batch'],$summary['ready']);
check(count($ocr->show($uid,$job['batch'])['ready'])===2,'foreign approval ignored');
$snapshot=$summary['ready'];
$ocr->decision($uid,$rows[0]['id'],'review');
$queued=$ocr->keepReady($uid,$job['batch'],$snapshot);
check((int)$queued['counts']['keeping']===1 && count($queued['ready'])===1,'stale review token excluded');
$queued=$ocr->keepReady($uid,$job['batch'],$queued['ready']);
check((int)$queued['counts']['keeping']===2,'current tokens frozen');
$changing->putContent($original);
foreach (array_slice($rows,0,2) as $row) $ocr->advanceTask($uid,$row['id']);
$summary=$ocr->show($uid,$job['batch']);
check((int)$summary['counts']['kept']===1 && (int)$summary['counts']['attention']===1,'changed return goes to review');
$accepted=$work->get('OCR-'.$job['batch'])->get('Accepted')->get($rows[0]['id'].'.pdf');
check($accepted->getContent()===$searchable && $ocr->copyId($uid,$ids[0])===$accepted->getId(),'open verified searchable copy');
$accepted->delete();
check($ocr->copyId($uid,$ids[0])===null,'deleted copy hidden');
$changing->putContent($searchable);
$review=$ocr->decision($uid,$rows[1]['id'],'review');
$ocr->decision($uid,$rows[1]['id'],'keep',$review['reviewId']);
foreach ($files as $file) check($file->getContent()===$original,'original bytes preserved');
check(count($items->filingSelection($uid,$filters))===1,'already sent and kept revisions excluded');
echo json_encode(['passed'=>true,'book'=>$ids[1],'batch'=>$job['batch'],'copy'=>$ocr->copyId($uid,$ids[1])],JSON_THROW_ON_ERROR);
