<?php
declare(strict_types=1);

use OCA\Library\Reader\KoreaderSync;
use OCA\Library\Reader\ReaderConnections;
use OCA\Library\Reader\ReaderSource;
use OCA\Library\Reader\ReadingActivity;
use OCA\Library\Reader\ReadingHistory;
use OCA\Library\Reader\ReadingStateStore;
use OCA\Library\Service\ItemService;
use OCA\Library\Service\LibraryScanner;
use OCA\Library\Service\PersonalListService;
use OCA\Library\Service\RootService;
use OCA\Library\WriteBack\EpubMetadataWriter;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $error): void { fwrite(STDERR,$error->getMessage()."\n"); exit(1); });

function verifyIdentity(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
}

$source = getenv('LIBRARY_READER_FIXTURE_DIR');
$epub = file_get_contents($source . '/Reader-2.epub');
$pdf = file_get_contents($source . '/fixture.pdf');
if ($epub === false || $pdf === false || !str_starts_with($pdf, '%PDF-')) throw new RuntimeException('Supply the generated EPUB 2 and PDF fixtures.');
$uid = 'reader-identity-' . bin2hex(random_bytes(6));
$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(18)));
$temporary = tempnam(sys_get_temp_dir(), 'library-edition-');
try {
    Server::get(IUserSession::class)->setUser($user);
    $shelf = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Reading identity');
    $first = $shelf->newFile('First.epub', $epub);
    $copy = $shelf->newFile('Duplicate.epub', $epub);
    $fixed = $shelf->newFile('Pages.pdf', $pdf);
    $nested = $shelf->newFolder('Moved');
    $root = Server::get(RootService::class)->saveRoot($uid, '/Reading identity', 'Identity fixture', true);
    $scanner = Server::get(LibraryScanner::class);
    $scan = fn() => $scanner->scan($uid, $root['id']);
    $scan();
    $db = Server::get(IDBConnection::class);
    $item = static function(int $fid) use ($db, $uid): int {
        $r = $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND f.file_id=?', [$uid,$fid]);
        try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
    };
    $id = $item($first->getId());
    $other = $item($copy->getId());
    $pdfItem = $item($fixed->getId());
    verifyIdentity($id && $other && $pdfItem && $id !== $other, 'Separate publication identities');
    $store = Server::get(ReadingStateStore::class);
    $items = Server::get(ItemService::class);
    $recent = $items->homeRows($uid, 3)['recentlyAdded'];
    verifyIdentity(count($recent) === 3, 'Initial recently added row has all three books');
    // Simulate ineligible files throughout the first index window.
    $db->beginTransaction();
    try {
        foreach (array_slice($recent, 0, 2) as $card) {
            $db->executeStatement('UPDATE *PREFIX*library_files SET scan_status=? WHERE user_id=? AND id=(
                SELECT library_file_id FROM *PREFIX*library_items WHERE user_id=? AND id=?)',
                ['sidecar', $uid, $uid, $card['id']]);
        }
        $eligible = $items->homeRows($uid, 1)['recentlyAdded'];
        verifyIdentity(array_column($eligible, 'id') === [$recent[2]['id']], 'Fallback finds the latest eligible file beyond the first window: '.json_encode([array_column($eligible,'id'),$recent[2]['id']]));
    } finally { $db->rollBack(); }
    $activity = Server::get(ReadingActivity::class);
    $history = Server::get(ReadingHistory::class);
    $reader = Server::get(ReaderSource::class);
    $lists = Server::get(PersonalListService::class);
    $native = ReadingStateStore::EPUB;
    $list = $lists->create($uid, 'Keep these readings', '');
    $lists->add($uid, $list['id'], $list['revision'], [$id]);
    $items->setWorkflowStatus($uid, $id, 'reading');
    $items->markOpened($uid, $id);
    $opened = $items->findItem($uid, $id)['lastOpenedAt'];
    verifyIdentity($activity->forItem($uid,$id) === null, 'Open and manual status do not fabricate progress');
    $book = $reader->find($uid, $id);
    $place = ['chapter'=>1,'total'=>2,'resource'=>hash('sha256','Book/Text/two.xhtml'),'block'=>10,'fraction'=>250];
    $store->record($uid,$id,$native,$store->read($uid,$id,$native)['version'],$first->getId(),$book['revision'],$place,
        bin2hex(random_bytes(16)),bin2hex(random_bytes(16)),null);
    $book['lease']->close();
    $saved = $history->checkpoints($uid,$id,0,$native);
    verifyIdentity($saved['checkpoints'][0]['sameRevision'], 'Native current revision');
    verifyIdentity(!$activity->forItem($uid,$other), 'Duplicate edition has independent progress');
    $connections = Server::get(ReaderConnections::class);
    $sync = Server::get(KoreaderSync::class);
    $device = $connections->create($uid,'Reader identity',ReaderConnections::KOREADER,'');
    $auth = $connections->koreader($device['login'],md5($device['password']));
    $pdfDigest = $sync->bind($uid,$pdfItem,0);
    $sync->exchange($auth,$pdfDigest,['progress'=>'1','percentage'=>0.25,'device'=>'Fixture PDF','device_id'=>'fixture']);
    $pdfState = $activity->readersForItem($uid,$pdfItem,0,'pdf')[0];
    verifyIdentity($pdfState['summary'] === 'Page 1 · 25% read' && $pdfState['paired'] && $pdfState['resumeUrl'] === null,'Reader-specific PDF page with percentage');
    verifyIdentity($sync->pairingStatus($uid,$id,0)['paired'] === false,'Fresh edition is ready to pair');
    $digest = $sync->bind($uid,$id,0);
    $status = $sync->pairingStatus($uid,$id,0);
    verifyIdentity($status['paired'] && !$status['observed'],'Pairing awaits a book request');
    try { $sync->bind($uid,$other,0); throw new RuntimeException('Ambiguous identical KOReader copies accepted'); }
    catch (DomainException) {}
    $sync->exchange($auth,$digest,['progress'=>'/body/DocFragment[2]/body/p[11].4','percentage'=>0.6,'device'=>'Fixture EPUB','device_id'=>'fixture']);
    $firstId = $first->getId();
    $first->move($nested->getPath().'/Renamed.epub');
    $scan();
    $moved = $nested->get('Renamed.epub');
    verifyIdentity($moved->getId() === $firstId && $item($firstId) === $id, 'Renamed and moved source maintains file and publication identity');
    verifyIdentity($history->checkpoints($uid,$id,0,$native) === $saved, 'Unchanged moved file retains the native checkpoint');
    verifyIdentity($sync->pairingStatus($uid,$id,0)['observed'],'A successful exchange is visible on the edition');
    verifyIdentity($sync->exchange($auth,$digest,null)['progress'] === '/body/DocFragment[2]/body/p[11].4','Unchanged moved file retains the KOReader checkpoint');
    file_put_contents($temporary,$moved->getContent());
    (new EpubMetadataWriter())->prepare($temporary,['title'=>'New title for this edition'],['title']);
    $moved->putContent(file_get_contents($temporary));
    $scan();
    $changed = $history->checkpoints($uid,$id,0,$native);
    verifyIdentity(!$changed['checkpoints'][0]['sameRevision'] && $changed['version'] === $saved['version'], 'Metadata write-back marks older locator and retains evidence');
    try { $history->restore($uid,$id,0,$native,$changed['version'],$changed['checkpoints'][0]['id']); throw new RuntimeException('Earlier edition restored'); }
    catch (DomainException) {}
    verifyIdentity(!$sync->pairingStatus($uid,$id,0)['paired'],'A revised edition is not shown as paired');
    try { $sync->exchange($auth,$digest,null); throw new RuntimeException('Changed KOReader edition served'); }
    catch (DomainException) {}
    $personal = $items->findItem($uid,$id);
    verifyIdentity($personal['lastOpenedAt'] === $opened && $personal['workflowStatus'] === 'reading' && $lists->page($uid,$list['id'])['total'] === 1,'Kept intentional status, last open and list membership');
    $moved->delete();
    $replacement = $nested->newFile('Renamed.epub',$epub);
    $scan();
    $replacementId = $item($replacement->getId());
    verifyIdentity($replacement->getId() !== $firstId && $replacementId > 0, 'Replacement has a new Files identity');
    $onReplacement = $activity->forItem($uid,$replacementId);
    verifyIdentity($onReplacement === null || (!$onReplacement['sameRevision'] && $onReplacement['resumeUrl'] === null), 'Replacement must not resume an older edition');
    $previous = $activity->forItem($uid,$id);
    verifyIdentity($previous === null || (!$previous['sameRevision'] && $previous['resumeUrl'] === null), 'Prior file must not offer a stale resume');
    verifyIdentity($replacementId !== $id && $onReplacement === null, 'Unverified replacement starts a separate reading history');
    verifyIdentity($items->findItem($uid,$id)['scanStatus'] === 'missing', 'The old catalogue record is retained as missing');
    echo "Rename, move, identical copies, PDF page, metadata rewrite, replacement, status, last open and list membership passed.\n";
} finally {
    if (is_file($temporary)) unlink($temporary);
    $user->delete();
}
