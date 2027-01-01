<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Metadata\ScannerMetadataFields;
use OCP\IDBConnection;
use OCP\IConfig;

final class SavedCollectionService {
    private const ALLOWED_FILTERS = [
        'q',
        'searchScope',
        'type',
        'periodicalOnly',
        'publication',
        'publisher',
        'year',
        'creator',
        'genreId',
        'format',
        'tag',
        'shelf',
        'folder',
        'status',
        'workflowStatus',
        'subject',
        'subjectFilters',
        'presence', 'rules', 'language', 'authorId', 'seriesId', 'share', 'sharedFolder', 'recentlyOpened', 'markedForDeletion', 'noDate', 'noDescription', 'unsupportedContainer', 'titleFromFilename',
        'classification', 'classificationBranch',
        'manuallyEdited',
        'scannerConflicts',
        'starred',
        'needsMetadata',
        'coverReview',
        'noCreator',
        'noPublication',
        'weakMetadata',
        'unreviewedImports',
        'sort',
    ];

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
    ) {
    }

    /**
     * @return array<int, array{id:int,name:string,filters:array<string, string>,createdAt:int,updatedAt:int}>
     */
    public function listCollections(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('*')
            ->from('library_saved_collections')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('name', 'ASC')
            ->executeQuery();

        $pins = array_flip($this->config->getUserKeys($userId, 'library'));
        $collections = [];
        while ($row = $result->fetch()) {
            $collections[] = $this->normalizeRow($row) + ['pinned' => isset($pins['pinned_collection_' . $row['id']])];
        }
        $result->closeCursor();
        return $collections;
    }

    public function saveCollection(string $userId, string $name, array $filters): array {
        $name = $this->normalizeName($name);
        $filters = $this->normalizeFilters($filters);
        if ($name === '' || $filters === []) {
            return ['id' => 0, 'name' => $name, 'filters' => $filters, 'createdAt' => 0, 'updatedAt' => 0];
        }

        $now = time();
        $existing = $this->findByName($userId, $name);
        $encoded = json_encode($filters, JSON_THROW_ON_ERROR);
        if ($existing !== null) {
            $qb = $this->db->getQueryBuilder();
            $qb->update('library_saved_collections')
                ->set('filters_json', $qb->createNamedParameter($encoded))
                ->set('updated_at', $qb->createNamedParameter($now))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'])))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->executeStatement();
            return $this->findByName($userId, $name) ?? $existing;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->insert('library_saved_collections')
            ->values([
                'user_id' => $qb->createNamedParameter($userId),
                'name' => $qb->createNamedParameter($name),
                'filters_json' => $qb->createNamedParameter($encoded),
                'created_at' => $qb->createNamedParameter($now),
                'updated_at' => $qb->createNamedParameter($now),
            ])
            ->executeStatement();

        return $this->findByName($userId, $name) ?? ['id' => 0, 'name' => $name, 'filters' => $filters, 'createdAt' => $now, 'updatedAt' => $now];
    }

    public function pin(string $uid, int $id, bool $pinned): bool {
        $result = $this->db->executeQuery('SELECT id FROM *PREFIX*library_saved_collections WHERE user_id=? AND id=?', [$uid, $id]);
        $owned = (bool)$result->fetch();
        $result->closeCursor();
        if (!$owned) return false;
        $key = 'pinned_collection_' . $id;
        if ($pinned) $this->config->setUserValue($uid, 'library', $key, '1');
        else $this->config->deleteUserValue($uid, 'library', $key);
        return true;
    }

    public function deleteCollection(string $userId, int $collectionId): void {
        $this->config->deleteUserValue($userId, 'library', 'pinned_collection_' . $collectionId);
        $qb = $this->db->getQueryBuilder();
        $qb->delete('library_saved_collections')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($collectionId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, string>
     */
    public function normalizeFilters(array $filters): array {
        $normalized = [];
        foreach (self::ALLOWED_FILTERS as $key) {
            if ($key === 'rules') {
                $value = CatalogueRules::normalize($filters[$key] ?? '');
                if ($value !== '') $normalized[$key] = $value;
                continue;
            }
            if ($key === 'presence') {
                $value = ValuePresence::normalize($filters[$key] ?? '');
                if ($value !== '') $normalized[$key] = $value;
                continue;
            }
            $value = trim((string)($filters[$key] ?? ''));
            if ($key === 'searchScope' && !in_array($value, CatalogueSearch::SCOPES, true)) continue;
            if ($value === '' || ($key === 'sort' && $value === 'title')) {
                continue;
            }
            if ($key === 'subjectFilters') {
                $labels = SubjectTopics::filters(['subjectFilters' => $value]);
                if ($labels) $normalized[$key] = json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } else {
                $limit = $key === 'publisher' ? ScannerMetadataFields::LIMITS['publisher'] : 255;
                $normalized[$key] = mb_substr($value, 0, $limit);
            }
        }
        ksort($normalized);
        return $normalized;
    }

    private function findByName(string $userId, string $name): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('*')
            ->from('library_saved_collections')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('name', $qb->createNamedParameter($name)))
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row === false ? null : $this->normalizeRow($row);
    }

    private function normalizeName(string $name): string {
        return mb_substr(trim(preg_replace('/\s+/', ' ', $name) ?? ''), 0, 120);
    }

    /**
     * @return array{id:int,name:string,filters:array<string, string>,createdAt:int,updatedAt:int}
     */
    private function normalizeRow(array $row): array {
        $filters = json_decode((string)($row['filters_json'] ?? '{}'), true);
        // Keep obsolete saved selections empty until edited. Dropping a filter could select the entire shelf.
        if (is_array($filters) && (isset($filters['ocrQuality']) || isset($filters['ocrDispatch'])
            || preg_match('/"(ocrQuality|ocrDispatch)"/', ($filters['rules'] ?? '') . ($filters['presence'] ?? '')))) {
            $filters = ['rules' => '{"match":"all","rows":[{"field":"fileSize","op":"lt","values":["0"]}]}'];
        }
        return [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'filters' => is_array($filters) ? $this->normalizeFilters($filters) : [],
            'createdAt' => (int)$row['created_at'],
            'updatedAt' => (int)$row['updated_at'],
        ];
    }
}
