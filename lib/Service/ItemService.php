<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\BatchLimitExceededException;
use OCA\Library\Exception\MetadataConflictException;
use OCA\Library\Presentation\PublicationDate;
use OCA\Library\Metadata\ScannerMetadataFields;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IConfig;

final class ItemService {
    public const CURATION_ITEMS_LIMIT = 50;
    private const BULK_ITEM_LIMIT = 5000;
    /** Encoded metadata import JSON payloads larger than 1 MiB are rejected before json_decode(). */
    public const METADATA_IMPORT_MAX_JSON_BYTES = 1048576;
    /** Maximum normalized metadata items accepted in one preview/apply request. */
    public const METADATA_IMPORT_MAX_ITEMS = self::BULK_ITEM_LIMIT;
    public const METADATA_IMPORT_MAX_FIELDS_PER_ITEM = 64;
    public const METADATA_IMPORT_MAX_LIST_VALUES = 200;
    public const METADATA_IMPORT_MAX_STRING_BYTES = 8192;
    public const METADATA_IMPORT_MAX_NESTING_DEPTH = 32;
    public const METADATA_IMPORT_MAX_REPORT_ITEMS = 200;
    public const SCANNER_INDEX_REVISION = 'scanner-index-v1';

    private const WORKFLOW_SORT_RANK = [
        'to-read' => 0, 'reading' => 1, 'paused' => 2, 'needs-action' => 3,
        'finished' => 4, 'reference' => 5, 'abandoned' => 6,
    ];

    private const ISSUE_FIELDS = ['printedIssue'=>'printed_issue','coverDateEnd'=>'cover_date_end','coverDateLabel'=>'cover_date_label'];


    private ItemIdentifierReader $identifiers;
    private CatalogueQueryService $catalogue;
    private ItemDerivedIndex $indexes;

    public function __construct(
        private IDBConnection $db,
        private ?DuplicateIndexService $duplicateIndex = null,
        private ?AuthorDisplayService $authorDisplay = null,
        private ?SeriesDisplayService $seriesDisplay = null,
        private ?ItemDeletionService $itemDeletion = null,
        private ?GenreService $genreService = null,
        private ?GenreDisplayService $genreDisplay = null,
        private ?LanguageReviewService $languageReviewService = null,
        private ?MetadataValueMappingService $valueMappings = null,
        private ?ChangeHistoryService $changeHistory = null,
        private ?IConfig $config = null,
        ?\OCA\Library\Reader\ReadingActivity $readingActivity = null, private ?WorkerQueue $workQueue = null,
        ?SubjectTopics $subjectTopics = null,
        ?CataloguePhraseIndex $phraseIndex = null,
        ?CatalogueNameIndex $nameIndex = null,
    ) {
        $this->identifiers = new ItemIdentifierReader($db);
        $this->indexes = new ItemDerivedIndex($db, $this->identifiers, $duplicateIndex, $phraseIndex, $nameIndex);
        $this->catalogue = new CatalogueQueryService($db, $this->identifiers, $authorDisplay, $seriesDisplay, $genreDisplay, $valueMappings, $readingActivity, $subjectTopics, $phraseIndex, $nameIndex);
    }

    /** Each cron run processes a bounded batch; opaque legacy text is never guessed apart. */
    public function backfillAuthors(int $limit = 200, ?string $userId = null, int $afterId = 0, ?int $throughId = null): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'user_id', 'creators', 'field_sources', 'metadata_source', 'user_edited')->from('library_items')
            ->where($qb->expr()->isNull('authors_json'))->orderBy('id', 'ASC')->setMaxResults(max(1, min(500, $limit)));
        if ($userId !== null) $qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        if ($afterId > 0) $qb->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)));
        if ($throughId !== null) $qb->andWhere($qb->expr()->lte('id', $qb->createNamedParameter($throughId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $rows = $result->fetchAll(); $result->closeCursor();
        foreach ($rows as $row) {
            $uid = $row['user_id']; $id = (int)$row['id'];
            $this->db->beginTransaction();
            try {
                $live = $this->inferenceState($uid, $id, true);
                if ($live['authors_json'] !== null) { $this->db->commit(); continue; }
                $sources = json_decode($live['field_sources'] ?: '{}', true) ?: [];
                $source = $sources['creators'] ?? $live['metadata_source'];
                $trusted = $live['user_edited'] === '0' && in_array($source, ['epub-opf', 'opf', 'sidecar-opf', 'cbz-comicinfo', 'cbr-comicinfo'], true);
                try { $names = AuthorNames::fromText($live['creators'], $trusted); } catch (\InvalidArgumentException) { $names = []; }
                $update = $this->db->getQueryBuilder();
                $update->update('library_items')->set('author_sync_status', $update->createNamedParameter(AuthorStorageService::PENDING, IQueryBuilder::PARAM_INT))->set('authors_json', $update->createNamedParameter(AuthorNames::encode($names)))
                    ->where($update->expr()->eq('id', $update->createNamedParameter($id)))
                    ->andWhere($update->expr()->eq('user_id', $update->createNamedParameter($uid)))->executeStatement();
                $this->indexes->refreshAuthorFacetIndex($uid, $id, $names);
                $this->duplicateIndex?->changed($uid, $id);
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        }
        return count($rows);
    }

    /** v6 produced the same accepted scalar values; inspect proposals before adopting v7. */
    public function canReuseV6ScannerMetadata(string $uid,int $fileId): bool {
        $r=$this->db->executeQuery('SELECT field_values FROM *PREFIX*library_items WHERE user_id=? AND library_file_id=?',[$uid,$fileId]);
        $row=$r->fetch();$r->closeCursor();if($row===false)return false;
        try {$values=json_decode($row['field_values']??'',true,64,JSON_THROW_ON_ERROR);} catch(\JsonException) {return false;}
        return is_array($values) && ScannerMetadataFields::rejected($values)===[];
    }

    /** v9 may have classified bare eight-digit source IDs as ISSNs. Reparse only affected files. */
    public function canReuseV9ScannerMetadata(string $uid,int $fileId): bool {
        $result=$this->db->executeQuery(
            'SELECT i.id FROM *PREFIX*library_items i WHERE i.user_id=? AND i.library_file_id=?'
            . " AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_item_identifiers idn WHERE idn.user_id=i.user_id AND idn.item_id=i.id AND idn.scheme='issn' AND idn.user_edited=FALSE AND idn.source IN ('epub-opf','opf','sidecar-opf','pdf-info'))",
            [$uid,$fileId],
        );
        try {return $result->fetch()!==false;} finally {$result->closeCursor();}
    }

    public function ensureItemForFile(string $userId, array $file, array $metadata = []): void {
        // Defend direct service callers as well as the Files extraction path.
        $rejected=ScannerMetadataFields::rejected($metadata);
        foreach($rejected as $field=>$value) unset($metadata[$field]);
        $metadata['_invalidFields']=array_values(array_unique(array_merge($metadata['_invalidFields']??[],array_keys($rejected))));
        $metadata['_rejectedFields']=array_merge($metadata['_rejectedFields']??[],$rejected);
        $candidate = $this->metadataCandidate($file, $metadata);
        // Extraction/file I/O happens before this short, per-publication transaction.
        $this->db->beginTransaction();
        try {
            RootLifetimeGuard::lock($this->db, $userId, (int)$file['rootId']);
            $fileResult = $this->db->executeQuery(
                'SELECT id FROM *PREFIX*library_files WHERE user_id=? AND root_id=? AND id=? AND file_id=?',
                [$userId, (int)$file['rootId'], (int)$file['id'], (int)$file['fileId']],
            );
            $fileExists = $fileResult->fetch() !== false;
            $fileResult->closeCursor();
            if (!$fileExists) throw new \OutOfBoundsException('library_file_not_found');
            $this->ensureScannerItem($userId, $file, $candidate, !empty($metadata['_invalidAuthors']));
            $this->db->commit();
            $this->workQueue?->indexing($userId);
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    private function ensureScannerItem(string $userId, array $file, array $metadataCandidate, bool $invalidAuthors): void {
        $existing = $this->scannerItemRow($userId, (int)$file['id']);
        if ($existing !== null) {
            if ($policy = ManagedShelfEvents::policy($this->db,$userId,(int)$existing['id'],true)) {
                $beforeFiling=null;
                ManagedShelfEvents::changed($this->db,$userId,(int)$existing['id'],$policy);
                if ($policy['sync_mode']!=='legacy' && in_array(strtolower($file['extension'] ?? ''),['epub','opf','pdf'],true)) return;
                if ($policy['filing_rule']) $beforeFiling=$this->findItem($userId,(int)$existing['id']);
            }
            $formatSort = strtolower((string)($file['extension'] ?? ''));
            if ((string)$existing['format_sort'] !== $formatSort) {
                $this->db->executeStatement('UPDATE *PREFIX*library_items SET format_sort=? WHERE user_id=? AND id=?', [$formatSort, $userId, (int)$existing['id']]);
                $existing['format_sort'] = $formatSort;
            }
            if ((bool)$existing['user_edited']) {
                $protected = $this->decodeProtectedFields($existing['protected_fields_json'] ?? null);
                $columns = ['field_sources'];
                if ($protected !== null) {
                    foreach (['description', 'subjects', 'classifications'] as $field) {
                        if (in_array($field, $protected, true) || in_array($field, $metadataCandidate['invalidFields'] ?? [], true)) {
                            $columns[] = $this->databaseColumnForField($field);
                        }
                    }
                }
                $existing = $this->loadScannerLargeColumns($userId, $existing, $columns);
                $acceptedSources = array_filter(
                    ItemMetadata::decodeJsonMap($existing['field_sources'] ?? null),
                    static fn (string $source): bool => str_starts_with($source, 'provider:'),
                );
                if ($protected !== null) {
                    $acceptedSources = array_intersect_key($acceptedSources, array_fill_keys($protected, true));
                }
                // Scanner proposals can change while accepted provider values retain their attribution.
                $metadataCandidate['fieldSources'] = array_replace($metadataCandidate['fieldSources'], $acceptedSources);
                if ($protected === null) {
                    $this->refreshScannerCandidatesForUserEditedItem($userId, (int)$existing['id'], $metadataCandidate);
                    return;
                }
                foreach ($protected as $field) {
                    if ($field === 'identifiers') {
                        $metadataCandidate['identifiers'] = $this->identifiers->itemIdentifiers((int)$existing['id']);
                    } elseif ($field === 'creators') {
                        $metadataCandidate['creators'] = $existing['creators'];
                        $metadataCandidate['authors'] = AuthorNames::read($existing['authors_json'], $existing['creators']);
                    } elseif ($field === 'subjects' || $field === 'classifications') {
                        $metadataCandidate[$field] = ItemMetadata::decodeJsonList($existing[$this->databaseColumnForField($field)] ?? null);
                    } elseif (isset(self::ISSUE_FIELDS[$field])) {
                        $metadataCandidate[$field]=$existing[self::ISSUE_FIELDS[$field]];
                    } elseif (in_array($field, ItemMetadata::PUBLICATION_FIELDS, true)) {
                        $column = $this->databaseColumnForField($field);
                        if ($column !== null) $metadataCandidate[$field] = $existing[$column];
                    }
                }
                $this->refreshInferredItem($userId, (int)$existing['id'], $file, $metadataCandidate, $existing, $invalidAuthors, true);
                return;
            }
            $largeColumns = [];
            foreach (['description', 'subjects', 'classifications'] as $field) {
                if (in_array($field, $metadataCandidate['invalidFields'] ?? [], true)) $largeColumns[] = $this->databaseColumnForField($field);
            }
            $existing = $this->loadScannerLargeColumns($userId, $existing, $largeColumns);
            $this->refreshInferredItem($userId, (int)$existing['id'], $file, $metadataCandidate, $existing, $invalidAuthors);
            if (!empty($beforeFiling)) {
                $after=$this->findItem($userId,(int)$existing['id']);
                if ($after) ManagedShelfEvents::markFilingChange($this->db,$userId,(int)$existing['id'],$policy,$beforeFiling,$after);
            }
            return;
        }
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->insert('library_items')
            ->values([
                'user_id' => $qb->createNamedParameter($userId),
                'library_file_id' => $qb->createNamedParameter((int)$file['id']),
                'format_sort' => $qb->createNamedParameter(strtolower((string)($file['extension'] ?? ''))),
                'publication_type' => $qb->createNamedParameter($metadataCandidate['publicationType']),
                'title' => $qb->createNamedParameter($metadataCandidate['title']),
                'subtitle' => $qb->createNamedParameter($metadataCandidate['subtitle']),
                'creators' => $qb->createNamedParameter($metadataCandidate['creators']),
                'authors_json' => $qb->createNamedParameter(AuthorNames::encode($metadataCandidate['authors'])),
                'publication' => $qb->createNamedParameter($metadataCandidate['publication']),
                'genre' => $qb->createNamedParameter($metadataCandidate['genre']),
                'series_number' => $qb->createNamedParameter($metadataCandidate['seriesNumber']),
                'series_name' => $qb->createNamedParameter($metadataCandidate['series']),
                'printed_issue' => $qb->createNamedParameter($metadataCandidate['printedIssue']),
                'issue_search_key' => $qb->createNamedParameter(\OCA\Library\Metadata\MagazineIssue::searchKey((string)$metadataCandidate['printedIssue'])),
                'cover_date_end' => $qb->createNamedParameter($metadataCandidate['coverDateEnd']),
                'cover_date_label' => $qb->createNamedParameter($metadataCandidate['coverDateLabel']),
                'publication_date' => $qb->createNamedParameter($metadataCandidate['publicationDate']),
                'language' => $qb->createNamedParameter($metadataCandidate['language']),
                'publisher' => $qb->createNamedParameter($metadataCandidate['publisher']),
                'description' => $qb->createNamedParameter($metadataCandidate['description']),
                'subjects_json' => $qb->createNamedParameter(ItemMetadata::jsonEncodeList($metadataCandidate['subjects'])),
                'classifications_json' => $qb->createNamedParameter(ItemMetadata::jsonEncodeList($metadataCandidate['classifications'])),
                'starred' => $qb->createNamedParameter(0),
                'workflow_status' => $qb->createNamedParameter(''),
                'workflow_sort_rank' => $qb->createNamedParameter(7),
                'last_opened_at' => $qb->createNamedParameter(null),
                'metadata_source' => $qb->createNamedParameter($metadataCandidate['metadataSource']),
                'field_sources' => $qb->createNamedParameter(json_encode($metadataCandidate['fieldSources'], JSON_THROW_ON_ERROR)),
                'field_values' => $qb->createNamedParameter(json_encode($metadataCandidate['fieldValues'], JSON_THROW_ON_ERROR)),
                'user_edited' => $qb->createNamedParameter(0),
                'created_at' => $qb->createNamedParameter($now),
                'updated_at' => $qb->createNamedParameter($now),
            ])
            ->executeStatement();
        $itemId = (int)$this->db->lastInsertId('library_items');
        $row = $this->scannerDatabaseValues($metadataCandidate) + ['user_edited'=>0, 'has_cover_override'=>0];
        $this->persistScannerIndexes($userId, $itemId, $file, $metadataCandidate, $row, null);
        if ($this->changeHistory) $this->changeHistory->record($userId,$itemId,'scan',[],$this->findItem($userId,$itemId));
    }

    /** Lock canonical metadata while respecting a concurrent user correction; never load cover blobs. */
    private function scannerItemRow(string $uid, int $libraryFileId): ?array {
        if ($this->db->getDatabaseProvider() === 'sqlite') {
            $this->db->executeStatement('UPDATE *PREFIX*library_items SET id=id WHERE user_id=? AND library_file_id=?', [$uid,$libraryFileId]);
        }
        $qb=$this->db->getQueryBuilder();
        $qb->select('id','user_edited','protected_fields_json','scanner_index_hash','format_sort','creators','authors_json','field_values','publication_type','title','subtitle','publication','series_name','series_number','genre','publication_date','printed_issue','cover_date_end','cover_date_label','language','publisher')
            ->addSelect($qb->createFunction("CASE WHEN (cover_override_url IS NOT NULL AND cover_override_url <> '') OR (cover_override_data IS NOT NULL AND cover_override_data <> '') THEN 1 ELSE 0 END AS has_cover_override"))
            ->from('library_items')->where($qb->expr()->eq('user_id',$qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('library_file_id',$qb->createNamedParameter($libraryFileId)));
        if ($this->db->getDatabaseProvider() !== 'sqlite') $qb->forUpdate();
        $r=$qb->executeQuery();$row=$r->fetch();$r->closeCursor();if($row===false)return null;
        $row['user_edited']=in_array($row['user_edited'],[true,1,'1','t','true'],true);return $row;
    }

    /** Load large values only when a correction or rejected extractor field needs them. */
    private function loadScannerLargeColumns(string $userId, array $existing, array $columns): array {
        if ($columns === []) return $existing;
        $details = $this->db->getQueryBuilder();
        $result = $details->select(...$columns)->from('library_items')
            ->where($details->expr()->eq('user_id', $details->createNamedParameter($userId)))
            ->andWhere($details->expr()->eq('id', $details->createNamedParameter((int)$existing['id'])))
            ->executeQuery();
        $values = $result->fetch();
        $result->closeCursor();
        if ($values === false) throw new \OutOfBoundsException('item_not_found');
        return $existing + $values;
    }

    /** Canonical values already produced by metadataCandidate; no database round trip. */
    private function scannerDatabaseValues(array $c): array {
        $map=['publication_type'=>'publicationType','title'=>'title','subtitle'=>'subtitle','creators'=>'creators','publication'=>'publication','series_name'=>'series','series_number'=>'seriesNumber','genre'=>'genre','publication_date'=>'publicationDate','language'=>'language','publisher'=>'publisher','description'=>'description','metadata_source'=>'metadataSource'];
        $row=[];foreach($map as $column=>$key)$row[$column]=$c[$key];
        foreach(['authors_json'=>'authors','subjects_json'=>'subjects','classifications_json'=>'classifications','field_sources'=>'fieldSources','field_values'=>'fieldValues'] as $column=>$key)$row[$column]=json_encode($c[$key],JSON_THROW_ON_ERROR);
        $row['authors_json']=AuthorNames::encode($c['authors']);
        $row['subjects_json']=ItemMetadata::jsonEncodeList($c['subjects']);
        $row['classifications_json']=ItemMetadata::jsonEncodeList($c['classifications']);
        return $row;
    }

    private function persistScannerIndexes(string $uid, int $id, array $file, array $candidate, array $row, ?string $previousHash, bool $verifyExisting = false): void {
        $row['cached_path']=(string)($file['cachedPath']??'');$row['scan_status']=(string)($file['scanStatus']??'indexed');$row['extension']=(string)($file['extension']??'');
        $identifiers=IdentifierService::normalizeIdentifierList($candidate['identifiers']??[], $candidate['metadataSource'], false);
        $input=$row;foreach(['field_sources','field_values','metadata_source','user_edited','has_cover_override','scan_status','extension'] as $key)unset($input[$key]);
        // Changing the generator revision forces a rebuild even when source metadata is identical.
        $hash=hash('sha256',json_encode([self::SCANNER_INDEX_REVISION,$input,$identifiers,[$file['fileId']??null,$file['rootId']??null,$file['size']??null,$file['extension']??null]],JSON_THROW_ON_ERROR));
        $row['identifiers']=implode(' ',array_map(static fn(array $v):string=>$v['displayValue'].' '.$v['normalizedValue'],$identifiers));
        $this->writeReviewFilterFlags($uid,$id,$row);
        if ($previousHash === $hash && ($file['previousScanStatus']??null)!=='missing') return;
        $verified = $verifyExisting && $previousHash === null && ($file['previousScanStatus']??null)!=='missing'
            && $this->indexes->scannerIndexesMatch($uid,$id,$candidate,$row,$identifiers);
        if (!$verified) {
            $this->refreshItemFacetIndex($uid,$id,$candidate['subjects'],$candidate['classifications'],$this->indexes->typeaheadScalarFacets($candidate),false);
            $this->syncItemIdentifiers($uid,$id,$identifiers,false);
            $this->indexes->refreshItemSearchIndex($uid,$id,$row,false);
        }
        $qb=$this->db->getQueryBuilder();$qb->update('library_items')->set('scanner_index_hash',$qb->createNamedParameter($hash))
            ->where($qb->expr()->eq('user_id',$qb->createNamedParameter($uid)))->andWhere($qb->expr()->eq('id',$qb->createNamedParameter($id)))->executeStatement();
        $this->languageReviewService?->record($uid, $id, (string)($candidate['languageSource'] ?? $candidate['language'] ?? ''));
    }

    public function deleteItemForLibraryFile(string $userId, int $libraryFileId): void {
        $existing = $this->findByLibraryFileId($userId, $libraryFileId);
        if ($existing !== null) ($this->itemDeletion ??= new ItemDeletionService($this->db, $this->duplicateIndex))
            ->deleteItem($userId, (int)$existing['id'], 'sidecar', true);
    }

    public function hasUserEditedItemForLibraryFile(string $userId, int $libraryFileId): bool {
        $existing = $this->findByLibraryFileId($userId, $libraryFileId);
        return $existing !== null && (bool)$existing['user_edited'];
    }

    public function hasItemForLibraryFile(string $userId, int $libraryFileId): bool {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id')
            ->from('library_items')
            ->where($qb->expr()->eq('library_file_id', $qb->createNamedParameter($libraryFileId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->setMaxResults(1)
            ->executeQuery();
        $exists = $result->fetch() !== false;
        $result->closeCursor();
        return $exists;
    }

    public function forgetMissingItem(string $userId, int $itemId): bool {
        return ($this->itemDeletion ??= new ItemDeletionService($this->db, $this->duplicateIndex))
            ->deleteItem($userId, $itemId, 'missing', false, true);
    }

    /** Snapshot metadata only; reading, stars and ratings do not invalidate inference undo. */
    public function inferenceState(string $userId, int $itemId, bool $lock = false): array {
        $columns = ['authors_json', 'library_file_id', 'metadata_source', 'user_edited', 'field_sources', 'field_values'];
        $columns = array_merge($columns,array_values(self::ISSUE_FIELDS));
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) $columns[] = $this->databaseColumnForField($field);
        if ($lock && $this->db->getDatabaseProvider() === 'sqlite') {
            // SQLite serializes writers and has no SELECT FOR UPDATE. Claim its write lock first.
            $claim = $this->db->getQueryBuilder();
            $claim->update('library_items')->set('id', $claim->createFunction('id'))
                ->where($claim->expr()->eq('id', $claim->createNamedParameter($itemId)))
                ->andWhere($claim->expr()->eq('user_id', $claim->createNamedParameter($userId)))->executeStatement();
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select(...$columns)->from('library_items')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        if ($lock && $this->db->getDatabaseProvider() !== 'sqlite') $qb->forUpdate();
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) throw new \OutOfBoundsException('missing_item');
        $row['user_edited'] = in_array($row['user_edited'], [true, 1, '1', 't', 'true'], true) ? '1' : '0';
        $row['identifiers_json'] = json_encode($this->identifiers->catalogueIdentifiers($userId, [$itemId])[$itemId] ?? [], JSON_THROW_ON_ERROR);
        return array_map(static fn($value) => $value === null ? null : (string)$value, $row);
    }

    /** Read-only inference snapshots in one bounded, ownership-scoped query. Writes still lock each item. */
    public function inferenceReadRows(string $uid, array $ids): array {
        if ($ids === [] || count($ids) > 40) return [];
        $columns = ['id','authors_json','library_file_id','metadata_source','user_edited','field_sources','field_values'];
        $columns = array_merge($columns,array_values(self::ISSUE_FIELDS));
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) $columns[] = $this->databaseColumnForField($field);
        $columns = array_map(static fn($column) => 'i.' . $column, $columns);
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select(...$columns)->addSelect('f.file_id','f.cached_path','f.root_id','r.path')
            ->from('library_items','i')->innerJoin('i','library_files','f',$qb->expr()->eq('i.library_file_id','f.id'))
            ->innerJoin('f','library_roots','r',$qb->expr()->eq('f.root_id','r.id'))
            ->where($qb->expr()->eq('i.user_id',$qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('f.user_id',$qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('r.user_id',$qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->in('i.id',$qb->createNamedParameter(array_map('intval',$ids),IQueryBuilder::PARAM_INT_ARRAY)))
            ->executeQuery();
        $rows = $result->fetchAll(); $result->closeCursor();
        $identifiers = $this->identifiers->catalogueIdentifiers($uid, array_map('intval', array_column($rows, 'id')));
        foreach ($rows as &$row) $row['identifiers_json'] = json_encode($identifiers[(int)$row['id']] ?? [], JSON_THROW_ON_ERROR);
        unset($row);
        return $rows;
    }

    /** Called inside InferenceBatchService's transaction after locking and snapshot validation. */
    public function writeInferenceState(string $userId, int $itemId, array $values, ?string $protectedFieldsJson = null): void {
        $before=$this->changeHistory ? $this->findItem($userId,$itemId) : null;
        $allowed = ['creators', 'metadata_source', 'user_edited', 'field_sources', 'identifiers_json'];
        foreach (InferenceChangeSet::FIELDS as [$column]) $allowed[] = $column;
        if (array_diff(array_keys($values), $allowed)) throw new \InvalidArgumentException('invalid_fields');
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_items')->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        if (array_key_exists('authors_json', $values) || array_key_exists('creators', $values)) $qb->set('author_sync_status', $qb->createNamedParameter(AuthorStorageService::PENDING, IQueryBuilder::PARAM_INT));
        if (array_key_exists('series_name', $values) || array_key_exists('series_number', $values)) $qb->set('series_sync_status', $qb->createNamedParameter(SeriesStorageService::PENDING, IQueryBuilder::PARAM_INT));
        if (array_key_exists('printed_issue',$values)) $qb->set('issue_search_key',$qb->createNamedParameter(\OCA\Library\Metadata\MagazineIssue::searchKey((string)$values['printed_issue'])));
        foreach ($values as $column => $value) if ($column !== 'identifiers_json') $qb->set($column, $qb->createNamedParameter($value));
        // Inference Apply/Undo has its own snapshot contract. Keep the older,
        // conservative whole-item protection until it records per-field intent.
        if (array_key_exists('user_edited', $values)) $qb->set('protected_fields_json', $qb->createNamedParameter($protectedFieldsJson));
        $qb->executeStatement();
        if (array_key_exists('identifiers_json', $values)) {
            $identifiers = json_decode($values['identifiers_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($identifiers)) throw new \InvalidArgumentException('invalid_fields');
            $this->syncItemIdentifiers($userId, $itemId, IdentifierService::normalizeIdentifierList($identifiers, 'path-inference', true), false);
        }
        $item = $this->findItem($userId, $itemId);
        $this->refreshReviewFilterFlags($userId, $itemId);
        $this->refreshItemFacetIndex($userId, $itemId, $item['subjects'], $item['classifications'], $this->indexes->typeaheadScalarFacets($item));
        $this->indexes->refreshItemSearchIndex($userId, $itemId);
        if ($item && ($policy=ManagedShelfEvents::policy($this->db,$userId,$itemId,true))) ManagedShelfEvents::edited($this->db,$userId,$itemId,$policy,$before,$item);
        if ($before && $item) {
            $this->changeHistory?->record($userId,$itemId,'path',$before,$item);
            if (QualityFiling::changed($before,$item)) \OCP\Server::get(QualityFiling::class)->assess($userId,$item,$before);
        }
    }

    public function updateItem(string $userId, int $itemId, array $metadata, ?string $expectedRevision = null, ?array $editorLinks = null, ?array $acceptedSources = null, string $changeKind = 'manual', ?string $reviewRevision = null, ?callable $afterSave = null, array $historySource = []): ?array {
        $explicitAuthors = array_key_exists('authors', $metadata);
        $metadata = $this->validateEditableMetadata($metadata);
        $hasIdentifierUpdate = array_key_exists('identifiers', $metadata);
        $identifiers = $hasIdentifierUpdate ? IdentifierService::normalizeIdentifierList($metadata['identifiers'], 'user', true) : [];
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId, $itemId);
            $existing = $this->findItem($userId, $itemId);
            if ($existing === null) throw new \OutOfBoundsException('item_not_found');
            if ($reviewRevision !== null && !hash_equals(CurationInboxService::revision($existing), $reviewRevision)) {
                throw new MetadataConflictException('metadata_changed');
            }
            if ($expectedRevision !== null && !hash_equals($existing['metadataRevision'], $expectedRevision)) {
                throw new MetadataConflictException('metadata_changed');
            }
            // Import and API callers may submit only the fields they changed.
            $submittedFields = array_fill_keys(array_keys($metadata), true);
            foreach ([...ItemMetadata::PUBLICATION_FIELDS, ...array_keys(self::ISSUE_FIELDS)] as $field) {
                if (!array_key_exists($field, $metadata)) $metadata[$field] = $existing[$field] ?? null;
            }
            if (!array_key_exists('personalRating', $metadata)) $metadata['personalRating'] = $existing['personalRating'];
            $authors = array_key_exists('authors', $metadata)
                ? AuthorNames::normalize($metadata['authors'])
                : ((string)($metadata['creators'] ?? '') === ($existing['creators'] ?? '')
                    ? ($existing['authors'] ?? []) : AuthorNames::fromText($metadata['creators'] ?? null, true));
            $metadata['authors'] = $authors;
            if ($explicitAuthors && ($authors !== ($existing['authors'] ?? []) || (string)($metadata['creators'] ?? '') !== ($existing['creators'] ?? ''))) $metadata['creators'] = implode('; ', $authors);
            $this->validateCoverRange($metadata);
            $now = time();
            $publicationType = ItemMetadata::normalizePublicationType((string)($metadata['publicationType'] ?? 'other'));
            $title = trim((string)($metadata['title'] ?? '')) ?: 'Untitled publication';
            $changedFields = [];
            foreach ([...ItemMetadata::PUBLICATION_FIELDS, ...array_keys(self::ISSUE_FIELDS)] as $field) {
                if (!isset($submittedFields[$field]) && !($field === 'creators' && $explicitAuthors)) continue;
                if ($field === 'subjects' || $field === 'classifications') {
                    if (ItemMetadata::normalizeMultiValueField($metadata[$field]) !== ($existing[$field] ?? [])) $changedFields[] = $field;
                    continue;
                }
                $nextValue = $field === 'publicationType' ? $publicationType : ($field === 'title' ? $title : trim((string)($metadata[$field] ?? '')));
                if ($nextValue !== trim((string)($existing[$field] ?? '')) || ($field === 'creators' && $authors !== ($existing['authors'] ?? []))) $changedFields[] = $field;
            }
            if ($hasIdentifierUpdate) {
                $before = array_map(static fn(array $row): string => $row['scheme'] . ':' . $row['displayValue'], $existing['identifiers']);
                $after = array_map(static fn(array $row): string => $row['scheme'] . ':' . $row['displayValue'], $identifiers);
                sort($before, SORT_STRING); sort($after, SORT_STRING);
                if ($before !== $after) $changedFields[] = 'identifiers';
            }
            $protected = [];
            if ($existing['userEdited']) {
                $protectionQuery = $this->db->executeQuery('SELECT protected_fields_json FROM *PREFIX*library_items WHERE user_id=? AND id=?', [$userId, $itemId]);
                $protectedRow = $protectionQuery->fetch();
                $protectionQuery->closeCursor();
                $protected = $this->decodeProtectedFields($protectedRow['protected_fields_json'] ?? null);
            }
            // NULL means an older edit whose individual corrections are unknown.
            $userEdited = $existing['userEdited'] || $changedFields !== [];
            $protected = $existing['userEdited'] && $protected === null ? null : array_values(array_unique(array_merge($protected ?? [], $changedFields)));
            $existingProvenance = $this->existingFieldProvenance($userId, $itemId);
            foreach ($changedFields as $field) if ($field !== 'identifiers') $existingProvenance['fieldSources'][$field] = $acceptedSources[$field] ?? 'user';

            $qb = $this->db->getQueryBuilder();
            $qb->update('library_items')
                ->set('publication_type', $qb->createNamedParameter($publicationType))
                ->set('title', $qb->createNamedParameter($title))
                ->set('subtitle', $qb->createNamedParameter($this->nullableString($metadata['subtitle'] ?? null)))
                ->set('creators', $qb->createNamedParameter($this->nullableString($metadata['creators'] ?? null)))
                ->set('authors_json', $qb->createNamedParameter(AuthorNames::encode($authors)))
                ->set('publication', $qb->createNamedParameter($this->nullableString($metadata['publication'] ?? null)))
                ->set('printed_issue', $qb->createNamedParameter($this->nullableString($metadata['printedIssue'] ?? null)))
                ->set('issue_search_key', $qb->createNamedParameter(\OCA\Library\Metadata\MagazineIssue::searchKey((string)($metadata['printedIssue'] ?? ''))))
                ->set('cover_date_end', $qb->createNamedParameter($this->nullableString($metadata['coverDateEnd'] ?? null)))
                ->set('cover_date_label', $qb->createNamedParameter($this->nullableString($metadata['coverDateLabel'] ?? null)))
                ->set('publication_date', $qb->createNamedParameter($this->nullableString($metadata['publicationDate'] ?? null)))
                ->set('language', $qb->createNamedParameter($this->nullableString($metadata['language'] ?? null)))
                ->set('publisher', $qb->createNamedParameter($this->nullableString($metadata['publisher'] ?? null)))
                ->set('description', $qb->createNamedParameter($this->nullableString($metadata['description'] ?? null)))
                ->set('subjects_json', $qb->createNamedParameter(ItemMetadata::jsonEncodeList(ItemMetadata::normalizeMultiValueField($metadata['subjects'] ?? []))))
                ->set('classifications_json', $qb->createNamedParameter(ItemMetadata::jsonEncodeList(ItemMetadata::normalizeMultiValueField($metadata['classifications'] ?? []))))
                ->set('personal_rating', $qb->createNamedParameter($this->normalizePersonalRating($metadata['personalRating'] ?? null)))
                ->set('metadata_source', $qb->createNamedParameter($userEdited ? 'user' : $existing['metadataSource']))
                ->set('field_sources', $qb->createNamedParameter(json_encode($existingProvenance['fieldSources'], JSON_THROW_ON_ERROR)))
                ->set('field_values', $qb->createNamedParameter(json_encode($existingProvenance['fieldValues'], JSON_THROW_ON_ERROR)))
                ->set('user_edited', $qb->createNamedParameter($userEdited ? 1 : 0))
                ->set('protected_fields_json', $qb->createNamedParameter($userEdited && $protected !== null ? json_encode($protected, JSON_THROW_ON_ERROR) : null))
                ->set('updated_at', $qb->createNamedParameter($now))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
            foreach (['series', 'seriesNumber', 'genre'] as $field) {
                if (array_key_exists($field, $metadata)) $qb->set($this->databaseColumnForField($field), $qb->createNamedParameter($metadata[$field]));
            }
            if (in_array('creators', $changedFields, true)) $qb->set('author_sync_status', $qb->createNamedParameter(AuthorStorageService::PENDING, IQueryBuilder::PARAM_INT));
            if (in_array('series', $changedFields, true) || in_array('seriesNumber', $changedFields, true)) $qb->set('series_sync_status', $qb->createNamedParameter(SeriesStorageService::PENDING, IQueryBuilder::PARAM_INT));
            $qb->executeStatement();

            if ($editorLinks !== null) $this->applyEditorLinks($userId, $itemId, $existing, $editorLinks, isset($historySource['comicVineUrl']));

            $this->refreshReviewFilterFlags($userId, $itemId);
            $this->refreshItemFacetIndex(
                $userId,
                $itemId,
                ItemMetadata::normalizeMultiValueField($metadata['subjects'] ?? []),
                ItemMetadata::normalizeMultiValueField($metadata['classifications'] ?? []),
                $this->indexes->typeaheadScalarFacets($metadata)
            );
            if (in_array('identifiers', $changedFields, true)) $this->syncItemIdentifiers($userId, $itemId, $identifiers);
            $this->indexes->refreshItemSearchIndex($userId, $itemId);
            $saved = $this->findItem($userId, $itemId);
            $historyId = $saved === null ? null : $this->changeHistory?->record($userId, $itemId, $acceptedSources !== null && $changeKind === 'manual' && !isset($historySource['comicVineUrl']) ? 'provider' : $changeKind, $existing, $saved, $historySource + ($acceptedSources ?? []));
            if ($saved !== null && $changeKind !== 'scan' && ($policy=ManagedShelfEvents::policy($this->db,$userId,$itemId,true))) {
                ManagedShelfEvents::edited($this->db,$userId,$itemId,$policy,$existing,$saved);
                ManagedShelfEvents::forgetChangedOverrides($this->db,$userId,$itemId,$existing,$saved);
            }
            if ($saved !== null && $changeKind !== 'scan' && QualityFiling::changed($existing,$saved)) {
                \OCP\Server::get(QualityFiling::class)->assess($userId,$saved,$existing,$saved['syncRun'] ?? null);
            }
            if ($saved !== null && $afterSave !== null) $afterSave($existing, $saved + ['catalogueEventId'=>$historyId]);
            $this->db->commit();
            $this->workQueue?->indexing($userId);
            // Queue exact Home counts after an approved edit; scans use the
            // normal snapshot TTL instead of writing a preference per file.
            if ($expectedRevision !== null && $changedFields !== [] && $this->config !== null) {
                try {
                    if ($this->config->getUserValue($userId,'library','home_health_requested','')==='')
                        $this->config->setUserValue($userId,'library','home_health_requested',(string)time());
                    $this->workQueue?->wake('CurationJob');
                } catch (\Throwable) { /* A dashboard failure cannot undo a committed book edit. */ }
            }
            return $saved;
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    /** Save the visible relationships with the publication fields in the same transaction. */
    private function applyEditorLinks(string $uid, int $itemId, array $item, array $links, bool $reviewedNames = false): void {
        $this->db->insertIfNotExist('*PREFIX*library_genre_tree_state',['user_id'=>$uid,'revision'=>0],['user_id']);
        $this->db->executeStatement('UPDATE *PREFIX*library_genre_tree_state SET revision=revision WHERE user_id=?',[$uid]);
        $ids = static function (mixed $value): array {
            if (!is_array($value) || !array_is_list($value) || count($value) > 128) throw new \InvalidArgumentException('editor_links');
            $result = [];
            foreach ($value as $id) {
                if (!is_int($id) || $id < 1 || $id > 2147483647 || in_array($id, $result, true)) throw new \InvalidArgumentException('editor_links');
                $result[] = $id;
            }
            return $result;
        };
        foreach (['beforeAuthors', 'authors', 'beforeGenres', 'genres'] as $key) if (!array_key_exists($key, $links)) throw new \InvalidArgumentException('editor_links');
        $beforeAuthors = $ids($links['beforeAuthors']);
        if ($reviewedNames && is_array($links['authors']) && array_is_list($links['authors'])) {
            $names = array_values(array_filter($links['authors'], 'is_string'));
            if ($names !== []) {
                if (count($links['authors']) > 128 || (int)$item['authorSyncStatus'] !== AuthorStorageService::SYNCED) {
                    throw new MetadataConflictException('authors_not_ready');
                }
                $resolved = \OCP\Server::get(AuthorStorageService::class)->resolveReviewedNames($uid, $names);
                $links['authors'] = array_values(array_unique(array_map(static fn($author) => is_string($author) ? $resolved[$author] : $author, $links['authors']), SORT_REGULAR));
            }
        }
        if (!is_array($links['authors']) || !array_is_list($links['authors']) || count($links['authors']) > 128) throw new \InvalidArgumentException('editor_links');
        foreach ($links['authors'] as &$credit) {
            if (!is_array($credit)) continue;
            if (array_keys($credit) !== ['create'] || !is_string($credit['create'])) throw new \InvalidArgumentException('editor_links');
            $credit = (int)\OCP\Server::get(AuthorDirectoryService::class)->create($uid, $credit['create'])['id'];
        }
        unset($credit);
        $authors = $ids($links['authors']);
        if ($reviewedNames && is_string($links['series'] ?? null)) {
            if ((int)$item['seriesSyncStatus'] !== SeriesStorageService::SYNCED) throw new MetadataConflictException('series_not_ready');
            $links['series'] = \OCP\Server::get(SeriesStorageService::class)->resolveReviewedName($uid, $links['series']);
        }
        $beforeGenres = $ids($links['beforeGenres']); $genres = $ids($links['genres']);
        foreach (['beforeSeries', 'series'] as $key) if (!array_key_exists($key, $links) || (!is_int($links[$key]) && $links[$key] !== null) || ($links[$key] !== null && ($links[$key] < 1 || $links[$key] > 2147483647))) throw new \InvalidArgumentException('editor_links');
        foreach (['beforePart', 'part'] as $key) if (!array_key_exists($key, $links) || !is_string($links[$key]) || mb_strlen($links[$key]) > 64) throw new \InvalidArgumentException('editor_links');
        $authorRows = $this->db->executeQuery('SELECT id,author_id,position FROM *PREFIX*library_item_authors WHERE user_id=? AND item_id=? ORDER BY position', [$uid, $itemId])->fetchAll();
        $currentAuthors = array_map('intval', array_column($authorRows, 'author_id'));
        $seriesRows = $this->db->executeQuery('SELECT series_id,part_number FROM *PREFIX*library_item_series WHERE user_id=? AND item_id=? AND slot=0', [$uid, $itemId])->fetchAll();
        $currentSeries = isset($seriesRows[0]) ? (int)$seriesRows[0]['series_id'] : null;
        $currentPart = (string)($seriesRows[0]['part_number'] ?? '');
        $genreRows = $this->db->executeQuery('SELECT genre_id FROM *PREFIX*library_item_genres WHERE user_id=? AND item_id=? AND active=1', [$uid, $itemId])->fetchAll();
        $currentGenres = array_map('intval', array_column($genreRows, 'genre_id'));
        sort($currentGenres); $sortedBeforeGenres = $beforeGenres; sort($sortedBeforeGenres);
        if ($currentAuthors !== $beforeAuthors || $currentSeries !== $links['beforeSeries'] || $currentPart !== $links['beforePart'] || $currentGenres !== $sortedBeforeGenres) throw new MetadataConflictException('relationships_changed');

        if ($authors !== $currentAuthors) {
            if ((int)$item['authorSyncStatus'] !== AuthorStorageService::SYNCED) throw new MetadataConflictException('authors_not_ready');
            foreach ($authors as $authorId) {
                $result = $this->db->executeQuery('SELECT display_name FROM *PREFIX*library_authors WHERE user_id=? AND id=? AND merged_into IS NULL', [$uid, $authorId]);
                $author = $result->fetch(); $result->closeCursor();
                if ($author === false) throw new \InvalidArgumentException('editor_author');
                $names[$authorId] = (string)$author['display_name'];
            }
            for ($position = count($authors); $position < count($authorRows); $position++) $this->db->executeStatement('DELETE FROM *PREFIX*library_item_authors WHERE user_id=? AND id=?', [$uid, (int)$authorRows[$position]['id']]);
            foreach ($authors as $position => $authorId) {
                if (isset($authorRows[$position])) {
                    if ((int)$authorRows[$position]['author_id'] !== $authorId) $this->db->executeStatement('UPDATE *PREFIX*library_item_authors SET author_id=?,assignment_source=?,revision=revision+1 WHERE user_id=? AND id=?', [$authorId, 'manual', $uid, (int)$authorRows[$position]['id']]);
                } else {
                    $this->db->executeStatement('INSERT INTO *PREFIX*library_item_authors (user_id,item_id,author_id,position,source_name,source_sort_name,assignment_source,revision) VALUES (?,?,?,?,?,?,?,?)', [$uid, $itemId, $authorId, $position, $names[$authorId], null, 'manual', 1]);
                }
            }
            $this->db->executeStatement('DELETE FROM *PREFIX*library_dup_hints WHERE user_id=? AND (left_id=? OR right_id=?)', [$uid, $itemId, $itemId]);
        }

        $part = trim($links['part']);
        if ($links['series'] !== $currentSeries || $part !== $currentPart) {
            $this->db->executeStatement('UPDATE *PREFIX*library_series_state SET updated_at=? WHERE user_id=?', [time(), $uid]);
            if ((int)$item['seriesSyncStatus'] !== SeriesStorageService::SYNCED) throw new MetadataConflictException('series_not_ready');
            if ($links['series'] !== null) {
                $lock = $this->db->getDatabaseProvider() === 'sqlite' ? '' : ' FOR UPDATE';
                $result = $this->db->executeQuery('SELECT id FROM *PREFIX*library_series WHERE user_id=? AND id=? AND merged_into IS NULL' . $lock, [$uid, $links['series']]);
                $found = $result->fetch() !== false; $result->closeCursor();
                if (!$found) throw new \InvalidArgumentException('editor_series');
            } elseif ($part !== '') throw new \InvalidArgumentException('editor_part');
            if ($currentSeries === null && $links['series'] !== null) {
                $this->db->executeStatement('INSERT INTO *PREFIX*library_item_series (user_id,item_id,slot,series_id,part_number,source_name,source_number,revision,assignment_source) VALUES (?,?,?,?,?,?,?,?,?)', [$uid, $itemId, 0, $links['series'], $part === '' ? null : $part, (string)($item['series'] ?? ''), $item['seriesNumber'] ?? null, 1, 'manual']);
            } elseif ($links['series'] === null) {
                $this->db->executeStatement('DELETE FROM *PREFIX*library_item_series WHERE user_id=? AND item_id=? AND slot=0', [$uid, $itemId]);
            } else {
                $this->db->executeStatement('UPDATE *PREFIX*library_item_series SET series_id=?,part_number=?,assignment_source=?,revision=revision+1 WHERE user_id=? AND item_id=? AND slot=0', [$links['series'], $part === '' ? null : $part, 'manual', $uid, $itemId]);
            }
        }

        foreach ($genres as $genreId) {
            $genreQuery=$this->db->getQueryBuilder();$genreQuery->select('id')->from('library_genres')->where($genreQuery->expr()->eq('user_id',$genreQuery->createNamedParameter($uid)))->andWhere($genreQuery->expr()->eq('id',$genreQuery->createNamedParameter($genreId)));
            if ($this->db->getDatabaseProvider()!=='sqlite') $genreQuery->forUpdate();
            $result=$genreQuery->executeQuery();$found=$result->fetch()!==false;$result->closeCursor();
            if (!$found) throw new \InvalidArgumentException('editor_genre');
        }
        foreach ($currentGenres as $genreId) if (!in_array($genreId, $genres, true)) $this->db->executeStatement('UPDATE *PREFIX*library_item_genres SET active=0,assignment_source=? WHERE user_id=? AND item_id=? AND genre_id=?', ['manual', $uid, $itemId, $genreId]);
        foreach ($genres as $genreId) if (!in_array($genreId, $currentGenres, true)) {
            $this->db->insertIfNotExist('*PREFIX*library_item_genres', ['user_id' => $uid, 'item_id' => $itemId, 'genre_id' => $genreId, 'active' => 1, 'assignment_source' => 'manual'], ['user_id', 'item_id', 'genre_id']);
            $this->db->executeStatement('UPDATE *PREFIX*library_item_genres SET active=1,assignment_source=? WHERE user_id=? AND item_id=? AND genre_id=?', ['manual', $uid, $itemId, $genreId]);
        }
    }

    /** Apply an approved source-language mapping while preserving existing manual corrections. */
    public function applyReviewedLanguage(string $userId, int $itemId, string $codes): string {
        $codes = LanguageNormalizer::reviewedCodes($codes);
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId, $itemId);
            $result = $this->db->executeQuery('SELECT user_edited,protected_fields_json,field_sources FROM *PREFIX*library_items WHERE user_id=? AND id=?', [$userId, $itemId]);
            $row = $result->fetch(); $result->closeCursor();
            if ($row === false) { $this->db->commit(); return 'missing'; }
            $edited = in_array($row['user_edited'], [true, 1, '1', 't', 'true'], true);
            $protected = $this->decodeProtectedFields($row['protected_fields_json'] ?? null);
            if ($edited && ($protected === null || in_array('language', $protected, true))) {
                $this->db->commit(); return 'protected';
            }
            $protected = array_values(array_unique([...($protected ?? []), 'language']));
            $sources = ItemMetadata::decodeJsonMap($row['field_sources'] ?? null);
            $sources['language'] = 'user';
            $this->db->executeStatement('UPDATE *PREFIX*library_items SET language=?,user_edited=TRUE,protected_fields_json=?,field_sources=?,metadata_source=?,scanner_index_hash=NULL,updated_at=? WHERE user_id=? AND id=?',
                [$codes, json_encode($protected, JSON_THROW_ON_ERROR), json_encode($sources, JSON_THROW_ON_ERROR), 'user', time(), $userId, $itemId]);
            $this->refreshReviewFilterFlags($userId, $itemId);
            $this->db->commit();
            return 'applied';
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    /** Normalize an older imported value only if no language correction appeared meanwhile. */
    public function normalizeImportedLanguage(string $userId, int $itemId, string $expectedReviewHash, string $codes): void {
        $codes = LanguageNormalizer::reviewedCodes($codes);
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId, $itemId);
            $result = $this->db->executeQuery('SELECT language,language_review_hash,user_edited,protected_fields_json,field_values FROM *PREFIX*library_items WHERE user_id=? AND id=?', [$userId, $itemId]);
            $row = $result->fetch(); $result->closeCursor();
            if ($row === false || $row['language_review_hash'] !== $expectedReviewHash || (string)($row['language'] ?? '') === $codes) {
                $this->db->commit(); return;
            }
            $edited = in_array($row['user_edited'], [true, 1, '1', 't', 'true'], true);
            $protected = $this->decodeProtectedFields($row['protected_fields_json'] ?? null);
            if ($edited && ($protected === null || in_array('language', $protected, true))) {
                $this->db->commit(); return;
            }
            $values = ItemMetadata::decodeJsonMap($row['field_values'] ?? null);
            if (!isset($values['languageOriginal'])) $values['languageOriginal'] = (string)($values['language'] ?? $row['language'] ?? '');
            $values['language'] = $codes;
            $this->db->executeStatement('UPDATE *PREFIX*library_items SET language=?,field_values=?,scanner_index_hash=NULL,updated_at=? WHERE user_id=? AND id=?',
                [$codes, json_encode($values, JSON_THROW_ON_ERROR), time(), $userId, $itemId]);
            $this->db->commit();
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }


    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function validateCoverRange(array $metadata): void {
        $start = (string)($metadata['publicationDate'] ?? '');
        $end = (string)($metadata['coverDateEnd'] ?? '');
        if ($end !== '' && (!\OCA\Library\Metadata\MagazineIssue::validDate($end) || $start === '' || $end < $start)) {
            throw new \InvalidArgumentException('Invalid cover date range');
        }
    }

    private function validateEditableMetadata(array $metadata): array {
        if (ScannerMetadataFields::rejected($metadata)!==[]) throw new \InvalidArgumentException('Metadata exceeds supported field limits.');
        if (array_key_exists('authors', $metadata)) AuthorNames::normalize($metadata['authors']);
        foreach (['series', 'seriesNumber', 'genre'] as $field) {
            if (array_key_exists($field, $metadata)) $metadata[$field] = $this->normalizeExtendedField($field, $metadata[$field]);
        }
        $publicationDate = trim((string)($metadata['publicationDate'] ?? ''));
        if ($publicationDate !== '' && preg_match('/^\d{4}(-\d{2}){0,2}$/', $publicationDate) !== 1) {
            throw new \InvalidArgumentException('Publication date must use YYYY, YYYY-MM, or YYYY-MM-DD.');
        }
        if ($publicationDate !== '') {
            $parts = array_map('intval', explode('-', $publicationDate));
            $year = $parts[0];
            $month = $parts[1] ?? 1;
            $day = $parts[2] ?? 1;
            if ($year < 1 || $month < 1 || $month > 12 || $day < 1 || !checkdate($month, $day, $year)) {
                throw new \InvalidArgumentException('Publication date must use YYYY, YYYY-MM, or YYYY-MM-DD.');
            }
        }

        $language = trim((string)($metadata['language'] ?? ''));
        if ($language !== '') $metadata['language'] = LanguageNormalizer::reviewedCodes($language);

        $this->normalizePersonalRating($metadata['personalRating'] ?? null);

        return $metadata;
    }

    /** Normalize only clearly coded source lists; preserve ambiguous source text. */
    private function sourceLanguage(string $language): ?string {
        $language = trim($language);
        if ($language === '') return null;
        return LanguageNormalizer::normalize($language) ?? $language;
    }

    public function setStarred(string $userId, int $itemId, bool $starred): bool {
        $this->db->beginTransaction();
        try {
        ItemWriteLock::lock($this->db, $userId,$itemId);
        $before=$this->changeHistory ? $this->findItem($userId,$itemId) : null;
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update('library_items')
            ->set('starred', $qb->createNamedParameter($starred ? 1 : 0))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();

        if ($before) $this->changeHistory?->record($userId,$itemId,'personal',$before,$this->findItem($userId,$itemId));
        $this->db->commit();
        return $affected > 0;
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }

    /** A Library-only state. Import updates keep this column unchanged. */
    public function setMarkedForDeletion(string $userId, int $itemId, bool $marked): ?int {
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId, $itemId);
            $item = $this->findItem($userId, $itemId);
            if ($item === null) throw new \OutOfBoundsException('item_not_found');
            $timestamp = $marked ? (($item['markedForDeletionAt'] ?? 0) ?: time()) : null;
            $qb = $this->db->getQueryBuilder();
            $qb->update('library_items')
                ->set('marked_for_deletion_at', $qb->createNamedParameter($timestamp))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->executeStatement();
            $this->duplicateIndex?->changed($userId, $itemId);
            $this->changeHistory?->record($userId,$itemId,'personal',$item,$this->findItem($userId,$itemId));
            $this->db->commit();
            if ($this->config !== null) ShelfCountSnapshot::invalidate($this->config, $userId);
            return $timestamp ?? 0;
        } catch (\OutOfBoundsException) {
            $this->db->rollBack();
            return null;
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    /** Save personal state without promoting imported publication metadata to a user edit. */
    public function setPersonalRating(string $userId, int $itemId, mixed $rating, string $expectedRevision, string $changeKind = 'manual'): array {
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) !== 1) throw new MetadataConflictException('metadata_revision_required');
        $normalized = $this->normalizePersonalRating($rating);
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId, $itemId);
            $current = $this->findItem($userId, $itemId);
            if ($current === null) throw new \OutOfBoundsException('item_not_found');
            if (!hash_equals($current['metadataRevision'], $expectedRevision)) throw new MetadataConflictException('metadata_changed');
            $qb = $this->db->getQueryBuilder();
            $qb->update('library_items')
                ->set('personal_rating', $qb->createNamedParameter($normalized))
                ->set('updated_at', $qb->createNamedParameter(time()))
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
                ->executeStatement();
            $updated = $this->findItem($userId, $itemId);
            if ($updated === null) throw new \OutOfBoundsException('item_not_found');
            $this->changeHistory?->record($userId,$itemId,$changeKind,$current,$updated);
            $this->db->commit();
            return ['rating' => $updated['personalRating'], 'metadataRevision' => $updated['metadataRevision']];
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    public function setWorkflowStatus(string $userId, int $itemId, string $workflowStatus): bool {
        $normalized = ItemMetadata::normalizeWorkflowStatus($workflowStatus);
        $this->db->beginTransaction();
        try {
        ItemWriteLock::lock($this->db, $userId,$itemId);
        $before=$this->changeHistory ? $this->findItem($userId,$itemId) : null;
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update('library_items')
            ->set('workflow_status', $qb->createNamedParameter($normalized))
            ->set('workflow_sort_rank', $qb->createNamedParameter(self::WORKFLOW_SORT_RANK[$normalized] ?? 7))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();

        if ($before) $this->changeHistory?->record($userId,$itemId,'personal',$before,$this->findItem($userId,$itemId));
        $this->db->commit();
        return $affected > 0;
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }

    public function markOpened(string $userId, int $itemId): ?array {
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update('library_items')
            ->set('last_opened_at', $qb->createNamedParameter($now))
            ->set('updated_at', $qb->createNamedParameter($now))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();

        return $affected > 0 ? $this->findItem($userId, $itemId) : null;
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

    public function resetFieldToScannerCandidate(string $userId, int $itemId, string $field): bool {
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId,$itemId);$before=$this->findItem($userId,$itemId);
            $changed=$this->resetFieldToScannerCandidateInternal($userId,$itemId,$field);
            if ($changed && $before) $this->changeHistory?->record($userId,$itemId,'scanner_accept',$before,$this->findItem($userId,$itemId));
            $this->db->commit();return $changed;
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }
    private function resetFieldToScannerCandidateInternal(string $userId, int $itemId, string $field): bool {
        $column = $this->databaseColumnForField($field);
        if ($column === null) {
            return false;
        }

        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('field_sources', 'field_values', 'protected_fields_json')
            ->from('library_items')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return false;
        }

        $candidateValues = ItemMetadata::decodeJsonMap($row['field_values'] ?? null);
        $candidateSources = ItemMetadata::decodeJsonMap($row['field_sources'] ?? null);
        $protected = $this->decodeProtectedFields($row['protected_fields_json'] ?? null);
        if (!array_key_exists($field, $candidateValues)) {
            return false;
        }

        if ($field === 'creators') $candidateValues['authors'] = $candidateValues['authors'] ?? AuthorNames::encode(AuthorNames::fromText($candidateValues[$field]));
        $candidateSources[$field] = ItemMetadata::scannerFieldSource($field, $candidateSources, $candidateValues);
        $candidateValues[$field] = (string)$candidateValues[$field];

        $qb = $this->db->getQueryBuilder();
        $qb->update('library_items');
        if ($field === 'creators') $qb->set('author_sync_status', $qb->createNamedParameter(AuthorStorageService::PENDING, IQueryBuilder::PARAM_INT))->set('authors_json', $qb->createNamedParameter($candidateValues['authors']));
        if ($field === 'series' || $field === 'seriesNumber') $qb->set('series_sync_status', $qb->createNamedParameter(SeriesStorageService::PENDING, IQueryBuilder::PARAM_INT));
        $affected = $qb
            ->set($column, $qb->createNamedParameter($this->databaseValueForField($field, $candidateValues[$field])))
            ->set('metadata_source', $qb->createNamedParameter('mixed'))
            ->set('user_edited', $qb->createNamedParameter(1))
            ->set('protected_fields_json', $qb->createNamedParameter($protected === null ? null : json_encode(array_values(array_diff($protected, [$field])), JSON_THROW_ON_ERROR)))
            ->set('field_sources', $qb->createNamedParameter(json_encode($candidateSources, JSON_THROW_ON_ERROR)))
            ->set('field_values', $qb->createNamedParameter(json_encode($candidateValues, JSON_THROW_ON_ERROR)))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();

        if ($affected > 0) {
            $this->refreshReviewFilterFlags($userId, $itemId);
            $item = $this->findItem($userId, $itemId);
            $this->refreshItemFacetIndex($userId, $itemId, $item['subjects'], $item['classifications'], $this->indexes->typeaheadScalarFacets($item));
            $this->indexes->refreshItemSearchIndex($userId, $itemId);
        }
        return $affected > 0;
    }

    public function resetAllFieldsToScannerCandidates(string $userId, int $itemId): bool {
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId,$itemId);$before=$this->findItem($userId,$itemId);
            $changed=$this->resetAllFieldsToScannerCandidatesInternal($userId,$itemId);
            if ($changed && $before) $this->changeHistory?->record($userId,$itemId,'scanner_accept',$before,$this->findItem($userId,$itemId));
            $this->db->commit();return $changed;
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }
    private function resetAllFieldsToScannerCandidatesInternal(string $userId, int $itemId): bool {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('field_sources', 'field_values', 'protected_fields_json')
            ->from('library_items')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return false;
        }

        $candidateValues = ItemMetadata::decodeJsonMap($row['field_values'] ?? null);
        $candidateSources = ItemMetadata::decodeJsonMap($row['field_sources'] ?? null);
        $protected = $this->decodeProtectedFields($row['protected_fields_json'] ?? null);
        $qb = $this->db->getQueryBuilder();
        $update = $qb->update('library_items');
        $hasCandidate = false;
        $resetFields = [];
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            if (!array_key_exists($field, $candidateValues)) {
                continue;
            }
            $column = $this->databaseColumnForField($field);
            if ($column === null) {
                continue;
            }
            $candidateSources[$field] = ItemMetadata::scannerFieldSource($field, $candidateSources, $candidateValues);
            $candidateValues[$field] = (string)$candidateValues[$field];
            $update->set($column, $qb->createNamedParameter($this->databaseValueForField($field, $candidateValues[$field])));
            if ($field === 'creators') $update->set('author_sync_status', $update->createNamedParameter(AuthorStorageService::PENDING, IQueryBuilder::PARAM_INT))->set('authors_json', $qb->createNamedParameter($candidateValues['authors'] ?? AuthorNames::encode(AuthorNames::fromText($candidateValues[$field]))));
            if ($field === 'series' || $field === 'seriesNumber') $update->set('series_sync_status', $qb->createNamedParameter(SeriesStorageService::PENDING, IQueryBuilder::PARAM_INT));
            $hasCandidate = true;
            $resetFields[] = $field;
        }
        if (!$hasCandidate) {
            return false;
        }

        $affected = $update
            ->set('metadata_source', $qb->createNamedParameter('mixed'))
            ->set('user_edited', $qb->createNamedParameter(1))
            ->set('protected_fields_json', $qb->createNamedParameter($protected === null ? null : json_encode(array_values(array_diff($protected, $resetFields)), JSON_THROW_ON_ERROR)))
            ->set('field_sources', $qb->createNamedParameter(json_encode($candidateSources, JSON_THROW_ON_ERROR)))
            ->set('field_values', $qb->createNamedParameter(json_encode($candidateValues, JSON_THROW_ON_ERROR)))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();

        if ($affected > 0) {
            $this->refreshReviewFilterFlags($userId, $itemId);
            $item = $this->findItem($userId, $itemId);
            $this->refreshItemFacetIndex($userId, $itemId, $item['subjects'], $item['classifications'], $this->indexes->typeaheadScalarFacets($item));
            $this->indexes->refreshItemSearchIndex($userId, $itemId);
        }
        return $affected > 0;
    }

    public function bulkResetFieldsToScannerCandidates(string $userId, mixed $itemIds): array {
        $ids = $this->normalizeBulkItemIds($itemIds);
        $resetItems = 0;
        foreach ($ids as $itemId) {
            if ($this->resetAllFieldsToScannerCandidates($userId, $itemId)) {
                $resetItems++;
            }
        }

        return [
            'requestedItems' => count($ids),
            'resetItems' => $resetItems,
            'skippedItems' => count($ids) - $resetItems,
        ];
    }

    public function previewBatchMetadataEdit(string $userId, array $itemIds, string $field, string $value): array {
        $ids = $this->normalizeBulkItemIds($itemIds);
        $field = trim($field);
        if (!in_array($field, ItemMetadata::PUBLICATION_FIELDS, true) || $this->databaseColumnForField($field) === null) {
            return [
                'previewOnly' => true,
                'invalidField' => true,
                'field' => $field,
                'value' => $value,
                'requestedItems' => count($ids),
                'changedItems' => 0,
                'unchangedItems' => 0,
                'skippedItems' => count($ids),
                'examples' => [],
            ];
        }

        $normalizedValue = $this->databaseValueForField($field, $value);
        $changedItems = 0;
        $unchangedItems = 0;
        $skippedItems = 0;
        $examples = [];
        $revisions = [];
        foreach ($ids as $itemId) {
            $item = $this->findItem($userId, $itemId);
            if ($item === null) {
                $skippedItems++;
                continue;
            }
            $revisions[$itemId]=$item['metadataRevision'];
            $currentValue = $this->previewComparableValue($item, $field);
            $willChange = $currentValue !== $normalizedValue;
            if ($willChange) {
                $changedItems++;
            } else {
                $unchangedItems++;
            }
            if (count($examples) < 5) {
                $examples[] = [
                    'itemId' => (int)$item['id'],
                    'title' => (string)$item['title'],
                    'currentValue' => $currentValue,
                    'newValue' => $normalizedValue,
                    'willChange' => $willChange,
                ];
            }
        }

        return [
            'previewOnly' => true,
            'invalidField' => false,
            'field' => $field,
            'value' => $normalizedValue,
            'requestedItems' => count($ids),
            'changedItems' => $changedItems,
            'unchangedItems' => $unchangedItems,
            'skippedItems' => $skippedItems,
            'examples' => $examples,'revisions'=>$revisions,
        ];
    }

    public function applyBatchMetadataEdit(string $userId, array $itemIds, string $field, string $value, ?array $revisions=null): array {
        $ids = $this->normalizeBulkItemIds($itemIds);
        $field = trim($field);
        $preview = $this->previewBatchMetadataEdit($userId, $ids, $field, $value);
        if (!empty($preview['invalidField'])) {
            return array_merge($preview, [
                'previewOnly' => false,
                'appliedItems' => 0,
            ]);
        }

        $normalizedValue = $preview['value'] ?? $this->databaseValueForField($field, $value);
        $appliedItems = 0;
        $unchangedItems = 0;
        $skippedItems = 0;
        foreach ($ids as $itemId) {
            $item = $this->findItem($userId, $itemId);
            if ($item === null) {
                $skippedItems++;
                continue;
            }
            if ($this->previewComparableValue($item, $field) === $normalizedValue) {
                $unchangedItems++;
                continue;
            }
            if ($this->updateSingleMetadataField($userId, $itemId, $field, $normalizedValue,$revisions===null ? null : ($revisions[$itemId] ?? ''))) {
                $appliedItems++;
            } else {
                $skippedItems++;
            }
        }

        return array_merge($preview, [
            'previewOnly' => false,
            'requestedItems' => count($ids),
            'appliedItems' => $appliedItems,
            'changedItems' => $appliedItems,
            'unchangedItems' => $unchangedItems,
            'skippedItems' => $skippedItems,
        ]);
    }

    private function updateSingleMetadataField(string $userId, int $itemId, string $field, ?string $normalizedValue, ?string $revision=null): bool {
        $column = $this->databaseColumnForField($field);
        if ($column === null || !in_array($field, ItemMetadata::PUBLICATION_FIELDS, true)) {
            return false;
        }
        $this->validateEditableMetadata([$field => $normalizedValue]);
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db, $userId, $itemId);
            $current = $this->findItem($userId, $itemId);
            if ($current === null || ($revision!==null && $revision!==$current['metadataRevision']) || $this->previewComparableValue($current, $field) === $normalizedValue) {
                $this->db->commit();
                return false;
            }
            $existingProvenance = $this->existingFieldProvenance($userId, $itemId);
            $existingProvenance['fieldSources'][$field] = 'user';
            $protectionQuery = $this->db->executeQuery('SELECT protected_fields_json FROM *PREFIX*library_items WHERE user_id=? AND id=?', [$userId, $itemId]);
            $protectionRow = $protectionQuery->fetch();
            $protectionQuery->closeCursor();
            $protected = $current['userEdited'] ? $this->decodeProtectedFields($protectionRow['protected_fields_json'] ?? null) : [];
            if ($protected !== null) $protected = array_values(array_unique([...$protected, $field]));

            $qb = $this->db->getQueryBuilder();
            $qb->update('library_items');
            if ($field === 'creators') $qb->set('author_sync_status', $qb->createNamedParameter(AuthorStorageService::PENDING, IQueryBuilder::PARAM_INT))->set('authors_json', $qb->createNamedParameter(AuthorNames::encode(AuthorNames::fromText($normalizedValue, true))));
            if ($field === 'series' || $field === 'seriesNumber') $qb->set('series_sync_status', $qb->createNamedParameter(SeriesStorageService::PENDING, IQueryBuilder::PARAM_INT));
            $affected = $qb
                ->set($column, $qb->createNamedParameter($normalizedValue))
                ->set('metadata_source', $qb->createNamedParameter('user'))
                ->set('field_sources', $qb->createNamedParameter(json_encode($existingProvenance['fieldSources'], JSON_THROW_ON_ERROR)))
                ->set('field_values', $qb->createNamedParameter(json_encode($existingProvenance['fieldValues'], JSON_THROW_ON_ERROR)))
                ->set('user_edited', $qb->createNamedParameter(1))
                ->set('protected_fields_json', $qb->createNamedParameter($protected === null ? null : json_encode($protected, JSON_THROW_ON_ERROR)))
                ->set('updated_at', $qb->createNamedParameter(time()))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->executeStatement();
            if ($affected > 0) {
                $this->refreshReviewFilterFlags($userId, $itemId);
                $item = $this->findItem($userId, $itemId);
                $this->refreshItemFacetIndex($userId, $itemId, $item['subjects'], $item['classifications'], $this->indexes->typeaheadScalarFacets($item));
                $this->indexes->refreshItemSearchIndex($userId, $itemId);
            }
            $this->db->commit();
            return $affected > 0;
        } catch (\OutOfBoundsException) { $this->db->rollBack(); return false;
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    private function previewComparableValue(array $item, string $field): ?string {
        if ($field === 'publicationType') {
            return ItemMetadata::normalizePublicationType((string)($item[$field] ?? 'other'));
        }
        if ($field === 'title') {
            return trim((string)($item[$field] ?? '')) ?: 'Untitled publication';
        }
        if ($field === 'subjects' || $field === 'classifications') {
            return ItemMetadata::jsonEncodeList(ItemMetadata::normalizeMultiValueField($item[$field] ?? []));
        }
        $current = trim((string)($item[$field] ?? ''));
        return $current === '' ? null : $current;
    }

    /**
     * @return array<int, int>
     */
    private function normalizeBulkItemIds(mixed $itemIds): array {
        if (is_array($itemIds)) {
            $parts = $itemIds;
        } else {
            $parts = preg_split('/[^0-9]+/', (string)$itemIds) ?: [];
        }
        $ids = [];
        foreach ($parts as $part) {
            $id = (int)$part;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > self::BULK_ITEM_LIMIT) {
            throw new BatchLimitExceededException(self::BULK_ITEM_LIMIT);
        }
        return $ids;
    }

    public function listItems(string $userId): array {
        return $this->catalogue->listItems($userId);
    }

    public function homeRows(string $userId, int $rowLimit = 8): array {
        return $this->catalogue->homeRows($userId, $rowLimit);
    }

    public function continueReadingRows(string $userId, int $rowLimit): array {
        return $this->catalogue->continueReadingRows($userId, $rowLimit);
    }


    public function homeShelfSummaries(string $userId, int $limit = 8): array {
        return $this->catalogue->homeShelfSummaries($userId, $limit);
    }

    public function shelfSummaries(string $userId, int $limit = 200): array {
        return $this->catalogue->shelfSummaries($userId, $limit);
    }

    public function shelfTree(string $userId, int $limit = 200): array {
        return $this->catalogue->shelfTree($userId, $limit);
    }

    public function shelfChildren(string $userId, int $rootId, string $parentPath, int $limit = 100, int $offset = 0): array {
        return $this->catalogue->shelfChildren($userId, $rootId, $parentPath, $limit, $offset);
    }

    public function smartViewCounts(string $userId, bool $includeScannerConflicts = true): array {
        return $this->catalogue->smartViewCounts($userId, $includeScannerConflicts);
    }

    public function countCatalogue(string $userId, array $filters): int {
        return $this->catalogue->countCatalogue($userId, $filters);
    }

    public function boundedSearchCount(string $userId, array $filters): int {
        return $this->catalogue->boundedSearchCount($userId, $filters);
    }

    public function catalogueLanguageValues(string $userId, array $filters): array {
        return $this->catalogue->languageValues($userId, $filters);
    }

    public function namingSelection(string $uid, array $filters, string $filename, ?array $ids = null): array {
        return $this->catalogue->namingSelection($uid, $filters, $filename, $ids);
    }

    public function namingRows(string $uid, array $filters, string $filename, ?array $ids = null): \Generator {
        return $this->catalogue->namingRows($uid, $filters, $filename, $ids);
    }

    public function filingSelection(string $userId, array $filters): array {
        return $this->catalogue->filingSelection($userId, $filters);
    }

    public function scopedOcrSelection(string $userId, array $filters, ?array $ids, ?int $rootId): array {
        return $this->catalogue->scopedOcrSelection($userId, $filters, $ids, $rootId);
    }

    public function itemIdsForCatalogueFilters(string $userId, array $filters, int $limit = 5000): array {
        return $this->catalogue->itemIdsForCatalogueFilters($userId, $filters, $limit);
    }

    public function queryCatalogue(string $userId, array $filters, array $pagination, bool $includeFacets = true): array {
        return $this->catalogue->queryCatalogue($userId, $filters, $pagination, $includeFacets);
    }

    public function curationItems(string $userId, array $ids): array {
        if (!$ids) return [];
        if (count($ids)>self::CURATION_ITEMS_LIMIT || array_filter($ids,static fn($id)=>!is_int($id) || $id<1)) throw new \InvalidArgumentException('item_ids');
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('i.id', 'i.library_file_id', 'i.publication_type', 'i.title', 'i.subtitle', 'i.creators', 'i.authors_json', 'i.author_sync_status', 'i.series_sync_status', 'i.publication', 'i.series_name', 'i.series_number', 'i.genre', 'i.printed_issue', 'i.cover_date_end', 'i.cover_date_label', 'i.publication_date', 'i.language', 'i.publisher', 'i.description', 'i.subjects_json', 'i.classifications_json', 'i.personal_rating', 'i.cover_override_url', 'i.cover_override_mime_type', 'i.cover_revision', 'f.etag', 'i.starred', 'i.marked_for_deletion_at', 'i.workflow_status', 'i.last_opened_at', 'i.metadata_source', 'i.field_sources', 'i.field_values', 'i.user_edited', 'f.file_id', 'f.cached_path', 'f.mime_type', 'f.size', 'f.extension', 'f.scan_status', 'f.scan_error', 'r.label', 'r.path')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->andX(
                $qb->expr()->eq('i.library_file_id', 'f.id'), $qb->expr()->eq('i.user_id', 'f.user_id')
            ))
            ->leftJoin('f', 'library_roots', 'r', $qb->expr()->andX(
                $qb->expr()->eq('f.root_id', 'r.id'), $qb->expr()->eq('f.user_id', 'r.user_id')
            ))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($ids,IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('sidecar')))
            ->executeQuery();

        $rows=$result->fetchAll();$result->closeCursor();$identifiers=$this->identifiers->catalogueIdentifiers($userId,$ids);$items=[];
        foreach ($rows as $row) { if (!isset($row['path'])) continue; $item=$this->catalogue->normalizeJoinedItemRow($row,$identifiers[(int)$row['id']] ?? []);$item['fileSize']=isset($row['size']) ? (int)$row['size'] : null;$item['metadataRevision']=$this->metadataRevisionForItem($item);$items[]=$item; }
        $out=[];foreach($this->catalogue->decorateSharedMetadata($userId,$items) as $item) $out[$item['id']]=$item;
        return $out;
    }

    public function findItem(string $userId, int $itemId): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('i.id', 'i.library_file_id', 'i.publication_type', 'i.title', 'i.subtitle', 'i.creators', 'i.authors_json', 'i.author_sync_status', 'i.series_sync_status', 'i.publication', 'i.series_name', 'i.series_number', 'i.genre', 'i.printed_issue', 'i.cover_date_end', 'i.cover_date_label', 'i.publication_date', 'i.language', 'i.publisher', 'i.description', 'i.subjects_json', 'i.classifications_json', 'i.personal_rating', 'i.cover_override_url', 'i.cover_override_data', 'i.cover_override_mime_type', 'i.cover_revision', 'f.etag', 'i.starred', 'i.marked_for_deletion_at', 'i.workflow_status', 'i.last_opened_at', 'i.metadata_source', 'i.field_sources', 'i.field_values', 'i.user_edited', 'f.file_id', 'f.cached_path', 'f.mime_type', 'f.size', 'f.extension', 'f.scan_status', 'f.scan_error', 'r.label', 'r.path')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->andX(
                $qb->expr()->eq('i.library_file_id', 'f.id'), $qb->expr()->eq('i.user_id', 'f.user_id')
            ))
            ->innerJoin('f', 'library_roots', 'r', $qb->expr()->andX(
                $qb->expr()->eq('f.root_id', 'r.id'), $qb->expr()->eq('f.user_id', 'r.user_id')
            ))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('i.id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('sidecar')))
            ->executeQuery();

        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }

        $item = $this->catalogue->normalizeJoinedItemRow($row);
        // Already indexed; no filesystem read or additional query on details loads.
        $item['fileSize'] = isset($row['size']) && (int)$row['size'] >= 0 ? (int)$row['size'] : null;
        $item['metadataRevision'] = $this->metadataRevisionForItem($item);
        return $this->catalogue->decorateSharedMetadata($userId, [$item])[0] ?? $item;
    }

    /** Shared by cached covers and live-source checks on retained Undo receipts. */
    public static function coverCacheRevisionFor(string $etag, string $coverRevision): string {
        return hash('sha256', 'thumb-v1|' . $etag . '|' . $coverRevision);
    }

    /** The browser's edit snapshot, independent of stars, reading activity and covers. */
    private function metadataRevisionForItem(array $item): string {
        $fields = ['publicationType', 'title', 'subtitle', 'creators', 'authors', 'publication',
            'series', 'seriesNumber', 'genre', 'publicationDate', 'printedIssue', 'coverDateLabel', 'coverDateEnd', 'language', 'publisher',
            'description', 'subjects', 'classifications', 'personalRating', 'identifiers',
            'metadataSource', 'fieldSources', 'fieldValues', 'userEdited'];
        $snapshot = [];
        foreach ($fields as $field) $snapshot[$field] = $item[$field] ?? null;
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public function exportCorrectedMetadata(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('i.id', 'i.library_file_id', 'i.publication_type', 'i.title', 'i.subtitle', 'i.creators', 'i.authors_json', 'i.publication', 'i.series_name', 'i.series_number', 'i.genre', 'i.printed_issue', 'i.cover_date_end', 'i.cover_date_label', 'i.publication_date', 'i.language', 'i.publisher', 'i.description', 'i.subjects_json', 'i.classifications_json', 'i.personal_rating', 'i.cover_override_url', 'i.cover_override_data', 'i.cover_override_mime_type', 'i.cover_revision', 'f.etag', 'i.starred', 'i.workflow_status', 'i.last_opened_at', 'i.metadata_source', 'i.field_sources', 'i.field_values', 'i.user_edited', 'f.file_id', 'f.cached_path', 'f.mime_type', 'f.extension', 'f.scan_status', 'f.scan_error', 'r.label', 'r.path')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->innerJoin('f', 'library_roots', 'r', $qb->expr()->eq('f.root_id', 'r.id'))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->eq('i.user_edited', $qb->createNamedParameter(1)),
                $qb->expr()->eq('i.starred', $qb->createNamedParameter(1)),
                $qb->expr()->neq('i.workflow_status', $qb->createNamedParameter('')),
                $qb->expr()->isNotNull('i.last_opened_at')
            ))
            ->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('sidecar')))
            ->orderBy('i.title', 'ASC')
            ->executeQuery();

        $items = [];
        while ($row = $result->fetch()) {
            $item = $this->catalogue->normalizeJoinedItemRow($row);
            $item['workflowStatus'] = (string)($item['workflowStatus'] ?? '');
            $item['lastOpenedAt'] = (int)($item['lastOpenedAt'] ?? 0);
            $item['rootPath'] = (string)($row['path'] ?? '');
            $items[] = $item;
        }
        $result->closeCursor();

        return [
            'schemaVersion' => 1,
            'exportedAt' => gmdate(DATE_ATOM),
            'exportKind' => 'library-corrected-metadata',
            'itemCount' => count($items),
            'items' => $items,
        ];
    }

    public function exportCorrectedMetadataSidecarManifest(string $userId): array {
        $export = $this->exportCorrectedMetadata($userId);
        $manifestItems = [];
        foreach (($export['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $cachedPath = (string)($item['cachedPath'] ?? '');
            $directory = trim(dirname('/' . ltrim($cachedPath, '/')), '/');
            $filename = basename($cachedPath) . '.library.json';
            $sidecarPath = ($directory === '' ? '' : $directory . '/') . $filename;
            $manifestItems[] = [
                'itemId' => (int)($item['id'] ?? 0),
                'libraryFileId' => (int)($item['libraryFileId'] ?? 0),
                'fileId' => (int)($item['fileId'] ?? 0),
                'sourcePath' => $cachedPath,
                'sidecarPath' => $sidecarPath,
                'metadata' => $item,
            ];
        }

        return [
            'schemaVersion' => 1,
            'exportedAt' => gmdate(DATE_ATOM),
            'manifestKind' => 'library-corrected-metadata-sidecar-manifest',
            'itemCount' => count($manifestItems),
            'items' => $manifestItems,
        ];
    }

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

    public function acquisitionPage(string $uid, array $filters, int $list, int $after, int $limit = 24): array {
        return $this->catalogue->acquisitionPage($uid, $filters, $list, $after, $limit);
    }

    /**
     * @return array{publicationTypes:array<int, string>,publishers:array<int, string>,shelves:array<int, string>,formats:array<int, string>,publications:array<int, string>,publicationSummaries:array<int, array{publication:string,itemCount:int}>,publicationYears:array<int, string>,creators:array<int, string>,scanStatuses:array<int, string>,workflowStatuses:array<int, string>,subjects:array<int, string>,classifications:array<int, string>}
     */
    public function catalogueBrowseFormats(string $userId): array {
        return $this->catalogue->catalogueBrowseFormats($userId);
    }

    public function catalogueAuxiliaryFacets(string $userId, array $filters): array {
        return $this->catalogue->catalogueAuxiliaryFacets($userId, $filters);
    }

    public function publicationIssueContext(string $userId, string $publication): array {
        return $this->catalogue->publicationIssueContext($userId, $publication);
    }

    public function publicationSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        return $this->catalogue->publicationSuggestions($userId, $filters, $query, $limit);
    }

    public function creatorIdentities(string $userId, array $filters, string $query): array {
        return $this->catalogue->creatorIdentities($userId, $filters, $query);
    }

    public function creatorSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        return $this->catalogue->creatorSuggestions($userId, $filters, $query, $limit);
    }


    public function publisherSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        return $this->catalogue->publisherSuggestions($userId, $filters, $query, $limit);
    }

    public function subjectSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        return $this->catalogue->subjectSuggestions($userId, $filters, $query, $limit);
    }

    public function folderSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        return $this->catalogue->folderSuggestions($userId, $filters, $query, $limit);
    }

    public function classificationSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        return $this->catalogue->classificationSuggestions($userId, $filters, $query, $limit);
    }

    public function yearSuggestions(string $userId, array $filters, string $query, int $limit = 20): array {
        return $this->catalogue->yearSuggestions($userId, $filters, $query, $limit);
    }

    private function refreshReviewFilterFlags(string $userId, int $itemId): void {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('i.publication_type','i.title','i.subtitle','i.publisher','i.language','i.subjects_json','i.classifications_json','i.field_values','i.creators', 'i.authors_json', 'i.publication', 'i.series_name', 'i.series_number', 'i.genre', 'i.printed_issue', 'i.cover_date_end', 'i.cover_date_label', 'i.publication_date', 'i.description', 'i.metadata_source', 'i.field_sources', 'i.user_edited', 'i.cover_override_url', 'i.cover_override_data', 'f.scan_status', 'f.extension')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->where($qb->expr()->eq('i.id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return;
        }

        $this->writeReviewFilterFlags($userId,$itemId,$row);
    }

    private function writeReviewFilterFlags(string $userId,int $itemId,array $row): void {
        $flags = $this->reviewFilterFlagsForRow($row);
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_items')
            ->set('quality_scanner', $qb->createNamedParameter(ScannerQualityFinding::matches($row) ? 1 : 0))
            ->set('needs_metadata', $qb->createNamedParameter($flags['needs_metadata'] ? 1 : 0))
            ->set('cover_review', $qb->createNamedParameter($flags['cover_review'] ? 1 : 0))
            ->set('no_publication', $qb->createNamedParameter($flags['no_publication'] ? 1 : 0))
            ->set('title_from_filename', $qb->createNamedParameter($flags['title_from_filename'] ? 1 : 0))
            ->set('no_description', $qb->createNamedParameter($flags['no_description'] ? 1 : 0))
            ->set('weak_metadata', $qb->createNamedParameter($flags['weak_metadata'] ? 1 : 0))
            ->set('unreviewed_import', $qb->createNamedParameter($flags['unreviewed_import'] ? 1 : 0))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    /** @return array{needs_metadata:bool,cover_review:bool,no_publication:bool,title_from_filename:bool,no_description:bool,weak_metadata:bool,unreviewed_import:bool} */
    private function reviewFilterFlagsForRow(array $row): array {
        $metadataSource = (string)($row['metadata_source'] ?? '');
        $fieldSources = (string)($row['field_sources'] ?? '');
        $scanStatus = (string)($row['scan_status'] ?? '');
        $extension = mb_strtolower((string)($row['extension'] ?? ''));
        $coverOverride = (bool)($row['has_cover_override']??false) || trim((string)($row['cover_override_url'] ?? '')) !== '' || trim((string)($row['cover_override_data'] ?? '')) !== '';
        $noPublication = $this->nullableString($row['publication'] ?? null) === null;
        $noDescription = $this->nullableString($row['description'] ?? null) === null;
        $titleFromFilename = $metadataSource === 'filename-pattern'
            || str_contains($fieldSources, '"title":"filename-pattern"')
            || str_contains($fieldSources, '"title":"filename"');
        $weakMetadata = $metadataSource === 'filename-pattern' || str_contains($fieldSources, 'filename-pattern');

        return [
            'needs_metadata' => $scanStatus === 'metadata_error'
                || $this->nullableString($row['creators'] ?? null) === null
                || $noPublication
                || $this->nullableString($row['publication_date'] ?? null) === null
                || $metadataSource === 'filename-pattern',
            'cover_review' => !$coverOverride && ($scanStatus === 'metadata_error' || !in_array($extension, ['pdf', 'epub', 'cbz', 'cbr', 'cb7'], true)),
            'no_publication' => $noPublication,
            'title_from_filename' => $titleFromFilename,
            'no_description' => $noDescription,
            'weak_metadata' => $weakMetadata,
            'unreviewed_import' => $metadataSource !== 'user' && !(bool)($row['user_edited'] ?? false),
        ];
    }

    private function findByLibraryFileId(string $userId, int $libraryFileId): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id', 'user_edited')
            ->from('library_items')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('library_file_id', $qb->createNamedParameter($libraryFileId)))
            ->executeQuery();

        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }

        return $row;
    }

    private function refreshScannerCandidatesForUserEditedItem(string $userId, int $itemId, array $metadataCandidate): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_items')
            ->set('field_sources', $qb->createNamedParameter(json_encode($metadataCandidate['fieldSources'], JSON_THROW_ON_ERROR)))
            ->set('field_values', $qb->createNamedParameter(json_encode($metadataCandidate['fieldValues'], JSON_THROW_ON_ERROR)))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('user_edited', $qb->createNamedParameter(1)))
            ->executeStatement();
        $this->refreshReviewFilterFlags($userId, $itemId);
    }

    private function refreshInferredItem(string $userId, int $itemId, array $file, array $metadataCandidate, array $existing, bool $invalidAuthors, bool $userEdited = false): void {
        if ($invalidAuthors) {
            $metadataCandidate['creators']=$existing['creators'];
            $metadataCandidate['authors']=AuthorNames::read($existing['authors_json'],$existing['creators']);
        }
        foreach ($metadataCandidate['invalidFields']??[] as $field) {
            $column=$this->databaseColumnForField($field);
            if ($column !== null) {
                $metadataCandidate[$field] = ($field === 'subjects' || $field === 'classifications')
                    ? ItemMetadata::decodeJsonList($existing[$column] ?? null)
                    : ($existing[$column] ?? null);
            }
        }
        // Reuse the scanner fingerprint to avoid hydrating a book (including its
        // cover) twice on an unchanged scan merely for the history journal.
        $historyInput=$this->scannerDatabaseValues($metadataCandidate);
        $historyInput['cached_path']=(string)($file['cachedPath'] ?? '');
        foreach(['field_sources','field_values','metadata_source'] as $key) unset($historyInput[$key]);
        $historyIdentifiers=IdentifierService::normalizeIdentifierList($metadataCandidate['identifiers'] ?? [],$metadataCandidate['metadataSource'],false);
        $historyHash=hash('sha256',json_encode([self::SCANNER_INDEX_REVISION,$historyInput,$historyIdentifiers,[$file['fileId']??null,$file['rootId']??null,$file['size']??null,$file['extension']??null]],JSON_THROW_ON_ERROR));
        $before=$this->changeHistory && $existing['scanner_index_hash']!==$historyHash ? $this->findItem($userId,$itemId) : null;
        $qb = $this->db->getQueryBuilder();
        $qb->update('library_items');
        $names = $metadataCandidate['authors'];
        $previousFields = json_decode($existing['field_values'] ?: '{}', true);
        if (AuthorNames::read($existing['authors_json'], $existing['creators']) !== $names
            || AuthorNames::sourceSortNames($previousFields, $names) !== AuthorNames::sourceSortNames($metadataCandidate['fieldValues'], $names)) {
            $qb->set('author_sync_status', $qb->createNamedParameter(AuthorStorageService::PENDING, IQueryBuilder::PARAM_INT));
        }
        if ((string)$existing['series_name'] !== (string)$metadataCandidate['series'] || (string)$existing['series_number'] !== (string)$metadataCandidate['seriesNumber']) $qb->set('series_sync_status', $qb->createNamedParameter(SeriesStorageService::PENDING, IQueryBuilder::PARAM_INT));
        $qb
            ->set('publication_type', $qb->createNamedParameter($metadataCandidate['publicationType']))
            ->set('title', $qb->createNamedParameter($metadataCandidate['title']))
            ->set('subtitle', $qb->createNamedParameter($metadataCandidate['subtitle']))
            ->set('creators', $qb->createNamedParameter($metadataCandidate['creators']))
            ->set('authors_json', $qb->createNamedParameter(AuthorNames::encode($metadataCandidate['authors'])))
            ->set('publication', $qb->createNamedParameter($metadataCandidate['publication']))
            ->set('genre', $qb->createNamedParameter($metadataCandidate['genre']))
            ->set('series_number', $qb->createNamedParameter($metadataCandidate['seriesNumber']))
            ->set('series_name', $qb->createNamedParameter($metadataCandidate['series']))
            ->set('printed_issue',$qb->createNamedParameter($metadataCandidate['printedIssue']))
            ->set('issue_search_key',$qb->createNamedParameter(\OCA\Library\Metadata\MagazineIssue::searchKey((string)$metadataCandidate['printedIssue'])))
            ->set('cover_date_end',$qb->createNamedParameter($metadataCandidate['coverDateEnd']))
            ->set('cover_date_label',$qb->createNamedParameter($metadataCandidate['coverDateLabel']))
            ->set('publication_date', $qb->createNamedParameter($metadataCandidate['publicationDate']))
            ->set('language', $qb->createNamedParameter($metadataCandidate['language']))
            ->set('publisher', $qb->createNamedParameter($metadataCandidate['publisher']))
            ->set('description', $qb->createNamedParameter($metadataCandidate['description']))
            ->set('subjects_json', $qb->createNamedParameter(ItemMetadata::jsonEncodeList($metadataCandidate['subjects'])))
            ->set('classifications_json', $qb->createNamedParameter(ItemMetadata::jsonEncodeList($metadataCandidate['classifications'])))
            ->set('metadata_source', $qb->createNamedParameter($userEdited ? 'user' : $metadataCandidate['metadataSource']))
            ->set('field_sources', $qb->createNamedParameter(json_encode($metadataCandidate['fieldSources'], JSON_THROW_ON_ERROR)))
            ->set('field_values', $qb->createNamedParameter(json_encode($metadataCandidate['fieldValues'], JSON_THROW_ON_ERROR)))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
        $row=$this->scannerDatabaseValues($metadataCandidate) + ['user_edited'=>$userEdited ? 1 : 0,'has_cover_override'=>(int)$existing['has_cover_override']];
        if ($userEdited) $row['metadata_source'] = 'user';
        $this->persistScannerIndexes($userId,$itemId,$file,$metadataCandidate,$row,$existing['scanner_index_hash'],true);
        if ($before) $this->changeHistory?->record($userId,$itemId,'scan',$before,$this->findItem($userId,$itemId));
    }

    public function backfillSearchIndex(int $limit = 50): int {
        return $this->indexes->backfillSearchIndex($limit);
    }

    public function refreshItemFacetIndex(string $userId, int $itemId, array $subjects, array $classifications, array $scalarFacets = [], bool $invalidate = true): void {
        $this->indexes->refreshItemFacetIndex($userId, $itemId, $subjects, $classifications, $scalarFacets, $invalidate);
    }


    public function rebuildFacetIndex(string $userId, int $limit = 500): int {
        return $this->indexes->rebuildFacetIndex($userId, $limit);
    }


    /**
     * @param array<int, array{scheme:string,displayValue:string,normalizedValue:string,valid:bool,source:string,userEdited:bool}> $identifiers
     */
    private function syncItemIdentifiers(string $userId, int $itemId, array $identifiers, bool $invalidate = true): void {
        if ($invalidate) $this->indexes->invalidateScannerIndexHash($userId,$itemId);
        $qb = $this->db->getQueryBuilder();
        $qb->delete('library_item_identifiers')
            ->where($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();

        $now = time();
        foreach ($identifiers as $identifier) {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('library_item_identifiers')
                ->values([
                    'item_id' => $qb->createNamedParameter($itemId),
                    'user_id' => $qb->createNamedParameter($userId),
                    'scheme' => $qb->createNamedParameter($identifier['scheme']),
                    'display_value' => $qb->createNamedParameter($identifier['displayValue']),
                    'normalized_value' => $qb->createNamedParameter($identifier['normalizedValue']),
                    'source' => $qb->createNamedParameter($identifier['source']),
                    'user_edited' => $qb->createNamedParameter($identifier['userEdited'] ? 1 : 0),
                    'valid' => $qb->createNamedParameter($identifier['valid'] ? 1 : 0),
                    'created_at' => $qb->createNamedParameter($now),
                    'updated_at' => $qb->createNamedParameter($now),
                ])
                ->executeStatement();
        }
    }

    private function inferTitle(array $file): string {
        $path = (string)($file['cachedPath'] ?? '');
        $name = pathinfo(basename($path), PATHINFO_FILENAME);
        $title = $this->cleanFilenameFallbackTitle($name);
        return $title === '' ? 'Untitled publication' : $title;
    }

    private function cleanFilenameFallbackTitle(string $name): string {
        // Real 1k staging sample: Real-00001-Durst_M707_Werbung should display as Durst M707 Werbung.
        $title = preg_replace('/^Real-\d{5}-/u', '', $name) ?? $name;
        $title = $this->stripArchiveSourceSuffix($title);
        $title = str_replace(['_', '-'], ' ', $title);
        $title = preg_replace('/\s+ocr$/iu', '', $title) ?? $title;
        $title = preg_replace('/\s+/', ' ', $title) ?? $title;
        return trim($title);
    }

    private function stripArchiveSourceSuffix(string $value): string {
        $value = preg_replace('/(?:[_\s-]+\(?z[-_\s]?library[^)]*\)?)+$/iu', '', $value) ?? $value;
        $value = preg_replace('/[_\s-]+Anna[_\s]+s[_\s]+Archive$/iu', '', $value) ?? $value;
        $value = preg_replace('/[_\s-]+[a-f0-9]{24,}$/iu', '', $value) ?? $value;
        $value = preg_replace('/[_\s-]+\d{10,13}$/u', '', $value) ?? $value;
        return trim($value, " \t\n\r\0\x0B-_–—");
    }

    /**
     * @param array<string, mixed> $file
     * @param array<string, string> $metadata
     * @return array{publicationType:string,title:string,subtitle:?string,creators:?string,publication:?string,publicationDate:?string,language:?string,publisher:?string,description:?string,metadataSource:string,fieldSources:array<string, string>,fieldValues:array<string, string>}
     */
    private function metadataCandidate(array $file, array $metadata): array {
        $source = (string)($metadata['metadataSource'] ?? 'filename');
        if (!in_array($source, ['epub-opf', 'pdf-info', 'opf', 'sidecar-opf', 'cbz-comicinfo', 'cbr-comicinfo', 'filename-pattern', 'filename'], true)) {
            $source = 'filename';
        }

        $candidate = [
            'publicationType' => ItemMetadata::normalizePublicationType((string)($metadata['publicationType'] ?? $this->inferPublicationType($file))),
            'title' => trim((string)($metadata['title'] ?? '')) ?: $this->inferTitle($file),
            'subtitle' => $this->nullableString($metadata['subtitle'] ?? null),
            'creators' => $this->nullableString($metadata['creators'] ?? null),
            'publication' => $this->nullableString($metadata['publication'] ?? null),
            'genre' => $this->normalizeExtendedField('genre', $metadata['genre'] ?? null),
            'seriesNumber' => $this->normalizeExtendedField('seriesNumber', $metadata['seriesNumber'] ?? null),
            'series' => $this->normalizeExtendedField('series', $metadata['series'] ?? null),
            'publicationDate' => $this->nullableString(PublicationDate::forEditor($metadata['publicationDate'] ?? null)),
            'language' => $this->sourceLanguage((string)($metadata['language'] ?? '')),
            'languageSource' => mb_check_encoding((string)($metadata['language'] ?? ''), 'UTF-8')
                ? mb_substr(trim((string)($metadata['language'] ?? '')), 0, 255, 'UTF-8') : '',
            'publisher' => $this->nullableString($metadata['publisher'] ?? null),
            'description' => $this->nullableString($metadata['description'] ?? null),
            'subjects' => ItemMetadata::normalizeMultiValueField($metadata['subjects'] ?? []),
            'classifications' => ItemMetadata::normalizeMultiValueField($metadata['classifications'] ?? []),
            'identifiers' => IdentifierService::normalizeIdentifierList($metadata['identifiers'] ?? [], $source, false),
            'metadataSource' => $source,
        ];

        foreach (self::ISSUE_FIELDS as $field=>$column) $candidate[$field]=$this->nullableString($metadata[$field] ?? null);
        $candidate['invalidFields']=$metadata['_invalidFields']??[];
        if (ScannerMetadataFields::invalid('title',$candidate['title'])) $candidate['title']='Untitled publication';
        $candidate['authors'] = isset($metadata['authors']) ? AuthorNames::normalize($metadata['authors']) : AuthorNames::fromText($candidate['creators']);
        $candidate['fieldSources'] = $this->buildInferredFieldSources($candidate);
        $candidate['fieldValues'] = $this->buildCurrentFieldValues($candidate);
        foreach (['subjects', 'classifications'] as $field) {
            if (!array_key_exists($field, $metadata)) continue;
            $raw = $metadata[$field];
            if (!is_array($raw) && !is_string($raw)) continue;
            $encoded = json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($encoded) <= 8192 && $encoded !== $candidate['fieldValues'][$field]) {
                $candidate['fieldValues'][$field . 'Original'] = $encoded;
            }
        }
        if ($candidate['languageSource'] !== '') $candidate['fieldValues']['languageOriginal'] = $candidate['languageSource'];
        $candidate['fieldValues']['authors'] = AuthorNames::encode($candidate['authors']);
        $candidate['fieldValues']['authorsSource'] = $source;
        if (!empty($metadata['authorSortNames']) && is_array($metadata['authorSortNames'])) {
            $candidate['fieldValues']['authorSortNames'] = json_encode($metadata['authorSortNames'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if (!empty($metadata['_invalidAuthors'])) {
            // A rejected scanner field must not become an empty reset candidate.
            unset($candidate['fieldValues']['creators'], $candidate['fieldValues']['authors'], $candidate['fieldValues']['authorsSource'], $candidate['fieldValues']['authorSortNames']);
            unset($candidate['fieldSources']['creators']);
        }
        foreach($metadata['_rejectedFields']??[] as $field=>$value) {
            unset($candidate['fieldValues'][$field],$candidate['fieldSources'][$field]);
            // Keep complete proposals when they fit the existing bounded provenance column.
            if (is_string($value) && mb_check_encoding($value,'UTF-8') && strlen($value)<=8192
                && strlen(json_encode($candidate['fieldValues']+[$field=>$value],JSON_THROW_ON_ERROR))<60000) {
                $candidate['fieldValues'][$field]=$value;
                $candidate['fieldSources'][$field]=$source;
            }
        }
        if ($candidate['invalidFields']!==[]) $candidate['fieldValues']['rejectedFields']=json_encode($candidate['invalidFields'],JSON_THROW_ON_ERROR);
        return $candidate;
    }


    /**
     * @param array<string, mixed> $metadataCandidate
     * @return array<string, string>
     */
    private function buildInferredFieldSources(array $metadataCandidate): array {
        $source = (string)($metadataCandidate['metadataSource'] ?? 'filename');
        $sources = [];
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            // An explicit empty candidate is still a scanner observation.
            $sources[$field] = $source;
        }
        return $sources;
    }

    /**
     * @return array{fieldSources:array<string, string>,fieldValues:array<string, string>}
     */
    private function existingFieldProvenance(string $userId, int $itemId): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('field_sources', 'field_values')
            ->from('library_items')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return ['fieldSources' => [], 'fieldValues' => []];
        }
        return [
            'fieldSources' => ItemMetadata::decodeJsonMap($row['field_sources'] ?? null),
            'fieldValues' => ItemMetadata::decodeJsonMap($row['field_values'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private function buildCurrentFieldValues(array $values): array {
        $fieldValues = [];
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            $value = $values[$field] ?? null;
            if (is_array($value)) {
                $fieldValues[$field] = ItemMetadata::jsonEncodeList($value);
            } else {
                $fieldValues[$field] = $value === null ? '' : (string)$value;
            }
        }
        return $fieldValues;
    }


    /** NULL means that the older whole-item protection contract still applies. */
    private function decodeProtectedFields(mixed $value): ?array {
        if (!is_string($value) || $value === '') return null;
        try { $fields = json_decode($value, true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return null; }
        if (!is_array($fields) || !array_is_list($fields)) return null;
        foreach ($fields as $field) if (!is_string($field) || !in_array($field, [...ItemMetadata::PUBLICATION_FIELDS, ...array_keys(self::ISSUE_FIELDS), 'identifiers'], true)) return null;
        return array_values(array_unique($fields));
    }

    private function inferPublicationType(array $file): string {
        $extension = strtolower((string)($file['extension'] ?? ''));
        $mimeType = strtolower((string)($file['mimeType'] ?? ''));
        if (in_array($extension, ['cbz', 'cbr', 'cb7'], true) || $mimeType === 'application/comicbook+zip') {
            return 'comic';
        }
        return 'other';
    }

    private function normalizePersonalRating(mixed $rating): ?int {
        $normalized = trim((string)$rating);
        if ($normalized === '') {
            return null;
        }
        if (preg_match('/^[0-5]$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Personal rating must be between 0 and 5 stars.');
        }
        return (int)$normalized;
    }

    public function setManualCoverOverride(string $userId, int $itemId, ?string $coverData, ?string $mimeType): bool {
        $data = $coverData !== null && trim($coverData) !== '' ? trim($coverData) : null;
        $mime = $mimeType !== null && trim($mimeType) !== '' ? trim($mimeType) : null;
        if ($data === null) {
            return false;
        }
        $this->db->beginTransaction();
        try {
        ItemWriteLock::lock($this->db, $userId,$itemId);
        $current=$this->findItem($userId,$itemId);
        if ($current===null) throw new \OutOfBoundsException('item_not_found');
        $sources=$current['fieldSources'] ?? [];
        $sources['cover']='user';
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update('library_items')
            ->set('cover_override_url', $qb->createNamedParameter(null))
            ->set('field_sources', $qb->createNamedParameter(json_encode($sources,JSON_THROW_ON_ERROR)))
            ->set('cover_revision', $qb->createNamedParameter(bin2hex(random_bytes(16))))
            ->set('cover_override_data', $qb->createNamedParameter($data))
            ->set('cover_override_mime_type', $qb->createNamedParameter($mime))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
        if ($affected > 0) {
            $this->refreshReviewFilterFlags($userId, $itemId);
        }
        if ($affected>0) $this->changeHistory?->record($userId,$itemId,'cover',$current,$this->findItem($userId,$itemId));
        $this->db->commit();
        return $affected > 0;
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    public function clearManualCoverOverride(string $userId, int $itemId): bool {
        $this->db->beginTransaction();
        try {
        ItemWriteLock::lock($this->db, $userId,$itemId);
        $current=$this->findItem($userId,$itemId);
        if ($current===null) throw new \OutOfBoundsException('item_not_found');
        $sources=$current['fieldSources'] ?? []; unset($sources['cover']);
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update('library_items')
            ->set('cover_override_url', $qb->createNamedParameter(null))
            ->set('field_sources', $qb->createNamedParameter(json_encode($sources,JSON_THROW_ON_ERROR)))
            ->set('cover_revision', $qb->createNamedParameter(bin2hex(random_bytes(16))))
            ->set('cover_override_data', $qb->createNamedParameter(null))
            ->set('cover_override_mime_type', $qb->createNamedParameter(null))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
        if ($affected > 0) {
            $this->refreshReviewFilterFlags($userId, $itemId);
        }
        if ($affected>0) $this->changeHistory?->record($userId,$itemId,'cover',$current,$this->findItem($userId,$itemId));
        $this->db->commit();
        return $affected > 0;
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    private function databaseColumnForField(string $field): ?string {
        return match ($field) {
            'publicationType' => 'publication_type',
            'title' => 'title',
            'subtitle' => 'subtitle',
            'creators' => 'creators',
            'publication' => 'publication',
            'genre' => 'genre',
            'seriesNumber' => 'series_number',
            'series' => 'series_name',
            'publicationDate' => 'publication_date',
            'language' => 'language',
            'publisher' => 'publisher',
            'description' => 'description',
            'subjects' => 'subjects_json',
            'classifications' => 'classifications_json',
            default => null,
        };
    }

    private function databaseValueForField(string $field, string $value): ?string {
        if (isset(ScannerMetadataFields::LIMITS[$field]) && ScannerMetadataFields::invalid($field,$value)) throw new \InvalidArgumentException('Metadata exceeds supported field limits.');
        if (in_array($field, ['series', 'seriesNumber', 'genre'], true)) return $this->normalizeExtendedField($field, $value);
        $trimmed = trim($value);
        if ($field === 'publicationType') {
            return ItemMetadata::normalizePublicationType($trimmed);
        }
        if ($field === 'title') {
            return $trimmed === '' ? 'Untitled publication' : $trimmed;
        }
        if ($field === 'subjects' || $field === 'classifications') {
            return ItemMetadata::jsonEncodeList(ItemMetadata::normalizeMultiValueField($trimmed));
        }
        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeExtendedField(string $field, mixed $value): ?string {
        $limit = $field === 'seriesNumber' ? 64 : 255;
        if ($value !== null && (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value))) {
            throw new \InvalidArgumentException('Series and genre must be text up to 255 characters; part in series must be text up to 64 characters, without control characters.');
        }
        return $this->nullableString($value);
    }

    private function nullableString(mixed $value): ?string {
        $normalized = trim((string)$value);
        return $normalized === '' ? null : $normalized;
    }
}
