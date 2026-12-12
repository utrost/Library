<?php
declare(strict_types=1);

use OCA\Library\Reader\ReaderConnections;
use OCA\Library\Service\ItemService;
use OCA\Library\Service\LibraryScanner;
use OCA\Library\Service\RootService;
use OCA\Library\Service\RootShareService;
use OCA\Library\Service\PersonalListService;
use OCP\IDBConnection;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
[$script, $action, $uid] = $argv;
if (!preg_match('/^opds-transfer-[a-f0-9]{16}$/D', $uid)) exit(2);
set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
});
$users = Server::get(IUserManager::class);
if ($action === 'remove') {
    $users->get($uid . '-reader')?->delete();
    $users->get($uid)?->delete();
    exit;
}
if ($action === 'register' || $action === 'register-recipient') {
    if ($action === 'register-recipient') $uid .= '-reader';
    Server::get(ReaderConnections::class)->create($uid, 'Acquisition fixture', ReaderConnections::OPDS, trim(stream_get_contents(STDIN)));
    exit;
}
if ($action === 'search-pages') {
    $owner = $users->get($uid);
    if (!$owner) exit(2);
    Server::get(IUserSession::class)->setUser($owner);
    $folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Search paging');
    $bytes = file_get_contents(__DIR__ . '/books/Book-02.epub');
    for ($i = 0; $i < 130; ++$i) $folder->newFile(sprintf('Volume-%03d.epub', $i), $bytes);
    $root = Server::get(RootService::class)->saveRoot($uid, '/Search paging', 'Search paging', true);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $db = Server::get(IDBConnection::class);
    $result = $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id
        WHERE i.user_id=? AND f.root_id=? ORDER BY i.id', [$uid, $root['id']]);
    try { $ids = array_map('intval', array_column($result->fetchAll(), 'id')); } finally { $result->closeCursor(); }
    if (count($ids) !== 130) throw new RuntimeException('Search paging fixture scan incomplete');
    $items = Server::get(ItemService::class);
    $sparse = [];
    foreach ($ids as $i => $id) {
        if ($i >= 9 && $i < 90) continue;
        $sparse[] = $id;
        $suffix = $i === 129 ? ' Lastneedle' : '';
        $items->updateItem($uid, $id, ['title' => 'Sparseword ' . $i . $suffix]);
    }
    echo json_encode(['Volume' => $ids, 'Sparseword' => $sparse, 'Lastneedle' => [end($ids)]]);
    exit;
}
if ($action === 'shares' || $action === 'revoke') {
    $owner = $users->get($uid);
    if (!$owner) exit(2);
    Server::get(IUserSession::class)->setUser($owner);
    $sharing = Server::get(RootShareService::class);
    if ($action === 'revoke') {
        if (!$sharing->revoke($uid, (int)($argv[3] ?? 0))) throw new RuntimeException('Revocation failed');
        exit;
    }
    $recipient = $uid . '-reader';
    if ($users->userExists($recipient)) exit(2);
    $users->createUser($recipient, bin2hex(random_bytes(24)));
    $home = Server::get(IRootFolder::class)->getUserFolder($uid);
    $roots = Server::get(RootService::class);
    $lists = Server::get(PersonalListService::class);
    $db = Server::get(IDBConnection::class);
    $ids = [];
    for ($i = 0; $i < 26; $i++) {
        $label = $i === 0 ? 'Acquisition fixture' : 'Shared fixture ' . $i;
        $folder = $i === 0 ? $home->get($label) : $home->newFolder($label);
        if ($i !== 0) $folder->newFile('Book-00.epub', file_get_contents(__DIR__ . '/books/Book-00.epub'));
        $root = $roots->saveRoot($uid, '/' . $label, $label, true);
        if ($i !== 0) Server::get(LibraryScanner::class)->scan($uid, $root['id']);
        $result = $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id
            AND f.user_id=i.user_id WHERE i.user_id=? AND f.root_id=? AND f.file_id=?',
            [$uid, $root['id'], $folder->get('Book-00.epub')->getId()]);
        try { $item = (int)$result->fetchOne(); } finally { $result->closeCursor(); }
        if (!$item) throw new RuntimeException('Missing share test book');
        $list = $lists->create($uid, $label, '');
        $lists->add($uid, $list['id'], $list['revision'], [$item]);
        $review = $sharing->previewGrant($uid, $root['id'], $recipient, 'library_only', $list['id']);
        $grant = $sharing->grant($uid, $root['id'], $recipient, $review['rootFileId'],
            'library_only', $list['id'], $review['selectionHash']);
        $ids[] = $grant['id'];
    }
    echo json_encode($ids, JSON_THROW_ON_ERROR);
    exit;
}
if ($action !== 'seed' || $users->userExists($uid)) exit(2);
$user = $users->createUser($uid, bin2hex(random_bytes(24)));
Server::get(IUserSession::class)->setUser($user);
$folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Acquisition fixture');
foreach (new DirectoryIterator(__DIR__ . '/books') as $entry) {
    if (!$entry->isFile()) continue;
    $stream = fopen($entry->getPathname(), 'rb');
    if ($stream === false) throw new RuntimeException('Fixture unavailable');
    try { $folder->newFile($entry->getFilename(), $stream); }
    finally { if (is_resource($stream)) fclose($stream); }
}
$root = Server::get(RootService::class)->saveRoot($uid, '/Acquisition fixture', 'Acquisition test', true);
Server::get(LibraryScanner::class)->scan($uid, $root['id']);

// A filename-derived title may itself be an ISBN. Its other identifiers must not duplicate the entry.
$db = Server::get(IDBConnection::class);
$result = $db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?', [$uid, 'Mixed EPUB Publication 0001']);
try { $book = (int)$result->fetchOne(); } finally { $result->closeCursor(); }
if (!$book) throw new RuntimeException('Identifier fixture publication missing');
Server::get(ItemService::class)->updateItem($uid, $book, [
    'title' => '9780306406157',
    'identifiers' => [
        ['scheme' => 'isbn', 'displayValue' => '9780306406157'],
        ['scheme' => 'isbn', 'displayValue' => '0306406152'],
    ],
]);
