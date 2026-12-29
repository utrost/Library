<?php
declare(strict_types=1);

use OCA\Library\Service\{AuthorStorageService, CurationJobService, LibraryScanner, RootService};
use OCP\{IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable fixture required');
set_exception_handler(static function (Throwable $e): void { file_put_contents("php://stderr", "$e\n"); exit(1); });
if (getenv('LIBRARY_FIXTURE_ACTION') === 'advance') {
    $jobs = Server::get(CurationJobService::class);
    for ($i = 0; $i < 100 && $jobs->advance(); $i++) {}
    exit;
}
$uid = 'library-smoke';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$key = 'Credit'.bin2hex(random_bytes(5));
$folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder($key);
[$old, $new, $other] = $names = ["Old $key", "New $key", "Other $key"];
$credits = [[$other, $old], [$old, $other, $new], [], [$old], [$new], [$other]];
foreach ($credits as $i => $namesOnBook) {
    $authors = '';
    foreach ($namesOnBook as $name) $authors .= "<dc:creator>$name</dc:creator>";
    $folder->newFile("book-$i.opf", '<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'.
        "<dc:title>$key $i</dc:title>$authors</metadata></package>");
}
$root = Server::get(RootService::class)->saveRoot($uid, '/'.$key);
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
Server::get(LibraryScanner::class)->scan($uid, $root['id']);
Server::get(AuthorStorageService::class)->advance($uid, 200, 10);
$db = Server::get(IDBConnection::class);
$items = $db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title LIKE ? ORDER BY title', [$uid, "$key %"])->fetchFirstColumn();
if (count($items) !== count($credits)) throw new RuntimeException('Fixture books missing');
echo json_encode(compact('key','names','credits','items'), JSON_THROW_ON_ERROR);
