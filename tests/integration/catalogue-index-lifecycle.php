<?php

declare(strict_types=1);

use OCA\Library\Service\ItemService;
use OCA\Library\Service\LibraryScanner;
use OCA\Library\Service\RootService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\Server;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') {
    throw new RuntimeException('Run on a disposable Nextcloud instance with SQLite.');
}
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, (string)$failure . PHP_EOL);
    exit(1);
});

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = Server::get(IDBConnection::class);
check($db->getDatabaseProvider() === 'sqlite', 'Failure injection requires disposable SQLite.');
$items = Server::get(ItemService::class);
$root = Server::get(IRootFolder::class);
$scanner = Server::get(LibraryScanner::class);
$roots = Server::get(RootService::class);
$owner = 'library-smoke';
$other = 'catalogue-fixture-outsider';
$source = $root->getUserFolder($owner)->get('LibraryLists/Recovery sample 23.epub');
$bookIds = [];
$files = [];
$rootIds = [];
foreach ([$owner, $other] as $account) {
    $shelf = $root->getUserFolder($account)->newFolder('Index fixture ' . bin2hex(random_bytes(5)));
    $file = $shelf->newFile('Generated EPUB.epub', $source->getContent());
    $rootId = (int)$roots->saveRoot($account, '/' . $shelf->getName())['id'];
    $files[$account] = $file;
    $rootIds[$account] = $rootId;
    $scan = $scanner->scan($account, $rootId);
    check($scan['indexed'] === 1 && !$scan['errors'], 'Fixture shelf was not indexed.');
    $bookIds[$account] = (int)$db->executeQuery(
        'SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',
        [$account, $file->getId()]
    )->fetchOne();
}
$id = $bookIds[$owner];
$otherId = $bookIds[$other];
check($id > 0 && $otherId > 0, 'Both fixture publications are required.');

function matchingIds(ItemService $items, string $account, string $query): array {
    $result = $items->queryCatalogue($account, ['q' => $query], ['limit' => 12]);
    return array_column($result['items'], 'id');
}

function hasSubject(ItemService $items, string $account, string $subject): bool {
    $result = $items->queryCatalogue($account, ['subject' => $subject], ['limit' => 12]);
    return count($result['items']) === 1;
}

$suffix = bin2hex(random_bytes(5));
$first = 'unicornrevision' . $suffix;
$retry = 'jellyfishrevision' . $suffix;
$otherTerm = 'orangerevision' . $suffix;
$ownerSubject = 'Owner fixture subject ' . $suffix;
$retrySubject = 'Retry fixture subject ' . $suffix;
$otherSubject = 'Other fixture subject ' . $suffix;
$items->updateItem($owner, $id, ['publisher' => $first, 'subjects' => [$ownerSubject]]);
$items->updateItem($other, $otherId, ['publisher' => $otherTerm, 'subjects' => [$otherSubject]]);
check(matchingIds($items, $owner, $first) === [$id], 'Edit refreshed the search index.');
check(matchingIds($items, $other, $first) === [], 'Owner grams leaked to another account.');
check(matchingIds($items, $other, $otherTerm) === [$otherId], 'The other account retains its own search row.');
check(hasSubject($items, $owner, $ownerSubject), 'Edit refreshed the facet index.');
check(!hasSubject($items, $other, $ownerSubject), 'Owner facets leaked to another account.');
check(!$scanner->scan($owner)['errors'], 'Rescan failed.');
check(matchingIds($items, $owner, $first) === [$id], 'Rescan erased protected indexed text.');

$gramTable = $db->getQueryBuilder()->getTableName('library_item_search_grams');
$db->executeStatement("CREATE TRIGGER library_fixture_index_fail BEFORE INSERT ON $gramTable
    WHEN NEW.item_id = $id AND NEW.gram = 'jel' BEGIN SELECT RAISE(ABORT, 'fixture index write failure'); END");
try {
    $failed = false;
    try {
        $items->updateItem($owner, $id, ['publisher' => $retry, 'subjects' => [$retrySubject]]);
    } catch (Throwable $error) {
        if (!str_contains($error->getMessage(), 'fixture index write failure')) {
            throw $error;
        }
        $failed = true;
    }
    check($failed, 'The fixture must fail after the index replacement starts.');
    check(matchingIds($items, $owner, $first) === [$id], 'The prior search index was lost after rollback.');
    check(hasSubject($items, $owner, $ownerSubject), 'The prior facet was lost after rollback.');
    check(!hasSubject($items, $owner, $retrySubject), 'The failed facet change escaped rollback.');
} finally {
    $db->executeStatement('DROP TRIGGER library_fixture_index_fail');
}
$items->updateItem($owner, $id, ['publisher' => $retry, 'subjects' => [$retrySubject]]);
check(matchingIds($items, $owner, $first) === [], 'Retry left the previous search grams.');
check(matchingIds($items, $owner, $retry) === [$id], 'Retry did not reconstruct the search document.');
check(hasSubject($items, $owner, $retrySubject), 'Retry did not reconstruct the facet.');

$db->executeStatement('UPDATE *PREFIX*library_items SET search_index_version=1, scanner_index_hash=NULL WHERE id IN (?,?)', [$id, $otherId]);
$db->executeStatement("DELETE FROM $gramTable WHERE item_id IN (?,?) AND gram IN ('jel','ora')", [$id, $otherId]);
for ($run = 0; $run < 5 && $items->backfillSearchIndex(150) > 0; $run++) {
}
check($items->backfillSearchIndex(150) === 0, 'Search backfill did not settle.');
check(matchingIds($items, $owner, $retry) === [$id], 'Search backfill did not restore the older owner index.');
check(matchingIds($items, $other, $otherTerm) === [$otherId], 'Search backfill did not restore the older account index.');
$items->rebuildFacetIndex($owner, 5);
$items->rebuildFacetIndex($owner, 5);
check(hasSubject($items, $owner, $retrySubject), 'Repeated facet rebuild lost the owner facet.');
check(hasSubject($items, $other, $otherSubject), 'Facet rebuild changed another account.');

$files[$owner]->delete();
check(!$scanner->scan($owner, $rootIds[$owner])['errors'], 'Scan after file removal failed.');
check($items->forgetMissingItem($owner, $id), 'Unable to forget the missing fixture book.');
check(matchingIds($items, $owner, $retry) === [], 'Deletion left a searchable book.');
check(!hasSubject($items, $owner, $retrySubject), 'Deletion left a browsable facet.');
foreach (['library_item_search_grams', 'library_item_facets'] as $name) {
    $table = $db->getQueryBuilder()->getTableName($name);
    check((int)$db->executeQuery("SELECT COUNT(*) FROM $table WHERE item_id=?", [$id])->fetchOne() === 0, 'Deletion left derived rows.');
}
check(matchingIds($items, $other, $otherTerm) === [$otherId], 'Deletion affected another account.');
echo "Two-account edit, rescan, rollback, retry, legacy backfill, rebuild and deletion passed.\n";
