<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\BatchLimitExceededException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class FileIndexService {
    private const COVER_REFRESH_BATCH_LIMIT = 5000;

    public function __construct(
        private IDBConnection $db,
    ) {
    }

    /**
     * @param array<string, mixed> $file
     */
    public function upsertFile(string $userId, int $rootId, array $file, ?array $observation = null, ?callable $oldFileIdUnavailable = null): array {
        $now = time();
        $fileId = (int)$file['fileId'];

        if ($observation !== null && (($observation['userId'] ?? '') !== $userId || (int)($observation['fileId'] ?? 0) !== $fileId)) throw new \InvalidArgumentException('invalid_file_observation');
        $existing = $observation ?? $this->findByFileId($userId, $fileId);
        $relinked = false;
        if ($existing === null && $oldFileIdUnavailable !== null) {
            // Recover an unambiguous Local rename or an older shelf's same-path entry.
            // In both cases the scanner must establish that the former ID is gone.
            $candidate = $this->findUniqueByPath($userId, $rootId, (string)$file['cachedPath']);
            if ($candidate !== null && ($this->db->executeQuery('SELECT CASE WHEN filing_rule<>0 THEN \'managed\' ELSE sync_mode END FROM *PREFIX*library_roots WHERE user_id=? AND id=?',[$userId,$rootId])->fetchOne() ?: 'legacy') !== 'legacy'
                && (!isset($candidate['localIdentity'],$file['localIdentity']) || !hash_equals($candidate['localIdentity'],$file['localIdentity']))) {
                $candidate = null;
            }
            if (isset($candidate['localSample'], $file['localSample'])
                && !hash_equals($candidate['localSample'], $file['localSample'])) {
                $candidate = null;
            }
            if ($candidate === null && isset($file['localIdentity'])) {
                $candidates = $this->db->executeQuery('SELECT * FROM *PREFIX*library_files WHERE user_id=? AND root_id=? AND local_identity=? AND scan_status IN (?,?) LIMIT 2',
                    [$userId, $rootId, $file['localIdentity'], 'indexed', 'missing'])->fetchAllAssociative();
                if (count($candidates) === 1) $candidate = $this->normalizeIndexRow($candidates[0]);
            }
            if ($candidate !== null && (int)$candidate['fileId'] !== $fileId
                && strtolower((string)$candidate['extension']) === strtolower((string)$file['extension'])
                && $oldFileIdUnavailable((int)$candidate['fileId'])) {
                $existing = $candidate;
                $relinked = true;
            }
        }
        // Only an insert or a move to another root can create a file row under
        // a deleted root. Keep unchanged-file scans on their existing fast path.
        $guarded = $existing === null || (int)$existing['rootId'] !== $rootId || $relinked;
        if ($guarded) $this->db->beginTransaction();
        try {
            if ($guarded) RootLifetimeGuard::lock($this->db, $userId, $rootId);
            if ($guarded || $existing['cachedPath'] !== $file['cachedPath']) {
                // Publication paths are reserved until re-linking and source cleanup finish.
                $held = $this->db->executeQuery('SELECT library_file_id FROM *PREFIX*library_filing_paths WHERE user_id=? AND path_hash=?',
                    [$userId, hash('sha256', $file['cachedPath'])])->fetchOne();
                if ($held !== false) {
                    if ($guarded) $this->db->commit();
                    return ['id'=>(int)$held, 'changeStatus'=>'filing'];
                }
            }

            if ($existing !== null) {
                $previousScanStatus = $existing['scanStatus'];
                $previousScanError = $existing['scanError'];
                $previousMetadataInputFingerprint = $existing['metadataInputFingerprint'];
                $previousMetadataExtractorRevision = $existing['metadataExtractorRevision'];
                $pathChanged = (string)$existing['cachedPath'] !== (string)$file['cachedPath'] || (int)$existing['rootId'] !== $rootId;
                $qb = $this->db->getQueryBuilder();
                $update = $qb->update('library_files')
                    ->set('root_id', $qb->createNamedParameter($rootId))
                    ->set('cached_path', $qb->createNamedParameter((string)$file['cachedPath']))
                    ->set('mime_type', $qb->createNamedParameter((string)$file['mimeType']))
                    ->set('extension', $qb->createNamedParameter($file['extension']))
                    ->set('etag', $qb->createNamedParameter($file['etag']))
                    ->set('mtime', $qb->createNamedParameter($file['mtime']))
                    ->set('size', $qb->createNamedParameter($file['size']))
                    ->set('scan_status', $qb->createNamedParameter('indexed'))
                    ->set('scan_error', $qb->createNamedParameter(null))
                    ->set('last_scanned_at', $qb->createNamedParameter($now))
                    ->set('updated_at', $qb->createNamedParameter($now))
                    ->where($qb->expr()->eq('id', $qb->createNamedParameter($existing['id'])))
                    ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
                if (array_key_exists('localRevision', $file)) {
                    $update->set('local_identity', $qb->createNamedParameter($file['localIdentity']))
                        ->set('local_revision', $qb->createNamedParameter($file['localRevision']))
                        ->set('local_sample', $qb->createNamedParameter($file['localSample']));
                }
                if ($relinked) {
                    $update->set('file_id', $qb->createNamedParameter($fileId))
                        ->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter((int)$existing['fileId'])))
                        ->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter($rootId)))
                        ->andWhere($qb->expr()->eq('cached_path', $qb->createNamedParameter((string)$existing['cachedPath'])));
                } else {
                    // An observation from before a root move must not move the
                    // same file row back under a root that was just deleted.
                    $update->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter((int)$existing['fileId'])))
                        ->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter((int)$existing['rootId'])));
                }
                $affected = $update->executeStatement();
                if ($relinked) {
                    if ($affected !== 1) {
                        throw new \RuntimeException('File identity changed during reconciliation; retry the scan');
                    }
                    // List entries retain the Nextcloud file ID as a guard against
                    // stale item references. Keep that guard aligned with the
                    // unchanged Library item and file row IDs.
                    $this->db->executeStatement(
                        'UPDATE *PREFIX*library_list_entries SET file_id = ? WHERE item_id IN (SELECT id FROM *PREFIX*library_items WHERE user_id = ? AND library_file_id = ?)',
                        [$fileId, $userId, (int)$existing['id']],
                    );
                } elseif ($affected === 0) {
                    // MySQL may report zero for an unchanged row. Verify that it
                    // still has this identity before using the stale observation.
                    $current = $this->findByFileId($userId, $fileId);
                    if ($current === null || (int)$current['id'] !== (int)$existing['id']
                        || (int)$current['rootId'] !== $rootId
                        || (string)$current['cachedPath'] !== (string)$file['cachedPath']
                        || (string)$current['etag'] !== (string)$file['etag']) {
                        throw new \RuntimeException('File index changed during scan; retry the file');
                    }
                }
                // A move in Files retains its catalogue row, which can predate the shelf's filing cutoff.
                // A nested shelf taking over the same path is a configuration change, not a physical move.
                if ($affected === 1 && (int)$existing['rootId'] !== $rootId && $existing['cachedPath'] !== $file['cachedPath']) {
                    ManagedShelfEvents::arrived($this->db, $userId, $rootId, (int)$existing['id']);
                }
                $updated = [...$existing, ...$file, 'rootId' => $rootId, 'fileId' => $fileId, 'scanStatus' => 'indexed',
                    'scanError' => null, 'lastScannedAt' => $now, 'updatedAt' => $now];
                $updated['changeStatus'] = $relinked ? 'relinked' : ($pathChanged ? 'path_updated' : 'unchanged');
                $updated['sourceChanged'] = $existing['etag'] !== $file['etag']
                    || (int)$existing['mtime'] !== (int)$file['mtime'] || (int)$existing['size'] !== (int)$file['size'];
                $updated['previousScanStatus'] = $previousScanStatus;
                $updated['previousScanError'] = $previousScanError;
                $updated['previousMetadataInputFingerprint'] = $previousMetadataInputFingerprint;
                $updated['previousMetadataExtractorRevision'] = $previousMetadataExtractorRevision;
                if ($guarded) $this->db->commit();
                return $updated;
            }

            $qb = $this->db->getQueryBuilder();
            $qb->insert('library_files')
                ->values([
                    'user_id' => $qb->createNamedParameter($userId),
                    'root_id' => $qb->createNamedParameter($rootId),
                    'file_id' => $qb->createNamedParameter($fileId),
                    'cached_path' => $qb->createNamedParameter((string)$file['cachedPath']),
                    'mime_type' => $qb->createNamedParameter((string)$file['mimeType']),
                    'extension' => $qb->createNamedParameter($file['extension']),
                    'etag' => $qb->createNamedParameter($file['etag']),
                    'mtime' => $qb->createNamedParameter($file['mtime']),
                    'size' => $qb->createNamedParameter($file['size']),
                    'scan_status' => $qb->createNamedParameter('indexed'),
                    'scan_error' => $qb->createNamedParameter(null),
                    'last_scanned_at' => $qb->createNamedParameter($now),
                    ...(!isset($file['localRevision']) ? [] : [
                        'local_identity' => $qb->createNamedParameter($file['localIdentity']),
                        'local_revision' => $qb->createNamedParameter($file['localRevision']),
                        'local_sample' => $qb->createNamedParameter($file['localSample']),
                    ]),
                    'created_at' => $qb->createNamedParameter($now),
                    'updated_at' => $qb->createNamedParameter($now),
                ])
                ->executeStatement();

            $created = $this->findByFileId($userId, $fileId);
            if ($created === null) {
                throw new \RuntimeException('Inserted library file could not be read back');
            }
            $created['changeStatus'] = 'added';
            $created['previousScanStatus'] = null;
            $created['previousMetadataInputFingerprint'] = null;
            $created['previousMetadataExtractorRevision'] = null;
            if ($guarded) $this->db->commit();
            return $created;
        } catch (\Throwable $e) {
            if ($guarded) $this->db->rollBack();
            throw $e;
        }
    }

    /** A non-unique path is unsafe to use as an identity recovery key. */
    private function findUniqueByPath(string $userId, int $rootId, string $path): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id', 'root_id', 'file_id', 'cached_path', 'mime_type', 'extension', 'etag', 'mtime', 'size', 'scan_status', 'scan_error', 'metadata_input_fingerprint', 'metadata_extractor_revision', 'last_scanned_at', 'local_identity', 'local_revision', 'local_sample')
            ->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter($rootId)))
            ->andWhere($qb->expr()->eq('cached_path', $qb->createNamedParameter($path)))
            ->executeQuery();
        $match = null;
        $ambiguous = false;
        while ($row = $result->fetch()) {
            // Database collations may compare paths case insensitively. Nextcloud
            // paths are identity keys here only when their bytes match exactly.
            if ((string)$row['cached_path'] !== $path) {
                continue;
            }
            if ($match !== null) {
                $ambiguous = true;
                break;
            }
            $match = $row;
        }
        $result->closeCursor();
        if ($ambiguous) {
            throw new \RuntimeException('Multiple Library records have the same path; resolve them before scanning this file');
        }
        return $match === null ? null : $this->normalizeIndexRow($match);
    }

    /** Avoid path lookups for every file on a root's first import. */
    public function hasFilesForRoot(string $userId, int $rootId): bool {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id')->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter($rootId)))
            ->setMaxResults(1)->executeQuery();
        $found = $result->fetchOne() !== false;
        $result->closeCursor();
        return $found;
    }

    public function markMetadataProcessed(string $userId, int $libraryFileId, string $fingerprint, string $revision): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_files')
            ->set('metadata_input_fingerprint', $qb->createNamedParameter($fingerprint))
            ->set('metadata_extractor_revision', $qb->createNamedParameter($revision))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryFileId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    public function ocrMetadataHash(string $userId, int $libraryFileId): ?string {
        $hash = $this->db->executeQuery('SELECT ocr_metadata_sha256 FROM *PREFIX*library_files WHERE user_id=? AND id=?', [$userId, $libraryFileId])->fetchOne();
        return is_string($hash) ? $hash : null;
    }

    public function markAsSidecar(string $userId, int $libraryFileId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_files')
            ->set('scan_status', $qb->createNamedParameter('sidecar'))
            ->set('scan_error', $qb->createNamedParameter(null))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryFileId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    public function markScanError(string $userId, int $libraryFileId, string $message, ?string $fingerprint = null, ?string $revision = null): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_files')
            ->set('scan_status', $qb->createNamedParameter('metadata_error'))
            ->set('scan_error', $qb->createNamedParameter(mb_substr($message, 0, 1024)))
            ->set('metadata_input_fingerprint', $qb->createNamedParameter($fingerprint))
            ->set('metadata_extractor_revision', $qb->createNamedParameter($revision))
            ->set('last_scanned_at', $qb->createNamedParameter(time()))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryFileId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    public function markMissingRecheckError(string $userId, int $libraryFileId, string $message): void {
        $message = str_starts_with($message, 'missing recheck failed') ? $message : 'missing recheck failed: ' . $message;
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_files')
            ->set('scan_status', $qb->createNamedParameter('missing'))
            ->set('scan_error', $qb->createNamedParameter(mb_substr($message, 0, 1024)))
            ->set('last_scanned_at', $qb->createNamedParameter(time()))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryFileId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    /** Verify all unseen rows before applying any missing transitions. */
    public function markMissingExcept(string $userId, int $rootId, array $seenLibraryFileIds, callable $confirmAbsent): int {
        return $this->markMissingUnderPathExcept($userId, $rootId, '/', $seenLibraryFileIds, $confirmAbsent);
    }

    public function markMissingUnderPathExcept(string $userId, int $rootId, string $directory, array $seenLibraryFileIds, callable $confirmAbsent): int {
        $seen = array_fill_keys($seenLibraryFileIds, true);
        $prefix = rtrim($directory, '/') . '/';
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'file_id', 'cached_path', 'scan_status')->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter($rootId)))
            ->andWhere($qb->expr()->notIn('scan_status', $qb->createNamedParameter(['missing','sidecar','filing'], IQueryBuilder::PARAM_STR_ARRAY)));
        if ($prefix !== '/') $qb->andWhere($qb->expr()->like('cached_path', $qb->createNamedParameter($this->db->escapeLikeParameter($prefix) . '%')));
        $rows = $qb->executeQuery();
        $candidates = [];
        try {
            while ($row = $rows->fetch()) {
                if (!isset($seen[(int)$row['id']]) && str_starts_with($row['cached_path'], $prefix)) $candidates[] = $row;
            }
        } finally {
            $rows->closeCursor();
        }
        foreach ($candidates as $row) {
            if (!$confirmAbsent((int)$row['file_id'], $row['cached_path'])) {
                throw new \RuntimeException('Unvisited catalogue file is still present or its absence could not be verified');
            }
        }
        if ($candidates === []) return 0;
        $missing = 0;
        $this->db->beginTransaction();
        try {
            foreach ($candidates as $row) {
                $qb = $this->db->getQueryBuilder();
                $changed = $qb->update('library_files')
                    ->set('scan_status', $qb->createNamedParameter('missing'))
                    ->set('scan_error', $qb->createNamedParameter('Source absence verified during scan'))
                    ->set('updated_at', $qb->createNamedParameter(time()))
                    ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                    ->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter($rootId)))
                    ->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($row['id'])))
                    ->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($row['file_id'])))
                    ->andWhere($qb->expr()->eq('cached_path', $qb->createNamedParameter($row['cached_path'])))
                    ->andWhere($qb->expr()->eq('scan_status', $qb->createNamedParameter($row['scan_status'])))
                    ->executeStatement();
                if ($changed !== 1) throw new \RuntimeException('Catalogue identity changed during missing-file reconciliation');
                $this->wakeMissing($userId,(int)$row['id']);
                ++$missing;
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $missing;
    }

    private function wakeMissing(string $uid,int $libraryFileId): void {
        $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET status='pending',due_at=0,generation=generation+1 WHERE user_id=? AND item_id IN (SELECT id FROM *PREFIX*library_items WHERE user_id=? AND library_file_id=?)",[$uid,$uid,$libraryFileId]);
    }

    public function markMissingAtPath(string $userId, int $rootId, string $path): int {
        $qb = $this->db->getQueryBuilder();
        $changed=$qb->update('library_files')
            ->set('scan_status', $qb->createNamedParameter('missing'))
            ->set('scan_error', $qb->createNamedParameter('File was not found during the latest incremental scan'))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter($rootId)))
            ->andWhere($qb->expr()->eq('cached_path', $qb->createNamedParameter($path)))
            ->andWhere($qb->expr()->neq('scan_status', $qb->createNamedParameter('missing')))
            ->andWhere($qb->expr()->neq('scan_status', $qb->createNamedParameter('sidecar')))
            ->executeStatement();
        if ($changed) {
            foreach ($this->db->executeQuery('SELECT id FROM *PREFIX*library_files WHERE user_id=? AND root_id=? AND cached_path=?',[$userId,$rootId,$path])->fetchFirstColumn() as $id) $this->wakeMissing($userId,(int)$id);
        }
        return $changed;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listFiles(string $userId): array {
        $rootLabels = $this->rootLabelsById($userId);

        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id', 'root_id', 'file_id', 'cached_path', 'mime_type', 'extension', 'scan_status', 'scan_error', 'last_scanned_at')
            ->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('cached_path', 'ASC')
            ->executeQuery();

        $files = [];
        while ($row = $result->fetch()) {
            $files[] = $this->normalizeFileRow($row, $rootLabels);
        }
        $result->closeCursor();

        return $files;
    }

    /** @return array<string, int> */
    public function fileStatusCounts(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('scan_status')->selectAlias($qb->func()->count('*'), 'item_count')
            ->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->groupBy('scan_status')->executeQuery();
        $counts = ['total' => 0];
        while ($row = $result->fetch()) {
            $count = (int)$row['item_count'];
            $counts[(string)$row['scan_status']] = $count;
            $counts['total'] += $count;
        }
        $result->closeCursor();
        return $counts;
    }

    /** @return array<int, int> Publication counts keyed by root ID. */
    public function publicationCountsByRoot(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('f.root_id')
            ->selectAlias($qb->createFunction('COUNT(i.id)'), 'publication_count')
            ->from('library_files', 'f')
            ->innerJoin('f', 'library_items', 'i', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->where($qb->expr()->eq('f.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('sidecar')))
            ->groupBy('f.root_id')
            ->executeQuery();

        $counts = [];
        while ($row = $result->fetch()) {
            $counts[(int)$row['root_id']] = (int)$row['publication_count'];
        }
        $result->closeCursor();
        return $counts;
    }

    /**
     * Return only explicitly requested catalogue item IDs owned by this user.
     * Invalid input fails closed; an oversized explicit batch is rejected.
     *
     * @return array<int, int>
     */
    public function coverRefreshItemIds(string $userId, mixed $itemIds): array {
        if (!is_array($itemIds) || $itemIds === []) {
            return [];
        }
        if (count($itemIds) > self::COVER_REFRESH_BATCH_LIMIT) {
            throw new BatchLimitExceededException(self::COVER_REFRESH_BATCH_LIMIT);
        }

        $ids = [];
        foreach ($itemIds as $candidate) {
            if (!is_int($candidate) && (!is_string($candidate) || preg_match('/^[1-9][0-9]*$/D', $candidate) !== 1)) {
                return [];
            }
            $id = (int)$candidate;
            if ($id < 1 || $id > 2147483647) {
                return [];
            }
            $ids[$id] = $id;
        }

        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id')
            ->from('library_items')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('id', $qb->createNamedParameter(array_values($ids), IQueryBuilder::PARAM_INT_ARRAY)))
            ->executeQuery();
        $owned = [];
        while ($row = $result->fetch()) {
            $owned[(int)$row['id']] = true;
        }
        $result->closeCursor();
        return array_values(array_filter($ids, static fn (int $id): bool => isset($owned[$id])));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function metadataErrorFiles(string $userId, ?int $rootId = null, array $reasons = []): array {
        return $this->filesWithScanStatus($userId, 'metadata_error', $rootId, $reasons);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function missingFiles(string $userId): array {
        $rootLabels = $this->rootLabelsById($userId);
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id', 'root_id', 'file_id', 'cached_path', 'mime_type', 'extension', 'scan_status', 'scan_error', 'last_scanned_at')
            ->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('scan_status', $qb->createNamedParameter('missing')))
            ->orderBy('last_scanned_at', 'ASC')
            ->executeQuery();

        $files = [];
        while ($row = $result->fetch()) {
            $files[] = $this->normalizeFileRow($row, $rootLabels);
        }
        $result->closeCursor();

        return $files;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function filesWithScanStatus(string $userId, string $scanStatus, ?int $rootId = null, array $reasons = []): array {
        $rootLabels = $this->rootLabelsById($userId);
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'root_id', 'file_id', 'cached_path', 'mime_type', 'extension', 'scan_status', 'scan_error', 'last_scanned_at')
            ->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('scan_status', $qb->createNamedParameter($scanStatus)));
        if ($rootId !== null) $qb->andWhere($qb->expr()->eq('root_id', $qb->createNamedParameter($rootId)));
        if ($reasons !== []) $qb->andWhere($qb->expr()->in('scan_error', $qb->createNamedParameter($reasons, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $qb->orderBy('last_scanned_at', 'ASC')
            ->executeQuery();

        $files = [];
        while ($row = $result->fetch()) {
            $files[] = $this->normalizeFileRow($row, $rootLabels);
        }
        $result->closeCursor();

        return $files;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $rootLabels
     * @return array<string, mixed>
     */
    private function normalizeFileRow(array $row, array $rootLabels): array {
        $rootId = (int)$row['root_id'];
        return [
            'id' => (int)$row['id'],
            'rootId' => $rootId,
            'rootLabel' => $rootLabels[$rootId] ?? ('root #' . $rootId),
            'fileId' => (int)$row['file_id'],
            'cachedPath' => (string)$row['cached_path'],
            'mimeType' => (string)$row['mime_type'],
            'extension' => $row['extension'] !== null ? (string)$row['extension'] : '',
            'scanStatus' => (string)$row['scan_status'],
            'scanError' => $row['scan_error'] !== null ? SafeDiagnostics::sanitizePublicError((string)$row['scan_error']) : '',
            'lastScannedAt' => (int)$row['last_scanned_at'],
        ];
    }

    private function rootLabelsById(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id', 'label', 'path')
            ->from('library_roots')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();

        $labels = [];
        while ($row = $result->fetch()) {
            $labels[(int)$row['id']] = $row['label'] ?: (string)$row['path'];
        }
        $result->closeCursor();

        return $labels;
    }

    public function findByFileId(string $userId, int $fileId): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id', 'root_id', 'file_id', 'cached_path', 'mime_type', 'extension', 'etag', 'mtime', 'size', 'scan_status', 'scan_error', 'metadata_input_fingerprint', 'metadata_extractor_revision', 'last_scanned_at', 'local_identity', 'local_revision', 'local_sample')
            ->from('library_files')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId)))
            ->executeQuery();

        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }

        return $this->normalizeIndexRow($row);
    }

    /** A scan page's previous observations, bounded and scoped to its owner. */
    public function findByFileIds(string $uid, array $ids): array {
        if ($ids === [] || count($ids) > 200) return [];
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('*')->from('library_files')
            ->where($qb->expr()->eq('user_id',$qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->in('file_id',$qb->createNamedParameter(array_map('intval',$ids),IQueryBuilder::PARAM_INT_ARRAY)))->executeQuery();
        $files=[];
        while ($row=$result->fetch()) $files[(int)$row['file_id']]=['userId'=>$uid,...$this->normalizeIndexRow($row)];
        $result->closeCursor();return $files;
    }

    private function normalizeIndexRow(array $row): array {
        return [
            'id' => (int)$row['id'],
            'rootId' => (int)$row['root_id'],
            'fileId' => (int)$row['file_id'],
            'localIdentity' => $row['local_identity'] ?? null,
            'localRevision' => $row['local_revision'] ?? null,
            'localSample' => $row['local_sample'] ?? null,
            'cachedPath' => (string)$row['cached_path'],
            'mimeType' => (string)$row['mime_type'],
            'extension' => $row['extension'] !== null ? (string)$row['extension'] : '',
            'etag' => $row['etag'] !== null ? (string)$row['etag'] : '',
            'mtime' => $row['mtime'] !== null ? (int)$row['mtime'] : null,
            'size' => $row['size'] !== null ? (int)$row['size'] : null,
            'scanStatus' => (string)$row['scan_status'],
            'metadataInputFingerprint' => $row['metadata_input_fingerprint'] !== null ? (string)$row['metadata_input_fingerprint'] : null,
            'metadataExtractorRevision' => $row['metadata_extractor_revision'] !== null ? (string)$row['metadata_extractor_revision'] : null,
            'scanError' => $row['scan_error'] !== null ? SafeDiagnostics::sanitizePublicError((string)$row['scan_error']) : '',
            'lastScannedAt' => (int)$row['last_scanned_at'],
        ];
    }
}
