<?php
declare(strict_types=1);

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, (string)$error . PHP_EOL);
    exit(1);
});

use OCA\Library\Service\{CatalogueQueryService, CurationJobService, FileSyncRuns, GenreService, ItemService, LibraryScanner, MetadataValueMappingService, PersonalListService, RootService, RootShareService, SavedCollectionService, SubjectTopics};
use OCP\{IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

$uid = 'library-smoke';
$recipient = 'library-subject-recipient';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$db = Server::get(IDBConnection::class);
$items = Server::get(ItemService::class);
$jobs = Server::get(CurationJobService::class);
$rootFolder = Server::get(IRootFolder::class)->getUserFolder($uid);
$mode = $argv[1] ?? '';
$statePath = '/tmp/library-subject-discovery-fixture.json';

function need(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function jobUntil(CurationJobService $jobs, string $uid, string $jobId, string $status): array {
    for ($i = 0; $i < 700; ++$i) {
        $job = $jobs->show($uid, $jobId);
        if ($job['status'] === $status) return $job;
        need($job['status'] !== 'failed' && $jobs->advance(), 'Organisation worker stopped before ' . $status);
    }
    throw new RuntimeException('Organisation work exceeded the fixture bound');
}
function countState(array $job, string $state): int {
    return (int)(array_column($job['counts'], 'n', 'status')[$state] ?? 0);
}

if ($mode === 'tree-ui' || $mode === 'focused-topic') {
    $suffix = bin2hex(random_bytes(5));
    $owner = 'topic-owner-'.$suffix;
    $reader = 'topic-reader-'.$suffix;
    $users = Server::get(IUserManager::class);
    foreach ([$owner,$reader] as $account) $users->createUser($account,'Disposable-topic-browser-2026');
    Server::get(IUserSession::class)->setUser($users->get($owner));
    $folder = Server::get(IRootFolder::class)->getUserFolder($owner)->newFolder('Topic shelf');
    $pdf = file_get_contents('/tmp/library-subject-fixture.pdf');
    $books = ['Crossover'=>['Science fiction romance'], 'Orbit'=>['Hard science fiction'], 'Private'=>['Hidden leaf']];
    foreach ($books as $name => $labels) $folder->newFile($name.'.pdf',$pdf);
    $root = Server::get(RootService::class)->saveRoot($owner,'/Topic shelf','Topic shelf',true);
    Server::get(LibraryScanner::class)->scan($owner,$root['id']);
    $rows = $db->executeQuery('SELECT f.cached_path,i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=?',[$owner])->fetchAllAssociative();
    $ids = [];
    foreach ($rows as $row) {
        $name = pathinfo($row['cached_path'], PATHINFO_FILENAME);
        $ids[$name] = (int)$row['id'];
        $metadata = ['title'=>$name,'subjects'=>$books[$name]];
        if ($mode === 'focused-topic') {
            $metadata['subjects'][] = 'Cameras';
            if ($name === 'Crossover') $metadata['subjects'][] = 'Hard science fiction';
            $metadata['authors'] = ['Writer of '.$name];
        }
        $items->updateItem($owner, $ids[$name], $metadata);
    }
    $lists = Server::get(PersonalListService::class);
    $list = $lists->create($owner,'Readable titles','');
    $lists->add($owner,$list['id'],$list['revision'],[$ids['Orbit'],$ids['Crossover']]);
    $sharing = Server::get(RootShareService::class);
    $preview = $sharing->previewGrant($owner,$root['id'],$reader,'library_only',$list['id']);
    $grant = $sharing->grant($owner,$root['id'],$reader,$preview['rootFileId'],'library_only',$list['id'],$preview['selectionHash']);
    echo json_encode(['owner'=>$owner,'reader'=>$reader,'grant'=>(int)$grant['id'],'book'=>$ids['Crossover']],JSON_THROW_ON_ERROR);
    exit;
}

if ($mode === 'seed') {
    $owners = Server::get(IUserManager::class);
    if (!$owners->get($recipient)) $owners->createUser($recipient, 'Disposable-subject-recipient-2026');
    $shelf = $rootFolder->newFolder('Subject discovery fixture');
    $group = $shelf->newFolder('Foto und Labor');
    $outside = $shelf->newFolder('Other material');
    $source = file_get_contents('/tmp/library-subject-fixture.pdf');
    for ($i = 1; $i <= 205; ++$i) $group->newFile(sprintf('Foto und Labor %03d.pdf', $i), $source);
    $outside->newFile('Other hidden publication.pdf', $source);
    $root = Server::get(RootService::class)->saveRoot($uid, '/Subject discovery fixture', 'Subject discovery fixture', true);
    // This journey exercises the existing explicit per-operation file review on an upgraded shelf.
    $db->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='books-legacy',shelf_edit_write=0 WHERE user_id=? AND id=?",[$uid,$root['id']]);
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $rows = $db->executeQuery('SELECT i.id, f.cached_path FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.root_id=? ORDER BY f.cached_path', [$uid, $root['id']])->fetchAll();
    need(count($rows) === 206, 'Baseline scanner did not index every fixture publication');
    $byFile = [];
    foreach ($rows as $row) $byFile[basename($row['cached_path'])] = (int)$row['id'];
    $first = $byFile['Foto und Labor 001.pdf'];
    $second = $byFile['Foto und Labor 002.pdf'];
    $third = $byFile['Foto und Labor 003.pdf'];
    $fourth = $byFile['Foto und Labor 004.pdf'];
    $fifth = $byFile['Foto und Labor 005.pdf'];
    $hidden = $byFile['Other hidden publication.pdf'];
    $multilineSubject = '"123456789X' . "\r\n" . '9781234567897"';
    foreach ([
        $first => ['Photography', 'Darkroom photography', $multilineSubject],
        $second => ['Chemistry'],
        $third => ['Photography', 'Chemistry', 'Photographic chemistry'],
        $fourth => ['Fotografie', 'Private taxonomy marker'],
        $fifth => ['Photographic chemistry'],
        $hidden => ['Outside-shelf subject', 'Imported (BIC subject category)CFGA', $multilineSubject, ...array_map(static fn(int $id): string => sprintf('Indexed subject %02d', $id), range(1, 60))],
    ] as $id => $subjects) {
        $book = $items->findItem($uid, $id);
        $items->updateItem($uid, $id, ['subjects' => $subjects, 'genre' => 'Original source genre'], $book['metadataRevision']);
    }
    Server::get(MetadataValueMappingService::class)->save($uid, 'subject', 'Fotografie', 'Photography');
    Server::get(MetadataValueMappingService::class)->save($uid, 'subject', 'Indexed subject 02', 'Indexed subject 60');
    $genres = Server::get(GenreService::class);
    $genre = $genres->create($uid, 'Legacy darkroom genre');
    $genres->assign($uid, $third, (int)$genre['id'], true);
    $saved = Server::get(SavedCollectionService::class)->saveCollection($uid, 'Legacy genre search', ['genreId' => (string)$genre['id']]);
    $lists = Server::get(PersonalListService::class);
    $list = $lists->create($uid, 'Shared subject fixture', '');
    $lists->add($uid, $list['id'], $list['revision'], [$first, $second, $third]);
    $sharing = Server::get(RootShareService::class);
    $preview = $sharing->previewGrant($uid, $root['id'], $recipient, 'library_only', $list['id']);
    $grant = $sharing->grant($uid, $root['id'], $recipient, $preview['rootFileId'], 'library_only', $list['id'], $preview['selectionHash']);
    $state = ['first' => $first, 'second' => $second, 'third' => $third, 'fifth' => $fifth, 'hidden' => $hidden,
        'hiddenSubjectsBeforeBulk' => $items->findItem($uid, $hidden)['subjects'],
        'genre' => (int)$genre['id'], 'saved' => (int)$saved['id'], 'grant' => (int)$grant['id'],
        'multilineSubject' => $multilineSubject, 'folder' => '/Subject discovery fixture/Foto und Labor', 'hash' => hash('sha256', $source), 'root' => (int)$root['id']];
    file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
    echo json_encode($state, JSON_THROW_ON_ERROR), "\n";
    exit;
}

$state = json_decode(file_get_contents($statePath), true, 12, JSON_THROW_ON_ERROR);
if ($mode === 'advance') {
    $jobID = $argv[2] ?? '';
    $status = $argv[3] ?? '';
    echo json_encode(jobUntil($jobs, $uid, $jobID, $status), JSON_THROW_ON_ERROR), "\n";
    exit;
}
if ($mode === 'advance-file-review') {
    $runs = Server::get(FileSyncRuns::class);
    $id = $argv[2] ?? '';
    for ($i = 0; $i < 12; ++$i) {
        $runs->advance($uid, $id);
        $run = $runs->detail($uid, $id, 1);
        if (!in_array($run['phase'], ['previewing', 'applying', 'restoring'], true)) {
            $first = $items->findItem($uid, $state['first']);
            $hidden = $items->findItem($uid, $state['hidden']);
            need(!in_array($state['multilineSubject'], $first['subjects'], true) && in_array($state['multilineSubject'], $hidden['subjects'], true),
                'Directory removal lost its scope');
            $bytes = $rootFolder->getById((int)$first['fileId'])[0]->getContent();
            if (($run['counts']['applied'] ?? 0) === 1) {
                need(hash('sha256', $bytes) !== $state['hash'], 'Approved file comparison did not update the source');
            } else {
                need(hash('sha256', $bytes) === $state['hash'], 'File preview or restore did not preserve the original bytes');
            }
            if ($run['phase'] === 'restored') {
                $items->updateItem($uid, $state['first'], ['subjects' => [...$first['subjects'], $state['multilineSubject']]], $first['metadataRevision']);
            }
            echo json_encode($run, JSON_THROW_ON_ERROR), "\n";
            exit;
        }
    }
    throw new RuntimeException('File sync exceeded the fixture bound');
}
if ($mode === 'late-match') {
    $rootFolder->get(ltrim($state['folder'], '/'))->newFile('Foto und Labor 206.pdf', file_get_contents('/tmp/library-subject-fixture.pdf'));
    Server::get(LibraryScanner::class)->scan($uid, $state['root']);
    exit;
}
if ($mode === 'suggestions') {
    set_exception_handler(static function (Throwable $error): never {
        fwrite(STDERR, (string)$error . PHP_EOL);
        exit(1);
    });
    $catalogue = Server::get(CatalogueQueryService::class);
    $mappings = Server::get(MetadataValueMappingService::class);
    $first = $items->findItem($uid, $state['first']);
    $recorded = '(BIC subject category)PRESERVED';
    $preferred = '(BIC subject category)PREFERRED';
    $outside = 'Imported (BIC subject category)CFGA';
    $literalWildcard = '(BIC%_literal)';
    $items->updateItem($uid, $state['first'], ['subjects' => [...$first['subjects'], $recorded, $literalWildcard,
        '(BICABliteral)', 'Temporary mapped subject']], $first['metadataRevision']);
    $mappings->save($uid, 'subject', 'Temporary mapped subject', $preferred);
    try {
        $matches = $catalogue->subjectSuggestions($uid, [], '(bic');
        need(in_array($recorded, $matches, true) && in_array($outside, $matches, true) && in_array($preferred, $matches, true),
            'A literal partial query omitted a recorded, embedded, or preferred subject label');
        need($catalogue->subjectSuggestions($uid, [], '(bic%_') === [$literalWildcard], 'Subject search interpreted literal wildcard characters');
        need(array_column($catalogue->subjectDirectory($uid, [], '(bic%_', 0, true)['subjects'], 'label') === [$literalWildcard],
            'The recorded subject directory interpreted literal wildcard characters');
        $photo = ['subjectFilters' => json_encode(['Photography'], JSON_THROW_ON_ERROR)];
        $scoped = $catalogue->subjectSuggestions($uid, $photo, '(bic');
        need(in_array($recorded, $scoped, true) && !in_array($outside, $scoped, true), 'Suggestions ignored the selected subject scope');
        $items->setMarkedForDeletion($uid, $state['first'], true);
        need($catalogue->subjectSuggestions($uid, [], '(bic') === [$outside], 'Suggestions included a hidden book or its mapped subject');
        $items->setMarkedForDeletion($uid, $state['first'], false);
        $current = $items->findItem($uid, $state['first']);
        $items->updateItem($uid, $state['first'], ['subjects' => $first['subjects']], $current['metadataRevision']);
        need($catalogue->subjectSuggestions($uid, [], '(bic') === [$outside], 'Suggestions retained a removed subject or an unused mapping target');
    } finally {
        $items->setMarkedForDeletion($uid, $state['first'], false);
        $current = $items->findItem($uid, $state['first']);
        $items->updateItem($uid, $state['first'], ['subjects' => $first['subjects']], $current['metadataRevision']);
        foreach ($mappings->mappings($uid, 'subject') as $mapping) {
            if ($mapping['target_value'] === $preferred) $mappings->remove($uid, 'subject', $mapping['source_key']);
        }
    }
    echo "literal, scoped, and visible subject suggestions verified\n";
    exit;
}
if ($mode === 'pagination') {
    set_exception_handler(static function (Throwable $error): never {
        fwrite(STDERR, (string)$error . PHP_EOL);
        exit(1);
    });
    $catalogue = Server::get(CatalogueQueryService::class);
    $first = $items->findItem($uid, $state['first']);
    $early = array_map(static fn(int $index): string => sprintf('Aardvark subject %02d', $index), range(1, 41));
    $items->updateItem($uid, $state['first'], ['subjects' => $early], $first['metadataRevision']);
    $items->setMarkedForDeletion($uid, $state['first'], true);
    try {
        foreach ([false, true] as $recordedOnly) {
            $page = $catalogue->subjectDirectory($uid, [], '', 0, $recordedOnly);
            need(count($page['subjects']) === 40 && $page['nextOffset'] === 40,
                'Hidden subjects consumed the first directory page');
            $next = $catalogue->subjectDirectory($uid, [], '', $page['nextOffset'], $recordedOnly);
            $labels = array_column([...$page['subjects'], ...$next['subjects']], 'label');
            need(count($labels) === count(array_unique($labels)) && $next['nextOffset'] === null,
                'Directory pages overlapped or had an incorrect end');
            need(!array_intersect($early, $labels) && in_array('Indexed subject 60', $labels, true),
                'Directory pages exposed a hidden subject or skipped a visible subject');
        }
        $recorded = $catalogue->subjectDirectory($uid, [], 'subject', 0, true);
        $merged = $catalogue->subjectDirectory($uid, [], 'Indexed subject 02', 0);
        need(count($merged['subjects']) === 1 && $merged['subjects'][0] === ['label' => 'Indexed subject 60', 'count' => 1, 'recorded' => true],
            'Searching an alias must count a book carrying both source and target only once');
        $recordedTail = $catalogue->subjectDirectory($uid, [], 'subject', 40, true);
        $recordedLabels = array_column([...$recorded['subjects'], ...$recordedTail['subjects']], 'label');
        need($recorded['nextOffset'] === 40 && count($recorded['subjects']) === 40
            && count($recordedLabels) === count(array_unique($recordedLabels))
            && !array_intersect($early, $recordedLabels) && in_array('Indexed subject 60', $recordedLabels, true),
            'Indexed substring search must page visible subjects across batches of hidden keys');

        $matches = $catalogue->subjectDirectory($uid, [], 'Indexed subject', 0);
        $tail = $catalogue->subjectDirectory($uid, [], 'Indexed subject', $matches['nextOffset']);
        $labels = array_column([...$matches['subjects'], ...$tail['subjects']], 'label');
        need(count($matches['subjects']) === 40 && count($labels) === 59
            && count(array_unique($labels)) === 59 && $tail['nextOffset'] === null,
            'Mapped terms must be grouped before paging search results');
        need(!in_array('Indexed subject 02', $labels, true)
            && in_array('Indexed subject 60', $labels, true), 'Mapped terms returned the wrong display label');

        $outside = $items->findItem($uid, $state['hidden']);
        $items->updateItem($uid, $state['hidden'], ['subjects' => ['Indexed subject 60']], $outside['metadataRevision']);
        try {
            $page = $catalogue->subjectDirectory($uid, [], 'Indexed subject', 0);
            need(array_column($page['subjects'], 'label') === ['Indexed subject 60'] && $page['nextOffset'] === null,
                'Removing subjects did not update the page or its navigation');
        } finally {
            $current = $items->findItem($uid, $state['hidden']);
            $items->updateItem($uid, $state['hidden'], ['subjects' => $outside['subjects']], $current['metadataRevision']);
        }
    } finally {
        $items->setMarkedForDeletion($uid, $state['first'], false);
        $current = $items->findItem($uid, $state['first']);
        $items->updateItem($uid, $state['first'], ['subjects' => $first['subjects']], $current['metadataRevision']);
    }
    echo "subject pagination after removals verified\n";
    exit;
}
if ($mode === 'verify') {
    need(SubjectTopics::label($state['multilineSubject']) === '', 'Topic editing must still reject multiline labels');
    need(SubjectTopics::filters(['subject' => $state['multilineSubject']]) === [$state['multilineSubject']], 'Subject selection lost line breaks');
    need(SubjectTopics::filters(['subject' => "Hidden\0control"]) === [], 'Subject selection accepted a disallowed control character');
    $topic = Server::get(SubjectTopics::class);
    $catalogue = Server::get(CatalogueQueryService::class);
    $filters = ['folder' => $state['folder']];
    $global = $catalogue->subjectDirectory($uid, [], '', 0);
    need($global['order'] === 'name' && $global['nextOffset'] === 40 && count($global['subjects']) === 40, 'Global discovery did not page the subject index');
    $next = $catalogue->subjectDirectory($uid, [], '', $global['nextOffset']);
    need($next['subjects'] !== [] && $next['order'] === 'name', 'Second global subject page is unavailable');
    $globalAlias = array_column($catalogue->subjectDirectory($uid, [], 'Fotografie', 0)['subjects'], 'count', 'label');
    need($globalAlias === ['Photography' => 3], 'Global search did not count the canonical subject and its aliases together');
    $browse = $catalogue->queryCatalogue($uid, ['subject' => 'Photography'], ['limit' => 1, 'deferTotal' => true], false);
    need(array_column($browse['items'], 'id') === [$state['first']] && $browse['hasNext'], 'Single-subject page lost its first ordered match');
    $nextBook = $catalogue->queryCatalogue($uid, ['subject' => 'Photography'],
        ['page' => 2, 'limit' => 1, 'deferTotal' => true, 'cursor' => $browse['nextCursor']], false);
    need(array_column($nextBook['items'], 'id') === [$state['third']] && $nextBook['hasNext'], 'Subject cursor duplicated or skipped a match');
    $back = $catalogue->queryCatalogue($uid, ['subject' => 'Photography'],
        ['limit' => 1, 'deferTotal' => true, 'cursor' => $nextBook['previousCursor']], false);
    need(array_column($back['items'], 'id') === [$state['first']], 'Moving backward through subject results skipped the first page');
    need($catalogue->countCatalogue($uid, ['subject' => 'Photography']) === 3, 'Subject count disagrees with the canonical and alias matches');
    $first = $items->findItem($uid, $state['first']);
    $items->updateItem($uid, $state['first'], ['subjects' => [...$first['subjects'], 'Fotografie', 'Ästhetik']], $first['metadataRevision']);
    try {
        need($catalogue->countCatalogue($uid, ['subject' => 'Photography']) === 3, 'An alias counted the same publication twice');
        $recorded = array_column($catalogue->subjectDirectory($uid, $filters, '', 0)['subjects'], 'recorded', 'label');
        need(($recorded['Ästhetik'] ?? false), 'A recorded label with an accented uppercase letter must be editable');
    } finally {
        $current = $items->findItem($uid, $state['first']);
        $items->updateItem($uid, $state['first'], ['subjects' => $first['subjects']], $current['metadataRevision']);
    }
    need($catalogue->countCatalogue($uid, ['subject' => 'Photography', 'format' => 'pdf']) === 3,
        'The combined format and subject count disagrees with the single-subject path');
    need($catalogue->catalogueBrowseFormats($uid) === ['pdf'], 'Catalogue formats did not reflect the visible fixture files');
    need($catalogue->countCatalogue($uid, []) === 206
        && $catalogue->countCatalogue($uid, ['format' => 'PDF']) === 206
        && $catalogue->countCatalogue($uid, ['shelf' => 'Subject discovery fixture']) === 206, 'A common catalogue count missed visible rows');
    $counts = array_column($catalogue->subjectDirectory($uid, $filters, 'Fotografie', 0)['subjects'], 'count', 'label');
    need(($counts['Photography'] ?? null) === 3 && !isset($counts['Fotografie']), 'The pre-existing indexed alias did not group or count');
    $topic->edit($uid, 'Photographic chemistry', 'Photography', false);
    $topic->edit($uid, 'Photographic chemistry', 'Chemistry', false);
    $topic->edit($uid, 'Chemistry', 'Science', false);
    try {
        $topic->edit($uid, 'Science', 'Photographic chemistry', false);
        throw new RuntimeException('A cyclic subject tree was accepted');
    } catch (DomainException $error) {
        need($error->getMessage() === 'subject_cycle', 'Wrong error for a cycle');
    }
    $and = ['subjectFilters' => json_encode(['Photography', 'Chemistry'], JSON_THROW_ON_ERROR)];
    $matches = array_column($catalogue->queryCatalogue($uid, $filters + $and, ['limit' => 20])['items'], 'id');
    need(array_map('intval', $matches) === [$state['third'], $state['fifth']], 'AND subject membership produced the wrong result');
    need($catalogue->subjectCounts($uid, $filters, ['Chemistry', 'Science']) === ['Chemistry'=>3, 'Science'=>3], 'Broader links double counted publications');
    $legacy = array_column($catalogue->queryCatalogue($uid, ['genreId' => (string)$state['genre']], ['limit' => 20])['items'], 'id');
    need(array_map('intval', $legacy) === [$state['third']], 'Legacy saved genre filter widened or lost its match');
    need($items->findItem($uid, $state['third'])['genre'] === 'Original source genre', 'Upgrade altered source genre metadata');
    need($db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_genres WHERE user_id=? AND id=?', [$uid, $state['genre']])->fetchOne() == 1, 'Upgrade lost legacy genre');
    echo "subject discovery, hierarchy, and legacy compatibility verified\n";
    exit;
}
if ($mode === 'path-proposal') {
    $id=$state['first'];
    $service=Server::get(\OCA\Library\Service\InferenceBatchService::class);
    echo json_encode(['id'=>$id,'revision'=>\OCA\Library\Service\InferenceChangeSet::fingerprint($service->snapshot($uid,$id)),
        'changes'=>['year'=>'2077']],JSON_THROW_ON_ERROR);
    exit;
}
if ($mode === 'undo-fixture') {
    $id=$argv[2];
    $jobs->control($uid,$id,'undo');
    jobUntil($jobs,$uid,$id,'undone');
    exit;
}
if ($mode === 'merge-seed') {
    $labels = ['Merge fixture survivor', 'Merge fixture retired', 'Merge fixture variant'];
    $owners = [$uid => $rootFolder, $recipient => Server::get(IRootFolder::class)->getUserFolder($recipient)];
    $bytes = file_get_contents('/tmp/library-subject-fixture.pdf');
    $records = [];
    foreach ($owners as $owner => $home) {
        Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($owner));
        $shelf = $home->newFolder('Subject merge fixture');
        $assignments = $owner === $uid ? [[$labels[1], 'Keep this other subject'], [$labels[0], $labels[2]], [$labels[0]]] : [[$labels[1]]];
        foreach ($assignments as $index => $subjects) $shelf->newFile('Merge test book ' . $index . '.pdf', $bytes);
        $root = Server::get(RootService::class)->saveRoot($owner, '/Subject merge fixture', 'Subject merge fixture', true);
        Server::get(LibraryScanner::class)->scan($owner, $root['id']);
        $ids = array_map('intval', $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.root_id=? ORDER BY f.cached_path',
            [$owner, $root['id']])->fetchFirstColumn());
        need(count($ids) === count($assignments), 'Could not index merge fixture books');
        foreach ($ids as $index => $id) {
            $book = $items->findItem($owner, $id);
            $items->updateItem($owner, $id, ['subjects'=>$assignments[$index], 'classifications'=>['DDC: 770']], $book['metadataRevision']);
        }
        $records[$owner] = $ids;
    }
    Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
    $mapping = Server::get(MetadataValueMappingService::class);
    $mapping->save($uid, 'subject', $labels[2], $labels[0]);
    $saved = Server::get(SavedCollectionService::class)->saveCollection($uid, 'Retired fixture subject', ['subject'=>$labels[1]]);
    $merge = ['labels'=>$labels, 'books'=>$records[$uid], 'other'=>$records[$recipient][0], 'filters'=>$saved['filters']];
    file_put_contents('/tmp/library-subject-merge-fixture.json', json_encode($merge, JSON_THROW_ON_ERROR));
    echo json_encode($merge, JSON_THROW_ON_ERROR), "\n";
    exit;
}
if (in_array($mode, ['merge-drift', 'merge-reset', 'merge-edit', 'merge-verify'], true)) {
    $merge = json_decode(file_get_contents('/tmp/library-subject-merge-fixture.json'), true, 12, JSON_THROW_ON_ERROR);
    [$survivor, $retired, $variant] = $merge['labels'];
    [$first, $overlap, $targetOnly] = $merge['books'];
    if ($mode !== 'merge-verify') {
        $id = $mode === 'merge-edit' ? $overlap : $targetOnly;
        $new = match ($mode) { 'merge-drift'=>[$survivor, $retired], 'merge-reset'=>[$survivor], 'merge-edit'=>['Later catalogue edit'] };
        $items->updateItem($uid, $id, ['subjects'=>$new], $items->findItem($uid, $id)['metadataRevision']);
        exit;
    }
    $undone = ($argv[2] ?? '') === 'undone';
    $firstBook = $items->findItem($uid, $first);
    $overlapBook = $items->findItem($uid, $overlap);
    $targetBook = $items->findItem($uid, $targetOnly);
    $expectedFirst = ['Keep this other subject', $undone ? $retired : $survivor];
    need($firstBook['subjects'] === $expectedFirst, 'Merge or undo lost an unrelated assignment');
    need($overlapBook['subjects'] === ($undone ? ['Later catalogue edit'] : [$survivor]), 'Deduplication or protection of a later edit failed');
    need($targetBook['subjects'] === [$survivor], 'The target-only book changed');
    need($items->findItem($recipient, $merge['other'])['subjects'] === [$retired], 'Merge changed a different owner’s catalogue');
    $catalogue = Server::get(CatalogueQueryService::class);
    need($catalogue->countCatalogue($uid, $merge['filters']) === ($undone ? 1 : 0), 'The saved source filter returned unexpected books');
    need($catalogue->countCatalogue($uid, ['subject'=>$variant]) === ($undone ? 1 : 3), 'The existing mapping was lost');
    $export = array_column($items->exportCorrectedMetadata($uid)['items'], 'subjects', 'id');
    need($export[$first] === $expectedFirst, 'Catalogue export did not reflect the assignments');
    foreach ([$firstBook, $overlapBook, $targetBook] as $book) {
        need($book['classifications'] === ['DDC: 770'], 'Merge altered a classification code');
        need(hash('sha256', $rootFolder->getById((int)$book['fileId'])[0]->getContent()) === $state['hash'], 'Merge wrote source bytes');
    }
    echo "merge assignments, owner scope, filters, exports and file bytes verified\n";
    exit;
}
if ($mode === 'verify-edit') {
    $job = $jobs->show($uid, $argv[2] ?? '');
    $status = $argv[3] ?? '';
    $replace = $job['spec']['mode'] === 'replace';
    need($job['status'] === $status, 'Edit job did not reach the expected status');
    if ($status === 'complete') {
        need(countState($job, 'applied') === 2, 'Edit job changed the wrong number of publications');
    }
    $first = $items->findItem($uid, $state['first']);
    $third = $items->findItem($uid, $state['third']);
    $expectedFirst = $replace && $status === 'complete' ? ['Chemistry', 'Darkroom photography'] : ['Darkroom photography', 'Photography'];
    if (!$replace && $status==='complete') $expectedFirst=['Darkroom photography'];
    $expectedFirst[] = $state['multilineSubject'];
    sort($expectedFirst, SORT_NATURAL | SORT_FLAG_CASE);
    $expectedThird = $status === 'complete' ? ['Chemistry', 'Photographic chemistry'] : ['Chemistry', 'Photographic chemistry', 'Photography'];
    need($first['subjects'] === $expectedFirst && $third['subjects'] === $expectedThird, 'Edit or Undo changed the wrong subjects');
    need($items->findItem($uid, $state['second'])['subjects'] === ['Chemistry'], 'Edit changed a publication without the recorded label');
    need($third['genre'] === 'Original source genre', 'Edit changed the source genre');
    $legacy = Server::get(CatalogueQueryService::class)->queryCatalogue($uid, ['genreId' => (string)$state['genre']], ['limit' => 20])['items'];
    need(array_map('intval', array_column($legacy, 'id')) === [$state['third']], 'Edit changed the curated genre');
    foreach ([$first, $third] as $book) {
        $files = $rootFolder->getById((int)$book['fileId']);
        need(hash('sha256', $files[0]->getContent()) === $state['hash'], 'Subject edits wrote to the source file');
    }
    echo "subjects, other metadata, and source bytes verified\n";
    exit;
}
if ($mode === 'verify-bulk') {
    $id = $argv[2] ?? '';
    $finished = $jobs->show($uid, $id);
    need($finished['status'] === 'complete' && countState($finished, 'applied') === 204 && countState($finished, 'unchanged') === 1,
        'Bulk job did not apply exactly its reviewed changes');
    $changed = $items->findItem($uid, $state['third']);
    need(in_array('Darkroom photography', $changed['subjects'], true) && in_array('Chemistry', $changed['subjects'], true),
        'Bulk job replaced instead of appending the existing subjects');
    $untouched = $items->findItem($uid, $state['hidden']);
    need($untouched['subjects'] === $state['hiddenSubjectsBeforeBulk']
        && in_array('Imported (BIC subject category)CFGA', $untouched['subjects'], true)
        && in_array('Outside-shelf subject', $untouched['subjects'], true)
        && in_array($state['multilineSubject'], $untouched['subjects'], true)
        && !in_array('Darkroom photography', $untouched['subjects'], true), 'Bulk job changed a publication outside the selected folder');
    $retry = $jobs->create($uid, [], ['field'=>'subjects','mode'=>'add','value'=>['Darkroom photography']], bin2hex(random_bytes(16)),
        ['folder'=>$state['folder'], 'q'=>'Foto und Labor']);
    $retry = jobUntil($jobs, $uid, $retry['id'], 'review');
    need(countState($retry, 'unchanged') === 205 && countState($retry, 'ready') === 1, 'Repeat did not skip all existing matches or the scope drifted');
    $jobs->control($uid, $retry['id'], 'delete');
    $files = $rootFolder->getById((int)$changed['fileId']);
    need(hash('sha256', $files[0]->getContent()) === $state['hash'], 'Subject edits wrote to the source file');
    $items->updateItem($uid, $state['third'], ['subjects' => ['Reviewed after bulk edit']], $changed['metadataRevision']);
    $jobs->control($uid, $id, 'undo');
    $undone = jobUntil($jobs, $uid, $id, 'undone');
    need(countState($undone, 'undo_conflict') === 1, 'Conditional Undo did not protect the newer edit');
    need($items->findItem($uid, $state['third'])['subjects'] === ['Reviewed after bulk edit'], 'Undo overwrote a newer subject');
    need($items->findItem($uid, $state['second'])['subjects'] === ['Chemistry'], 'Undo did not restore the previous subjects');
    echo "bulk scope, repeat, source bytes, and conditional Undo verified\n";
    exit;
}
throw new RuntimeException('Unknown subject fixture mode');
