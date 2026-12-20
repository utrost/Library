<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\Constants;
use OCP\Collaboration\AutoComplete\AutoCompleteFilterEvent;
use OCP\Collaboration\Collaborators\ISearch as ICollaboratorSearch;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/** Files-backed grants reuse a Files share; Library-only grants expose a fixed list snapshot. */
final class RootShareService {
    private const MANAGED_NOTE_PREFIX = 'Library managed share: ';
    private const LIBRARY_ONLY_LIMIT = 100;
    private const FILES_PAGE_WINDOW = 160;

    public function __construct(
        private IDBConnection $db,
        private RootService $roots,
        private IRootFolder $files,
        private IUserManager $users,
        private IShareManager $shares,
        private ILockingProvider $locks,
        private ICollaboratorSearch $collaborators,
        private IEventDispatcher $events,
        private AuthorDisplayService $authorDisplay,
        private SeriesDisplayService $seriesDisplay,
        private GenreDisplayService $genreDisplay,
        private IConfig $config,
        private IGroupManager $groups,
        private ICrypto $crypto,
        private ?ItemIdentifierReader $identifiers = null,
    ) {
    }

    /** Inspect the exact folder and Files access before the owner confirms a grant. */
    public function previewGrant(string $owner, int $rootId, string $recipient, string $filesMode = 'reuse', int $listId = 0, bool $wholeShelfStatus = false): array {
        $this->assertSharingAvailable();
        $recipientUser = $this->users->get(trim($recipient));
        if ($recipientUser === null || !$recipientUser->isEnabled() || $recipientUser->getUID() === $owner) {
            throw new \InvalidArgumentException('invalid_recipient');
        }
        $recipient = $recipientUser->getUID();
        $root = $this->roots->findRoot($owner, $rootId);
        if ($root === null || !$root['enabled'] || $root['path'] === '/') {
            throw new \InvalidArgumentException('invalid_root');
        }
        $existing = $this->findOwnedGrant($owner, $rootId, $recipient);
        if ($existing !== null) {
            if ($existing['revoked_at'] !== null) {
                throw new \InvalidArgumentException('revocation_pending');
            }
            $status = $this->presentGrant($existing)['status'];
            if ($wholeShelfStatus && $status === 'awaiting-acceptance') throw new \InvalidArgumentException('files_acceptance_pending');
            if ($wholeShelfStatus && $status === 'ready' && $existing['access_mode'] === 'library_only') throw new \InvalidArgumentException('selected_only');
            throw new \InvalidArgumentException(in_array($status, ['ready', 'awaiting-acceptance'], true)
                ? 'already_shared' : 'existing_share_changed');
        }
        $countResult = $this->db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_root_shares WHERE owner_user_id=?', [$owner]);
        $grantCount = (int)$countResult->fetchOne();
        $countResult->closeCursor();
        if ($grantCount >= 100) {
            throw new \InvalidArgumentException('share_limit_reached');
        }
        try {
            $node = $this->files->getUserFolder($owner)->get(ltrim($root['path'], '/'));
        } catch (\Throwable) {
            throw new \InvalidArgumentException('invalid_root');
        }
        if (!$node instanceof Folder || !$node->isReadable() || $node->getMountPoint()->getMountType() === 'shared' || (int)$node->getId() <= 0) {
            throw new \InvalidArgumentException('invalid_root');
        }
        if (!$this->recipientDiscoverable($recipient, (int)$node->getId())) {
            throw new \InvalidArgumentException('invalid_recipient');
        }
        $selection = null;
        if ($filesMode === 'library_only') {
            if (!$this->librarySharingAllowed($owner, $recipient) || !$node->isShareable()) {
                throw new \InvalidArgumentException('sharing_not_allowed');
            }
            $selection = $this->selectedBooks($owner, $rootId, $listId);
        } elseif ($filesMode === 'reuse') {
            $this->requireReadOnlyFilesAccess($owner, $recipient, $node);
        } else {
            throw new \InvalidArgumentException('share_changed');
        }
        return [
            'rootId' => $rootId,
            'rootLabel' => trim((string)$root['label']) ?: $root['path'],
            'rootFileId' => (int)$node->getId(),
            'recipientId' => $recipient,
            'recipientName' => $recipientUser->getDisplayName(),
            'filesMode' => $filesMode,
            'listId' => $listId,
            'selectionHash' => $selection['hash'] ?? '',
            'bookCount' => count($selection['books'] ?? []),
            'scopeName' => $selection['name'] ?? '',
            'reviewBooks' => $selection['reviewBooks'] ?? [],
        ];
    }

    /** Check existing Files access without creating or changing any share. */
    public function eligibleShelves(string $owner, string $recipient): array {
        $this->assertSharingAvailable();
        $user = $this->users->get($recipient);
        if ($user === null || !$user->isEnabled() || $user->getUID() === $owner) {
            throw new \InvalidArgumentException('invalid_recipient');
        }
        $status = [];
        foreach ($this->roots->listEnabledRoots($owner) as $root) {
            if ($root['path'] === '/') continue;
            try {
                $this->previewGrant($owner, $root['id'], $recipient);
                $status[$root['id']] = 'eligible';
            } catch (\InvalidArgumentException $error) {
                $status[$root['id']] = $error->getMessage();
            }
        }
        return $status;
    }

    /** @return array<int, array{id:int, name:string, count:int}> */
    public function shareableLists(string $owner): array {
        $result = $this->db->executeQuery('SELECT l.id,l.name,COUNT(e.id) AS entry_count FROM *PREFIX*library_lists l '
            . 'LEFT JOIN *PREFIX*library_list_entries e ON e.list_id=l.id '
            . 'WHERE l.user_id=? GROUP BY l.id,l.name ORDER BY l.name,l.id LIMIT 200', [$owner]);
        $rows = $result->fetchAll();
        $result->closeCursor();
        return array_map(static fn (array $row): array => ['id' => (int)$row['id'],
            'name' => (string)$row['name'], 'count' => (int)$row['entry_count']], $rows);
    }

    /** Find a likely share target from the index. The sharing review checks live access. */
    public function indexedListShareRoot(string $owner, int $listId): int {
        if ($listId <= 0) return 0;
        $rows = $this->listShareEntries($owner, $listId);
        if ($rows === [] || count($rows) > self::LIBRARY_ONLY_LIMIT) return 0;
        $rootId = (int)$rows[0]['root_id'];
        if ($rootId <= 0) return 0;
        foreach ($rows as $row) {
            if (!$this->isIndexedListBook($row, $rootId)) return 0;
        }
        $root = $this->roots->findRoot($owner, $rootId);
        return $root !== null && $root['enabled'] && $root['path'] !== '/' ? $rootId : 0;
    }

    private function listShareEntries(string $owner, int $listId): array {
        $result = $this->db->executeQuery('SELECT l.name,e.item_id,e.file_id,i.id AS present_item,i.title,i.marked_for_deletion_at, '
            . 'f.root_id,f.scan_status,f.file_id AS current_file_id,f.cached_path FROM *PREFIX*library_lists l '
            . 'INNER JOIN *PREFIX*library_list_entries e ON e.list_id=l.id '
            . 'LEFT JOIN *PREFIX*library_items i ON i.id=e.item_id AND i.user_id=l.user_id '
            . 'LEFT JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=l.user_id '
            . 'WHERE l.user_id=? AND l.id=? ORDER BY e.item_id ASC LIMIT 101', [$owner, $listId]);
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    private function isIndexedListBook(array $row, int $rootId): bool {
        return $row['present_item'] !== null && (int)$row['root_id'] === $rootId
            && $row['scan_status'] === 'indexed' && $row['marked_for_deletion_at'] === null
            && (int)$row['file_id'] === (int)$row['current_file_id'];
    }

    /** @return array{name:string, books:array<int, array{itemId:int,fileId:int}>, reviewBooks:array, hash:string} */
    private function selectedBooks(string $owner, int $rootId, int $listId): array {
        if ($listId <= 0) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        $rows = $this->listShareEntries($owner, $listId);
        if ($rows === [] || count($rows) > self::LIBRARY_ONLY_LIMIT) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        $root = $this->roots->findRoot($owner, $rootId);
        try {
            $rootNode = $root === null ? null : $this->files->getUserFolder($owner)->get(ltrim($root['path'], '/'));
        } catch (\Throwable) {
            $rootNode = null;
        }
        if (!$rootNode instanceof Folder || !$rootNode->isReadable() || !$rootNode->isShareable()) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        $source = ['owner_user_id' => $owner, 'path' => $root['path'], 'root_file_id' => (int)$rootNode->getId()];
        $books = [];
        foreach ($rows as $row) {
            if (!$this->isIndexedListBook($row, $rootId) || $this->ownerFile($source, $row) === null) {
                throw new \InvalidArgumentException('invalid_selection');
            }
            $books[] = ['itemId' => (int)$row['item_id'], 'fileId' => (int)$row['file_id']];
        }
        return ['name' => (string)$rows[0]['name'], 'books' => $books,
            'reviewBooks' => array_map(static fn (array $row): array => ['title' => (string)$row['title'],
                'path' => (string)$row['cached_path']], $rows),
            'hash' => hash('sha256', json_encode($books, JSON_THROW_ON_ERROR))];
    }

    /** @return array<int, array{id: string, label: string}> */
    public function recipientSuggestions(string $owner, int $rootId, string $search): array {
        $search = trim($search);
        if (!mb_check_encoding($search, 'UTF-8') || preg_match('/[\p{Cc}]/u', $search)
            || mb_strlen($search) < 3 || mb_strlen($search) > 160) {
            throw new \InvalidArgumentException('invalid_query');
        }
        if ($rootId === 0) {
            foreach ($this->roots->listEnabledRoots($owner) as $candidate) {
                try { return $this->recipientSuggestions($owner, $candidate['id'], $search); }
                catch (\InvalidArgumentException $error) {
                    if ($error->getMessage() !== 'invalid_root') throw $error;
                }
            }
            return [];
        }
        $root = $this->roots->findRoot($owner, $rootId);
        if ($root === null || !$root['enabled'] || $root['path'] === '/') {
            throw new \InvalidArgumentException('invalid_root');
        }
        try {
            $node = $this->files->getUserFolder($owner)->get(ltrim($root['path'], '/'));
        } catch (\Throwable) {
            throw new \InvalidArgumentException('invalid_root');
        }
        if (!$node instanceof Folder || !$node->isReadable() || $node->getMountPoint()->getMountType() === 'shared'
            || (int)$node->getId() <= 0) {
            throw new \InvalidArgumentException('invalid_root');
        }
        $found = [];
        foreach ($this->collaboratorMatches($search, (int)$node->getId()) as $result) {
            $id = $result['value']['shareWith'] ?? null;
            if (!is_string($id) || $id === $owner || isset($found[$id]) || $this->users->get($id)?->isEnabled() !== true) {
                continue;
            }
            $label = $result['label'] ?? null;
            $found[$id] = ['id' => $id, 'label' => is_string($label) && $label !== '' ? mb_substr($label, 0, 160) : $id];
            if (count($found) >= 8) {
                break;
            }
        }
        return array_values($found);
    }

    /** @return array<string, mixed> */
    public function grant(string $owner, int $rootId, string $recipient, int $expectedRootFileId, string $expectedFilesMode,
        int $listId = 0, string $selectionHash = ''): array {
        $recipient = trim($recipient);
        $recipientUser = $this->users->get($recipient);
        if ($recipient === '' || $recipientUser === null || !$recipientUser->isEnabled()) {
            throw new \InvalidArgumentException('invalid_recipient');
        }
        $recipient = $recipientUser->getUID();
        if ($recipient === $owner) {
            throw new \InvalidArgumentException('invalid_recipient');
        }
        return $this->withLifecycleLock(function () use ($owner, $rootId, $recipient, $expectedRootFileId, $expectedFilesMode, $listId, $selectionHash): array {
            $this->assertSharingAvailable();
            return $this->withRootLock($owner, $rootId,
                fn (): array => $this->withGrantLock($owner, $rootId, $recipient,
                    fn (): array => $this->grantLocked($owner, $rootId, $recipient, $expectedRootFileId, $expectedFilesMode, $listId, $selectionHash)));
        });
    }

    private function grantLocked(string $owner, int $rootId, string $recipient, int $expectedRootFileId, string $expectedFilesMode,
        int $listId, string $selectionHash): array {
        $root = $this->roots->findRoot($owner, $rootId);
        if ($root === null || !$root['enabled'] || $root['path'] === '/') {
            throw new \InvalidArgumentException('invalid_root');
        }
        $existing = $this->findOwnedGrant($owner, $rootId, $recipient);
        if ($existing !== null && $existing['revoked_at'] === null) {
            $current = $this->presentGrant($existing);
            if (!in_array($current['status'], ['ready', 'awaiting-acceptance'], true)) {
                throw new \InvalidArgumentException('existing_share_changed');
            }
            $existingMode = ($existing['access_mode'] ?? 'files') === 'library_only' ? 'library_only'
                : (!empty($existing['managed_share_id']) ? 'create' : 'reuse');
            if ((int)$existing['root_file_id'] !== $expectedRootFileId
                || $existingMode !== $expectedFilesMode
                || ($existingMode === 'library_only' && !$this->snapshotMatches((int)$existing['id'], $selectionHash))) {
                throw new \InvalidArgumentException('share_changed');
            }
            return $current;
        }
        if ($existing !== null) {
            throw new \RuntimeException('revocation_pending');
        }
        $countResult = $this->db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_root_shares WHERE owner_user_id=?', [$owner]);
        $grantCount = (int)$countResult->fetchOne();
        $countResult->closeCursor();
        if ($grantCount >= 100) {
            throw new \InvalidArgumentException('share_limit_reached');
        }
        try {
            $node = $this->files->getUserFolder($owner)->get(ltrim($root['path'], '/'));
        } catch (\Throwable) {
            throw new \InvalidArgumentException('invalid_root');
        }
        if (!$node instanceof Folder || !$node->isReadable() || $node->getMountPoint()->getMountType() === 'shared') {
            throw new \InvalidArgumentException('invalid_root');
        }
        $rootFileId = (int)$node->getId();
        if ($rootFileId <= 0) {
            throw new \InvalidArgumentException('invalid_root');
        }
        if (!$this->recipientDiscoverable($recipient, $rootFileId)) {
            throw new \InvalidArgumentException('invalid_recipient');
        }
        $selection = null;
        if ($expectedFilesMode === 'library_only') {
            if (!$this->librarySharingAllowed($owner, $recipient) || !$node->isShareable()) {
                throw new \InvalidArgumentException('sharing_not_allowed');
            }
            $selection = $this->selectedBooks($owner, $rootId, $listId);
            if (!hash_equals($selection['hash'], $selectionHash)) {
                throw new \InvalidArgumentException('share_changed');
            }
        } elseif ($expectedFilesMode === 'reuse') {
            $this->requireReadOnlyFilesAccess($owner, $recipient, $node);
        } else {
            throw new \InvalidArgumentException('share_changed');
        }
        if ($rootFileId !== $expectedRootFileId) {
            throw new \InvalidArgumentException('share_changed');
        }
        $transactionStarted = false;
        try {
            $this->db->beginTransaction();
            $transactionStarted = true;
            $this->db->executeStatement('INSERT INTO *PREFIX*library_root_shares '
                . '(owner_user_id,recipient_user_id,root_id,root_file_id,managed_share_id,recovery_token,access_mode,scope_name,revoked_at,created_at) '
                . 'VALUES (?,?,?,?,?,?,?,?,?,?)', [$owner, $recipient, $rootId, $rootFileId,
                    null, null, $selection === null ? 'files' : 'library_only', $selection['name'] ?? null, null, time()]);
            $grantId = (int)$this->db->lastInsertId('library_root_shares');
            foreach ($selection['books'] ?? [] as $book) {
                $this->db->executeStatement('INSERT INTO *PREFIX*library_share_books (grant_id,item_id,file_id) VALUES (?,?,?)',
                    [$grantId, $book['itemId'], $book['fileId']]);
            }
            $this->db->commit();
            $transactionStarted = false;
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->rollBack();
            }
            $concurrent = $this->findOwnedGrant($owner, $rootId, $recipient);
            if ($concurrent !== null && $concurrent['revoked_at'] === null) {
                $current = $this->presentGrant($concurrent);
                if (in_array($current['status'], ['ready', 'awaiting-acceptance'], true)) {
                    $concurrentMode = ($concurrent['access_mode'] ?? 'files') === 'library_only' ? 'library_only'
                        : (!empty($concurrent['managed_share_id']) ? 'create' : 'reuse');
                    if ((int)$concurrent['root_file_id'] !== $expectedRootFileId
                        || $concurrentMode !== $expectedFilesMode
                        || ($concurrentMode === 'library_only' && !$this->snapshotMatches((int)$concurrent['id'], $selectionHash))) {
                        throw new \InvalidArgumentException('share_changed', 0, $e);
                    }
                    return $current;
                }
                throw new \InvalidArgumentException('existing_share_changed', 0, $e);
            }
            if ($concurrent !== null) {
                throw new \RuntimeException('revocation_pending', 0, $e);
            }
            throw new \RuntimeException('grant_failed', 0, $e);
        }
        $created = $this->findOwnedGrant($owner, $rootId, $recipient);
        if ($created === null) {
            throw new \RuntimeException('grant_failed');
        }
        return $this->presentGrant($created);
    }

    private function snapshotMatches(int $grantId, string $expectedHash): bool {
        $result = $this->db->executeQuery('SELECT item_id,file_id FROM *PREFIX*library_share_books WHERE grant_id=? ORDER BY item_id', [$grantId]);
        $books = array_map(static fn (array $row): array => ['itemId' => (int)$row['item_id'], 'fileId' => (int)$row['file_id']], $result->fetchAll());
        $result->closeCursor();
        return hash_equals(hash('sha256', json_encode($books, JSON_THROW_ON_ERROR)), $expectedHash);
    }

    /** Revocation hides Library data first; a failed Files cleanup remains retryable. */
    public function revoke(string $owner, int $grantId): bool {
        $grant = $this->findById($grantId);
        if ($grant === null || $grant['owner_user_id'] !== $owner) {
            return false;
        }
        return $this->withRootLock($owner, (int)$grant['root_id'],
            fn (): bool => $this->withGrantLock($owner, (int)$grant['root_id'], (string)$grant['recipient_user_id'],
                fn (): bool => $this->revokeLocked($owner, $grantId)));
    }

    private function revokeLocked(string $owner, int $grantId): bool {
        $grant = $this->findById($grantId);
        if ($grant === null || $grant['owner_user_id'] !== $owner) {
            return false;
        }
        $this->db->executeStatement('UPDATE *PREFIX*library_root_shares SET revoked_at=? WHERE id=? AND owner_user_id=? AND revoked_at IS NULL', [time(), $grantId, $owner]);
        $managedId = (string)($grant['managed_share_id'] ?? '');
        if ($managedId !== '') {
            try {
                $share = $this->shares->getShareById($this->managedShareId($managedId));
                if ($share->getFullId() !== $this->managedShareId($managedId) || !$this->managedShareMatches($share, $grant)) {
                    throw new \RuntimeException('share_identity_changed');
                }
                $this->shares->deleteShare($share);
            } catch (\OCP\Share\Exceptions\ShareNotFound) {
                // The recipient or owner may already have removed the Files share.
            } catch (\Throwable $e) {
                throw new \RuntimeException('file_share_cleanup_pending', 0, $e);
            }
        } elseif (is_string($grant['recovery_token'] ?? null) && $grant['recovery_token'] !== '') {
            $this->cleanupPendingShare($grant);
        }
        $this->db->executeStatement('DELETE FROM *PREFIX*library_share_books WHERE grant_id=?', [$grantId]);
        $this->db->executeStatement('DELETE FROM *PREFIX*library_root_shares WHERE id=? AND owner_user_id=? AND revoked_at IS NOT NULL', [$grantId, $owner]);
        return true;
    }

    public function revokeRoot(string $owner, int $rootId): void {
        $this->withRootLock($owner, $rootId, fn () => $this->revokeRootUnderLock($owner, $rootId));
    }

    /** Call only from a shelf mutation while the matching root lock is held. */
    public function revokeRootUnderLock(string $owner, int $rootId): void {
        $result = $this->db->executeQuery('SELECT id FROM *PREFIX*library_root_shares WHERE owner_user_id=? AND root_id=? ORDER BY id', [$owner, $rootId]);
        $ids = array_map('intval', array_column($result->fetchAll(), 'id'));
        $result->closeCursor();
        foreach ($ids as $id) {
            $grant = $this->findById($id);
            if ($grant !== null && $grant['owner_user_id'] === $owner && (int)$grant['root_id'] === $rootId) {
                $this->withGrantLock($owner, $rootId, (string)$grant['recipient_user_id'],
                    fn (): bool => $this->revokeLocked($owner, $id));
            }
        }
    }

    /** Revoke every Library grant before the app is disabled or uninstalled.
     *
     * Cursor paging keeps the pass bounded in memory. Revoke removes its row only
     * after the exact managed Files share has been removed; an interruption leaves
     * a hidden row that a subsequent pass can retry.
     */
    public function revokeAllForShutdown(): int {
        return $this->withLifecycleLock(function (): int {
            // A concurrent grant has completed before this marker is set. New
            // confirmations fail until Nextcloud enables Library again.
            $this->config->setAppValue('library', 'sharing_shutdown', 'yes');
            return $this->revokeAllForShutdownLocked();
        });
    }

    private function revokeAllForShutdownLocked(): int {
        $cursor = 0;
        $revoked = 0;
        do {
            $result = $this->db->executeQuery('SELECT id,owner_user_id FROM *PREFIX*library_root_shares '
                . 'WHERE id>? ORDER BY id ASC LIMIT 100', [$cursor]);
            $rows = $result->fetchAll();
            $result->closeCursor();
            foreach ($rows as $row) {
                $cursor = (int)$row['id'];
                if ($this->revoke((string)$row['owner_user_id'], $cursor)) {
                    $revoked++;
                }
            }
        } while (count($rows) === 100);
        return $revoked;
    }

    public function allowSharesAfterEnable(): void {
        $this->withLifecycleLock(function (): void {
            $this->config->deleteAppValue('library', 'sharing_shutdown');
        });
    }

    private function assertSharingAvailable(): void {
        if ($this->config->getAppValue('library', 'sharing_shutdown', 'no') === 'yes') {
            throw new \RuntimeException('sharing_unavailable');
        }
    }

    private function withLifecycleLock(callable $operation): mixed {
        $key = 'library/root-share-lifecycle';
        $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            return $operation();
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function owned(string $owner): array {
        $result = $this->db->executeQuery('SELECT s.*,r.path,r.label,r.enabled FROM *PREFIX*library_root_shares s '
            . 'LEFT JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.owner_user_id '
            . 'WHERE s.owner_user_id=? ORDER BY s.id DESC LIMIT 101', [$owner]);
        $rows = $result->fetchAll();
        $result->closeCursor();
        return array_map(fn (array $row): array => $this->presentGrant($row), array_slice($rows, 0, 100));
    }

    /** @return array<int, array<string, mixed>> */
    public function received(string $recipient): array {
        return $this->receivedPage($recipient, 0, 100)['items'];
    }

    /** @return array{items:array<int,array<string,mixed>>,nextCursor:?int,unavailable:array<int,string>} */
    public function receivedPage(string $recipient, int $before, int $limit = 24, bool $showAvailability = false): array {
        $limit = max(1, min(100, $limit));
        $parameters = [$recipient];
        $cursor = '';
        if ($before > 0) {
            $cursor = ' AND s.id < ?';
            $parameters[] = $before;
        }
        $result = $this->db->executeQuery('SELECT s.*,r.path,r.label,r.enabled FROM *PREFIX*library_root_shares s '
            . 'LEFT JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.owner_user_id '
            . 'WHERE s.recipient_user_id=?' . ($showAvailability ? '' : ' AND r.enabled=TRUE AND s.revoked_at IS NULL') . $cursor
            . ' ORDER BY s.id DESC LIMIT ' . ($limit + 1), $parameters);
        try { $rows = $result->fetchAll(); } finally { $result->closeCursor(); }
        $visible = [];
        $unavailable = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $grant = $this->presentGrant($row);
            if (in_array($grant['status'], ['ready', 'awaiting-acceptance'], true)) {
                $visible[] = $grant;
            } elseif ($showAvailability) {
                $unavailable[$grant['status']] = true;
            }
        }
        return ['items'=>$visible, 'unavailable'=>array_keys($unavailable), 'nextCursor'=>count($rows) > $limit ? (int)$rows[$limit - 1]['id'] : null];
    }

    /** @return array<string, mixed>|null */
    public function visibleGrant(string $recipient, int $grantId): ?array {
        $grant = $this->findById($grantId);
        if ($grant === null || $grant['recipient_user_id'] !== $recipient || $grant['revoked_at'] !== null || !$grant['enabled']) {
            return null;
        }
        if ($this->matchingRoot($grant) === null) {
            return null;
        }
        $allowed = ($grant['access_mode'] ?? 'files') === 'library_only'
            ? $this->librarySharingAllowed((string)$grant['owner_user_id'], $recipient)
            : $this->recipientReadOnlyRootNodes($recipient, (int)$grant['root_file_id']) !== [];
        return $allowed ? $grant : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function activeGrants(string $recipient): array {
        if ($recipient === '') return [];
        $result = $this->db->executeQuery('SELECT s.id FROM *PREFIX*library_root_shares s '
            . 'INNER JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.owner_user_id '
            . 'WHERE s.recipient_user_id=? AND s.revoked_at IS NULL AND r.enabled=TRUE ORDER BY s.id DESC', [$recipient]);
        try { $ids = $result->fetchFirstColumn(); }
        finally { $result->closeCursor(); }
        $grants = [];
        foreach ($ids as $id) {
            $grant = $this->visibleGrant($recipient, (int)$id);
            if ($grant !== null) $grants[(int)$id] = $grant;
        }
        return $grants;
    }

    /** The grant was resolved in this request, and the query pinned the source identity and selection. */
    public function readableCandidate(string $recipient, array $grant, array $row, array &$roots): bool {
        if (($grant['access_mode'] ?? '') === 'library_only') return $this->ownerFile($grant, $row) !== null;
        $id = (int)$grant['root_file_id'];
        $roots[$id] ??= $this->recipientReadOnlyRootNodes($recipient, $id);
        return $this->recipientFile($recipient, $grant, $row, $roots[$id]) !== null;
    }

    /** Only Files-backed grants expose the recipient's readable subfolders. */
    public function readableFolders(string $recipient, int $grantId, string $parent): array {
        $grant = $this->visibleGrant($recipient, $grantId);
        if (!$grant || ($grant['access_mode'] ?? '') !== 'files') return [];
        $folders = [];
        foreach ($this->recipientReadOnlyRootNodes($recipient, (int)$grant['root_file_id']) as $root) {
            try {
                $folder = $parent === '' ? $root : $root->get($parent);
                if (!$folder instanceof Folder || !$folder->isReadable()) continue;
                foreach ($folder->getDirectoryListing() as $child) {
                    if ($child instanceof Folder && $child->isReadable()) $folders[$child->getName()] = true;
                }
            } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) {
                continue;
            }
        }
        $names = array_keys($folders);
        natcasesort($names);
        return array_map('strval', array_values($names));
    }

    /** @return array{items: array<int, array<string, mixed>>, nextCursor: int|string|null} */
    public function books(string $recipient, int $grantId, int|string $cursor = 0, string $search = '', array $filters = []): array {
        $grant = $this->visibleGrant($recipient, $grantId);
        if ($grant === null) {
            throw new \OutOfBoundsException('share_not_found');
        }
        $search = trim($search);
        if (!mb_check_encoding($search, 'UTF-8') || preg_match('/[\p{Cc}]/u', $search) === 1
            || ($search !== '' && (mb_strlen($search) < 3 || mb_strlen($search) > 100))) {
            throw new \InvalidArgumentException('invalid_search');
        }
        $libraryOnly = ($grant['access_mode'] ?? 'files') === 'library_only';
        $from = ' FROM *PREFIX*library_items i INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id '
            . 'INNER JOIN *PREFIX*filecache fc ON fc.fileid=f.file_id ';
        if ($libraryOnly) {
            $from .= 'INNER JOIN *PREFIX*library_share_books sb ON sb.grant_id=? AND sb.item_id=i.id AND sb.file_id=f.file_id ';
        }
        $from .= 'WHERE i.user_id=? AND f.root_id=? AND i.marked_for_deletion_at IS NULL AND f.scan_status=? ';
        $params = $libraryOnly ? [$grantId] : [];
        array_push($params, $grant['owner_user_id'], (int)$grant['root_id'], 'indexed');
        $descending = ($filters['sort'] ?? '') === 'newest';
        $order = $descending ? ' DESC' : ' ASC';
        $comparison = $descending ? ' < ? ' : ' > ? ';
        ksort($filters);
        $context = hash('sha256', json_encode(['shared-page', $recipient, $grantId, $search, $filters], JSON_THROW_ON_ERROR));
        if (is_string($cursor)) {
            try {
                [$scope, $position] = explode(':', $this->crypto->decrypt($cursor), 2) + [1 => ''];
            } catch (\Throwable) {
                throw new \InvalidArgumentException('invalid_cursor');
            }
            if (!hash_equals($context, $scope) || !ctype_digit($position) || (int)$position < 1) {
                throw new \InvalidArgumentException('invalid_cursor');
            }
            $cursor = (int)$position;
        }
        if ($cursor > 0) {
            $from .= 'AND i.id' . $comparison;
            $params[] = $cursor;
        }
        $next = null;
        $query = 'SELECT i.id,i.title,i.subtitle,i.creators,i.publisher,i.publication_date,f.file_id,f.cached_path,f.extension' . $from;
        // SQLite's LOWER only folds ASCII. For non-ASCII input, match the bounded
        // page in PHP using the same display names the recipient will see.
        $unicodeSqlite = $this->db->getDatabaseProvider() === 'sqlite' && preg_match('/[^\x00-\x7f]/', $search);
        if ($search !== '' && !$unicodeSqlite) {
            $matches = static fn(string $column): string => "LOWER($column) LIKE ? ESCAPE '!'";
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)) . '%';
            $matchedAuthors = 'SELECT l.item_id FROM *PREFIX*library_item_authors l '
                . 'INNER JOIN *PREFIX*library_authors a ON a.id=l.author_id AND a.user_id=l.user_id '
                . 'WHERE l.user_id=? AND ' . $matches('a.display_name');
            $query .= 'AND (' . $matches('i.title') . ' '
                . "OR (i.author_sync_status IN (0,2) AND i.id IN ({$matchedAuthors})) "
                . "OR ((i.author_sync_status NOT IN (0,2) OR NOT EXISTS (SELECT 1 FROM *PREFIX*library_item_authors l "
                . "WHERE l.user_id=i.user_id AND l.item_id=i.id)) "
                . 'AND ' . $matches('i.creators') . ')) ';
            array_push($params, $pattern, (string)$grant['owner_user_id'], $pattern, $pattern);
        }
        // A facet is always intersected with the owned root and grant snapshot above.
        if (isset($filters['author'])) {
            $query .= 'AND i.author_sync_status IN (0,2) AND EXISTS (SELECT 1 FROM *PREFIX*library_item_authors a '
                . 'WHERE a.user_id=i.user_id AND a.item_id=i.id AND a.author_id=?) ';
            $params[] = $filters['author'];
        }
        if (isset($filters['series'])) {
            $query .= 'AND i.series_sync_status IN (?,?) AND EXISTS (SELECT 1 FROM *PREFIX*library_item_series s '
                . 'WHERE s.user_id=i.user_id AND s.item_id=i.id AND s.series_id=?) ';
            array_push($params, SeriesStorageService::SYNCED, SeriesStorageService::CONFLICT, $filters['series']);
        }
        if (isset($filters['genre'])) {
            $query .= 'AND EXISTS (SELECT 1 FROM *PREFIX*library_item_genres g WHERE g.user_id=i.user_id '
                . 'AND g.item_id=i.id AND g.active=1 AND g.genre_id=?) ';
            $params[] = $filters['genre'];
        }
        $rootNodes = $libraryOnly ? [] : $this->recipientReadOnlyRootNodes($recipient, (int)$grant['root_file_id']);
        $authorized = [];
        $result = $this->db->executeQuery($query . 'ORDER BY i.id' . $order
            . ' LIMIT ' . (self::FILES_PAGE_WINDOW + 1), $params);
        try {
            $rows = $result->fetchAll();
        } finally {
            $result->closeCursor();
        }
        if (!$libraryOnly && count($rows) > self::FILES_PAGE_WINDOW) {
            $rows = array_slice($rows, 0, self::FILES_PAGE_WINDOW);
            $next = $this->crypto->encrypt($context . ':' . (int)$rows[array_key_last($rows)]['id']);
        }
        if ($unicodeSqlite) {
            $rows = $this->authorDisplay->decorate((string)$grant['owner_user_id'], $rows);
            $rows = array_filter($rows, static fn(array $row): bool => mb_stripos((string)$row['title'], $search) !== false
                || mb_stripos((string)($row['displayCreators'] ?? $row['creators']), $search) !== false);
        }
        foreach ($rows as $row) {
            $file = $libraryOnly ? $this->ownerFile($grant, $row) : $this->recipientFile($recipient, $grant, $row, $rootNodes);
            if ($file === null) {
                continue;
            }
            if (count($authorized) === 80) {
                $next = (int)$authorized[79]['id'];
                break;
            }
            $authorized[] = $row;
        }
        $items = array_map(fn (array $row): array => $this->bookProjection($row),
            $unicodeSqlite ? $authorized : $this->authorDisplay->decorate((string)$grant['owner_user_id'], $authorized));
        return ['items' => $items, 'nextCursor' => $next];
    }

    /** @return array<string, mixed>|null */
    public function book(string $recipient, int $grantId, int $itemId, bool $includeLocation = false): ?array {
        $grant = $this->visibleGrant($recipient, $grantId);
        if ($grant === null) {
            return null;
        }
        $libraryOnly = ($grant['access_mode'] ?? 'files') === 'library_only';
        $query = 'SELECT i.id,i.title,i.subtitle,i.creators,i.publisher,i.publication_date,i.description,i.language,i.subjects_json,
            i.classifications_json,i.publication_type,i.publication,i.series_name,i.series_number,i.genre,i.printed_issue,
            i.cover_date_label,i.cover_date_end,i.author_sync_status,i.series_sync_status,f.file_id,f.cached_path,f.extension '
            . 'FROM *PREFIX*library_items i INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id ';
        if ($libraryOnly) {
            $query .= 'INNER JOIN *PREFIX*library_share_books sb ON sb.grant_id=? AND sb.item_id=i.id AND sb.file_id=f.file_id ';
        }
        $query .= 'WHERE i.user_id=? AND f.root_id=? AND i.id=? AND i.marked_for_deletion_at IS NULL AND f.scan_status=?';
        $params = $libraryOnly ? [$grantId] : [];
        array_push($params, $grant['owner_user_id'], (int)$grant['root_id'], $itemId, 'indexed');
        $result = $this->db->executeQuery($query, $params);
        $row = $result->fetch();
        $result->closeCursor();
        if (!is_array($row)) return null;
        $file = $libraryOnly ? $this->ownerFile($grant, $row) : $this->recipientFile($recipient, $grant, $row);
        if ($file === null) return null;
        $location = null;
        if ($includeLocation && !$libraryOnly) {
            try {
                $relative = $this->files->getUserFolder($recipient)->getRelativePath($file->getPath());
                if (is_string($relative) && $relative !== '') $location = '/' . ltrim($relative, '/');
            } catch (\OCP\Files\NotFoundException) {
                // Location is optional when the recipient no longer has a Files folder here.
            }
        }
        $owner = (string)$grant['owner_user_id'];
        $rows = $this->authorDisplay->decorate($owner, [$row]);
        $rows = $this->seriesDisplay->decorate($owner, $rows);
        $row = $this->genreDisplay->decorate($owner, $rows)[0];
        $facetLinks = static fn (array $entries): array => array_map(
            static fn (array $entry): array => ['id' => (int)$entry['id'], 'name' => (string)$entry['name']], $entries
        );
        return $this->bookProjection($row) + [
            'authors' => $facetLinks($row['canonicalAuthors'] ?? []),
            'series' => $facetLinks($row['canonicalSeries'] ?? []),
            'genres' => $facetLinks($row['canonicalGenres'] ?? []),
            'description' => (string)($row['description'] ?? ''),
            'language' => (string)($row['language'] ?? ''),
            'subjects' => $this->subjects($row['subjects_json'] ?? null),
            'classifications' => $this->subjects($row['classifications_json'] ?? null),
            'publicationType' => (string)($row['publication_type'] ?? ''),
            'publication' => (string)($row['publication'] ?? ''),
            'seriesName' => (string)($row['series_name'] ?? ''),
            'seriesNumber' => (string)($row['series_number'] ?? ''),
            'genre' => (string)($row['genre'] ?? ''),
            'printedIssue' => (string)($row['printed_issue'] ?? ''),
            'coverDateLabel' => (string)($row['cover_date_label'] ?? ''),
            'coverDateEnd' => (string)($row['cover_date_end'] ?? ''),
            'identifiers' => array_map(static fn (array $id): array => array_intersect_key($id, array_flip(['scheme', 'displayValue'])),
                $this->identifiers?->itemIdentifiers($itemId) ?? []),
        ] + ($location === null ? [] : ['fileLocation' => $location]);
    }

    public function bookFile(string $recipient, int $grantId, int $itemId): ?File {
        $grant = $this->visibleGrant($recipient, $grantId);
        if ($grant === null) {
            return null;
        }
        return $this->resolveBookFile($recipient, $grant, $itemId);
    }

    /** Lock before rechecking access; keep the lease alive until bytes have been read. */
    public function leaseBookFile(string $recipient, int $grantId, int $itemId): ?SharedFileLease {
        if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
            return null;
        }
        $file = $this->bookFile($recipient, $grantId, $itemId);
        if ($file === null) {
            return null;
        }
        $lease = null;
        try {
            $lease = new SharedFileLease($file);
            $current = $this->bookFile($recipient, $grantId, $itemId);
            if ($current === null || $current->getId() !== $file->getId()
                || $current->getPath() !== $file->getPath()) {
                $lease->close();
                return null;
            }
            return $lease;
        } catch (\Throwable) {
            $lease?->close();
            return null;
        }
    }

    private function resolveBookFile(string $recipient, array $grant, int $itemId): ?File {
        $libraryOnly = ($grant['access_mode'] ?? 'files') === 'library_only';
        $query = 'SELECT f.file_id,f.cached_path FROM *PREFIX*library_items i '
            . 'INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id ';
        if ($libraryOnly) {
            $query .= 'INNER JOIN *PREFIX*library_share_books sb ON sb.grant_id=? AND sb.item_id=i.id AND sb.file_id=f.file_id ';
        }
        $query .= 'WHERE i.user_id=? AND f.root_id=? AND i.id=? AND i.marked_for_deletion_at IS NULL AND f.scan_status=?';
        $params = $libraryOnly ? [(int)$grant['id']] : [];
        array_push($params, $grant['owner_user_id'], (int)$grant['root_id'], $itemId, 'indexed');
        $result = $this->db->executeQuery($query, $params);
        $row = $result->fetch();
        $result->closeCursor();
        return is_array($row) ? ($libraryOnly ? $this->ownerFile($grant, $row) : $this->recipientFile($recipient, $grant, $row)) : null;
    }

    /** Return a cover candidate only after checking the grant and current source access. */
    public function bookCover(string $recipient, int $grantId, int $itemId): ?array {
        $grant = $this->visibleGrant($recipient, $grantId);
        if ($grant === null) {
            return null;
        }
        $file = $this->resolveBookFile($recipient, $grant, $itemId);
        if ($file === null) {
            return null;
        }
        $libraryOnly = ($grant['access_mode'] ?? 'files') === 'library_only';
        $query = 'SELECT i.cover_override_data,i.cover_override_mime_type '
            . 'FROM *PREFIX*library_items i INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id ';
        if ($libraryOnly) {
            $query .= 'INNER JOIN *PREFIX*library_share_books sb ON sb.grant_id=? AND sb.item_id=i.id AND sb.file_id=f.file_id ';
        }
        $query .= 'WHERE i.user_id=? AND f.root_id=? AND i.id=? AND f.file_id=? AND i.marked_for_deletion_at IS NULL AND f.scan_status=?';
        $params = $libraryOnly ? [$grantId] : [];
        array_push($params, $grant['owner_user_id'], (int)$grant['root_id'], $itemId, (int)$file->getId(), 'indexed');
        $result = $this->db->executeQuery($query, $params);
        $row = $result->fetch();
        $result->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        return [
            'file' => $file,
            'overrideData' => (string)($row['cover_override_data'] ?? ''),
            'overrideMime' => (string)($row['cover_override_mime_type'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $grant @param array<string, mixed> $row */
    private function recipientFile(string $recipient, array $grant, array $row, ?array $rootNodes = null): ?File {
        $rootPath = rtrim((string)$grant['path'], '/');
        $cachedPath = '/' . ltrim((string)$row['cached_path'], '/');
        if ($rootPath === '' || !str_starts_with($cachedPath, $rootPath . '/')) {
            return null;
        }
        $relative = substr($cachedPath, strlen($rootPath) + 1);
        if ($relative === '' || in_array('..', explode('/', $relative), true)) {
            return null;
        }
        foreach ($rootNodes ?? $this->recipientReadOnlyRootNodes($recipient, (int)$grant['root_file_id']) as $root) {
            try {
                $file = $root->get($relative);
                $write = Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE;
                if ($file instanceof File && (int)$file->getId() === (int)$row['file_id'] && $file->isReadable()
                    && ($file->getPermissions() & $write) === 0) {
                    return $file;
                }
            } catch (\Throwable) {
                // The source moved or access changed after the catalogue was indexed.
            }
        }
        return null;
    }

    /** Resolve only the selected file through the owner's current, readable shelf. */
    private function ownerFile(array $grant, array $row): ?File {
        $rootPath = rtrim((string)$grant['path'], '/');
        $cachedPath = '/' . ltrim((string)$row['cached_path'], '/');
        if ($rootPath === '' || !str_starts_with($cachedPath, $rootPath . '/')) {
            return null;
        }
        $relative = substr($cachedPath, strlen($rootPath) + 1);
        if ($relative === '' || in_array('..', explode('/', $relative), true)) {
            return null;
        }
        try {
            $root = $this->files->getUserFolder((string)$grant['owner_user_id'])->get(ltrim($rootPath, '/'));
            if (!$root instanceof Folder || (int)$root->getId() !== (int)$grant['root_file_id']
                || !$root->isReadable() || !$root->isShareable() || $root->getMountPoint()->getMountType() === 'shared') {
                return null;
            }
            $file = $root->get($relative);
            return $file instanceof File && (int)$file->getId() === (int)$row['file_id'] && $file->isReadable()
                && $file->isShareable() && $file->getMountPoint()->getMountType() !== 'shared' ? $file : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function requireReadOnlyFilesAccess(string $owner, string $recipient, Folder $folder): void {
        $roots = $this->recipientRootNodes($recipient, (int)$folder->getId());
        $write = Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE;
        if ($roots === []) {
            if ($this->hasPendingInvitation($owner, $recipient, $folder)) {
                throw new \InvalidArgumentException('files_acceptance_pending');
            }
            $mount = $folder->getMountPoint();
            throw new \InvalidArgumentException($mount->getMountType() === 'external' && !$mount->getOption('enable_sharing', true)
                ? 'mount_sharing_disabled' : 'files_access_required');
        }
        foreach ($roots as $root) {
            if (($root->getPermissions() & $write) !== 0) {
                throw new \InvalidArgumentException('recipient_has_writable_access');
            }
        }
    }

    /** An invitation explains what to do next. Only an accepted mount grants access. */
    private function hasPendingInvitation(string $owner, string $recipient, Folder $folder): bool {
        $write = Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE;
        try {
            $invitations = $this->shares->getSharedWith($recipient, IShare::TYPE_USER, $folder);
        } catch (\Exception) {
            return false;
        }
        foreach ($invitations as $share) {
            if ($share->getShareOwner() === $owner && $share->getSharedBy() === $owner
                && $share->getStatus() === IShare::STATUS_PENDING
                && ($share->getPermissions() & (Constants::PERMISSION_READ | $write)) === Constants::PERMISSION_READ) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, Folder> */
    private function recipientRootNodes(string $recipient, int $rootFileId): array {
        try {
            $nodes = $this->files->getUserFolder($recipient)->getById($rootFileId);
            return array_values(array_filter($nodes, static fn ($node): bool => $node instanceof Folder && $node->isReadable()));
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<int, Folder> */
    private function recipientReadOnlyRootNodes(string $recipient, int $rootFileId): array {
        $write = Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE;
        $nodes = $this->recipientRootNodes($recipient, $rootFileId);
        foreach ($nodes as $node) {
            if (($node->getPermissions() & $write) !== 0) {
                return [];
            }
        }
        return $nodes;
    }

    /** Support early development rows that stored an internal user-share ID. */
    private function managedShareId(string $id): string {
        return str_contains($id, ':') ? $id : 'ocinternal:' . $id;
    }

    private function withGrantLock(string $owner, int $rootId, string $recipient, callable $operation): mixed {
        // DBLockingProvider stores keys in VARCHAR(64); include the namespace in the hash.
        $key = hash('sha256', 'library/root-share/' . $owner . "\0" . $rootId . "\0" . $recipient);
        $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            return $operation();
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    /** Use Nextcloud's own sharee visibility rules, including third-party filters. */
    private function recipientDiscoverable(string $recipient, int $rootFileId): bool {
        foreach ($this->collaboratorMatches($recipient, $rootFileId) as $result) {
            if (($result['value']['shareWith'] ?? null) === $recipient) {
                return true;
            }
        }
        return false;
    }

    /** Recheck core sharing restrictions without relying on the recipient's session for owner policy. */
    private function librarySharingAllowed(string $owner, string $recipient): bool {
        if (!$this->config->getSystemValueBool('filelocking.enabled', true)
            || !$this->shares->shareApiEnabled() || $this->shares->sharingDisabledForUser($owner)) {
            return false;
        }
        $ownerUser = $this->users->get($owner);
        $recipientUser = $this->users->get($recipient);
        if ($ownerUser === null || !$ownerUser->isEnabled() || $recipientUser === null || !$recipientUser->isEnabled()) {
            return false;
        }
        if ($this->shares->shareWithGroupMembersOnly()) {
            $allowedGroups = array_diff($this->groups->getUserGroupIds($ownerUser),
                $this->shares->shareWithGroupMembersOnlyExcludeGroupsList());
            return array_intersect($allowedGroups, $this->groups->getUserGroupIds($recipientUser)) !== [];
        }
        return true;
    }

    /** @return array<int, array<string, mixed>> */
    private function collaboratorMatches(string $search, int $rootFileId): array {
        if (method_exists($this->collaborators, 'filteredSearch')) {
            [$results] = $this->collaborators->filteredSearch($search, [IShare::TYPE_USER], false,
                'folder', (string)$rootFileId, 20, 0);
        } else {
            [$results] = $this->collaborators->search($search, [IShare::TYPE_USER], false, 20, 0);
            $event = new AutoCompleteFilterEvent($results, $search, 'folder', (string)$rootFileId,
                null, [IShare::TYPE_USER], 20);
            $this->events->dispatchTyped($event);
            $results = $event->getResults();
        }
        $matches = [];
        foreach (array_merge($results['exact']['users'] ?? [], $results['users'] ?? []) as $result) {
            if (is_array($result) && ($result['value']['shareType'] ?? null) === IShare::TYPE_USER
                && is_string($result['value']['shareWith'] ?? null)) {
                $matches[] = $result;
            }
        }
        return $matches;
    }

    /** Serialize the Files grant lifecycle with path, disable and delete changes. */
    public function withRootLock(string $owner, int $rootId, callable $operation): mixed {
        $key = hash('sha256', 'library/root-share-root/' . $owner . "\0" . $rootId);
        $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            return $operation();
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    /** Only an unchanged share with our exact recovery marker is safe to remove. */
    private function managedShareMatches(IShare $share, array $grant): bool {
        $marker = $grant['recovery_token'] ?? null;
        return is_string($marker) && $marker !== ''
            && $share->getShareType() === IShare::TYPE_USER
            && $share->getShareOwner() === $grant['owner_user_id']
            && $share->getSharedBy() === $grant['owner_user_id']
            && $share->getSharedWith() === $grant['recipient_user_id']
            && $share->getNodeId() === (int)$grant['root_file_id']
            && $share->getPermissions() === Constants::PERMISSION_READ
            && $share->getExpirationDate() === null
            && $share->getNote() === self::MANAGED_NOTE_PREFIX . $marker;
    }

    private function cleanupPendingShare(array $grant): void {
        try {
            $nodes = $this->files->getUserFolder((string)$grant['owner_user_id'])->getById((int)$grant['root_file_id']);
            $node = current(array_filter($nodes, static fn ($entry): bool => $entry instanceof Folder
                && (int)$entry->getId() === (int)$grant['root_file_id']));
            if (!$node instanceof Folder) {
                throw new \RuntimeException('folder_unavailable');
            }
            $matches = [];
            $possible = 0;
            for ($offset = 0; $offset <= 500; $offset += 50) {
                $page = $this->shares->getSharesBy((string)$grant['owner_user_id'], IShare::TYPE_USER, $node, false, 50, $offset, false);
                foreach ($page as $share) {
                    if ($share->getSharedWith() !== $grant['recipient_user_id'] || $share->getShareOwner() !== $grant['owner_user_id']
                        || $share->getSharedBy() !== $grant['owner_user_id'] || $share->getNodeId() !== (int)$grant['root_file_id']) {
                        continue;
                    }
                    $possible++;
                    if ($this->managedShareMatches($share, $grant)) {
                        $matches[] = $share;
                    }
                }
                if (count($page) < 50) {
                    break;
                }
                if ($offset === 500) {
                    throw new \RuntimeException('share_search_limit');
                }
            }
            if (count($matches) > 1) {
                throw new \RuntimeException('ambiguous_managed_share');
            }
            if ($matches !== []) {
                $this->shares->deleteShare($matches[0]);
            } elseif ($possible > 0 || time() - (int)$grant['created_at'] < 60) {
                // Its note may have changed. Keep the row so the owner can
                // inspect Files access; a recent create may still be running.
                throw new \RuntimeException('share_identity_unknown');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('file_share_cleanup_pending', 0, $e);
        }
    }

    /** @param array<string, mixed> $grant */
    private function matchingRoot(array $grant): ?Folder {
        if (!is_string($grant['path'] ?? null) || $grant['path'] === '/') {
            return null;
        }
        $owner = $this->users->get((string)$grant['owner_user_id']);
        if ($owner === null || !$owner->isEnabled()) {
            return null;
        }
        try {
            $node = $this->files->getUserFolder((string)$grant['owner_user_id'])->get(ltrim($grant['path'], '/'));
            return $node instanceof Folder && (int)$node->getId() === (int)$grant['root_file_id']
                && (($grant['access_mode'] ?? 'files') !== 'library_only'
                    || ($node->isReadable() && $node->isShareable() && $node->getMountPoint()->getMountType() !== 'shared')) ? $node : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function findOwnedGrant(string $owner, int $rootId, string $recipient): ?array {
        $result = $this->db->executeQuery('SELECT s.*,r.path,r.label,r.enabled FROM *PREFIX*library_root_shares s '
            . 'LEFT JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.owner_user_id '
            . 'WHERE s.owner_user_id=? AND s.root_id=? AND s.recipient_user_id=?', [$owner, $rootId, $recipient]);
        $row = $result->fetch();
        $result->closeCursor();
        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function findById(int $id): ?array {
        $result = $this->db->executeQuery('SELECT s.*,r.path,r.label,r.enabled FROM *PREFIX*library_root_shares s '
            . 'LEFT JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.owner_user_id WHERE s.id=?', [$id]);
        $row = $result->fetch();
        $result->closeCursor();
        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function presentGrant(array $row): array {
        $recipient = (string)$row['recipient_user_id'];
        $status = 'access-changed';
        if ($row['revoked_at'] !== null) {
            $status = 'cleanup-pending';
        } elseif (($row['enabled'] ?? false) && ($folder = $this->matchingRoot($row)) !== null) {
            if (($row['access_mode'] ?? 'files') === 'library_only'
                ? $this->librarySharingAllowed((string)$row['owner_user_id'], $recipient)
                : $this->recipientReadOnlyRootNodes($recipient, (int)$row['root_file_id']) !== []) {
                $status = 'ready';
            } elseif (is_string($row['managed_share_id'] ?? null) && $row['managed_share_id'] !== '') {
                try {
                    $share = $this->shares->getShareById($this->managedShareId($row['managed_share_id']));
                    if ($share->getShareType() === IShare::TYPE_USER && $share->getShareOwner() === $row['owner_user_id']
                        && $share->getSharedBy() === $row['owner_user_id']
                        && $share->getSharedWith() === $recipient && $share->getNodeId() === (int)$row['root_file_id']
                        && $share->getStatus() === IShare::STATUS_PENDING) {
                        $status = 'awaiting-acceptance';
                    }
                } catch (\Throwable) {
                    // A removed or inaccessible Files share is not ready.
                }
            } elseif (($row['access_mode'] ?? 'files') === 'files'
                && $this->hasPendingInvitation((string)$row['owner_user_id'], $recipient, $folder)) {
                $status = 'awaiting-acceptance';
            }
        }
        return [
            'id' => (int)$row['id'],
            'rootId' => (int)$row['root_id'],
            'rootLabel' => trim((string)($row['label'] ?? '')) ?: 'Shared shelf',
            'ownerId' => (string)$row['owner_user_id'],
            'recipientId' => $recipient,
            'recipientName' => $this->users->get($recipient)?->getDisplayName() ?? $recipient,
            'managedFilesShare' => ($row['managed_share_id'] ?? null) !== null,
            'accessMode' => (string)($row['access_mode'] ?? 'files'),
            'scopeName' => (string)($row['scope_name'] ?? ''),
            'status' => $status,
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function bookProjection(array $row): array {
        return [
            'id' => (int)$row['id'],
            'title' => (string)($row['title'] ?? ''),
            'subtitle' => (string)($row['subtitle'] ?? ''),
            'creators' => (string)($row['displayCreators'] ?? $row['creators'] ?? ''),
            'publisher' => (string)($row['publisher'] ?? ''),
            'publicationDate' => (string)($row['publication_date'] ?? ''),
            'format' => strtoupper((string)($row['extension'] ?? '')),
        ];
    }

    /** @return array<int, string> */
    private function subjects(mixed $json): array {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
