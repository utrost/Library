<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;

trait CorrectedMetadataImport {
    public function previewCorrectedMetadataImport(string $userId, string $metadataJson): array {
        $decoded = $this->decodeAndValidateImportPayload($metadataJson, false);
        if ($decoded['error'] !== '') {
            return $this->emptyImportPreview(false, $decoded['error'], $decoded['httpStatus']);
        }
        $importItems = $decoded['items'];

        $previewItems = [];
        $matchedItems = 0;
        $missingItems = 0;
        $invalidItems = 0;
        $changedFields = 0;
        foreach ($importItems as $importItem) {
            if (!is_array($importItem)) {
                $invalidItems++;
                $this->appendImportReportItem($previewItems, [
                    'status' => 'invalid',
                    'changedFields' => [],
                ]);
                continue;
            }
            $current = $this->findItemForImportPreview($userId, $importItem);
            if ($current === null) {
                $missingItems++;
                $this->appendImportReportItem($previewItems, [
                    'status' => 'missing',
                    'cachedPath' => (string)($importItem['cachedPath'] ?? ''),
                    'changedFields' => [],
                ]);
                continue;
            }

            $itemChangedFields = $this->changedImportFields($current, $importItem);
            $matchedItems++;
            $changedFields += count($itemChangedFields);
            $this->appendImportReportItem($previewItems, [
                'status' => 'matched',
                'itemId' => (int)$current['id'],
                'libraryFileId' => (int)$current['libraryFileId'],
                'cachedPath' => (string)($current['cachedPath'] ?? ''),
                'changedFields' => $itemChangedFields,
                'title' => (string)($current['title'] ?? ''),
                'changes' => array_map(static fn (string $field): array => ['field' => $field, 'before' => $current[$field] ?? null, 'after' => $importItem[$field] ?? null], $itemChangedFields),
            ]);
        }

        return [
            'schemaVersion' => 1,
            'previewKind' => 'library-metadata-import-preview',
            'valid' => true,
            'error' => '',
            'totalItems' => count($importItems),
            'matchedItems' => $matchedItems,
            'missingItems' => $missingItems,
            'invalidItems' => $invalidItems,
            'changedFields' => $changedFields,
            'items' => $previewItems,
            'reportTruncated' => count($importItems) > count($previewItems),
        ];
    }

    public function applyCorrectedMetadataImport(string $userId, string $metadataJson): array {
        $decoded = $this->decodeAndValidateImportPayload($metadataJson, true);
        if ($decoded['error'] !== '') {
            return $this->emptyImportApply(false, $decoded['error'], $decoded['httpStatus']);
        }
        $importItems = $decoded['items'];

        $applyItems = [];
        $matchedItems = 0;
        $appliedItems = 0;
        $skippedItems = 0;
        $missingItems = 0;
        $invalidItems = 0;
        $changedFields = 0;
        foreach ($importItems as $importItem) {
            if (!is_array($importItem)) {
                $invalidItems++;
                $this->appendImportReportItem($applyItems, [
                    'status' => 'invalid',
                    'changedFields' => [],
                ]);
                continue;
            }
            $current = $this->findItemForImportPreview($userId, $importItem);
            if ($current === null) {
                $missingItems++;
                $this->appendImportReportItem($applyItems, [
                    'status' => 'missing',
                    'cachedPath' => (string)($importItem['cachedPath'] ?? ''),
                    'changedFields' => [],
                ]);
                continue;
            }

            $itemChangedFields = $this->changedImportFields($current, $importItem);
            $matchedItems++;
            if ($itemChangedFields === []) {
                $skippedItems++;
                $this->appendImportReportItem($applyItems, [
                    'status' => 'unchanged',
                    'itemId' => (int)$current['id'],
                    'libraryFileId' => (int)$current['libraryFileId'],
                    'cachedPath' => (string)($current['cachedPath'] ?? ''),
                    'changedFields' => [],
                ]);
                continue;
            }

            try {
                $merged = array_replace($current, $importItem);
                if (array_key_exists('creators', $importItem) && !array_key_exists('authors', $importItem)) unset($merged['authors']);
                $this->updateItem($userId, (int)$current['id'], $merged);
            } catch (\InvalidArgumentException $e) {
                $invalidItems++;
                $this->appendImportReportItem($applyItems, [
                    'status' => 'invalid',
                    'itemId' => (int)$current['id'],
                    'libraryFileId' => (int)$current['libraryFileId'],
                    'cachedPath' => (string)($current['cachedPath'] ?? ''),
                    'changedFields' => $itemChangedFields,
                    'validationError' => $e->getMessage(),
                ]);
                continue;
            }
            $changedFields += count($itemChangedFields);
            if (array_key_exists('starred', $importItem)) {
                $this->setStarred($userId, (int)$current['id'], (bool)$importItem['starred']);
            }
            if (array_key_exists('workflowStatus', $importItem)) {
                $this->setWorkflowStatus($userId, (int)$current['id'], (string)$importItem['workflowStatus']);
            }
            if (array_key_exists('lastOpenedAt', $importItem)) {
                $this->setLastOpenedAtForImport($userId, (int)$current['id'], $importItem['lastOpenedAt']);
            }
            $appliedItems++;
            $this->appendImportReportItem($applyItems, [
                'status' => 'applied',
                'itemId' => (int)$current['id'],
                'libraryFileId' => (int)$current['libraryFileId'],
                'cachedPath' => (string)($current['cachedPath'] ?? ''),
                'changedFields' => $itemChangedFields,
            ]);
        }

        return [
            'schemaVersion' => 1,
            'applicationKind' => 'library-metadata-import-apply',
            'valid' => true,
            'error' => '',
            'totalItems' => count($importItems),
            'matchedItems' => $matchedItems,
            'appliedItems' => $appliedItems,
            'skippedItems' => $skippedItems,
            'missingItems' => $missingItems,
            'invalidItems' => $invalidItems,
            'changedFields' => $changedFields,
            'items' => $applyItems,
            'reportTruncated' => count($importItems) > count($applyItems),
        ];
    }

    /**
     * @return array{error:string,httpStatus:int,items:array<int, mixed>}
     */
    private function decodeAndValidateImportPayload(string $metadataJson, bool $forApply): array {
        if (strlen($metadataJson) > self::METADATA_IMPORT_MAX_JSON_BYTES) {
            return ['error' => 'payload_too_large', 'httpStatus' => 413, 'items' => []];
        }

        try {
            $payload = json_decode($metadataJson, true, self::METADATA_IMPORT_MAX_NESTING_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['error' => 'invalid_json', 'httpStatus' => 400, 'items' => []];
        }
        if (!is_array($payload)) {
            return ['error' => 'unsupported_export', 'httpStatus' => 400, 'items' => []];
        }

        $importItems = $this->importItemsFromPayload($payload);
        if ($importItems === null) {
            return ['error' => 'unsupported_export', 'httpStatus' => 400, 'items' => []];
        }
        if (count($importItems) > self::METADATA_IMPORT_MAX_ITEMS) {
            return ['error' => 'too_many_items', 'httpStatus' => 413, 'items' => []];
        }

        foreach ($importItems as $importItem) {
            if (!is_array($importItem)) {
                continue;
            }
            if (count($importItem) > self::METADATA_IMPORT_MAX_FIELDS_PER_ITEM) {
                return ['error' => 'too_many_fields', 'httpStatus' => 413, 'items' => []];
            }
            foreach (['subjects', 'classifications'] as $field) {
                if (is_array($importItem[$field] ?? null) && count($importItem[$field]) > self::METADATA_IMPORT_MAX_LIST_VALUES) {
                    return ['error' => 'too_many_list_values', 'httpStatus' => 413, 'items' => []];
                }
            }
            $error = $this->validateImportValueLimits($importItem, 1);
            if ($error !== '') {
                return ['error' => $error, 'httpStatus' => 413, 'items' => []];
            }
            try {
                if (array_key_exists('authors', $importItem)) AuthorNames::normalize($importItem['authors']);
                foreach (['series', 'seriesNumber', 'genre'] as $field) {
                    if (array_key_exists($field, $importItem)) $this->normalizeExtendedField($field, $importItem[$field]);
                }
            } catch (\InvalidArgumentException) {
                return ['error' => 'invalid_item', 'httpStatus' => 400, 'items' => []];
            }
            if ($forApply) {
                try {
                    $this->validateEditableMetadata($importItem);
                } catch (\InvalidArgumentException) {
                    return ['error' => 'invalid_item', 'httpStatus' => 400, 'items' => []];
                }
            }
        }

        return ['error' => '', 'httpStatus' => 200, 'items' => $importItems];
    }

    private function validateImportValueLimits(mixed $value, int $depth): string {
        if ($depth > self::METADATA_IMPORT_MAX_NESTING_DEPTH) {
            return 'nesting_too_deep';
        }
        if (is_string($value) && strlen($value) > self::METADATA_IMPORT_MAX_STRING_BYTES) {
            return 'string_too_long';
        }
        if (!is_array($value)) {
            return '';
        }
        foreach ($value as $child) {
            $error = $this->validateImportValueLimits($child, $depth + 1);
            if ($error !== '') {
                return $error;
            }
        }
        return '';
    }

    private function appendImportReportItem(array &$items, array $item): void {
        if (count($items) < self::METADATA_IMPORT_MAX_REPORT_ITEMS) {
            $items[] = $this->truncateImportReportItem($item);
        }
    }

    private function truncateImportReportItem(array $item): array {
        foreach ($item as $key => $value) {
            if (is_string($value) && strlen($value) > 512) {
                $item[$key] = substr($value, 0, 512);
            } elseif (is_array($value) && count($value) > self::METADATA_IMPORT_MAX_LIST_VALUES) {
                $item[$key] = array_slice($value, 0, self::METADATA_IMPORT_MAX_LIST_VALUES);
            }
        }
        return $item;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, mixed>|null
     */
    private function importItemsFromPayload(array $payload): ?array {
        if ((string)($payload['exportKind'] ?? '') === 'library-corrected-metadata' && is_array($payload['items'] ?? null)) {
            return $payload['items'];
        }
        if ($this->looksLikeSingleSidecarMetadata($payload)) {
            return [$payload];
        }

        if ((string)($payload['manifestKind'] ?? '') !== 'library-corrected-metadata-sidecar-manifest' || !is_array($payload['items'] ?? null)) {
            return null;
        }

        $items = [];
        foreach ($payload['items'] as $manifestItem) {
            if (!is_array($manifestItem) || !is_array($manifestItem['metadata'] ?? null)) {
                $items[] = $manifestItem;
                continue;
            }
            $metadata = $manifestItem['metadata'];
            if (!array_key_exists('cachedPath', $metadata) && array_key_exists('sourcePath', $manifestItem)) {
                $metadata['cachedPath'] = (string)$manifestItem['sourcePath'];
            }
            if (!array_key_exists('sidecarPath', $metadata) && array_key_exists('sidecarPath', $manifestItem)) {
                $metadata['sidecarPath'] = (string)$manifestItem['sidecarPath'];
            }
            $items[] = $metadata;
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function looksLikeSingleSidecarMetadata(array $payload): bool {
        if (isset($payload['exportKind']) || isset($payload['manifestKind']) || isset($payload['items'])) {
            return false;
        }
        if ((string)($payload['cachedPath'] ?? '') !== '' || (string)($payload['sourcePath'] ?? '') !== '') {
            return true;
        }
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            if (array_key_exists($field, $payload)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $importItem
     * @return array<int, string>
     */
    private function changedImportFields(array $current, array $importItem): array {
        $changedFields = [];
        if (array_key_exists('authors', $importItem) && AuthorNames::normalize($importItem['authors']) !== ($current['authors'] ?? [])) $changedFields[] = 'authors';
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            if ($field === 'subjects' || $field === 'classifications') {
                if (array_key_exists($field, $importItem) && ItemMetadata::normalizeMultiValueField($importItem[$field]) !== ItemMetadata::normalizeMultiValueField($current[$field] ?? [])) {
                    $changedFields[] = $field;
                }
                continue;
            }
            if (array_key_exists($field, $importItem) && (string)($importItem[$field] ?? '') !== (string)($current[$field] ?? '')) {
                $changedFields[] = $field;
            }
        }
        if (array_key_exists('starred', $importItem) && (bool)$importItem['starred'] !== (bool)($current['starred'] ?? false)) {
            $changedFields[] = 'starred';
        }
        if (array_key_exists('workflowStatus', $importItem) && ItemMetadata::normalizeWorkflowStatus((string)$importItem['workflowStatus']) !== (string)($current['workflowStatus'] ?? '')) {
            $changedFields[] = 'workflowStatus';
        }
        if (array_key_exists('lastOpenedAt', $importItem) && (int)($importItem['lastOpenedAt'] ?? 0) !== (int)($current['lastOpenedAt'] ?? 0)) {
            $changedFields[] = 'lastOpenedAt';
        }
        return $changedFields;
    }

    private function emptyImportPreview(bool $valid, string $error, int $httpStatus = 200): array {
        return [
            'schemaVersion' => 1,
            'previewKind' => 'library-metadata-import-preview',
            'valid' => $valid,
            'error' => $error,
            'httpStatus' => $httpStatus,
            'totalItems' => 0,
            'matchedItems' => 0,
            'missingItems' => 0,
            'invalidItems' => 0,
            'changedFields' => 0,
            'items' => [],
            'reportTruncated' => false,
        ];
    }

    private function emptyImportApply(bool $valid, string $error, int $httpStatus = 200): array {
        return [
            'schemaVersion' => 1,
            'applicationKind' => 'library-metadata-import-apply',
            'valid' => $valid,
            'error' => $error,
            'httpStatus' => $httpStatus,
            'totalItems' => 0,
            'matchedItems' => 0,
            'appliedItems' => 0,
            'skippedItems' => 0,
            'missingItems' => 0,
            'invalidItems' => 0,
            'changedFields' => 0,
            'items' => [],
            'reportTruncated' => false,
        ];
    }

    /**
     * @param array<string, mixed> $importItem
     */
    private function findItemForImportPreview(string $userId, array $importItem): ?array {
        $libraryFileId = (int)($importItem['libraryFileId'] ?? 0);
        $fileId = (int)($importItem['fileId'] ?? 0);
        $cachedPath = trim((string)($importItem['cachedPath'] ?? ''));

        $qb = $this->db->getQueryBuilder();
        $qb->select('i.id', 'i.library_file_id', 'i.publication_type', 'i.title', 'i.subtitle', 'i.creators', 'i.authors_json', 'i.publication', 'i.series_name', 'i.series_number', 'i.genre', 'i.printed_issue', 'i.cover_date_end', 'i.cover_date_label', 'i.publication_date', 'i.language', 'i.publisher', 'i.description', 'i.subjects_json', 'i.classifications_json', 'i.personal_rating', 'i.cover_override_url', 'i.cover_override_data', 'i.cover_override_mime_type', 'i.cover_revision', 'f.etag', 'i.starred', 'i.workflow_status', 'i.last_opened_at', 'i.metadata_source', 'i.field_sources', 'i.field_values', 'i.user_edited', 'f.file_id', 'f.cached_path', 'f.mime_type', 'f.extension', 'f.scan_status', 'f.scan_error', 'r.label', 'r.path')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->innerJoin('f', 'library_roots', 'r', $qb->expr()->eq('f.root_id', 'r.id'))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->setMaxResults(1);
        if ($libraryFileId > 0) {
            $qb->andWhere($qb->expr()->eq('i.library_file_id', $qb->createNamedParameter($libraryFileId)));
        } elseif ($fileId > 0) {
            $qb->andWhere($qb->expr()->eq('f.file_id', $qb->createNamedParameter($fileId)));
        } elseif ($cachedPath !== '') {
            $qb->andWhere($qb->expr()->eq('f.cached_path', $qb->createNamedParameter($cachedPath)));
        } else {
            return null;
        }

        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row === false ? null : $this->catalogue->normalizeJoinedItemRow($row);
    }

    private function setLastOpenedAtForImport(string $userId, int $itemId, mixed $lastOpenedAt): bool {
        $timestamp = is_numeric($lastOpenedAt) ? max(0, (int)$lastOpenedAt) : 0;
        $value = $timestamp > 0 ? $timestamp : null;
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update('library_items')
            ->set('last_opened_at', $qb->createNamedParameter($value))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();

        return $affected > 0;
    }
}
