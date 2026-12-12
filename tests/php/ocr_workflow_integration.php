<?php
declare(strict_types=1);
// Run on an explicitly disposable installed Nextcloud with the generated pilot directory.
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('Disposable fixture required');
use OCA\Library\Service\{OcrWorkflow,RootService,LibraryScanner,ItemService};
use OCP\{Server,IUserManager,IUserSession,IDBConnection};
use OCP\Files\IRootFolder;

set_exception_handler(static function (Throwable $e): void { fwrite(STDERR,$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL); exit(1); });
function verify(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
function conflict(callable $fn): void { try { $fn(); } catch (\DomainException|\OutOfBoundsException|\OCA\Library\Exception\MetadataConflictException) { return; } throw new RuntimeException('Expected refusal'); }
if (($argv[1] ?? '') === '--verify-revoked') {
    $reader = Server::get(IUserManager::class)->get($argv[2]);
    verify($reader !== null, 'recipient exists');
    Server::get(IUserSession::class)->setUser($reader);
    $workflow = Server::get(OcrWorkflow::class);
    foreach ([
        fn() => $workflow->detail($reader->getUID(), (int)$argv[3]),
        fn() => $workflow->decision($reader->getUID(), $argv[4], 'review'),
    ] as $request) {
        try {
            $request();
        } catch (\OutOfBoundsException $e) {
            continue;
        }
        throw new RuntimeException('Revoked book remained visible on the next request');
    }
    exit(0);
}
$uid='ocr-'.bin2hex(random_bytes(5));
$password=bin2hex(random_bytes(16));
$user=Server::get(IUserManager::class)->createUser($uid,$password);
Server::get(IUserSession::class)->setUser($user);
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$work=$home->newFolder('OCR');
$service=Server::get(OcrWorkflow::class); $items=Server::get(ItemService::class);
$source=file_get_contents($argv[1].'/enriched-scan.pdf');
$returned=file_get_contents(isset($argv[2])?$argv[2].'/enriched-scan.pdf':$argv[1].'/digital-control.pdf');
$files=[];
foreach (['Shelf One','Shelf Two'] as $name) {
    $shelf=$home->newFolder($name);
    $files[]=$shelf->newFile('Same name.pdf',$source);
    $root=Server::get(RootService::class)->saveRoot($uid,'/'.$name,$name,true);
    Server::get(LibraryScanner::class)->scan($uid,$root['id']);
}
$ids=$items->filingSelection($uid,['ocrQuality'=>'unchecked']);
sort($ids); verify(count($ids)===2,'two unchecked PDFs');
$test=$service->start($uid,$ids,'assess','','');
while ($service->advance()) {}
verify((int)($service->show($uid,$test['batch'])['counts']['assessed']??0)===2,'assessment completed');
foreach ($ids as $i) {
    $detail=$service->detail($uid,$i);
    verify(count($detail['evidence']['samples'])===3,'page evidence visible');
    $service->mark($uid,$i,$detail['etag'],'needs_ocr');
}
$test=$service->start($uid,$ids,'assess','','');
while ($service->advance()) {}
verify($service->detail($uid,$ids[0])['manual'],'manual review survived recheck');
conflict(fn()=>$service->detail('other',$ids[0]));
conflict(fn()=>$service->start($uid,$ids,'export','Shelf One',''));
$job=$service->start($uid,$ids,'export','OCR','English');
while ($service->advance()) {}
$show=$service->show($uid,$job['batch']);verify((int)($show['counts']['sent']??0)===2,'dispatch: '.json_encode($show));
$dir=$work->get('OCR-'.$job['batch']);
verify(count($items->filingSelection($uid,['ocrQuality'=>'needs_ocr','ocrDispatch'=>'sent']))===2,'quality and sent independent');
verify(count($items->filingSelection($uid,['ocrDispatch'=>'unsent']))===0,'not-yet-sent filter');
$results=$dir->get('Results');
foreach ($show['rows'] as $k=>$row) {
    $task=$row['id'];
    conflict(fn()=>$service->decision($uid,$task,'review'));
    $copy=$dir->get('To process')->get($task.'.pdf');
    verify($copy->getContent()===$source,'working copy retained original');
    $output=$k===0?$results->newFolder('Separate outputs'):$results;
    $result=$output->newFile($task.'.pdf',$returned);
    if ($k===0) {
        $duplicate=$results->newFile($task.'.pdf',$returned);
        conflict(fn()=>$service->decision($uid,$task,'review'));
        $duplicate->delete();
    }
    $review=$service->decision($uid,$task,'review');
    verify(in_array('Bookmarks',$review['changed'],true),'lost bookmark shown');
    verify(in_array('Dewey',$review['removed'],true) && in_array('Library of Congress',$review['removed'],true),'lost classifications identified');
    verify(in_array('documentXmp {http://purl.org/dc/elements/1.1/}identifier',$review['removed'],true),'lost bibliographic identifier shown');
    verify(str_contains($review['before']['examples']['Dewey'],'401'),'original Dewey value shown');
    verify(in_array('Annotations',$review['changed'],true),'lost annotation shown');
    verify($review['before']['pages']===$review['after']['pages'],'same physical pages');
    if ($k===0) {
        $service->decision($uid,$task,'keep',$review['reviewId']);
        verify($dir->get('Accepted')->get($task.'.pdf')->getContent()===$returned,'accepted derivative retained separately');
        verify($files[0]->getContent()===$source,'keeping a derivative preserved the original');
    } else {
        $result->putContent($source);
        conflict(fn()=>$service->decision($uid,$task,'replace',$review['reviewId']));
        $inferior=$service->decision($uid,$task,'review');
        verify($inferior['after']['quality']==='needs_ocr','inferior result remains visible');
        $result->putContent('Incomplete transfer');
        conflict(fn()=>$service->decision($uid,$task,'review'));
        $result->putContent($returned);
        $review=$service->decision($uid,$task,'review');
        verify($review['canReplace'],'writable local original eligible');
        $service->decision($uid,$task,'replace',$review['reviewId']);
        verify($files[1]->getContent()===$returned,'verified replacement');
        // Simulate exit after the file writer committed but before the task receipt was recorded.
        $db=Server::get(IDBConnection::class);
        $db->executeStatement("UPDATE *PREFIX*library_ocr_tasks SET status='applying' WHERE user_id=? AND id=?",[$uid,$task]);
        $service->decision($uid,$task,'replace',$review['reviewId']);
        verify($files[1]->getContent()===$returned,'resume did not write the file twice');
        $files[1]->putContent('Later edit');
        conflict(fn()=>$service->decision($uid,$task,'restore'));
        verify($files[1]->getContent()==='Later edit','later edits survived guarded restore');
        $files[1]->putContent($returned);
        $service->decision($uid,$task,'restore');
        verify($files[1]->getContent()===$source,'byte-identical restoration');
    }
}
$job=$service->start($uid,$ids,'assess','','');$service->cancel($uid,$job['batch']);
verify((int)$service->show($uid,$job['batch'])['counts']['cancelled']===2,'queue cancellation');
$recipient='ocr-reader-'.bin2hex(random_bytes(5));
$reader=Server::get(IUserManager::class)->createUser($recipient,bin2hex(random_bytes(16)));
$manager=Server::get(\OCP\Share\IManager::class);
$share=$manager->newShare()->setShareType(\OCP\Share\IShare::TYPE_USER)->setSharedBy($uid)->setShareOwner($uid)
    ->setSharedWith($recipient)->setNode($home->get('Shelf One'))->setPermissions(\OCP\Constants::PERMISSION_READ);
$share=$manager->createShare($share);
$manager->acceptShare($share,$recipient);
Server::get(IUserSession::class)->setUser($reader);
$readerHome=Server::get(IRootFolder::class)->getUserFolder($recipient);
$readerWork=$readerHome->newFolder('OCR');
$shared=$readerHome->getById($files[0]->getId())[0];
verify(!$shared->isUpdateable(),'read-only share enforced');
$mount=$shared->getParent()->getName();
$readerRoot=Server::get(RootService::class)->saveRoot($recipient,'/'.$mount,'Shared shelf',true);
Server::get(LibraryScanner::class)->scan($recipient,$readerRoot['id']);
$readerIds=$items->filingSelection($recipient,['ocrQuality'=>'unchecked']);
verify(count($readerIds)===1,'read-only selection');
$export=$service->start($recipient,$readerIds,'export','OCR','English');
while ($service->advance()) {}
$row=$service->show($recipient,$export['batch'])['rows'][0];
$out=$readerWork->get('OCR-'.$export['batch'])->get('Results');
$out->newFile($row['id'].'.pdf',$returned);
$review=$service->decision($recipient,$row['id'],'review');
verify(!$review['canReplace'],'read-only source is ineligible for replacement');
$service->decision($recipient,$row['id'],'keep',$review['reviewId']);
Server::get(IUserSession::class)->setUser($user);
$manager->deleteShare($share);
// A new Nextcloud request rebuilds the recipient's Files mount cache.
$check = proc_open([PHP_BINARY, __FILE__, '--verify-revoked', $recipient, (string)$readerIds[0], $row['id']],
    [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
verify(is_resource($check) && proc_close($check) === 0, 'next recipient request rejected');
Server::get(IUserSession::class)->setUser($user);
$job=$service->start($uid,[$ids[0]],'export','OCR','');
while ($service->advance()) {}
$row=$service->show($uid,$job['batch'])['rows'][0];
$work->get('OCR-'.$job['batch'])->get('Results')->newFile($row['id'].'.pdf',$returned);
$files[0]->putContent($returned);
conflict(fn()=>$service->decision($uid,$row['id'],'review'));
$service->decision($uid,$row['id'],'reject');
verify($service->detail($uid,$ids[0])['stale'],'assessment became stale');
if (is_dir($argv[1].'/review')) {
    $reviewDir = $argv[1].'/review';
    $reviewSource = file_get_contents($reviewDir.'/source.pdf');
    $shelf = $home->newFolder('Review fixtures');
    $original = $shelf->newFile('Review fixture.pdf', $reviewSource);
    $root = Server::get(RootService::class)->saveRoot($uid, '/Review fixtures', 'Review fixtures', true);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $reviewBook = (int)Server::get(IDBConnection::class)->executeQuery(
        'SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',
        [$uid, $original->getId()],
    )->fetchOne();
    verify($reviewBook > 0, 'review original indexed');
    $job = $service->start($uid, [$reviewBook], 'export', 'OCR', '');
    while ($service->advance()) {}
    $task = $service->show($uid, $job['batch'])['rows'][0]['id'];
    $results = $work->get('OCR-'.$job['batch'])->get('Results');
    $result = $results->newFile($task.'.pdf', file_get_contents($reviewDir.'/short.pdf'));
    $compare = fn()=> $service->decision($uid, $task, 'review');
    $review = $compare();
    verify($review['before']['pages'] === 3 && $review['after']['pages'] === 2, 'physical page mismatch shown');
    verify(array_column($review['before']['samples'], 'page') === [1,2,3], 'original sampled pages shown');
    verify(array_column($review['after']['samples'], 'page') === [1,2], 'short return compares the same available pages');
    verify(!$review['canReplace'], 'short return cannot replace the original');
    foreach (['info-changed'=>'pdfInfo /FixtureLabel', 'xmp-changed'=>'documentXmp {urn:ebook-sorter:metadata:}fixture_label'] as $fixture=>$key) {
        $result->putContent(file_get_contents($reviewDir.'/'.$fixture.'.pdf'));
        verify($compare()['changed'] === [$key], 'PDF Info and XMP are compared independently: '.$fixture);
    }
    $result->putContent(file_get_contents($reviewDir.'/incomplete-xmp.pdf'));
    $review = $compare();
    verify($review['after']['incomplete'] && !$review['canReplace'], 'incomplete XMP is unavailable for comparison and blocks replacement');
    verify($review['removed'] === [] && $review['changed'] === [], 'unreadable fields are not reported as missing or changed');
    $reopened = $service->show($uid, $job['batch']);
    verify((int)$reopened['counts']['review'] === 1, 'deferred review stays available');
    $service->decision($uid, $task, 'reject');
    verify($service->detail($uid, $reviewBook)['quality'] === 'unchecked', 'rejecting a return does not mark the book usable');
    verify($original->getContent() === $reviewSource, 'review, deferral and rejection preserve the original bytes');
    echo "ocr_review=passed page_count=1 independent_metadata=2 incomplete_metadata=1 deferred_and_rejected=1\n";
}
if (getenv('LIBRARY_OCR_BROWSER_FIXTURE')==='1') {
    $filename='/tmp/ocr-browser-fixture.json';
    file_put_contents($filename,json_encode(['user'=>$uid,'password'=>$password,'book'=>$ids[1]]));
    chmod($filename,0600);
}
echo "ocr_workflow=passed duplicate_names=2 restored=1 readonly_derivative=1 stale_source=1\n";
