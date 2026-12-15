<?php
declare(strict_types=1);

use OCA\Library\Service\{AuthorDirectoryService, AuthorStorageService, ChangeHistoryService, GenreService, LibraryScanner, SeriesStorageService};
use OCP\Server;

// Reuse the generated EPUBs, owner and offline provider from the editor/cover journey.
require __DIR__.'/lookup_editor_cover_integration.php';

$book = $ids[34];
$history = Server::get(ChangeHistoryService::class);
$series = Server::get(SeriesStorageService::class);
$series->advance($uid, 100, 30);
Server::get(AuthorStorageService::class)->advance($uid, 100, 30);
$makeLinks = static function (string $name) use ($uid, $series): array {
    return [
        'authors' => [(int)Server::get(AuthorDirectoryService::class)->create($uid, $name.' author')['id']],
        'genres' => [(int)Server::get(GenreService::class)->create($uid, $name.' genre')['id']],
        'series' => $series->create($uid, $name.' series'),
        'part' => '2',
    ];
};
$assign = static function (array $wanted) use ($items, $history, $uid, $book): void {
    $current = $items->findItem($uid, $book);
    $links = $wanted;
    foreach ($history->links($current) as $key => $value) {
        $links['before'.ucfirst($key)] = $value;
    }
    $items->updateItem($uid, $book, [], $current['metadataRevision'], $links);
};
$assertMembership = static function (array $wanted, bool $present) use ($items, $uid, $book): void {
    foreach (['authorId' => $wanted['authors'][0], 'seriesId' => $wanted['series'], 'genreId' => $wanted['genres'][0]] as $filter => $id) {
        $page = $items->queryCatalogue($uid, [$filter => (string)$id], ['page' => 1, 'limit' => 50], false);
        check(in_array($book, array_map('intval', array_column($page['items'], 'id')), true) === $present, 'Catalogue membership for '.$filter);
    }
};
$assertLinks = static function (array $wanted) use ($items, $uid, $book, $history, $assertMembership): void {
    check($history->links($items->findItem($uid, $book)) === $wanted, 'Exact owner-assigned author, series, part and genre');
    $assertMembership($wanted, true);
};

$initial = $makeLinks('Lookup original');
$later = $makeLinks('Lookup reassigned');
$assign($initial);
$assertLinks($initial);
$before = $items->findItem($uid, $book);
$chosen = $service->prepareEditor($uid, $book, 'openlibrary', 'OL1M');
$approval = $chosen['lookup'] + ['fields' => ['publisher']];
foreach (['authors', 'series', 'genres'] as $field) {
    $invalid = array_replace($approval, ['fields' => ['publisher', $field]]);
    rejects(InvalidArgumentException::class, fn() => $service->saveEditor($uid, $book, $invalid, ['publisher' => 'Cover Press'], $before['metadataRevision'], null));
}
check($items->findItem($uid, $book)['metadataRevision'] === $before['metadataRevision'], 'Invalid field approvals left the book unchanged');
$service->saveEditor($uid, $book, $approval, ['publisher' => 'Cover Press'], $before['metadataRevision'], null);
$assertLinks($initial);

$db->executeStatement('UPDATE *PREFIX*library_files SET metadata_extractor_revision=? WHERE user_id=? AND file_id=?',
    ['editor-relationship-fixture', $uid, $before['fileId']]);
$scan = Server::get(LibraryScanner::class)->scan($uid, (int)$lookupRoot['id']);
$revision = $db->executeQuery('SELECT metadata_extractor_revision FROM *PREFIX*library_files WHERE user_id=? AND file_id=?',
    [$uid, $before['fileId']])->fetchOne();
check($scan['errors'] === [] && $scan['metadataExtractions'] >= 1 && is_string($revision)
    && $revision !== 'editor-relationship-fixture', 'Rescanned the edited EPUB: '.json_encode($scan));
Server::get(AuthorStorageService::class)->advance($uid, 100, 30);
$series->advance($uid, 100, 30);
$assertLinks($initial);
check($items->findItem($uid, $book)['fieldSources']['publisher'] === 'provider:openlibrary', 'Rescan retained publisher attribution');
review($service, $uid, $approval['jobId'], $book, 'undo', []);
check($items->findItem($uid, $book)['publisher'] === $before['publisher'], 'Undo restored publisher');
$assertLinks($initial);

$current = $items->findItem($uid, $book);
$chosen = $service->prepareEditor($uid, $book, 'openlibrary', 'OL1M');
$approval = $chosen['lookup'] + ['fields' => ['publisher']];
$service->saveEditor($uid, $book, $approval, ['publisher' => 'Cover Press'], $current['metadataRevision'], null);
$assign($later);
review($service, $uid, $approval['jobId'], $book, 'undo', []);
check($items->findItem($uid, $book)['publisher'] === $current['publisher'], 'Undo only restored the provider edit');
$assertLinks($later);
$assertMembership($initial, false);
echo "editor_relationships=passed rescan=true conditional_undo=true catalogue_filters=author,series,genre\n";

