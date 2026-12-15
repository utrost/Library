<?php
declare(strict_types=1);

use OCA\Library\Service\{ItemService,LibraryScanner,OcrWorkflow,RootService};
use OCP\{IDBConnection,IUserManager,IUserSession,Server};
use OCP\Files\IRootFolder;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable fixture required');
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR,$error->getMessage().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(1);
});

function verifyReplacement(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS $message\n";
}

$password = bin2hex(random_bytes(16));
$user = Server::get(IUserManager::class)->createUser('ocr-replace-'.bin2hex(random_bytes(5)), $password);
$uid = $user->getUID();
Server::get(IUserSession::class)->setUser($user);
$home = Server::get(IRootFolder::class)->getUserFolder($uid);
$ocr = Server::get(OcrWorkflow::class);
$items = Server::get(ItemService::class);
$scanner = Server::get(LibraryScanner::class);
$db = Server::get(IDBConnection::class);
$source = file_get_contents($argv[1].'/digital-control.pdf');
// Trailing PDF comments change the bytes without modifying any pages or document features.
$returned = $source."\n% FineReader fixture result\n";
$retainedFixture = false;
try {
    $shelf = $home->newFolder('Publications');
    $work = $home->newFolder('OCR');
    for ($i=1; $i<=8; $i++) {
        $shelf->newFile("Book $i.pdf", $i===8 ? file_get_contents($argv[1].'/enriched-scan.pdf') : $source);
    }
    $rootId = (int)Server::get(RootService::class)->saveRoot($uid, '/Publications', 'Publications', true)['id'];
    $scanner->scan($uid, $rootId);
    $ids = $items->filingSelection($uid, ['ocrQuality'=>'unchecked']);
    verifyReplacement(count($ids)===8, 'Eight existing publications indexed');
    $db->executeStatement('UPDATE *PREFIX*library_items SET publisher=? WHERE user_id=?', ['Catalogue value to retain', $uid]);
    $snapshot = [];
    foreach ($ids as $id) {
        $snapshot[$id] = $items->findItem($uid,$id);
        $snapshot[$id]['fixturePath'] = $home->getById($snapshot[$id]['fileId'])[0]->getPath();
    }
    $dispatch = $ocr->start($uid,$ids,'export','OCR','English');
    $batch = $dispatch['batch'];
    foreach ($dispatch['rows'] as $row) $ocr->advanceTask($uid,$row['id']);
    $folder = $work->get('OCR-'.$batch);
    $results = $folder->get('Results');
    foreach ($ocr->show($uid,$batch)['rows'] as $row) $results->newFile($row['id'].'.pdf',$returned);
    while ($ocr->advance()) {}
    $state = $ocr->show($uid,$batch);
    $ready = $state['ready'];
    verifyReplacement(count($ready)===7 && (int)($state['counts']['review']??0)===1, 'Document changes are excluded from the ready batch: '.json_encode($state['counts']));
    if (getenv('LIBRARY_OCR_REPLACE_LEGACY_FIXTURE')==='1') {
        $fixture = '/tmp/ocr-replace-legacy-fixture.json';
        file_put_contents($fixture,json_encode(['user'=>$uid,'batch'=>$batch],JSON_THROW_ON_ERROR));
        chmod($fixture,0600);
        $retainedFixture = true;
        return;
    }
    $exception = array_values(array_filter($state['rows'],fn($row)=>$row['status']==='review'))[0];
    verifyReplacement($exception['error']==='ocr_document_changed', 'Metadata and document-feature difference has a reason');
    verifyReplacement($ocr->nextReview($uid,$batch,(int)$state['rows'][0]['item_id'])===['task'=>$state['rows'][1]['id'],'page'=>1]
        && $ocr->nextReview($uid.'other',$batch,0)===[], 'Next review follows the batch order and stays private');
    if (getenv('LIBRARY_OCR_REPLACE_BROWSER_FIXTURE')==='1') {
        $first = array_values(array_filter($state['rows'],fn($row)=>$row['status']==='ready'))[0];
        Server::get(\OCP\Config\IUserConfig::class)->setValueString($uid,'firstrunwizard','show',implode('.',Server::get(\OCP\ServerVersion::class)->getVersion()));
        $fixture = '/tmp/ocr-replace-browser-fixture.json';
        file_put_contents($fixture,json_encode(['user'=>$uid,'password'=>$password,'book'=>(int)$first['item_id']],JSON_THROW_ON_ERROR));
        chmod($fixture,0600);
        $retainedFixture = true;
        return;
    }
    $ocr->replaceReady($uid,$batch,[array_key_first($ready)=>str_repeat('0',32)]);
    verifyReplacement(count($ocr->show($uid,$batch)['ready'])===7, 'Obsolete review tokens do not queue writes');
    $batchState = $ocr->replaceReady($uid,$batch,$ready);
    verifyReplacement((int)($batchState['counts']['replacing']??0)===7, 'One approval queues seven reviewed replacements');
    $staleTask = array_key_last($ready);
    $results->get($staleTask.'.pdf')->putContent($returned."\n% New revision\n");
    while ($ocr->advance()) {}
    $state = $ocr->show($uid,$batch);
    verifyReplacement((int)($state['counts']['replaced']??0)===6 && (int)($state['counts']['attention']??0)===1, 'Six replacements complete and the changed return goes to review');
    $scanner->scan($uid,$rootId);
    foreach ($state['rows'] as $row) {
        $before = $snapshot[$row['item_id']];
        $after = $items->findItem($uid,(int)$row['item_id']);
        $file = $home->getById($before['fileId'])[0];
        verifyReplacement($after['fileId']===$before['fileId'] && $after['id']===$before['id'] && $file->getPath()===$before['fixturePath'] && $after['publisher']===$before['publisher'], 'File identity, book identity and catalogue publisher survive rescan');
        if ($row['status']==='replaced') verifyReplacement($file->getContent()===$returned, 'Replacement writes reviewed bytes in place');
        if ($row['id']===$staleTask) verifyReplacement($file->getContent()===$source, 'Changed return leaves original PDF intact');
    }
    verifyReplacement(count($shelf->getDirectoryListing())===8 && !$folder->nodeExists('Accepted'), 'No duplicate publication or accepted copy is created');
    $restored = array_values(array_filter($state['rows'],fn($row)=>$row['status']==='replaced'))[0];
    $ocr->decision($uid,$restored['id'],'restore');
    $restoredItem = $items->findItem($uid,(int)$restored['item_id']);
    verifyReplacement($home->getById($restoredItem['fileId'])[0]->getContent()===$source, 'Guarded restore recovers the original bytes');
    $scanner->scan($uid,$rootId);
    verifyReplacement($items->findItem($uid,(int)$restored['item_id'])['publisher']==='Catalogue value to retain', 'Catalogue metadata also survives restoring the original');

    $receipt = $db->executeQuery('SELECT id FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND retained_bytes IS NOT NULL',[$uid])->fetchOne();
    $db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET retained_bytes=? WHERE user_id=? AND id=?',[4294967296,$uid,$receipt]);
    $review = $ocr->decision($uid,$staleTask,'review');
    $ocr->replaceReady($uid,$batch,[$staleTask=>$review['reviewId']]);
    $ocr->advanceTask($uid,$staleTask);
    $blocked = array_values(array_filter($ocr->show($uid,$batch)['rows'],fn($row)=>$row['id']===$staleTask))[0];
    verifyReplacement($blocked['status']==='attention' && $blocked['error']==='ocr_backup_budget' && !$folder->nodeExists('Accepted'), 'Full backup budget prevents replacement without creating a copy');
} finally {
    if (!$retainedFixture) $user->delete();
}
