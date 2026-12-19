<?php
declare(strict_types=1);

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{CatalogueNameIndex, CataloguePhraseIndex, CatalogueSearch, ItemService, LibraryScanner, RootService};
use OCP\{IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

$uid = 'library-smoke';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
$items = Server::get(ItemService::class);
$books = [
    'Exact.pdf' => ['Do More Art', ''],
    'Phrase.pdf' => ['An Atlas of Do More Art', ''],
    'Description.pdf' => ['A Gallery Guide', 'The chapter asks students to do more art. It credits Coliaro.'],
    'Do More Art.pdf' => ['A Studio Manual', ''],
    'Short word.pdf' => ['A Creative Practice', 'Try to make more art.'],
    'Prefix.pdf' => ['A Practice Journal', 'Learn to do more artwork.'],
    'Longmire.pdf' => ["A Serpent's Tooth", '', 'Craig Johnson'],
    'Folklore.pdf' => ['A Guide to Folklore', 'Serpents tooth Craig Johnson'],
    'Accent.pdf' => ['Café-Atlas', '', 'Zoë Exampleton'],
    'Direct.pdf' => ['Cafe Atlas', ''],
    'Unrelated.pdf' => ['A Garden Guide', 'A guide to planting basil in cold, solid and familiar soil near Absaroka.'],
];
for ($number = 1; $number <= 18; $number++) {
    $label = sprintf('Transit Atlas %02d', $number);
    $language = $number % 3 === 0 ? 'de' : ($number % 3 === 1 ? 'en; fr' : 'en');
    $books[$label . '.pdf'] = [$label, '', 'Transit Press', $language];
}
$path = '/Catalogue phrase fixture';
if (($argv[1] ?? '') === 'seed') {
    $shelf = $folder->newFolder(ltrim($path, '/'));
    $source = file_get_contents('/tmp/library-search-fixture.pdf');
    foreach ($books as $name => $metadata) $shelf->newFile($name, $source);
    $root = Server::get(RootService::class)->saveRoot($uid, $path, 'Catalogue phrase fixture', true);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $indexed = $items->queryCatalogue($uid, ['folder' => $path], ['limit' => 50], false)['items'];
    if (count($indexed) !== count($books)) throw new RuntimeException('Search fixture did not index every publication');
    foreach ($indexed as $book) {
        $metadata = $books[basename($book['cachedPath'])];
        [$title, $description] = $metadata;
        $items->updateItem($uid, $book['id'], ['title' => $title, 'description' => $description, 'language' => $metadata[3] ?? '', 'creators' => $metadata[2] ?? ($title === 'Do More Art' ? 'Mira Example' : 'Another Author')], $book['metadataRevision']);
    }
    echo "Seeded the catalogue search fixture.\n";
    exit;
}
if (($argv[1] ?? '') === 'seed-cutoff') {
    $db = Server::get(\OCP\IDBConnection::class);
    $shelf = $folder->nodeExists('Search cutoff fixture') ? $folder->get('Search cutoff fixture') : $folder->newFolder('Search cutoff fixture');
    $root = Server::get(RootService::class)->saveRoot($uid, '/Search cutoff fixture', 'Search cutoff fixture', true);
    $derived = Server::get(\OCA\Library\Service\ItemDerivedIndex::class);
    $pdf = file_get_contents('/tmp/library-search-fixture.pdf');
    $now = time();
    // Exceed the inline posting limit on MariaDB while keeping 104 visible
    // matches for the cutoff and language checks.
    $seedCount = $db->getDatabaseProvider() === 'mysql' ? 510 : 104;
    for ($number = 1; $number <= $seedCount; $number++) {
        $pattern = match (true) {
            $number <= 101 => 'Cutoff Atlas %03d',
            $number <= 104 => 'Cutoff Essays %03d',
            default => 'Cutoff Missing %03d',
        };
        $title = sprintf($pattern, $number);
        if ($shelf->nodeExists($title . '.pdf')) continue;
        $node = $shelf->newFile($title . '.pdf', $pdf);
        $language = match (true) { $number === 101 => 'is', $number > 101 => 'es', default => 'en' };
        $db->executeStatement('INSERT INTO *PREFIX*library_files
            (user_id,root_id,file_id,cached_path,mime_type,extension,scan_status,last_scanned_at,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$uid, $root['id'], $node->getId(), '/Search cutoff fixture/' . $title . '.pdf', 'application/pdf', 'pdf',
                $number <= 104 ? 'indexed' : 'missing', $now, $now, $now]);
        $file = (int)$db->lastInsertId('*PREFIX*library_files');
        $db->executeStatement('INSERT INTO *PREFIX*library_items
            (user_id,library_file_id,publication_type,title,creators,description,language,metadata_source,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$uid, $file, 'book', $title, 'Cutoff Press', '', $language, 'fixture', $now, $now]);
        $id = (int)$db->lastInsertId('*PREFIX*library_items');
        $derived->refreshItemSearchIndex($uid, $id, notifyDuplicates: false);
    }
    echo "Seeded cutoff publications.\n";
    exit;
}
if (($argv[1] ?? '') === 'verify-cutoff') {
    $filter = ['q' => 'Cutoff Atlas', 'folder' => '/Search cutoff fixture'];
    if ($items->boundedSearchCount($uid, $filter) !== 101 || $items->boundedSearchCount($uid, $filter + ['language' => 'en']) !== 100
        || $items->countCatalogue($uid, $filter) !== 101
        || $items->boundedSearchCount($uid, ['q' => 'Cutoff']) !== 101
        || $items->countCatalogue($uid, ['q' => 'Cutoff']) !== 104) {
        throw new RuntimeException('Search cutoff, language restriction or exact count is incorrect');
    }
    foreach (['', 'pdf'] as $format) {
        $filters = ['q' => 'Cutoff', 'sort' => 'relevance', 'format' => $format];
        foreach ([1, 2] as $page) {
            $data = $items->queryCatalogue($uid, $filters, ['page' => $page, 'limit' => 10, 'deferTotal' => true], false);
            $expected = array_map(static fn (int $number): string => sprintf('Cutoff Atlas %03d', $number),
                range(($page - 1) * 10 + 1, $page * 10));
            if (array_column($data['items'], 'title') !== $expected || !$data['hasNext']) {
                throw new RuntimeException('The ranked broad search lost its ordering, format or lookahead');
            }
        }
    }
    $complete = $items->queryCatalogue($uid, ['q' => 'Cutoff', 'sort' => 'relevance'],
        ['limit' => 150, 'deferTotal' => true], false);
    if ($complete['total'] !== 104 || $complete['hasNext'] || count($complete['items']) !== 104) {
        throw new RuntimeException('An incomplete title window replaced the complete catalogue result');
    }
    // A rebuild can leave the earliest literal match without postings. An
    // independent exact/curated-name match must still retain its true rank.
    $db = Server::get(\OCP\IDBConnection::class);
    $db->beginTransaction();
    try {
        $id = $db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?',
            [$uid, 'Cutoff Atlas 001'])->fetchOne();
        $db->executeStatement('DELETE FROM *PREFIX*library_item_search_grams WHERE user_id=? AND item_id=?', [$uid, $id]);
        $filters = ['q' => 'Cutoff', 'sort' => 'relevance', 'format' => 'pdf'];
        $page = ['page' => 1, 'limit' => 10];
        $complete = $items->queryCatalogue($uid, $filters, $page, false);
        $fast = $items->queryCatalogue($uid, $filters, $page + ['deferTotal' => true], false);
        if (array_column($complete['items'], 'id') !== array_column($fast['items'], 'id') || !$fast['hasNext']) {
            throw new RuntimeException('Partial search postings changed the first page');
        }
    } finally {
        $db->rollBack();
    }
    echo "Bounded counts verified at 100 and 101 matches.\n";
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
if ($loose['total'] !== 4 || array_slice(array_column($loose['items'], 'title'), 0, 2) !== array_slice($expected, 0, 2)) {
    throw new RuntimeException('Ordinary search lost broader matches or exact title priority');
}
foreach (['Coliaro', 'Oliar'] as $term) {
    $results = $relevant(['q' => $term], ['limit' => 1]);
    if ($results['total'] !== 1 || array_column($results['items'], 'title') !== ['A Gallery Guide']
        || $items->countCatalogue($uid, ['q' => $term] + $base) !== 1
        || CatalogueSearch::matchField($results['items'][0], $term, false) !== 'description') {
        throw new RuntimeException('An indexed fragment was accepted or a literal substring was lost');
    }
}
$crossField = $relevant(['q' => 'Gallery students']);
if (array_column($crossField['items'], 'title') !== ['A Gallery Guide']) {
    throw new RuntimeException('An ordinary search did not find verified words in separate fields');
}
$identifierBook = $relevant(['q' => 'A Garden Guide', 'searchScope' => 'title'])['items'][0];
$identifierBook = $items->findItem($uid, $identifierBook['id']);
$items->updateItem($uid, $identifierBook['id'], [
    'identifiers' => [['scheme' => 'isbn', 'displayValue' => '978-0-306-40615-7']],
], $identifierBook['metadataRevision']);
foreach (['9780306406157', '40615'] as $term) {
    if (array_column($relevant(['q' => $term])['items'], 'title') !== ['A Garden Guide']) {
        throw new RuntimeException('Search stopped finding an ISBN or its literal fragment');
    }
}
$scoped = $relevant(['q' => '"do more art"', 'searchScope' => 'title_description']);
if ($scoped['total'] !== 3 || array_column($scoped['items'], 'title') !== array_slice($expected, 0, 3)) {
    throw new RuntimeException('The title and description scope accepted a filename match');
}
$titleScope = $relevant(['q' => 'art more do', 'searchScope' => 'title']);
if ($titleScope['total'] !== 2) throw new RuntimeException('Title scope did not require all words within a single title');
if ($relevant(['q' => 'mira example', 'searchScope' => 'author'])['total'] !== 1) {
    throw new RuntimeException('Author scope did not match a source credit');
}
$db = Server::get(\OCP\IDBConnection::class);
if ($db->getDatabaseProvider() === 'mysql') {
    $phrases = Server::get(CataloguePhraseIndex::class);
    while ($phrases->backfill() !== 0) {}
    $config = Server::get(\OCP\IConfig::class);
    if ($config->getAppValue('library', 'phrase_index_ready', '0') !== '1' || $relevant(['q' => '"do more art"'])['total'] !== 4
        || $relevant(['q' => 'art more do'])['total'] !== 4) {
        throw new RuntimeException('The positional index is incomplete or changed exact results');
    }
    $book = $items->findItem($uid, $quoted['items'][0]['id']);
    $items->updateItem($uid, $book['id'], ['title' => 'Do More Design'], $book['metadataRevision']);
    if ($relevant(['q' => '"do more design"'])['total'] !== 1 || $relevant(['q' => '"do more art"'])['total'] !== 3) {
        throw new RuntimeException('An edited title did not update the positional index');
    }
    $book = $items->findItem($uid, $book['id']);
    $items->updateItem($uid, $book['id'], ['title' => 'Do More Art'], $book['metadataRevision']);
}
$french = ['q' => 'Transit Atlas', 'language' => 'fr'];
if ($relevant(['q' => 'Transit Atlas'])['total'] !== 18 || $relevant($french)['total'] !== 6
    || $items->countCatalogue($uid, $french + $base) !== 6) {
    throw new RuntimeException('The language filter did not match multilingual publications or the exact total');
}
$names = Server::get(CatalogueNameIndex::class);
while ($names->backfill() !== 0) {}
$match = $relevant(['q' => 'serpents tooth craig johnson']);
if (!$names->ready() || array_column($match['items'], 'title') !== ["A Serpent's Tooth", 'A Guide to Folklore']
    || $match['total'] !== 2 || CatalogueSearch::matchField($match['items'][0], 'serpents tooth craig johnson', false) !== 'title_author') {
    throw new RuntimeException('Title and author evidence did not outrank a description match: ' . json_encode($match['items']));
}
if (array_column($relevant(['q' => 'cafe atlas', 'searchScope' => 'title'])['items'], 'title') !== ['Cafe Atlas', 'Café-Atlas']
    || $relevant(['q' => 'zoe exampleton', 'searchScope' => 'author'])['total'] !== 1) {
    throw new RuntimeException('Normalized names or original spelling priority are incorrect');
}
$book = $items->findItem($uid, $match['items'][0]['id']);
$items->updateItem($uid, $book['id'], ['title' => 'A Dragon’s Tooth'], $book['metadataRevision']);
if ($relevant(['q' => 'dragons tooth craig johnson'])['total'] !== 1 || $relevant(['q' => 'serpents tooth craig johnson'])['total'] !== 1) {
    throw new RuntimeException('An edited title did not update normalized search');
}
$book = $items->findItem($uid, $book['id']);
$items->updateItem($uid, $book['id'], ['title' => "A Serpent's Tooth"], $book['metadataRevision']);
$search = $relevant(['q' => 'Coliaro']);
$excerpt = CatalogueSearch::matchExcerpt($search['items'][0], 'Coliaro', 'description');
if (array_column(array_filter($excerpt, static fn(array $part): bool => $part['match']), 'text') !== ['Coliaro']) {
    throw new RuntimeException('The verified term is missing from its excerpt');
}
echo "Normalized names, title and author ranking, and highlighted excerpts verified.\n";
echo "Phrase membership, word boundaries, totals, relevance order, and pagination verified.\n";
