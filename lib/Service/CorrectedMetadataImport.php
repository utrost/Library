<?php
declare(strict_types=1);

namespace OCA\Library\Service;

trait CorrectedMetadataImport {
    public function previewCorrectedMetadataImport(string $userId, string $metadataJson, int $page = 1): array {
        $decoded = $this->decodeAndValidateImportPayload($metadataJson);
        if ($decoded['error'] !== '') return $this->emptyImportPreview(false, $decoded['error'], $decoded['httpStatus']);
        $report = $this->emptyImportPreview(true, '');
        $report['totalItems'] = count($decoded['items']);
        $report['pages'] = max(1, (int)ceil($report['totalItems']/self::METADATA_IMPORT_MAX_REPORT_ITEMS));
        $report['page'] = max(1, min($page, $report['pages']));
        $report['reportTruncated'] = $report['pages'] > 1;
        $rows = [];
        $entries = array_slice(array_values($decoded['items']), ($report['page']-1)*self::METADATA_IMPORT_MAX_REPORT_ITEMS, self::METADATA_IMPORT_MAX_REPORT_ITEMS);
        foreach ($entries as $entry) {
            $plan = $this->planImportRow($userId, $entry);
            $rows[] = array_intersect_key($plan, array_flip(['status', 'itemId', 'stamp']));
            unset($plan['stamp'], $plan['patch']);
            $this->recordImportRow($report, $plan);
        }
        $report['previewToken'] = $report['changedFields'] ? CorrectedImportPlan::seal($userId, $metadataJson, $rows, $report['page']) : '';
        return $report;
    }

    private function planImportRow(string $owner, mixed $entry): array {
        if (!is_array($entry)) return ['status'=>'invalid', 'changedFields'=>[]];
        $row = CorrectedImportPlan::target($this->db, $owner, $entry);
        $row['cachedPath'] = (string)($entry['cachedPath'] ?? $entry['sourcePath'] ?? '');
        $row['changedFields'] = [];
        if ($row['status'] !== 'matched') return $row;
        $current = $this->findItem($owner, $row['itemId']);
        if (!$current) return ['status'=>'missing', 'changedFields'=>[]];
        try {
            $patch = CorrectedImportPlan::patch($current, $this->validateEditableMetadata($entry));
            \OCA\Library\Metadata\MagazineIssue::validateCoverRange(array_replace($current, $patch));
        } catch (\InvalidArgumentException $e) {
            return ['status'=>'invalid', 'itemId'=>$row['itemId'], 'cachedPath'=>$row['cachedPath'], 'changedFields'=>[], 'validationError'=>$e->getMessage()];
        }
        $fields = array_keys($patch);
        return ['status'=>'matched', 'itemId'=>$row['itemId'], 'cachedPath'=>$current['cachedPath'],
            'title'=>$current['title'], 'libraryFileId'=>$current['libraryFileId'], 'changedFields'=>$fields,
            'changes'=>array_map(static fn($key) => ['field'=>$key,'before'=>$current[$key] ?? null,'after'=>$patch[$key]], $fields),
            'stamp'=>CorrectedImportPlan::stamp($current, $patch), 'patch'=>$patch];
    }

    private function recordImportRow(array &$report, array $row): void {
        $report['items'][] = $row;
        $counter = match ($row['status']) {
            'matched', 'applied', 'unchanged' => 'matchedItems',
            'missing' => 'missingItems',
            'invalid', 'identity_conflict' => 'invalidItems',
            default => 'skippedItems',
        };
        $report[$counter]++;
        if ($row['status'] === 'applied') $report['appliedItems']++;
        if ($row['status'] === 'unchanged') $report['skippedItems']++;
        $report['changedFields'] += count($row['changedFields']);
    }

    public function applyCorrectedMetadataImport(string $userId, string $metadataJson, string $previewToken = ''): array {
        $decoded = $this->decodeAndValidateImportPayload($metadataJson);
        if ($decoded['error'] !== '') return $this->emptyImportApply(false, $decoded['error'], $decoded['httpStatus']);
        $report = $this->emptyImportApply(true, '');
        if (!$decoded['items']) return $report;
        $receipt = CorrectedImportPlan::open($userId, $metadataJson, $previewToken);
        if (!$receipt) return $this->emptyImportApply(false, 'preview_required', 409);
        $offset = ($receipt['page'] - 1) * self::METADATA_IMPORT_MAX_REPORT_ITEMS;
        $entries = array_values($decoded['items']);
        $report['totalItems'] = count($receipt['rows']);
        $report['page'] = $receipt['page'];
        $report['pages'] = (int)ceil(count($entries)/self::METADATA_IMPORT_MAX_REPORT_ITEMS);
        foreach ($receipt['rows'] as $index => $review) {
            $entry = $entries[$offset + $index];
            $row = ['status'=>$review['status'], 'cachedPath'=>(string)($entry['cachedPath'] ?? ''), 'changedFields'=>[]];
            if ($review['status'] === 'matched') $row = $this->applyReviewedImportRow($userId, $entry, $review);
            $this->recordImportRow($report, $row);
        }
        return $report;
    }

    private function applyReviewedImportRow(string $owner, array $entry, array $review): array {
        $id = $review['itemId'];
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $owner, $id);
            $row = $this->planImportRow($owner, $entry);
            if (($row['itemId'] ?? null) !== $id || ($row['stamp'] ?? null) !== $review['stamp']) {
                throw new \OCA\Library\Exception\MetadataConflictException('metadata_changed');
            }
            $patch = $row['patch'];
            $metadata = array_diff_key($patch, array_flip(['starred','workflowStatus','lastOpenedAt']));
            if ($metadata) $this->updateItem($owner, $id, $metadata);
            if (array_key_exists('starred', $patch)) $this->setStarred($owner, $id, $patch['starred']);
            if (array_key_exists('workflowStatus', $patch)) $this->setWorkflowStatus($owner, $id, $patch['workflowStatus']);
            if (array_key_exists('lastOpenedAt', $patch)) $this->setLastOpenedAtForImport($owner, $id, $patch['lastOpenedAt']);
            $row['status'] = $patch ? 'applied' : 'unchanged';
            unset($row['patch'], $row['stamp']);
            $this->db->commit();
            return $row;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \InvalidArgumentException) {
                return ['status'=>'invalid', 'itemId'=>$id, 'validationError'=>$e->getMessage(), 'changedFields'=>[]];
            }
            if (!$e instanceof \OutOfBoundsException && !$e instanceof \OCA\Library\Exception\MetadataConflictException) throw $e;
            return ['status'=>'stale', 'itemId'=>$id, 'cachedPath'=>(string)($entry['cachedPath'] ?? ''), 'changedFields'=>[]];
        }
    }

    /**
     * @return array{error:string,httpStatus:int,items:array<int, mixed>}
     */
    private function decodeAndValidateImportPayload(string $metadataJson): array {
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
