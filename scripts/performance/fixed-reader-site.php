<?php
// The companion browser fixture uses this helper only in a labelled disposable instance.
declare(strict_types=1);
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\PersonalListService;
use OCA\Library\Service\RootShareService;
use OCP\Server;

$uid = 'library-smoke';
$db = Server::get(\OCP\IDBConnection::class);
$users = Server::get(\OCP\IUserManager::class);
Server::get(\OCP\IUserSession::class)->setUser($users->get($uid));
$sharing = Server::get(RootShareService::class);
if ($argv[1] === 'revoke') {
    exit($sharing->revoke($uid, (int)$argv[2]) ? 0 : 1);
}
$rows = $db->executeQuery('SELECT f.cached_path, f.root_id, f.file_id, i.id FROM *PREFIX*library_items i '
    .'JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.cached_path LIKE ?',
    [$uid,'/LargeAtlas/%'])->fetchAll();
$ids = [];
foreach ($rows as $row) $ids[basename($row['cached_path'])] = [(int)$row['id'], (int)$row['file_id']];
if ($argv[1] === 'ids') {
    echo json_encode(['ids'=>$ids], JSON_THROW_ON_ERROR);
    exit;
}
if ($argv[1] !== 'grant') exit(2);
$guest = 'fixed-reader-guest';
if (!$users->userExists($guest)) $users->createUser($guest, 'Disposable-fixed-fixture');
$lists = Server::get(PersonalListService::class);
$list = $lists->create($uid, 'Fixed-page fixture ' . bin2hex(random_bytes(5)), '');
$selected = [$ids['Atlas.pdf'][0], $ids['Panels.cbz'][0]];
$lists->add($uid, $list['id'], $list['revision'], $selected);
$root = (int)$rows[0]['root_id'];
$preview = $sharing->previewGrant($uid, $root, $guest, 'library_only', (int)$list['id']);
$grant = $sharing->grant($uid, $root, $guest, (int)$preview['rootFileId'], 'library_only', (int)$list['id'], $preview['selectionHash']);
echo json_encode(['grant'=>(int)$grant['id']], JSON_THROW_ON_ERROR);
