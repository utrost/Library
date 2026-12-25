<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;
use OCP\Security\ICrypto;
use OCP\Server;

final class CorrectedImportPlan {
    public static function target(IDBConnection $db, string $owner, array $row): array {
        $claims = array_filter([
            'i.library_file_id' => (int)($row['libraryFileId'] ?? 0),
            'f.file_id' => (int)($row['fileId'] ?? 0),
            'f.cached_path' => trim((string)($row['cachedPath'] ?? $row['sourcePath'] ?? '')),
        ], static fn($value) => is_int($value) ? $value > 0 : $value !== '');
        if (!$claims) return ['status'=>'missing'];
        $predicates = array_map(static fn($column) => "$column=?", array_keys($claims));
        $matches = $db->executeQuery('SELECT DISTINCT i.id, i.library_file_id, f.file_id FROM *PREFIX*library_items i
            INNER JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
            WHERE i.user_id=? AND f.scan_status<>? AND (' . implode(' OR ', $predicates) . ') LIMIT 2',
            [$owner, 'sidecar', ...array_values($claims)])->fetchAllAssociative();
        if (!$matches) return ['status'=>'missing'];
        if (count($matches) !== 1) return ['status'=>'identity_conflict'];
        $match = $matches[0];
        foreach (['i.library_file_id'=>'library_file_id', 'f.file_id'=>'file_id'] as $column=>$key) {
            if (isset($claims[$column]) && $claims[$column] !== (int)$match[$key]) return ['status'=>'identity_conflict'];
        }
        return ['status'=>'matched', 'itemId'=>(int)$match['id']];
    }

    /** Normalize exactly the writable fields. The same patch drives the comparison and write. */
    public static function patch(array $current, array $input): array {
        $patch = [];
        foreach ([...ItemMetadata::PUBLICATION_FIELDS, 'authors', 'printedIssue', 'coverDateLabel', 'coverDateEnd', 'personalRating', 'identifiers', 'starred', 'workflowStatus', 'lastOpenedAt'] as $field) {
            if (!array_key_exists($field, $input)) continue;
            $value = $input[$field];
            $patch[$field] = match ($field) {
                'authors' => AuthorNames::normalize($value),
                'subjects', 'classifications' => ItemMetadata::normalizeMultiValueField($value),
                'identifiers' => IdentifierService::normalizeIdentifierList($value),
                'workflowStatus' => ItemMetadata::normalizeWorkflowStatus((string)$value),
                'publicationType' => ItemMetadata::normalizePublicationType((string)$value),
                'title' => trim((string)$value) ?: 'Untitled publication',
                'personalRating' => $value === null || trim((string)$value) === '' ? null : (int)$value,
                'lastOpenedAt' => max(0, (int)$value) ?: null,
                'starred' => (bool)$value,
                default => trim((string)$value) === '' ? null : trim((string)$value),
            };
        }
        if (isset($patch['authors']) && ($patch['authors'] !== $current['authors'] || (isset($patch['creators']) && $patch['creators'] !== $current['creators']))) {
            $patch['creators'] = implode('; ', $patch['authors']) ?: null;
        } elseif (!isset($patch['authors']) && array_key_exists('creators', $patch) && $patch['creators'] !== $current['creators']) {
            $patch['authors'] = AuthorNames::fromText($patch['creators'], true);
            $patch['creators'] = implode('; ', $patch['authors']) ?: null;
        }
        if (isset($patch['identifiers']) && IdentifierService::normalizeIdentifierList($current['identifiers']) === $patch['identifiers']) unset($patch['identifiers']);
        return array_filter($patch, static function ($value, $key) use ($current) {
            $before = $current[$key] ?? null;
            return ($before === '' ? null : $before) !== ($value === '' ? null : $value);
        }, ARRAY_FILTER_USE_BOTH);
    }

    public static function stamp(array $current, array $patch): string {
        return hash('sha256', serialize([$current['id'], $current['libraryFileId'], $current['fileId'], $current['cachedPath'],
            $current['metadataRevision'], array_intersect_key($current, $patch), $patch]));
    }

    public static function seal(string $owner, string $json, array $rows, int $page): string {
        $data = ['purpose'=>'library-corrected-import-v1', 'owner'=>$owner, 'digest'=>hash('sha256', $json),
            'expires'=>time()+3600, 'page'=>$page, 'rows'=>$rows];
        return Server::get(ICrypto::class)->encrypt(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public static function open(string $owner, string $json, string $token): ?array {
        if ($token === '' || strlen($token) > 262144) return null;
        try {
            $data = json_decode(Server::get(ICrypto::class)->decrypt($token), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Exception) { return null; }
        if (($data['purpose'] ?? '') !== 'library-corrected-import-v1' || $data['owner'] !== $owner
            || $data['expires'] < time() || $data['digest'] !== hash('sha256', $json)) return null;
        return $data;
    }
}
