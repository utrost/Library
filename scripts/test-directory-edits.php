<?php
declare(strict_types=1);
// Run with PHP CLI on a disposable Nextcloud test installation with Library enabled.
if (PHP_SAPI !== 'cli' || getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{CatalogueQueryService, CurationJobService, FileSyncRuns, ItemService, LibraryScanner, MetadataValueMappingService, RootService,
    SeriesAssignmentService, SeriesDirectoryService, SeriesStorageService};
use OCP\{Files\IRootFolder, IDBConnection, IUserManager, IUserSession, Server};

set_exception_handler(static function (Throwable $error): void {
    file_put_contents('php://stderr', $error->getMessage().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(1);
});

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function reject(callable $work, string $reason): void {
    try { $work(); } catch (DomainException $error) {
        check($error->getMessage() === $reason, $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected $reason");
}
function fixtureBook(string $title, string $publisher, string $subject, string $series): string {
    $file = tempnam(sys_get_temp_dir(), 'library-dir-');
    try {
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::OVERWRITE);
        $zip->addFromString('META-INF/container.xml', '<container><rootfiles><rootfile full-path="book.opf"/></rootfiles></container>');
        $zip->addFromString('book.opf', '<package xmlns="http://www.idpf.org/2007/opf" xmlns:dc="http://purl.org/dc/elements/1.1/"><metadata>'
            . "<dc:title>$title</dc:title><dc:publisher>$publisher</dc:publisher><dc:subject>$subject</dc:subject><dc:subject>Keep</dc:subject>"
            . '<meta name="calibre:series" content="'.$series.'"/><meta name="calibre:series_index" content="2.5"/></metadata></package>');
        $zip->close();
        return file_get_contents($file);
    } finally { unlink($file); }
}

$db = Server::get(IDBConnection::class);
check(!(int)$db->executeQuery("SELECT COUNT(*) FROM *PREFIX*library_curation_jobs WHERE status IN ('preparing','applying','undoing') AND expires_at>?", [time()])->fetchOne(), 'Test worker requires an idle fixture');
$uid = 'directory-test-'.bin2hex(random_bytes(6));
$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
try {
    Server::get(IUserSession::class)->setUser($user);
    $folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Directory');
    foreach ([['First','Press A','Red','One'], ['Second','Press B','Blue','Two'], ['Novel','Book Press','Fiction','Journal A']] as $args) {
        $folder->newFile($args[0].'.epub', fixtureBook(...$args));
    }
    $root = Server::get(RootService::class)->saveRoot($uid, '/Directory', 'Directory');
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $jobs = Server::get(CurationJobService::class);
    $catalogue = Server::get(CatalogueQueryService::class);
    $rid = static fn() => bin2hex(random_bytes(16));
    $first = (int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?', [$uid,'First'])->fetchOne();
    $items = Server::get(ItemService::class);
    $book = static fn() => $items->findItem($uid, $first);
    $advance = static function(string $id, string $until) use ($jobs, $uid): void {
        for ($i=0; $i<12; $i++) {
            if ($jobs->show($uid,$id)['status'] === $until) return;
            $jobs->advance();
        }
        throw new RuntimeException("Did not reach $until");
    };
    $apply = static function(array $job) use ($advance, $jobs, $uid): void {
        $advance($job['id'], 'review');
        $jobs->control($uid, $job['id'], 'approve');
        $advance($job['id'], 'complete');
        check($jobs->show($uid,$job['id'])['rows'][0]['status'] === 'applied', 'Job did not apply');
    };
    $row = $catalogue->publisherDirectory($uid, [], 'Press A', false, 1)['rows'][0];
    check($row['credits'] === ['Press A'], 'Publisher row exposes exact editable credit');
    $window = Server::get(MetadataValueMappingService::class)->sharedPublisherCounts($uid, [
        ['publisher'=>'Press A'], ['publisher'=>'Shared only','shareOwner'=>'foreign-owner'],
    ]);
    check(array_values((array)$window['credits']) === [['Press A']], 'Shared directories expose edit actions only for owned credits');
    reject(fn() => $jobs->createPublisherRename($uid, 'Press A', 'Press B', $rid()), 'publisher_name_exists');
    reject(fn() => $jobs->createPublisherRename($uid.'-other', 'Press A', 'New', $rid()), 'metadata_merge_selection_changed');
    reject(fn() => $jobs->createPublisherMerge($uid, ['Press A'], 'Missing', $rid()), 'metadata_merge_selection_changed');
    $request = $rid();
    $rename = $jobs->createPublisherRename($uid, 'Press A', 'Press a', $request);
    check($jobs->createPublisherRename($uid, 'Press A', 'Press a', $request)['id'] === $rename['id'], 'Retry duplicated preview');
    check($book()['publisher'] === 'Press A' && $rename['count'] === 1, 'Preview must preserve book');
    $advance($rename['id'], 'review');
    $second = (int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?', [$uid,'Second'])->fetchOne();
    $items->updateItem($uid, $second, ['publisher'=>'Press a']);
    reject(fn() => $jobs->control($uid, $rename['id'], 'approve'), 'publisher_name_exists');
    $items->updateItem($uid, $second, ['publisher'=>'Press B']);
    $apply($rename);
    check($book()['publisher'] === 'Press a', 'Case-only rename');
    check($jobs->appliedDirectoryItems($uid, $rename['id'], 'publisher') === [$first], 'File review selects applied book');
    $fileReview = Server::get(FileSyncRuns::class)->previewDirectoryEdits($uid, [$first], 'publisher');
    check($fileReview !== '', 'Create a separate publisher file comparison');
    reject(fn() => $jobs->appliedDirectoryItems($uid, $rename['id'], 'subjects'), 'invalid_transition');
    $apply($jobs->createPublisherMerge($uid, ['Press a'], 'Press B', $rid()));
    check($book()['publisher'] === 'Press B', 'Publisher merge');
    $apply($jobs->create($uid, [], ['field'=>'subjects','mode'=>'replace','value'=>['Red','Ruby']], $rid(), [], true));
    $apply($jobs->createSubjectMerge($uid, ['Ruby','Blue'], 'Blue', $rid()));
    check(in_array('Keep', $book()['subjects'], true) && in_array('Blue', $book()['subjects'], true)
        && !in_array('Ruby', $book()['subjects'], true), 'Subject merge preserves other subjects');
    $novel = (int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?', [$uid, 'Novel'])->fetchOne();
    $items->updateItem($uid, $novel, ['publicationType'=>'book', 'publication'=>'Book-only collection']);
    check(!$catalogue->publicationDirectory($uid, [], 'Book-only', false, 1)['rows'], 'A named book collection is excluded');
    $items->updateItem($uid, $first, ['publicationType'=>'magazine', 'publication'=>'Journal A','printedIssue'=>'09']);
    $items->updateItem($uid, $second, ['publicationType'=>'journal', 'publication'=>'Journal B']);
    reject(fn() => $jobs->createGroupChange($uid, 'publication', 'merge', 'Journal A', 'Book-only collection', $rid()), 'metadata_merge_selection_changed');
    $items->updateItem($uid, $novel, ['publication'=>'Journal A']);
    $scope = ['publication'=>'Journal A', 'periodicalOnly'=>'1'];
    check($catalogue->countCatalogue($uid, $scope) === 1 && $catalogue->countCatalogue($uid, ['publication'=>'Journal A']) === 2, 'Periodical results omit a book with the same publication name');
    $shared = Server::get(\OCA\Library\Service\SharedCatalogue::class)->query($uid, [], $scope, ['limit'=>20], publishersOnly: true);
    check(count($shared['items']) === 1, 'Permission-window counts use the same type filter');
    check($catalogue->publicationIssueContext($uid, 'Journal A', true)['itemCount'] === 1
        && $catalogue->publicationIssueContext($uid, 'Journal A')['itemCount'] === 2, 'Filtered and legacy issue timelines');

    $groups = $catalogue->publicationDirectory($uid, [], 'journal', false, 1);
    check(array_column($groups['rows'], 'label') === ['Journal A','Journal B'] && (int)$groups['rows'][0]['publications'] === 1,
        'Named publications list exact labels and counts');
    check(!$catalogue->publicationDirectory($uid.'-other', [], 'journal', false, 1)['rows'], 'Directory ownership');
    reject(fn() => $jobs->createGroupChange($uid.'-other', 'publication', 'rename', 'Journal A', 'New', $rid()), 'metadata_merge_selection_changed');
    reject(fn() => $jobs->createGroupChange($uid, 'publication', 'rename', 'Journal A', 'Journal B', $rid()), 'publication_name_exists');
    $stale = $jobs->createGroupChange($uid, 'publication', 'rename', 'Journal A', 'New periodical', $rid());
    $advance($stale['id'], 'review');
    $items->updateItem($uid, $first, ['publicationType'=>'other']);
    reject(fn() => $jobs->control($uid, $stale['id'], 'approve'), 'metadata_merge_selection_changed');
    check(!$catalogue->publicationDirectory($uid, [], 'Journal A', false, 1)['rows'], 'Other and Book types stay outside Periodicals');
    $items->updateItem($uid, $first, ['publicationType'=>'magazine']);
    $renamePublication = $jobs->createGroupChange($uid, 'publication', 'rename', 'Journal A', 'Journal C', $rid());
    $advance($renamePublication['id'], 'review');
    check($book()['publication'] === 'Journal A', 'Publication preview is read only');
    $apply($renamePublication);
    $mergePublication = $jobs->createGroupChange($uid, 'publication', 'merge', 'Journal C', 'Journal B', $rid());
    $apply($mergePublication);
    check($book()['publication'] === 'Journal B' && $book()['printedIssue'] === '09' && $book()['publisher'] === 'Press B',
        'Publication merge changes only the publication');
    check($items->findItem($uid, $novel)['publication'] === 'Journal A', 'Periodical renames and merges preserve same-name book metadata');
    check($jobs->appliedDirectoryItems($uid,$mergePublication['id'],'publication') === [$first], 'File review uses the applied journal issues');
    $jobs->control($uid,$mergePublication['id'],'undo');
    $advance($mergePublication['id'], 'undone');
    check($book()['publication'] === 'Journal C' && $book()['printedIssue'] === '09', 'Undo restores the journal name');
    $storage = Server::get(SeriesStorageService::class);
    $storage->advance($uid);
    $directory = Server::get(SeriesDirectoryService::class);
    $series = array_column($directory->directory($uid)['series'], null, 'display_name');
    $one = (int)$series['One']['id'];
    $two = (int)$series['Two']['id'];
    $directory->update($uid, $one, (int)$series['One']['revision'], 'First series', '');
    $moves = Server::get(SeriesAssignmentService::class);
    $review = $moves->preview($uid, $one, $two);
    check($review['bookCount'] === 1 && $review['source'] === 'First series', 'Series rename and merge preview');
    $moves->apply($uid, $one, $two, [], $review['token']);
    $link = $db->executeQuery('SELECT series_id,part_number FROM *PREFIX*library_item_series WHERE user_id=? AND item_id=? AND slot=0',[$uid,$first])->fetchAssociative();
    check((int)$link['series_id'] === $two && $link['part_number'] === '2.5', 'Series merge preserves part number');
    // Exercise shelf browsing against real files. Only the shelf preference may change.
    $roots = Server::get(RootService::class);
    $shelf = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Zeitschriften');
    $issues = $shelf->newFolder('Fötö Praxis')->newFolder('2026');
    $pdf = $issues->newFile('Issue 79.epub', fixtureBook('Issue 79','Press','Test','Collection'));
    $shelf->newFile('Loose.epub', fixtureBook('Loose','Press','Test','Collection'));
    $magazines = $roots->saveRoot($uid, '/Zeitschriften', 'Zeitschriften');
    Server::get(LibraryScanner::class)->scan($uid, $magazines['id']);
    $issue = (int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?',[$uid,'Issue 79'])->fetchOne();
    $items->updateItem($uid,$issue,['publication'=>null,'publicationType'=>'other']);
    $before = $items->findItem($uid,$issue);
    $hash = hash('sha256', $pdf->getContent());
    $queueCounts = static function () use ($db, $uid): array {
        $counts = [];
        foreach (['library_curation_jobs','library_file_sync','library_filing_jobs','library_shelf_sync'] as $table) {
            $counts[$table] = (int)$db->executeQuery("SELECT COUNT(*) FROM *PREFIX*$table WHERE user_id=?",[$uid])->fetchOne();
        }
        return $counts;
    };
    $queued = $queueCounts();
    $roots->setBrowseMode($uid.'-other',$magazines['id'],'periodicals');
    check($roots->findRoot($uid,$magazines['id'])['browseMode'] === 'mixed', 'Shelf ownership');
    $roots->setBrowseMode($uid,$magazines['id'],'periodicals');
    $filtered = ['periodicalOnly'=>'1','publication'=>'Fötö Praxis'];
    $folderGroup = $catalogue->publicationDirectory($uid, ['folder'=>'/Zeitschriften'], 'Fötö', false, 1)['rows'];
    check($folderGroup === [['label'=>'Fötö Praxis','credits'=>[],'publications'=>1]], 'Nested issue uses first folder, with no editable credit');
    check($catalogue->countCatalogue($uid,$filtered) === 1 && !$catalogue->publicationDirectory($uid, [], 'Loose', false, 1)['rows'], 'Group counts and loose files');
    check($catalogue->publicationIssueContext($uid,'Fötö Praxis',true)['itemCount'] === 1, 'Folder-based timeline');
    $window = Server::get(\OCA\Library\Service\SharedCatalogue::class)->query($uid, [], $filtered, ['limit'=>20], publishersOnly:true);
    check(count($window['items']) === 1 && $window['items'][0]['periodicalLabel'] === 'Fötö Praxis', 'Permission-window projection and filtering');
    check(!$catalogue->publicationDirectory($uid, [], 'Fötö', false, 1, recordedOnly:true)['rows'], 'Folder groups are excluded from metadata merge targets');
    reject(fn() => $jobs->createGroupChange($uid, 'publication', 'rename', 'Fötö Praxis', 'Changed', $rid()), 'metadata_merge_selection_changed');
    $after = $items->findItem($uid,$issue);
    foreach (['metadataRevision','publication','publicationType','series','seriesNumber'] as $field) check($before[$field] === $after[$field], 'Catalogue field changed: '.$field);
    check($hash === hash('sha256', $pdf->getContent()) && $queueCounts() === $queued, 'Setting did not write files or create edit jobs');
    $items->updateItem($uid,$issue,['publication'=>'Recorded Title']);
    check($catalogue->countCatalogue($uid,$filtered) === 0 && $catalogue->publicationDirectory($uid, [], 'Recorded Title', false, 1)['rows'][0]['credits'] === ['Recorded Title'], 'Recorded title takes precedence');
    foreach (['books','comics','mixed'] as $mode) {
        $roots->setBrowseMode($uid,$magazines['id'],$mode);
        check(!$catalogue->publicationDirectory($uid, [], 'Recorded Title', false, 1)['rows'], 'Switching mode changes browsing immediately');
    }
    $roots->setBrowseMode($uid,$magazines['id'],'comics');
    foreach (['magazine','journal','comic'] as $type) {
        $items->updateItem($uid,$issue,['publicationType'=>$type,'printedIssue'=>null]);
        $expected = $type === 'comic' ? 0 : 1;
        $scope = ['folder'=>'/Zeitschriften','periodicalOnly'=>'1','publication'=>'Recorded Title'];
        $rows = $catalogue->publicationDirectory($uid, $scope, '', false, 1)['rows'];
        check(count($rows) === $expected && $catalogue->countCatalogue($uid,$scope) === $expected, 'Comics shelf directory and issue count for '.$type);
        check($catalogue->publicationIssueContext($uid,'Recorded Title',true,$scope)['itemCount'] === $expected, 'Comics shelf timeline for '.$type);
        check($catalogue->isEditablePeriodical($uid,$issue) === (bool)$expected, 'Comics shelf edit scope for '.$type);
    }
    $items->updateItem($uid,$issue,['publicationType'=>'comic','printedIssue'=>'3A']);
    check($catalogue->countCatalogue($uid,$scope) === 1 && $catalogue->isEditablePeriodical($uid,$issue), 'Explicit comic issue is a periodical');
    check($catalogue->publicationIssueContext($uid,'Recorded Title',true,$scope)['itemCount'] === 1, 'Comic issue timeline');
    $roots->setBrowseMode($uid,$magazines['id'],'mixed');
    check($catalogue->countCatalogue($uid,$scope) === 0, 'Comics shelf rule is scoped to Comics');
    $roots->setBrowseMode($uid,$magazines['id'],'comics');
    $items->updateItem($uid,$issue,['publication'=>null]);
    check(!$catalogue->publicationDirectory($uid,['folder'=>'/Zeitschriften'],'',false,1)['rows'], 'Printed issue alone cannot name a series');
    $items->updateItem($uid,$issue,['publicationType'=>'magazine','publication'=>null]);
    check(!$catalogue->publicationDirectory($uid, ['folder'=>'/Zeitschriften'], '', false, 1)['rows'], 'Comics shelves do not infer publication names from folders');
    echo "Publisher, publication, subject and series edit and merge checks passed.\n";
} finally { $user->delete(); }
