<?php
declare(strict_types=1);
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n"); exit(1); });

use OCA\Library\Service\{AuthorStorageService,FileSyncDocuments,FileSyncRuns,ItemService,LibraryScanner,RootService,WriteBackService};
use OCA\Library\WriteBack\ComicCredits;
use OCP\{IDBConnection,Server};
use OCP\Files\IRootFolder;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$uid = 'library-smoke';
// This fixture also exercises optional post-verification restore.
Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','keep_verified_sync_originals','1');
$db = Server::get(IDBConnection::class);
$runs = Server::get(FileSyncRuns::class);
$items = Server::get(ItemService::class);
$scanner = Server::get(LibraryScanner::class);
$authors = Server::get(AuthorStorageService::class);
$home = Server::get(IRootFolder::class)->getUserFolder($uid);
function createBook($name,$original): array {
    global $folder,$root,$scanner,$uid,$db,$authors;
    $node = $folder->newFile($name,$original);
    $scanner->scan($uid,$root['id']);
    $id = (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$node->getId()])->fetchOne();
    check($id>0,'book indexed');
    $authors->synchronize($uid,$id);
    return [$id,$node];
}
function settle($run): array {
    global $uid,$runs;
    for ($i=0;$i<12;$i++) {
        $runs->advance($uid,$run);
        $review=$runs->detail($uid,$run,1);
        if (!in_array($review['phase'],['previewing','manual_compare','edit_queued','applying','restoring'],true)) return $review;
    }
    throw new RuntimeException('worker did not settle');
}
function edit($id,$names,$queue): void {
    global $uid,$items,$runs,$authors;
    $items->updateItem($uid,$id,['authors'=>$names,'creators'=>implode('; ',$names)],afterSave:$queue ? function ($before,$after) use ($runs,$uid,$id) {
        check($runs->queueEdit($uid,$id,$before,$after),'author-only edit queued');
    } : null);
    if (!$queue) $authors->synchronize($uid,$id);
}
function rowStatus($run,$expected): array {
    $row=settle($run)['rows'][0];
    check($row['status']===$expected,'Expected '.$expected.', got '.$row['status'].' '.$row['reason']);
    return $row;
}
function cbz($xml): string {
    $path=tempnam(sys_get_temp_dir(),'credits'); $z=new ZipArchive();
    $z->open($path,ZipArchive::OVERWRITE);
    $z->addFromString('02.png','second image');
    if ($xml) $z->addFromString('ComicInfo.xml','<ComicInfo><Title>Original</Title>'.$xml.'</ComicInfo>');
    $z->addFromString('01.png','first image'); $z->close();
    $bytes=file_get_contents($path);unlink($path);return $bytes;
}
function credits($node,$pages=true): SimpleXMLElement {
    $path=tempnam(sys_get_temp_dir(),'credits');file_put_contents($path,$node->getContent());
    $z=new ZipArchive();check($z->open($path)===true,'valid archive');
    if ($pages) check($z->getNameIndex(0)==='02.png' && $z->getFromName('01.png')==='first image' && $z->getFromName('02.png')==='second image','page order and bytes');
    $xml=simplexml_load_string($z->getFromName('ComicInfo.xml'));$z->close();unlink($path);
    return $xml;
}
if (($argv[1]??'')==='advance') { settle($argv[2]); exit; }
if (($argv[1] ?? '') === 'shared-hash') {
    $id=(int)$argv[2];
    $friend='rar-fixture-reader';
    $nodes=Server::get(IRootFolder::class)->getUserFolder($friend)->getById($id);
    check(count($nodes)===1,'recipient can open the shared source');
    try {
        Server::get(WriteBackService::class)->writableFile($friend,$id);
        throw new RuntimeException('read-only share allowed source writes');
    } catch (OutOfBoundsException) {}
    echo hash('sha256',reset($nodes)->getContent());
    exit;
}
function sharedHash(int $id): string {
    $process=new \Symfony\Component\Process\Process([PHP_BINARY,__FILE__,'shared-hash',(string)$id]);
    $process->mustRun();
    return $process->getOutput();
}
$folder = $home->newFolder('Credit review '.bin2hex(random_bytes(5)));
$root = Server::get(RootService::class)->saveRoot($uid,'/'.$folder->getName());
if (($argv[1] ?? '') === 'direct') {
    $shares = Server::get(\OCP\Share\IManager::class);
    $friend = 'rar-fixture-reader';
    $users = Server::get(\OCP\IUserManager::class);
    if (!$users->userExists($friend)) $users->createUser($friend,bin2hex(random_bytes(24)));
    foreach (['Direct.cbr'=>'/tmp/credit-fixture.cbr','Direct5.rar'=>'/tmp/credit-fixture5.cbr'] as $name=>$fixture) {
        $original = file_get_contents($fixture);
        [$id,$file] = createBook($name,$original);
        $nodeId = $file->getId();
        $share = $shares->newShare()->setShareType(\OCP\Share\IShare::TYPE_USER)->setSharedBy($uid)->setShareOwner($uid)
            ->setSharedWith($friend)->setNode($file)->setPermissions(\OCP\Constants::PERMISSION_READ);
        $created = $shares->createShare($share);
        $shares->acceptShare($created,$friend);
        edit($id,['New Writer'],true);
        $run = $runs->latestForBook($uid,$id)['id'];
        rowStatus($run,'applied');
        $saved = $file->getContent();
        check(sharedHash($nodeId) === hash('sha256',$saved) && $saved !== $original && $file->getName() === $name,'share follows direct update');
        $metadata=(new \OCA\Library\Metadata\CbzComicInfoMetadataExtractor())->extract($file);
        check(str_contains($metadata['creators'],'New Writer') && $metadata['title']==='Fixture Adventures','verified RAR metadata');
        $scanner->scan($uid,$root['id']);
        check((int)$items->findItem($uid,$id)['fileId']===$nodeId,'stable catalogue and Files IDs');
        // Interrupt an in-place restore after some of the original bytes have been copied.
        $key=substr(hash('sha256',$run.':'.$id.':cbr'),0,32);
        $receipt=Server::get(WriteBackService::class)->syncReceipt($uid,$key)['data'];
        check($receipt['operation'] === 'update_rar','direct intent recorded in receipt');
        unset($receipt['operation']);
        $receipt['directRar']=true; // Receipt written by rc.8.
        $receipt['conversionRestore']=true;
        $db->executeStatement("UPDATE *PREFIX*library_writeback_jobs SET status='writing',payload=? WHERE user_id=? AND id=?",
            [json_encode($receipt,JSON_THROW_ON_ERROR),$uid,$key]);
        $stream=$file->fopen('r+');fwrite($stream,substr($original,0,intdiv(strlen($original),2)));fclose($stream);
        $runs->command($uid,$run,'restore');rowStatus($run,'restored');
        check($file->getContent()===$original && sharedHash($nodeId)===hash('sha256',$original),'exact restore including shared access');
        $authors->synchronize($uid,$id);
        $review=$runs->create($uid,[],['ids'=>[$id],'fields'=>['authors']]);
        rowStatus($review,'conflict');
        $roles=array_fill_keys(ComicCredits::ROLES,[]);$roles['Writer']=['New Writer'];
        $runs->chooseCredits($uid,$review,['item'=>$id,'roles'=>$roles]);
        $file->putContent($original.'external');
        $runs->command($uid,$review,'approve');rowStatus($review,'changed');
        check($file->getContent()===$original.'external','external change retained');
        $shares->deleteShare($created);
    }
    echo "Direct RAR4/5 writes, share access, rescan, interrupted restore and changed-source checks passed\n";
    exit;
}
[$id,$file]=createBook('Writer.cbz',cbz('<Writer>Old</Writer>'));
edit($id,['Doe, Jane'],true);
$run=$runs->latestForBook($uid,$id)['id'];
rowStatus($run,'applied');
check((string)credits($file)->Writer==='Doe, Jane' && (string)credits($file)->Title==='Original','writer verified');
// The catalogue baseline differed from the file before this edit; even one role needs review.
$file->putContent(cbz('<Writer>External edit</Writer>'));
edit($id,['New name'],true);
rowStatus($runs->latestForBook($uid,$id)['id'],'conflict');
check((string)credits($file)->Writer==='External edit','embedded conflict preserved');
[$emptyId,$empty]=createBook('No metadata.cbz',cbz(''));
edit($emptyId,['First writer'],true);
$emptyRun=$runs->latestForBook($uid,$emptyId)['id'];
rowStatus($emptyRun,'conflict');
$roles=array_fill_keys(ComicCredits::ROLES,[]);$roles['Writer']=['First writer'];
$runs->chooseCredits($uid,$emptyRun,['item'=>$emptyId,'roles'=>$roles]);
$runs->command($uid,$emptyRun,'approve');rowStatus($emptyRun,'applied');
check((string)credits($empty)->Writer==='First writer','new ComicInfo verified');
$original=cbz('<Writer>Old</Writer><Penciller>Artist</Penciller><CoverArtist>Artist</CoverArtist>');
[$id,$file]=createBook('Roles.cbz',$original);
edit($id,['New','Artist'],false);
check($file->getContent()===$original && !$runs->latestForBook($uid,$id),'catalogue-only save');
$selection=['ids'=>[$id],'fields'=>['authors']];
$run=$runs->create($uid,[],$selection);rowStatus($run,'conflict');
$roles=array_fill_keys(ComicCredits::ROLES,[]);
$roles['Writer']=['New'];$roles['Penciller']=$roles['CoverArtist']=['Artist'];
$runs->chooseCredits($uid,$run,['item'=>$id,'roles'=>$roles]);
$runs->command($uid,$run,'approve');
rowStatus($run,'applied');$xml=credits($file);
check((string)$xml->Writer==='New' && (string)$xml->Penciller==='Artist' && (string)$xml->CoverArtist==='Artist' && (string)$xml->Title==='Original','roles preserved');
$rar=file_get_contents('/tmp/credit-fixture.cbr');
[$id,$file]=createBook('Convert.cbr',$rar);
$readOnly = new class(Server::get(IRootFolder::class),new \OC\Files\View(''),$file->getPath()) extends \OC\Files\Node\File {
    public function isDeletable() { return false; }
};
try {
    (new ReflectionMethod(Server::get(FileSyncDocuments::class),'checkRename'))->invoke(Server::get(FileSyncDocuments::class),$readOnly,$folder->getPath().'/Convert.cbz');
    throw new RuntimeException('read-only archive accepted');
} catch (DomainException $e) { check($e->getMessage()==='conversion_read_only','read-only archive explained'); }
$nodeId=$file->getId();
edit($id,['Reviewer'],false);
$selection=['ids'=>[$id],'fields'=>['authors'],'convertCbr'=>true];
$run=$runs->create($uid,[],$selection);rowStatus($run,'conflict');
$runs->command($uid,$run,'cancel');check($folder->get('Convert.cbr')->getContent()===$rar,'cancel preserves original');
$bad=$folder->newFile('Broken.cbr','Unreadable archive');
$scanner->scan($uid,$root['id']);
$badId=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$bad->getId()])->fetchOne();
$badRun=$runs->create($uid,[],['ids'=>[$badId],'fields'=>['title'],'convertCbr'=>true]);
check(rowStatus($badRun,'unsupported')['reason']==='cbr_conversion_unavailable','unsupported archive explained');
$collision=$folder->newFile('Convert.cbz','existing');
$run=$runs->create($uid,[],$selection);
check(rowStatus($run,'unsupported')['reason']==='conversion_name_taken','collision reported');
$collision->delete();
$run=$runs->create($uid,[],$selection);
// A queued seed from before direct RAR support has only the item and fields.
$db->executeStatement("UPDATE *PREFIX*library_file_sync_rows SET payload=? WHERE run_id=? AND status='seed'",
    [json_encode([[$id,['authors']]],JSON_THROW_ON_ERROR),$run]);
rowStatus($run,'conflict');$roles=array_fill_keys(ComicCredits::ROLES,[]);$roles['Writer']=['Reviewer'];
if (($argv[1]??'')==='browser') { echo json_encode(['item'=>$id,'run'=>$run]);exit; }
$runs->chooseCredits($uid,$run,['item'=>$id,'roles'=>$roles]);
$runs->command($uid,$run,'approve',[$id.':cbr']);
$data=json_decode($db->executeQuery('SELECT payload FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND item_id=?',[$run,$id])->fetchOne(),true);
$docs=Server::get(FileSyncDocuments::class);
$receipt=substr(hash('sha256',$run.':'.$id.':cbr'),0,32);
$part=$data['destinations']['cbr'];
(new ReflectionMethod($docs,'stage'))->invoke($docs,$uid,$id,$items->findItem($uid,$id),$file,'cbr',$data['values'],$receipt,$part,$run,null,$roles,\OCA\Library\WriteBack\FileWriteOperation::ConvertToCbz);
(new ReflectionMethod($docs,'moveConversion'))->invoke($docs,$uid,$file,substr($file->getPath(),0,-3).'cbz',$part['hash']);
// Simulate process loss after the guarded rename and before write-back opens the node.
$writer = Server::get(WriteBackService::class);
$receiptData = $writer->syncReceipt($uid,$receipt)['data'];
check($receiptData['operation'] === 'convert_to_cbz','legacy seed retains its conversion intent');
unset($receiptData['operation']); // Resume using the original conversion receipt format.
$receiptData['conversionRestore'] = false;
$db->executeStatement("UPDATE *PREFIX*library_writeback_jobs SET status='writing',payload=? WHERE user_id=? AND id=?",
    [json_encode($receiptData,JSON_THROW_ON_ERROR),$uid,$receipt]);
$private=(new ReflectionMethod($writer,'folder'))->invoke($writer,$uid);
$input=$private->getFile($receipt.'-candidate.epub')->read();
$prefix=fread($input,17);fclose($input);
$partial=$folder->get('Convert.cbz')->fopen('r+');
fwrite($partial,$prefix);fclose($partial);
$docs->execute($uid,$run,$id,$data,false);
rowStatus($run,'applied'); // Retry after the conversion finished but before the worker acknowledged it.
$converted=$folder->get('Convert.cbz');
check($converted->getId()===$nodeId && !$folder->nodeExists('Convert.cbr') && (string)credits($converted,false)->Writer==='Reviewer','stable converted source');
$scanner->scan($uid,$root['id']);
check($items->findItem($uid,$id)['extension']==='cbz','rescan preserves item');
$runs->command($uid,$run,'restore');rowStatus($run,'restored');
check($folder->get('Convert.cbr')->getContent()===$rar && $folder->get('Convert.cbr')->getId()===$nodeId && !$folder->nodeExists('Convert.cbz'),'restore original');
echo "Comic credit sync, role review, CBR conversion, retry, rescan and restore passed\n";
