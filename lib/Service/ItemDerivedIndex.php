<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Presentation\PublicationDate;
use OCP\IDBConnection;

/** Maintains derived rows within the transaction owned by each mutation caller. */
final class ItemDerivedIndex {
    public const SEARCH_INDEX_VERSION = 2;

    public function __construct(
        private IDBConnection $db,
        private ItemIdentifierReader $identifiers,
        private ?DuplicateIndexService $duplicateIndex,
        private ?CataloguePhraseIndex $phraseIndex = null,
        private ?CatalogueNameIndex $nameIndex = null,
    ) {
    }

    /** Legacy/invalidated fingerprints are trusted only after exact, bounded content verification. */
    public function scannerIndexesMatch(string $uid,int $id,array $candidate,array $row,array $identifiers): bool {
        $scalar=$this->typeaheadScalarFacets($candidate);$expected=[];
        foreach (['subject'=>$candidate['subjects'],'classification'=>$candidate['classifications']]+LccOutline::facets($candidate['classifications'])+$scalar as $type=>$values) {
            foreach($this->facetRowsForValues($uid,$id,$type,$values,isset($scalar[$type])) as $v)$expected[$v[2]."\0".$v[4]]=$v[3];
        }
        $r=$this->db->executeQuery('SELECT facet_type,facet_value,normalized_value FROM *PREFIX*library_item_facets WHERE user_id=? AND item_id=? LIMIT '.(count($expected)+1),[$uid,$id]);$actual=[];
        while($v=$r->fetch())$actual[$v['facet_type']."\0".$v['normalized_value']]=$v['facet_value'];$r->closeCursor();ksort($actual);ksort($expected);if($actual!==$expected)return false;
        $expected=array_map('strval',ItemSearchGrams::forText($this->searchDocumentForRow($row)));$r=$this->db->executeQuery('SELECT gram FROM *PREFIX*library_item_search_grams WHERE user_id=? AND item_id=? LIMIT '.(count($expected)+1),[$uid,$id]);$actual=array_column($r->fetchAll(),'gram');$r->closeCursor();sort($actual,SORT_STRING);sort($expected,SORT_STRING);if($actual!==$expected)return false;
        $actual=$this->identifiers->catalogueIdentifiers($uid,[$id])[$id]??[];
        $sort=static function(array $values):array {usort($values,static fn(array $a,array $b):int=>strcmp(json_encode($a,JSON_THROW_ON_ERROR),json_encode($b,JSON_THROW_ON_ERROR)));return $values;};
        if($sort($actual)!==$sort($identifiers))return false;
        return $this->duplicateIndex?->matchesCurrent($uid,$id)??true;
    }

    public function invalidateScannerIndexHash(string $uid,int $id): void {
        $qb=$this->db->getQueryBuilder();$qb->update('library_items')->set('scanner_index_hash',$qb->createNamedParameter(null))
            ->where($qb->expr()->eq('user_id',$qb->createNamedParameter($uid)))->andWhere($qb->expr()->eq('id',$qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->isNotNull('scanner_index_hash'))->executeStatement();
    }

    /** Backfill replaces only creator facets, preserving every other derived index. */
    public function refreshAuthorFacetIndex(string $uid, int $id, array $names): void {
        $this->invalidateScannerIndexHash($uid,$id);
        $qb = $this->db->getQueryBuilder();
        $qb->delete('library_item_facets')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('facet_type', $qb->createNamedParameter('creator')))->executeStatement();
        $this->insertFacetValues($uid, $id, 'creator', $names, true);
    }

    /** Shared prefix keys belong to one item, even when several authors share a name part. */
    private function insertFacetValues(string $uid, int $id, string $type, array $values, bool $prefixKeys): void {
        $rows=$this->facetRowsForValues($uid,$id,$type,$values,$prefixKeys);
        // Let the database resolve accent/case collisions; full names precede word keys.
        // Conflict-ignore clauses affect only the existing unique facet key.
        $provider = $this->db->getDatabaseProvider();
        $table = $this->db->getQueryBuilder()->getTableName('library_item_facets');
        if (!in_array($provider, ['mysql', 'sqlite', 'pgsql'], true)) {
            foreach ($rows as $row) $this->db->insertIfNotExist('*PREFIX*library_item_facets',
                array_combine(['user_id','item_id','facet_type','facet_value','normalized_value'], $row),
                ['item_id', 'facet_type', 'normalized_value']);
            return;
        }
        foreach (array_chunk($rows, 150) as $chunk) {
            $sql = 'INSERT INTO ' . $table . ' (user_id,item_id,facet_type,facet_value,normalized_value) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?)'));
            $sql .= $provider === 'mysql' ? ' ON DUPLICATE KEY UPDATE facet_value=facet_value'
                : ' ON CONFLICT (item_id,facet_type,normalized_value) DO NOTHING';
            $this->db->executeStatement($sql, array_merge(...$chunk));
        }
    }

    /** Full names precede derived keys; verification uses the same generator as insertion. */
    private function facetRowsForValues(string $uid,int $id,string $type,array $values,bool $prefixKeys): array {
        $values = array_map(static fn(string $v): string => mb_substr($v, 0, 255), ItemMetadata::normalizeMultiValueField($values));
        $pairs = [];
        foreach ($values as $value) $pairs[] = [$value, mb_strtolower($value)];
        if ($prefixKeys) foreach ($values as $value) foreach (FacetSearchKeyGenerator::forValue($value) as $key) $pairs[] = [$value, $key];
        $seen = []; $rows = [];
        foreach ($pairs as [$value, $key]) {
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $rows[] = [$uid, $id, $type, $value, $key];
        }
        return $rows;
    }

    /** @return array<string, array<int, string>> */
    public function typeaheadScalarFacets(array $metadata): array {
        $publicationDate = PublicationDate::forEditor($metadata['publicationDate'] ?? $metadata['publication_date'] ?? '');
        $year = mb_substr($publicationDate, 0, 4);
        return [
            'publication' => [(string)($metadata['publication'] ?? '')],
            'creator' => isset($metadata['authors']) ? $metadata['authors'] : AuthorNames::read($metadata['authors_json'] ?? null, $metadata['creators'] ?? null),
            'publisher' => [(string)($metadata['publisher'] ?? '')],
            'classification' => ItemMetadata::normalizeMultiValueField($metadata['classifications'] ?? []),
            'year' => preg_match('/^\\d{4}$/', $year) === 1 ? [$year] : [],
        ];
    }

    public function refreshItemSearchIndex(string $userId, int $itemId, ?array $sourceRow = null, bool $invalidate = true, bool $notifyDuplicates = true): void {
        if ($invalidate) $this->invalidateScannerIndexHash($userId,$itemId);
        if ($notifyDuplicates) $this->duplicateIndex?->changed($userId, $itemId);
        $this->deleteItemSearchIndex($userId, $itemId);
        $row = $sourceRow ?? $this->searchIndexSourceRow($userId, $itemId);
        if ($row === null) {
            return;
        }
        $this->phraseIndex?->replace($userId, $itemId, $row);
        $this->nameIndex?->replace($userId, $itemId, $row);
        $table = $this->db->getQueryBuilder()->getTableName('library_item_search_grams');
        // 200 rows = 600 parameters, below SQLite's conservative 999 parameter limit.
        foreach (array_chunk(ItemSearchGrams::forText($this->searchDocumentForRow($row)), 200) as $grams) {
            $values = []; $parameters = [];
            foreach ($grams as $gram) {
                $values[] = '(?, ?, ?)';
                array_push($parameters, $userId, $itemId, $gram);
            }
            $this->db->executeStatement('INSERT INTO ' . $table . ' (user_id, item_id, gram) VALUES ' . implode(', ', $values), $parameters);
        }
        $this->db->executeStatement('UPDATE *PREFIX*library_items SET search_index_version=? WHERE user_id=? AND id=?',
            [self::SEARCH_INDEX_VERSION, $userId, $itemId]);
    }

    /** Rebuild search grams without reading publication files or re-extracting metadata. */
    public function backfillSearchIndex(int $limit = 50): int {
        $result = $this->db->executeQuery(
            'SELECT id,user_id FROM *PREFIX*library_items WHERE search_index_version IS NULL OR search_index_version<>? ORDER BY id LIMIT ' . max(1, min(200, $limit)),
            [self::SEARCH_INDEX_VERSION],
        );
        $rows = $result->fetchAll();
        $result->closeCursor();
        foreach ($rows as $row) {
            $this->db->beginTransaction();
            try {
                $uid = (string)$row['user_id'];
                $id = (int)$row['id'];
                ItemWriteLock::lock($this->db, $uid, $id);
                $current = $this->db->executeQuery('SELECT search_index_version,scanner_index_hash,publisher FROM *PREFIX*library_items WHERE user_id=? AND id=?', [$uid, $id]);
                $state = $current->fetch();
                $current->closeCursor();
                if ($state !== false && (int)($state['search_index_version'] ?? 0) !== self::SEARCH_INDEX_VERSION) {
                    if ($state['scanner_index_hash'] === null) {
                        $this->refreshItemSearchIndex($uid, $id, null, false, false);
                    } else {
                        $this->appendPublisherSearchGrams($uid, $id, (string)($state['publisher'] ?? ''));
                        $this->db->executeStatement('UPDATE *PREFIX*library_items SET search_index_version=? WHERE user_id=? AND id=?',
                            [self::SEARCH_INDEX_VERSION, $uid, $id]);
                    }
                }
                $this->db->commit();
            } catch (\OutOfBoundsException) {
                $this->db->rollBack();
                continue;
            } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
        }
        return count($rows);
    }

    /** Existing v1 documents already contain every other field; add only missing publisher grams. */
    private function appendPublisherSearchGrams(string $uid, int $id, string $publisher): void {
        $grams = ItemSearchGrams::forText($publisher);
        if ($grams === []) return;
        $provider = $this->db->getDatabaseProvider();
        if (!in_array($provider, ['mysql', 'sqlite', 'pgsql'], true)) {
            foreach ($grams as $gram) $this->db->insertIfNotExist('*PREFIX*library_item_search_grams',
                ['user_id'=>$uid, 'item_id'=>$id, 'gram'=>$gram], ['item_id','gram']);
            return;
        }
        $table = $this->db->getQueryBuilder()->getTableName('library_item_search_grams');
        foreach (array_chunk($grams, 200) as $chunk) {
            $sql = 'INSERT INTO ' . $table . ' (user_id,item_id,gram) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?)'));
            $sql .= $provider === 'mysql' ? ' ON DUPLICATE KEY UPDATE gram=gram' : ' ON CONFLICT (item_id,gram) DO NOTHING';
            $parameters = [];
            foreach ($chunk as $gram) array_push($parameters, $uid, $id, $gram);
            $this->db->executeStatement($sql, $parameters);
        }
    }

    private function deleteItemSearchIndex(string $userId, int $itemId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('library_item_search_grams')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId)))
            ->executeStatement();
    }

    private function searchIndexSourceRow(string $userId, int $itemId): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('i.title', 'i.subtitle', 'i.creators', 'i.authors_json', 'i.publication', 'i.printed_issue', 'i.cover_date_label', 'i.publisher', 'i.description', 'i.subjects_json', 'i.classifications_json', 'f.cached_path')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->where($qb->expr()->eq('i.id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }
        $row['identifiers'] = implode(' ', array_map(
            static fn (array $identifier): string => $identifier['displayValue'] . ' ' . $identifier['normalizedValue'],
            $this->identifiers->itemIdentifiers($itemId)
        ));
        return $row;
    }

    private function searchDocumentForRow(array $row): string {
        return implode(' ', [
            (string)($row['title'] ?? ''),
            (string)($row['subtitle'] ?? ''),
            (string)($row['creators'] ?? ''),
            (string)($row['publication'] ?? ''),
            (string)($row['publisher'] ?? ''),
            (string)($row['description'] ?? ''),
            (string)($row['subjects_json'] ?? ''),
            (string)($row['classifications_json'] ?? ''),
            (string)($row['printed_issue'] ?? ''),
            (string)($row['cover_date_label'] ?? ''),
            (string)($row['cached_path'] ?? ''),
            (string)($row['identifiers'] ?? ''),
        ]);
    }

    /**
     * Replace the derived searchable facet rows for one item.
     *
     * @param array<int, string> $subjects
     * @param array<int, string> $classifications
     * @param array<string, array<int, string>> $scalarFacets
     */
    public function refreshItemFacetIndex(string $userId, int $itemId, array $subjects, array $classifications, array $scalarFacets = [], bool $invalidate = true): void {
        if ($invalidate) $this->invalidateScannerIndexHash($userId,$itemId);
        $this->deleteItemFacetIndex($userId, $itemId);
        $facetValues = ['subject' => $subjects, 'classification' => $classifications] + LccOutline::facets($classifications) + $scalarFacets;
        $scalarFacetTypes = array_fill_keys(array_keys($scalarFacets), true);
        foreach ($facetValues as $facetType => $values) {
            $this->insertFacetValues($userId, $itemId, $facetType, $values, isset($scalarFacetTypes[$facetType]));
        }
    }

    private function deleteItemFacetIndex(string $userId, int $itemId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('library_item_facets')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId)))
            ->executeStatement();
    }

    /** Rebuild all derived rows for a user while reading source items in bounded batches. */
    public function rebuildFacetIndex(string $userId, int $limit = 500): int {
        $userId = trim($userId);
        if ($userId === '') {
            throw new \InvalidArgumentException('A user ID is required.');
        }
        $limit = max(1, min(5000, $limit));
        $lastId = 0;
        $rebuilt = 0;
        do {
            $qb = $this->db->getQueryBuilder();
            $result = $qb->select('id', 'subjects_json', 'classifications_json', 'publication', 'creators', 'authors_json', 'publisher', 'publication_date')
                ->from('library_items')
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($lastId)))
                ->orderBy('id', 'ASC')
                ->setMaxResults($limit)
                ->executeQuery();
            $batch = [];
            while ($row = $result->fetch()) $batch[] = $row;
            $result->closeCursor();
            foreach ($batch as $row) {
                $lastId = (int)$row['id'];
                $this->refreshItemFacetIndex(
                    $userId,
                    $lastId,
                    ItemMetadata::decodeJsonList($row['subjects_json'] ?? null),
                    ItemMetadata::decodeJsonList($row['classifications_json'] ?? null),
                    $this->typeaheadScalarFacets($row)
                );
                $rebuilt++;
            }
        } while (count($batch) === $limit);
        return $rebuilt;
    }
}
