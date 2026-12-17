<?php
declare(strict_types=1);

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{ItemService, LibraryScanner, RootService};
use OCP\{IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

$uid = 'library-smoke';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
$items = Server::get(ItemService::class);
$books = [
    'Exact.pdf' => ['Do More Art', ''],
    'Phrase.pdf' => ['An Atlas of Do More Art', ''],
    'Description.pdf' => ['A Gallery Guide', 'The chapter asks students to do more art.'],
    'Do More Art.pdf' => ['A Studio Manual', ''],
    'Short word.pdf' => ['A Creative Practice', 'Try to make more art.'],
    'Prefix.pdf' => ['A Practice Journal', 'Learn to do more artwork.'],
    'Unrelated.pdf' => ['A Garden Guide', 'A guide to planting basil.'],
];
$path = '/Catalogue phrase fixture';
if (($argv[1] ?? '') === 'seed') {
    $shelf = $folder->newFolder(ltrim($path, '/'));
    $source = file_get_contents('/tmp/library-search-fixture.pdf');
    foreach ($books as $name => $metadata) $shelf->newFile($name, $source);
    $root = Server::get(RootService::class)->saveRoot($uid, $path, 'Catalogue phrase fixture', true);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $indexed = $items->queryCatalogue($uid, ['folder' => $path], ['limit' => 20], false)['items'];
    if (count($indexed) !== count($books)) throw new RuntimeException('Search fixture did not index every publication');
    foreach ($indexed as $book) {
        [$title, $description] = $books[basename($book['cachedPath'])];
        $items->updateItem($uid, $book['id'], ['title' => $title, 'description' => $description], $book['metadataRevision']);
    }
    echo "Seeded the catalogue search fixture.\n";
    exit;
}
$base = ['folder' => $path, 'sort' => 'relevance'];
$relevant = static fn(array $filters, array $pagination = []) =>
    $items->queryCatalogue($uid, $filters + $base, $pagination + ['limit' => 20], false);
$expected = ['Do More Art', 'An Atlas of Do More Art', 'A Gallery Guide', 'A Studio Manual'];
$quoted = $relevant(['q' => '"do more art"']);
if ($quoted['total'] !== 4 || array_column($quoted['items'], 'title') !== $expected) {
    throw new RuntimeException('Quoted search membership or relevance order is incorrect: ' . json_encode(array_column($quoted['items'], 'title')));
}
if ($items->countCatalogue($uid, ['q' => '“Do More Art”'] + $base) !== 4) {
    throw new RuntimeException('Curly quotes or exact total differ from the results');
}
$next = $relevant(['q' => '"do more art"'], ['limit' => 2, 'page' => 2, 'deferTotal' => true]);
if (array_column($next['items'], 'title') !== array_slice($expected, 2)) {
    throw new RuntimeException('Relevance pagination does not preserve order');
}
$loose = $relevant(['q' => 'do more art']);
if ($loose['total'] !== 6 || array_slice(array_column($loose['items'], 'title'), 0, 2) !== array_slice($expected, 0, 2)) {
    throw new RuntimeException('Ordinary search lost broader matches or exact title priority');
}
$scoped = $relevant(['q' => '"do more art"', 'searchScope' => 'title_description']);
if ($scoped['total'] !== 3 || array_column($scoped['items'], 'title') !== array_slice($expected, 0, 3)) {
    throw new RuntimeException('The title and description scope accepted a filename match');
}
echo "Phrase membership, word boundaries, totals, relevance order, and pagination verified.\n";
