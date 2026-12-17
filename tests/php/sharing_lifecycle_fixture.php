<?php
declare(strict_types=1);
// Run only inside scripts/smoke-shared-lifecycle.sh's disposable instance.
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n");
    exit(1);
});

use OCA\Library\Service\ItemService;
use OCA\Library\Service\RootService;
use OCA\Library\Service\RootShareService;
use OCA\Library\Service\PersonalListService;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\Share\IManager;
use OCP\Share\IShare;

$owner = 'library-smoke';
$recipient = 'library-recipient';
$otherRecipient = 'library-other';
$mode = $argv[1] ?? '';
$files = \OC::$server->get(IRootFolder::class)->getUserFolder($owner);
$shares = \OC::$server->get(IManager::class);
$db = \OC::$server->get(IDBConnection::class);
\OC::$server->get(\OCP\IUserSession::class)->setUser(
    \OC::$server->get(\OCP\IUserManager::class)->get($owner));

function folder(string $name): \OCP\Files\Folder {
    global $files;
    return $files->nodeExists($name) ? $files->get($name) : $files->newFolder($name);
}
function grants(): array {
    global $db, $owner;
    $result = $db->executeQuery('SELECT id,root_id,root_file_id,managed_share_id,recovery_token,access_mode,revoked_at FROM *PREFIX*library_root_shares WHERE owner_user_id=? ORDER BY id', [$owner]);
    $rows = $result->fetchAll();
    $result->closeCursor();
    return $rows;
}
function fileShares(string $folder): array {
    global $owner, $shares;
    $found = [];
    foreach ($shares->getSharesBy($owner, IShare::TYPE_USER, folder($folder), false, 100, 0, false) as $share) {
        $found[] = ['id' => $share->getFullId(), 'recipient' => $share->getSharedWith(),
            'note' => $share->getNote(), 'permissions' => $share->getPermissions()];
    }
    return $found;
}

function assertPublicProjection(RootShareService $sharing, string $owner, string $recipient, int $grantId, int $itemId): void {
    $items = \OC::$server->get(ItemService::class);
    $items->setStarred($owner, $itemId, true);
    $saved = $items->setPersonalRating($owner, $itemId, 4, $items->findItem($owner, $itemId)['metadataRevision']);
    if ($saved['rating'] !== 4) throw new RuntimeException('fixture rating missing');

    $shelf = $sharing->books($recipient, $grantId)['items'];
    $listed = array_values(array_filter($shelf, static fn (array $book): bool => $book['id'] === $itemId))[0] ?? [];
    $detail = $sharing->book($recipient, $grantId, $itemId) ?? [];
    $public = ['id', 'title', 'subtitle', 'creators', 'publisher', 'publicationDate', 'format'];
    foreach (['authors', 'series', 'genres'] as $group) {
        foreach ($detail[$group] as $entry) {
            if (array_keys($entry) !== ['id', 'name']) {
                throw new RuntimeException('unexpected shared navigation fields');
            }
        }
    }
    foreach ([[$listed, $public], [$detail, [...$public, 'description', 'language', 'subjects', 'authors', 'series', 'genres', 'classifications', 'publicationType',
        'publication', 'seriesName', 'seriesNumber', 'genre', 'printedIssue', 'coverDateLabel', 'coverDateEnd', 'identifiers']]] as [$book, $allowed]) {
        $keys = array_keys($book);
        sort($keys);
        sort($allowed);
        if ($keys !== $allowed) {
            throw new RuntimeException('recipient projection differs from the publication-field allowlist');
        }
    }
    $withLocation = $sharing->book($recipient, $grantId, $itemId, includeLocation: true) ?? [];
    $grant = $sharing->visibleGrant($recipient, $grantId);
    if (($grant['access_mode'] ?? '') === 'library_only') {
        if (array_key_exists('fileLocation', $withLocation)) {
            throw new RuntimeException('Library-only detail exposed a file location');
        }
    } else {
        $file = $sharing->bookFile($recipient, $grantId, $itemId);
        $files = \OCP\Server::get(\OCP\Files\IRootFolder::class);
        $relative = $file ? $files->getUserFolder($recipient)->getRelativePath($file->getPath()) : null;
        if (!is_string($relative) || ($withLocation['fileLocation'] ?? '') !== '/' . ltrim($relative, '/')) {
            throw new RuntimeException('File-backed detail did not return the recipient location');
        }
    }
}

if (str_starts_with($mode, 'eligibility-')) {
    if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable Nextcloud required');
    $sharing = \OCP\Server::get(RootShareService::class);
    $roots = \OCP\Server::get(RootService::class);
    folder('EligibilityOne');
    folder('EligibilityTwo');
    $first = $roots->saveRoot($owner, '/EligibilityOne', 'Eligibility shelf one', true);
    $second = $roots->saveRoot($owner, '/EligibilityTwo', 'Eligibility shelf two', true);
    $accept = static function (string $name) use ($shares, $recipient): void {
        $matches = $shares->getSharedWith($recipient, IShare::TYPE_USER, folder($name));
        $shares->acceptShare(reset($matches), $recipient);
    };
    if (in_array($mode, ['eligibility-seed','eligibility-invite'], true)) {
        $name = $mode === 'eligibility-seed' ? 'EligibilityOne' : 'EligibilityTwo';
        $share = $shares->newShare()->setShareType(IShare::TYPE_USER)->setSharedBy($owner)->setShareOwner($owner)
            ->setSharedWith($recipient)->setNode(folder($name))->setPermissions(Constants::PERMISSION_READ);
        $shares->createShare($share);
        if ($mode === 'eligibility-seed') $accept($name);
    }
    if ($mode === 'eligibility-accept') $accept('EligibilityTwo');
    if ($mode === 'eligibility-write') {
        $existing = $shares->getSharesBy($owner, IShare::TYPE_USER, folder('EligibilityTwo'), false, 1, 0);
        $share = reset($existing);
        $shares->updateShare($share->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE));
    }
    echo json_encode(['first' => $first['id'], 'second' => $second['id'], 'status' => $sharing->eligibleShelves($owner,$recipient)]);
    return;
}

if ($mode === 'seed') {
    \OC::$server->get(\OCP\IUserSession::class)->setUser(
        \OC::$server->get(\OCP\IUserManager::class)->get($owner));
    $root = folder('LibraryLifecycle');
    if (!$root->nodeExists('example.pdf')) {
        $root->newFile('example.pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF\n");
    }
    $manual = folder('ManualControl');
    if (!$manual->nodeExists('keep.txt')) {
        $manual->newFile('keep.txt', 'manual share must remain');
    }
    if (fileShares('ManualControl') === []) {
        $share = $shares->newShare();
        $share->setShareType(IShare::TYPE_USER)->setSharedBy($owner)->setShareOwner($owner)
            ->setSharedWith($recipient)->setNode($manual)->setPermissions(Constants::PERMISSION_READ)
            ->setNote('manual-control');
        $shares->createShare($share);
    }
    $libraryRoot = \OC::$server->get(RootService::class)->saveRoot($owner, '/LibraryLifecycle', 'Lifecycle fixture', true);
    $review = \OC::$server->get(RootShareService::class)->previewGrant($owner, (int)$libraryRoot['id'], $recipient);
    $grant = \OC::$server->get(RootShareService::class)->grant($owner, (int)$libraryRoot['id'], $recipient,
        (int)$review['rootFileId'], (string)$review['filesMode']);
    echo json_encode(['review' => $review, 'grant' => $grant, 'rootShares' => fileShares('LibraryLifecycle'),
        'manual' => fileShares('ManualControl')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'share-root' || $mode === 'invite-root') {
    $share = $shares->newShare();
    $share->setShareType(IShare::TYPE_USER)->setSharedBy($owner)->setShareOwner($owner)
        ->setSharedWith($recipient)->setNode(folder('LibraryLifecycle'))
        ->setPermissions(Constants::PERMISSION_READ)->setNote('manual-root-share');
    $created = $shares->createShare($share);
    if ($mode === 'share-root') {
        if (grants() !== []) {
            $sharing = \OCP\Server::get(RootShareService::class);
            $overview = $sharing->receivedPage($recipient, 0, 100, true);
            if (($overview['items'][0]['status'] ?? '') !== 'awaiting-acceptance'
                || $sharing->visibleGrant($recipient, (int)grants()[0]['id']) !== null) {
                throw new RuntimeException('expected pending invitation without catalogue access');
            }
        }
        $shares->acceptShare($created, $recipient);
    }
    echo json_encode(['manualRootShare' => $created->getFullId(), 'filesShareId' => (int)$created->getId(),
        'rootShares' => fileShares('LibraryLifecycle')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'accept-root') {
    $invitations = $shares->getSharedWith($recipient, IShare::TYPE_USER, folder('LibraryLifecycle'));
    if (count($invitations) !== 1 || reset($invitations)->getStatus() !== IShare::STATUS_PENDING) {
        throw new RuntimeException('expected one pending folder invitation');
    }
    $shares->acceptShare(reset($invitations), $recipient);
} elseif ($mode === 'share-other') {
    $share = $shares->newShare();
    $share->setShareType(IShare::TYPE_USER)->setSharedBy($owner)->setShareOwner($owner)
        ->setSharedWith($otherRecipient)->setNode(folder('LibraryLifecycle'))
        ->setPermissions(Constants::PERMISSION_READ)->setNote('other-files-only');
    $created = $shares->createShare($share);
    $shares->acceptShare($created, $otherRecipient);
    echo json_encode(['otherFilesOnly' => $created->getFullId(),
        'rootShares' => fileShares('LibraryLifecycle')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'unshare-other') {
    foreach ($shares->getSharesBy($owner, IShare::TYPE_USER, folder('LibraryLifecycle'), false, 100, 0, false) as $share) {
        if ($share->getSharedWith() === $otherRecipient) {
            $shares->deleteShare($share);
        }
    }
    echo json_encode(['rootShares' => fileShares('LibraryLifecycle')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'unshare-root') {
    foreach ($shares->getSharesBy($owner, IShare::TYPE_USER, folder('LibraryLifecycle'), false, 100, 0, false) as $share) {
        if ($share->getSharedWith() === $recipient) {
            $shares->deleteShare($share);
        }
    }
    $grant = grants()[0] ?? null;
    if ($grant === null) throw new RuntimeException('missing Library grant');
    $visible = \OC::$server->get(RootShareService::class)->visibleGrant($recipient, (int)$grant['id']);
    if ($visible !== null) throw new RuntimeException('Library access survived Files share removal');
    $overview = \OCP\Server::get(RootShareService::class)->receivedPage($recipient, 0, 100, true);
    if (!in_array('access-changed',$overview['unavailable'],true) || in_array((int)$grant['id'],array_column($overview['items'],'id'),true)) {
        throw new RuntimeException('recipient did not receive a private access-change notice');
    }
    echo json_encode(['grantId' => (int)$grant['id'], 'rootShares' => fileShares('LibraryLifecycle'),
        'manual' => fileShares('ManualControl'), 'libraryVisible' => false], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'inspect') {
    echo json_encode(['grants' => grants(), 'rootShares' => fileShares('LibraryLifecycle'),
        'snapshotCount' => (int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_share_books')->fetchOne(),
        'manual' => fileShares('ManualControl')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'revoke') {
    $row = grants()[0] ?? null;
    if ($row === null) throw new RuntimeException('missing Library grant');
    $removed = \OC::$server->get(RootShareService::class)->revoke($owner, (int)$row['id']);
    if ((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_share_books WHERE grant_id=?', [(int)$row['id']])->fetchOne() !== 0
        || \OC::$server->get(RootShareService::class)->visibleGrant($otherRecipient, (int)$row['id']) !== null) {
        throw new RuntimeException('revoked share retained access or snapshot rows');
    }
    echo json_encode(['removed' => $removed, 'grants' => grants(),
        'rootShares' => fileShares('LibraryLifecycle')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'sparse-page') {
    $grant = grants()[0];
    $grantId = (int)$grant['id'];
    $sharing = \OCP\Server::get(RootShareService::class);
    $moved = $files->newFolder('MovedLibraryPageFixture');
    try {
        $now = time();
        for ($i = 0; $i < 161; $i++) {
            $name = "moved-$i.pdf";
            $node = $moved->newFile($name, 'fixture');
            $db->executeStatement('INSERT INTO *PREFIX*library_files '
                . '(user_id,root_id,file_id,cached_path,mime_type,extension,scan_status,last_scanned_at,created_at,updated_at) '
                . 'VALUES (?,?,?,?,?,?,?,?,?,?)', [$owner,$grant['root_id'],$node->getId(),'/LibraryLifecycle/'.$name,
                    'application/pdf','pdf','indexed',$now,$now,$now]);
        }
        $db->executeStatement('INSERT INTO *PREFIX*library_items (user_id,library_file_id,publication_type,title,creators,metadata_source,created_at,updated_at) '
            . 'SELECT user_id,id,?,?,?,?,?,? FROM *PREFIX*library_files WHERE user_id=? AND cached_path LIKE ?',
            ['book','Moved fixture title','Fixture author','fixture',$now,$now,$owner,'/LibraryLifecycle/moved-%']);
        $sort = ['sort' => 'newest'];
        $page = $sharing->books($recipient, $grantId, 0, '', $sort);
        if ($page['items'] !== [] || !is_string($page['nextCursor'])) {
            throw new RuntimeException('expected an empty bounded page with an opaque continuation');
        }
        $search = $sharing->books($recipient, $grantId, 0, 'Nonmatching title', $sort);
        if ($search['items'] !== [] || $search['nextCursor'] !== null) {
            throw new RuntimeException('nonmatching books consumed the search window');
        }
        $next = $sharing->books($recipient, $grantId, $page['nextCursor'], '', $sort);
        if (count($next['items']) !== 1 || $next['nextCursor'] !== null) {
            throw new RuntimeException('visible book after moved files was skipped');
        }
        try {
            $sharing->books($recipient, $grantId, $page['nextCursor'], 'another search', $sort);
            throw new RuntimeException('cursor reused with different search');
        } catch (InvalidArgumentException $expected) {
            if ($expected->getMessage() !== 'invalid_cursor') throw $expected;
        }
    } finally {
        $db->executeStatement('DELETE FROM *PREFIX*library_items WHERE user_id=? AND library_file_id IN '
            . '(SELECT id FROM *PREFIX*library_files WHERE user_id=? AND cached_path LIKE ?)', [$owner,$owner,'/LibraryLifecycle/moved-%']);
        $db->executeStatement('DELETE FROM *PREFIX*library_files WHERE user_id=? AND cached_path LIKE ?', [$owner,'/LibraryLifecycle/moved-%']);
        $moved->delete();
    }
    echo "sparse_permission_pagination_verified=true\n";
} elseif ($mode === 'search') {
    $grant = grants()[0] ?? null;
    if ($grant === null) throw new RuntimeException('missing Library grant');
    $scan = \OC::$server->get(\OCA\Library\Service\LibraryScanner::class)->scan($owner, (int)$grant['root_id']);
    if (!empty($scan['errors'])) throw new RuntimeException('fixture scan failed');
    $item = $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i '
        . 'JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id '
        . 'WHERE i.user_id=? AND f.root_id=? ORDER BY i.id LIMIT 1',
        [$owner, $grant['root_id']])->fetch();
    if (!is_array($item)) throw new RuntimeException('fixture book was not indexed');
    $db->executeStatement('UPDATE *PREFIX*library_items SET authors_json=?,creators=?,author_sync_status=1 '
        . 'WHERE user_id=? AND id=?', ['["Original Fixture Credit"]', 'Original Fixture Credit', $owner, $item['id']]);
    \OC::$server->get(\OCA\Library\Service\AuthorStorageService::class)->advance($owner);
    $author = $db->executeQuery('SELECT a.id,a.revision FROM *PREFIX*library_authors a '
        . 'JOIN *PREFIX*library_item_authors l ON l.author_id=a.id AND l.user_id=a.user_id '
        . 'WHERE l.user_id=? AND l.item_id=? LIMIT 1', [$owner, $item['id']])->fetch();
    if (!is_array($author)) throw new RuntimeException('canonical author link missing');
    \OC::$server->get(\OCA\Library\Service\AuthorDirectoryService::class)->update(
        $owner, (int)$author['id'], (int)$author['revision'], [
            'display_name' => 'Canonical Fixture Name', 'sort_name' => 'Fixture, Canonical',
            'given_name' => '', 'family_name' => '',
        ]);
    $shared = \OC::$server->get(RootShareService::class);
    $oldTitle = $db->executeQuery('SELECT title FROM *PREFIX*library_items WHERE id=?', [$item['id']])->fetchOne();
    $db->executeStatement('UPDATE *PREFIX*library_items SET title=? WHERE id=?', ['Étoiles #1 (β)', $item['id']]);
    try {
        foreach (['étoiles', '#1 (Β)'] as $term) {
            if (array_column($shared->books($recipient, (int)$grant['id'], 0, $term)['items'], 'id') !== [(int)$item['id']]) {
                throw new RuntimeException('shared Unicode search lost the readable book');
            }
        }
    } finally {
        $db->executeStatement('UPDATE *PREFIX*library_items SET title=? WHERE id=?', [$oldTitle, $item['id']]);
    }
    $canonical = $shared->books($recipient, (int)$grant['id'], 0, 'Canonical Fixture Name');
    $old = $shared->books($recipient, (int)$grant['id'], 0, 'Original Fixture Credit');
    $result = $canonical['items'][0] ?? null;
    if (!is_array($result) || (int)$result['id'] !== (int)$item['id']
        || $result['creators'] !== 'Canonical Fixture Name' || $old['items'] !== []) {
        throw new RuntimeException('shared canonical-author search disagrees with displayed author');
    }
    $filtered = $shared->books($recipient, (int)$grant['id'], 0, '', ['author' => (int)$author['id'], 'sort' => 'newest']);
    if (array_column($filtered['items'], 'id') !== [(int)$item['id']] || $filtered['nextCursor'] !== null) {
        throw new RuntimeException('shared author filter disagrees with visible books');
    }
    $db->executeStatement('UPDATE *PREFIX*library_items SET series_name=?,series_sync_status=? WHERE user_id=? AND id=?',
        ['Shared series fixture', \OCA\Library\Service\SeriesStorageService::PENDING, $owner, $item['id']]);
    \OCP\Server::get(\OCA\Library\Service\SeriesStorageService::class)->advance($owner);
    $genres = \OCP\Server::get(\OCA\Library\Service\GenreService::class);
    $genre = $genres->create($owner, 'Shared genre fixture');
    $genres->assign($owner, (int)$item['id'], (int)$genre['id'], true);
    $detail = $shared->book($recipient, (int)$grant['id'], (int)$item['id']);
    foreach (['series' => 'series', 'genre' => 'genres'] as $filter => $field) {
        $facet = $detail[$field][0] ?? null;
        if ($facet === null || array_column($shared->books($recipient, (int)$grant['id'], 0, '',
                [$filter => $facet['id']])['items'], 'id') !== [(int)$item['id']]) {
            throw new RuntimeException("shared $filter navigation missing");
        }
    }
    assertPublicProjection($shared, $owner, $recipient, (int)$grant['id'], (int)$item['id']);
    echo json_encode(['canonicalSearch' => true, 'sourceCreditExcluded' => true,
        'matchingBooks' => count($canonical['items'])], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'workspace') {
    $directory = folder('LibraryLifecycle');
    $nested = $directory->nodeExists('Campaigns') ? $directory->get('Campaigns') : $directory->newFolder('Campaigns');
    $secondary = folder('LibraryWorkspaceSecond');
    $private = folder('LibraryWorkspacePrivate');
    $roots = \OCP\Server::get(RootService::class);
    $first = grants()[0];
    $second = $roots->saveRoot($owner, '/LibraryWorkspaceSecond', 'Second shared shelf', true);
    $privateRoot = $roots->saveRoot($owner, '/LibraryWorkspacePrivate', 'Private owner shelf', true);
    $rootIds = ['first' => (int)$first['root_id'], 'second' => (int)$second['id'], 'private' => (int)$privateRoot['id']];
    $pdf = file_get_contents('/tmp/library-fixture.pdf');
    $epub = file_get_contents('/tmp/library-fixture.epub');
    $derived = \OCP\Server::get(\OCA\Library\Service\ItemDerivedIndex::class);
    $now = time();
    $index = function ($file, int $rootId, string $title, string $format, string $mime, string $description = '') use ($db, $owner, $now, $derived): int {
        $path = '/' . explode('/files/', $file->getPath(), 2)[1];
        $db->executeStatement('INSERT INTO *PREFIX*library_files '
            . '(user_id,root_id,file_id,cached_path,mime_type,extension,scan_status,last_scanned_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$owner, $rootId, $file->getId(), $path, $mime, $format, 'indexed', $now, $now, $now]);
        $fileRow = (int)$db->lastInsertId('*PREFIX*library_files');
        $db->executeStatement('INSERT INTO *PREFIX*library_items '
            . '(user_id,library_file_id,publication_type,title,creators,description,publication_date,publisher,metadata_source,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$owner, $fileRow, 'book', $title, 'Workspace Author', $description, '2022-03-15', 'Workspace Press', 'fixture', $now, $now]);
        $itemId = (int)$db->lastInsertId('*PREFIX*library_items');
        $derived->refreshItemSearchIndex($owner, $itemId, notifyDuplicates: false);
        return $itemId;
    };
    for ($i = 1; $i <= 325; $i++) {
        $title = sprintf('Campaign %04d', $i);
        $node = $nested->newFile($title . '.pdf', 'fixture');
        $index($node, $rootIds['first'], $title, 'pdf', 'application/pdf');
    }
    $target = $index($nested->newFile('late-match.pdf', $pdf), $rootIds['first'], 'Zeta tabletop exact title', 'pdf', 'application/pdf', 'A rare Planescape sourcebook used to verify shared search.');
    $epubId = $index($secondary->newFile('workspace.epub', $epub), $rootIds['second'], 'Zeta shared EPUB', 'epub', 'application/epub+zip');
    $privateId = $index($private->newFile('private.pdf', '%PDF-1.4 fixture'), $rootIds['private'], 'Zeta owner private', 'pdf', 'application/pdf');
    $sharing = \OCP\Server::get(RootShareService::class);
    foreach ([[$secondary, $rootIds['second'], $recipient], [$directory, $rootIds['first'], $otherRecipient]] as [$node, $rootId, $viewer]) {
        $current = $shares->getSharedWith($viewer, IShare::TYPE_USER, $node);
        if ($current === []) {
            $share = $shares->newShare()->setShareType(IShare::TYPE_USER)->setSharedBy($owner)->setShareOwner($owner)
                ->setSharedWith($viewer)->setNode($node)->setPermissions(Constants::PERMISSION_READ);
            $shares->acceptShare($shares->createShare($share), $viewer);
        }
        $review = $sharing->previewGrant($owner, $rootId, $viewer);
        $sharing->grant($owner, $rootId, $viewer, (int)$review['rootFileId'], (string)$review['filesMode']);
    }
    // Seed a second catalogue with one owned book after testing the share-only account.
    $recipientFiles = \OCP\Server::get(IRootFolder::class)->getUserFolder($recipient);
    $shelf = $recipientFiles->newFolder('WorkspaceOwned');
    $shelf->newFile('Owned control.pdf', $pdf);
    $personal = $roots->saveRoot($recipient, '/WorkspaceOwned', 'Owned control shelf', false);
    echo json_encode(['first' => (int)$first['id'], 'second' => array_key_first($sharing->activeGrants($recipient)),
        'other' => array_key_first($sharing->activeGrants($otherRecipient)), 'target' => $target, 'epub' => $epubId,
        'private' => $privateId, 'mixedRoot' => (int)$personal['id']], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'workspace-index') {
    $derived = \OCP\Server::get(\OCA\Library\Service\ItemDerivedIndex::class);
    while ($derived->backfillSearchIndex(150) > 0) {}
} elseif ($mode === 'workspace-mixed') {
    $roots = \OCP\Server::get(RootService::class);
    $root = $roots->saveRoot($recipient, '/WorkspaceOwned', 'Owned control shelf', true);
    \OCP\Server::get(\OCA\Library\Service\LibraryScanner::class)->scan($recipient, (int)$root['id']);
} elseif ($mode === 'workspace-settings') {
    $roots = \OCP\Server::get(RootService::class);
    for ($i = 1; $i <= 29; $i++) {
        $name = sprintf('Settings fixture %02d', $i);
        if ($i === 28) $name .= ' ' . str_repeat('LongShelfPath', 9);
        $root = folder($name);
        $roots->saveRoot($owner, '/' . $name, $name, $i !== 28);
    }
} elseif ($mode === 'restricted-picker') {
    $sharing = \OCP\Server::get(RootShareService::class);
    $rootId = (int)grants()[0]['root_id'];
    if ($sharing->recipientSuggestions($owner, $rootId, 'library-reci') !== []) {
        throw new RuntimeException('restricted discovery returned a partial-name match');
    }
    echo "restricted_recipient_discovery_verified=true\n";
} elseif ($mode === 'independent-owners') {
    $sharing = \OCP\Server::get(RootShareService::class);
    $firstGrant = (int)grants()[0]['id'];
    $firstBooks = $sharing->books($recipient, $firstGrant)['items'];
    $users = \OCP\Server::get(\OCP\IUserManager::class);
    $second = 'library-second-owner';
    \OCP\Server::get(\OCP\IUserSession::class)->setUser($users->get($second));
    $folder = \OCP\Server::get(IRootFolder::class)->getUserFolder($second)->newFolder('SameShelf');
    $folder->newFile('example.pdf', folder('LibraryLifecycle')->get('example.pdf')->getContent());
    $root = \OCP\Server::get(RootService::class)->saveRoot($second, '/SameShelf', 'Lifecycle fixture', true);
    \OCP\Server::get(\OCA\Library\Service\LibraryScanner::class)->scan($second, $root['id']);
    $id = (int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=?', [$second])->fetchOne();
    $lists = \OCP\Server::get(PersonalListService::class);
    $list = $lists->create($second, 'Second owner selected book', '');
    $lists->add($second, $list['id'], $list['revision'], [$id]);
    $preview = $sharing->previewGrant($second, $root['id'], $recipient, 'library_only', $list['id']);
    $grant = $sharing->grant($second, $root['id'], $recipient, $preview['rootFileId'], 'library_only', $list['id'], $preview['selectionHash']);
    $secondGrant = (int)$grant['id'];
    $entries = $sharing->received($recipient);
    if (count($entries) !== 2 || count(array_unique(array_column($entries, 'ownerId'))) !== 2
        || array_column($sharing->books($recipient, $secondGrant)['items'], 'id') !== [$id]
        || $sharing->book($recipient, $firstGrant, $id) !== null
        || $sharing->book($recipient, $secondGrant, $firstBooks[0]['id']) !== null) {
        throw new RuntimeException('same-label shelves must stay scoped to their grants');
    }
    $sharing->revoke($second, $secondGrant);
    if ($sharing->visibleGrant($recipient, $secondGrant) !== null || $sharing->books($recipient, $firstGrant)['items'] !== $firstBooks) {
        throw new RuntimeException('revoking one owner grant changed independent access');
    }
    echo "independent_owners_verified=true\n";
} elseif ($mode === 'library-only-list') {
    $root = array_values(array_filter(\OC::$server->get(RootService::class)->listRoots($owner),
        static fn (array $entry): bool => $entry['path'] === '/LibraryLifecycle'))[0] ?? null;
    if ($root === null) throw new RuntimeException('fixture shelf missing');
    $shelf = folder('LibraryLifecycle');
    if (!$shelf->nodeExists('excluded.pdf')) {
        $shelf->newFile('excluded.pdf', $shelf->get('example.pdf')->getContent());
    }
    $scan = \OC::$server->get(\OCA\Library\Service\LibraryScanner::class)->scan($owner, (int)$root['id']);
    if (!empty($scan['errors'])) throw new RuntimeException('fixture scan failed');
    $result = $db->executeQuery('SELECT i.id,f.cached_path FROM *PREFIX*library_items i '
        . 'JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id '
        . 'WHERE i.user_id=? AND f.root_id=? AND f.scan_status=? ORDER BY i.id',
        [$owner, (int)$root['id'], 'indexed']);
    $books = $result->fetchAll();
    $result->closeCursor();
    if (count($books) !== 2) throw new RuntimeException('expected exactly two indexed fixture books');
    $selected = array_values(array_filter($books,
        static fn (array $book): bool => str_ends_with((string)$book['cached_path'], '/example.pdf')))[0] ?? null;
    $excluded = array_values(array_filter($books,
        static fn (array $book): bool => str_ends_with((string)$book['cached_path'], '/excluded.pdf')))[0] ?? null;
    if ($selected === null || $excluded === null) throw new RuntimeException('fixture book identities missing');
    $lists = \OC::$server->get(PersonalListService::class);
    $list = $lists->create($owner, 'One selected fixture book', 'Disposable sharing acceptance');
    $lists->add($owner, (int)$list['id'], (int)$list['revision'], [(int)$selected['id']]);
    $shared = \OC::$server->get(RootShareService::class);
    $stale = $lists->create($owner, 'Stale selection fixture', '');
    try {
        $shared->previewGrant($owner, (int)$root['id'], $otherRecipient, 'library_only', (int)$stale['id']);
        throw new RuntimeException('empty selected list was accepted');
    } catch (InvalidArgumentException $error) {
        if ($error->getMessage() !== 'invalid_selection') throw $error;
    }
    $lists->add($owner, (int)$stale['id'], (int)$stale['revision'], [(int)$selected['id']]);
    $preview = $shared->previewGrant($owner, (int)$root['id'], $otherRecipient, 'library_only', (int)$stale['id']);
    $stale = $lists->find($owner, (int)$stale['id']);
    $lists->add($owner, (int)$stale['id'], (int)$stale['revision'], [(int)$excluded['id']]);
    try {
        $shared->grant($owner, (int)$root['id'], $otherRecipient, (int)$preview['rootFileId'],
            'library_only', (int)$stale['id'], $preview['selectionHash']);
        throw new RuntimeException('stale selection was accepted');
    } catch (InvalidArgumentException $error) {
        if ($error->getMessage() !== 'share_changed') throw $error;
    }
    $stale = $lists->find($owner, (int)$stale['id']);
    $lists->delete($owner, (int)$stale['id'], (int)$stale['revision']);
    echo json_encode(['listId' => (int)$list['id'], 'selectedItemId' => (int)$selected['id'],
        'excludedItemId' => (int)$excluded['id']], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'library-only-check') {
    $grant = array_values(array_filter(grants(), static fn (array $entry): bool => $entry['access_mode'] === 'library_only'))[0] ?? null;
    if ($grant === null) throw new RuntimeException('Library-only grant missing');
    $lists = \OC::$server->get(PersonalListService::class);
    $list = array_values(array_filter($lists->lists($owner),
        static fn (array $entry): bool => $entry['name'] === 'One selected fixture book'))[0] ?? null;
    if ($list === null) throw new RuntimeException('selected list missing');
    $books = $db->executeQuery('SELECT i.id,f.cached_path FROM *PREFIX*library_items i '
        . 'JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id '
        . 'WHERE i.user_id=? AND f.root_id=? ORDER BY i.id', [$owner, (int)$grant['root_id']])->fetchAll();
    $excluded = array_values(array_filter($books,
        static fn (array $book): bool => str_ends_with((string)$book['cached_path'], '/excluded.pdf')))[0] ?? null;
    if ($excluded === null) throw new RuntimeException('excluded fixture book missing');
    $lists->add($owner, (int)$list['id'], (int)$list['revision'], [(int)$excluded['id']]);
    $shared = \OC::$server->get(RootShareService::class);
    $visible = $shared->books($otherRecipient, (int)$grant['id']);
    if (count($visible['items']) !== 1 || $shared->book($otherRecipient, (int)$grant['id'], (int)$excluded['id']) !== null
        || $shared->bookFile($otherRecipient, (int)$grant['id'], (int)$excluded['id']) !== null
        || $shared->bookCover($otherRecipient, (int)$grant['id'], (int)$excluded['id']) !== null
        || $shared->visibleGrant($recipient, (int)$grant['id']) !== null) {
        throw new RuntimeException('Library-only share broadened or leaked to another user');
    }
    $selectedId = (int)$visible['items'][0]['id'];
    assertPublicProjection($shared, $owner, $otherRecipient, (int)$grant['id'], $selectedId);
    $selectedFile = $shared->bookFile($otherRecipient, (int)$grant['id'], $selectedId);
    if ($selectedFile === null) throw new RuntimeException('selected source unavailable');
    $lease = $shared->leaseBookFile($otherRecipient, (int)$grant['id'], $selectedId);
    if ($lease === null) throw new RuntimeException('selected source could not be locked');
    try {
        $selectedFile->move(folder('LibraryLifecycle')->getPath() . '/must-not-move.pdf');
        throw new RuntimeException('source moved while download lease was held');
    } catch (\OCP\Lock\LockedException) {
        // The shared lease prevents replacement before the response opens its stream.
    } finally {
        $lease->close();
    }
    $config = \OC::$server->get(\OCP\IConfig::class);
    $enabled = $config->getAppValue('core', 'shareapi_enabled', 'yes');
    $config->setAppValue('core', 'shareapi_enabled', 'no');
    try {
        if ($shared->visibleGrant($otherRecipient, (int)$grant['id']) !== null
            || $shared->bookFile($otherRecipient, (int)$grant['id'], $selectedId) !== null) {
            throw new RuntimeException('disabled sharing policy was bypassed');
        }
    } finally {
        $config->setAppValue('core', 'shareapi_enabled', $enabled);
    }
    $originalPath = $selectedFile->getPath();
    // Keep a separate cached Node to reproduce the check/open race.
    $staleNode = clone $selectedFile;
    $selectedFile->move(folder('LibraryLifecycle')->getPath() . '/moved-source.pdf');
    $replacement = folder('LibraryLifecycle')->newFile('example.pdf', 'Replacement must never be shared');
    try {
        try {
            $staleLease = new \OCA\Library\Service\SharedFileLease($staleNode);
            $staleLease->close();
            throw new RuntimeException('cached source node authorized a replacement');
        } catch (\RuntimeException $error) {
            if ($error->getMessage() !== 'shared_source_changed') throw $error;
        }
        if ($shared->bookFile($otherRecipient, (int)$grant['id'], $selectedId) !== null
            || $shared->books($otherRecipient, (int)$grant['id'])['items'] !== []) {
            throw new RuntimeException('replacement at old path inherited access');
        }
    } finally {
        $replacement->delete();
        $selectedFile->move($originalPath);
    }
    if ($shared->bookFile($otherRecipient, (int)$grant['id'], $selectedId) === null) {
        throw new RuntimeException('restored selected source unavailable');
    }
    echo json_encode(['grantId' => (int)$grant['id'], 'selectedItemId' => (int)$visible['items'][0]['id'],
        'excludedItemId' => (int)$excluded['id'], 'rootShares' => fileShares('LibraryLifecycle')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'library-only-grant') {
    $root = array_values(array_filter(\OC::$server->get(RootService::class)->listRoots($owner),
        static fn (array $entry): bool => $entry['path'] === '/LibraryLifecycle'))[0] ?? null;
    $list = array_values(array_filter(\OC::$server->get(PersonalListService::class)->lists($owner),
        static fn (array $entry): bool => $entry['name'] === 'One selected fixture book'))[0] ?? null;
    if ($root === null || $list === null) throw new RuntimeException('sharing fixture missing');
    $shared = \OC::$server->get(RootShareService::class);
    $preview = $shared->previewGrant($owner, (int)$root['id'], $otherRecipient, 'library_only', (int)$list['id']);
    $grant = $shared->grant($owner, (int)$root['id'], $otherRecipient, (int)$preview['rootFileId'],
        'library_only', (int)$list['id'], (string)$preview['selectionHash']);
    echo json_encode(['grant' => $grant, 'rootShares' => fileShares('LibraryLifecycle')], JSON_THROW_ON_ERROR), "\n";
} elseif ($mode === 'library-only-account-cleanup') {
    $grant = array_values(array_filter(grants(), static fn (array $entry): bool => $entry['access_mode'] === 'library_only'))[0] ?? null;
    if ($grant === null) throw new RuntimeException('Library-only grant missing');
    \OC::$server->get(\OCA\Library\Service\LibraryCleanupService::class)->deleteAccount($otherRecipient);
    if ((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_share_books WHERE grant_id=?', [(int)$grant['id']])->fetchOne() !== 0
        || \OC::$server->get(RootShareService::class)->visibleGrant($otherRecipient, (int)$grant['id']) !== null) {
        throw new RuntimeException('account cleanup retained access or snapshot rows');
    }
    echo json_encode(['accountCleanup' => true, 'rootShares' => fileShares('LibraryLifecycle')], JSON_THROW_ON_ERROR), "\n";
} else {
    throw new InvalidArgumentException('unknown fixture mode');
}
