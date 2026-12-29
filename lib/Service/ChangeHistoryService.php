<?php
declare(strict_types=1);
namespace OCA\Library\Service;
use OCP\IDBConnection;
use OCP\Files\{File,IRootFolder,NotFoundException,NotPermittedException};
use OCA\Library\Exception\MetadataConflictException;

/** Private, bounded change evidence. Call record inside the mutation transaction. */
final class ChangeHistoryService {
    public const FIELDS=['publicationType','title','subtitle','creators','authors','publication','series','seriesNumber','genre','publicationDate','printedIssue','coverDateEnd','coverDateLabel','language','publisher','description','subjects','classifications','personalRating','identifiers','starred','workflowStatus','markedForDeletionAt'];
    public function __construct(private IDBConnection $db,private IRootFolder $root) {}
    public function snapshot(array $item): array {
        $data=[];
        foreach (self::FIELDS as $key) $data[$key]=$item[$key] ?? null;
        $data['links']=$this->links($item);
        $data['coverRevision']=$item['coverRevision'] ?? null;
        return $data;
    }
    public function links(array $item): array {
        return ['authors'=>array_map('intval',array_column($item['canonicalAuthors'] ?? [],'id')),
            'genres'=>array_map('intval',array_column($item['canonicalGenres'] ?? [],'id')),
            'series'=>isset($item['canonicalSeries'][0]['id']) ? (int)$item['canonicalSeries'][0]['id'] : null,
            'part'=>(string)($item['canonicalSeries'][0]['part'] ?? '')];
    }
    public function record(string $uid,int $itemId,string $kind,array $before,array $after,array $evidence=[]): ?int {
        $old=$this->snapshot($before); $new=$this->snapshot($after);
        $changed=[];
        foreach ($new as $field=>$value) if ($value!==($old[$field] ?? null)) $changed[]=$field;
        if (!$changed) return null;
        $payload=['fields'=>$changed,'before'=>array_intersect_key($old,array_flip($changed)),
            'after'=>array_intersect_key($new,array_flip($changed)),
            'revision'=>$after['metadataRevision'] ?? '', 'fileId'=>$after['fileId'] ?? 0,
            'sourceRevision'=>$after['coverCacheRevision'] ?? '', 'beforeSources'=>$before['fieldSources'] ?? [],'source'=>$evidence];
        if (in_array('links',$changed,true)) { $names=static fn(array $item): array=>array_merge(array_column($item['canonicalAuthors'] ?? [],'name'),array_column($item['canonicalSeries'] ?? [],'name'),array_column($item['canonicalGenres'] ?? [],'name'));$payload['linkNames']=['before'=>$names($before),'after'=>$names($after)]; }
        if ($kind !== 'scan' && isset($after['fileId'], $after['cachedPath']) && array_intersect($changed, ShelfFieldMerge::FIELDS)
            && ($policy = ManagedShelfEvents::policy($this->db, $uid, $itemId))) {
            // Observe the file and sidecar together. A book-wide modification time cannot order field edits.
            try {
                $file = $this->root->getUserFolder($uid)->get(ltrim($after['cachedPath'], '/'));
                if ($file instanceof File && (int)$file->getId() === (int)$after['fileId']) {
                    $payload['shelfEpoch'] = (int)$policy['sync_epoch'];
                    $payload['shelfRevision'] = \OCP\Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)
                        ->metadataInputFingerprint($file, (int)$policy['id'],embeddedOnly:ShelfDirection::embedded($policy['sync_mode']));
                }
            } catch (NotFoundException|NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Files\ConnectionLostException) {
                // A catalogue edit is still available while the shelf is offline.
            }
        }
        return $this->insertEvent($uid, $itemId, $kind, $payload);
    }

    /** Only a field's most recent retained edit can establish an ordering. */
    public function shelfEdits(string $uid, int $item, int $fileId, int $epoch): array {
        $rows = $this->db->executeQuery('SELECT payload FROM *PREFIX*library_change_history
            WHERE user_id=? AND item_id=? AND expires_at>? ORDER BY id DESC LIMIT 30', [$uid,$item,time()]);
        $edits = [];
        foreach ($rows->fetchAllAssociative() as $row) {
            $event = json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR);
            foreach ($event['after'] ?? [] as $field => $value) {
                if (array_key_exists($field, $edits)) continue;
                $edits[$field] = !empty($event['shelfRevision']) && (int)$event['fileId'] === $fileId && (int)($event['shelfEpoch'] ?? -1) === $epoch
                    ? ['revision'=>$event['shelfRevision'], 'value'=>$value,
                        'writeRequested'=>in_array($field, $event['shelfWriteFields'] ?? [], true)] : null;
            }
        }
        return $edits;
    }

    private function insertEvent(string $uid, int $itemId, string $kind, array $payload): int {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        if (strlen($json) > 524288) throw new \LengthException('history_too_large');
        $this->db->executeStatement('INSERT INTO *PREFIX*library_change_history
            (user_id,item_id,kind,payload,created_at,expires_at,undone) VALUES (?,?,?,?,?,?,FALSE)',
            [$uid, $itemId, $kind, $json, time(), time()+15552000]);
        return (int)$this->db->lastInsertId('library_change_history');
    }

    /** Record only the fields explicitly requested for the edit just saved in this transaction. */
    public function requestShelfWrite(string $uid, int $itemId, array $after, ?string $onlyField=null): void {
        $id = $after['catalogueEventId'] ?? null;
        if (!$id) return;
        $params = [$uid,$itemId,$id];
        $where = 'user_id=? AND item_id=? AND id=?';
        $raw = $this->db->executeQuery("SELECT payload FROM *PREFIX*library_change_history WHERE $where", $params)->fetchOne();
        if ($raw === false) return;
        $event = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (empty($event['shelfRevision']) || $event['revision'] !== $after['metadataRevision']) return;
        $fields = array_intersect($event['fields'], $onlyField === null ? ShelfFieldMerge::FIELDS : [$onlyField]);
        $event['shelfWriteFields'] = array_values(array_unique(array_merge($event['shelfWriteFields'] ?? [], $fields)));
        $this->db->executeStatement("UPDATE *PREFIX*library_change_history SET payload=? WHERE $where", [json_encode($event, JSON_THROW_ON_ERROR), ...$params]);
    }

    /** The caller owns the transaction that just inserted this catalogue event. */
    public function linkQueuedEdit(string $uid, int $itemId, array $edit, string $runId): void {
        $id = $edit['catalogueEventId'] ?? null;
        if (!$id) return;
        $params = [$uid, $itemId, $id];
        $where = 'user_id=? AND item_id=? AND id=?';
        $raw = $this->db->executeQuery("SELECT payload FROM *PREFIX*library_change_history WHERE $where", $params)->fetchOne();
        if ($raw === false) return;
        $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if ($payload['revision'] !== $edit['revision']) return;
        $payload['requestedRun'] = $runId;
        $this->db->executeStatement("UPDATE *PREFIX*library_change_history SET payload=? WHERE $where",
            [json_encode($payload, JSON_THROW_ON_ERROR), ...$params]);
    }

    /** Called inside the receipt or comparison transaction. Only an exact revision links an edit. */
    public function sourceWrite(string $uid, int $itemId, string $jobId, string $outcome, array $review, array $context = [], string $kind = 'source_write'): void {
        $source = ['operationId'=>$jobId, 'outcome'=>$outcome, 'review'=>$review] + $context;
        $eventId = $this->insertEvent($uid, $itemId, $kind, ['fields'=>[], 'before'=>[], 'after'=>[], 'source'=>$source]);
        $revision = $context['revision'] ?? '';
        if ($revision === '') return;
        $params = [$uid, $itemId, time()];
        $where = "user_id=? AND item_id=? AND expires_at>? AND kind IN ('manual','organisation','provider','path','scan','scanner_accept','undo','restore')";
        if (!empty($context['catalogueEventId'])) {
            $where .= ' AND id=?';
            $params[] = $context['catalogueEventId'];
        }
        // The latest applicable edit is a candidate only. Recheck the revision under the lock.
        $id = $this->db->executeQuery("SELECT id FROM *PREFIX*library_change_history WHERE $where ORDER BY id DESC LIMIT 1", $params)->fetchOne();
        if (!$id) return;
        $this->db->executeStatement('UPDATE *PREFIX*library_change_history SET id=id WHERE id=?', [$id]);
        $raw = $this->db->executeQuery('SELECT payload FROM *PREFIX*library_change_history WHERE id=?', [$id])->fetchOne();
        if ($raw === false) return;
        $edit = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (($edit['revision'] ?? '') !== $revision) return;
        $fields = array_values(array_intersect($edit['fields'], array_keys($review['after'] ?? []) ?: ($context['fields'] ?? [])));
        if (!$fields) return;
        $format = $context['format'] ?? 'book';
        // Bounded per-destination summary. Each original observation stays in the timeline.
        $edit['fileOutcomes'][$format] = ['eventId'=>$eventId, 'outcome'=>$outcome, 'fields'=>$fields]
            + array_intersect_key($context, array_flip(['format','name','runId']));
        $this->db->executeStatement('UPDATE *PREFIX*library_change_history SET payload=? WHERE id=?', [json_encode($edit, JSON_THROW_ON_ERROR), $id]);
    }

    /** Existing operation journals remain the authority for merge Undo. */
    public function operation(string $uid,int $itemId,string $kind,string $operationId,array $before,array $after): void {
        $this->record($uid,$itemId,$kind,['canonicalAuthors'=>[],'canonicalSeries'=>[],'canonicalGenres'=>[]]+$before,['canonicalAuthors'=>[],'canonicalSeries'=>[],'canonicalGenres'=>[]]+$after,['operationId'=>$operationId]);
    }
    public function page(string $uid,int $itemId,int $before=0): array {
        $q=$this->db->getQueryBuilder();$q->select('id','kind','payload','created_at','undone','expires_at')->from('library_change_history')
            ->where($q->expr()->eq('user_id',$q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('item_id',$q->createNamedParameter($itemId)))
            ->andWhere($q->expr()->gt('expires_at',$q->createNamedParameter(time())));
        if ($before>0) $q->andWhere($q->expr()->lt('id',$q->createNamedParameter($before)));
        $r=$q->orderBy('id','DESC')->setMaxResults(31)->executeQuery();$rows=$r->fetchAll();$r->closeCursor();
        $more=count($rows)>30;$rows=array_slice($rows,0,30);
        foreach ($rows as &$row) { $row['id']=(int)$row['id'];$row['changes']=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);unset($row['payload']);$row['undone']=in_array($row['undone'],[true,1,'1','t','true'],true); }
        unset($row);
        $receiptIds = [];
        foreach ($rows as $row) {
            if ($row['kind'] === 'source_write') $receiptIds[] = $row['changes']['source']['operationId'];
        }
        $receipts = [];
        if ($receiptIds) {
            $marks = implode(',', array_fill(0, count($receiptIds), '?'));
            $receipts = array_column($this->db->executeQuery("SELECT id,status,sync_run_id,expires_at FROM *PREFIX*library_writeback_jobs
                WHERE user_id=? AND item_id=? AND id IN ($marks)", [$uid, $itemId, ...$receiptIds])->fetchAllAssociative(), null, 'id');
        }
        foreach ($rows as &$row) {
            if ($row['kind'] === 'source_write') $row['receipt'] = $receipts[$row['changes']['source']['operationId']] ?? null;
        }
        unset($row);
        return ['writableFields'=>\OCA\Library\WriteBack\EpubMetadataWriter::syncFields(), 'rows'=>$rows,'next'=>$more ? $rows[array_key_last($rows)]['id'] : null];
    }
    public function undo(string $uid,int $itemId,int $eventId,ItemService $items): void {
        $this->db->beginTransaction();
        try {
            // Serialize with ordinary metadata saves, including on SQLite.
            $this->db->executeStatement('UPDATE *PREFIX*library_items SET id=id WHERE user_id=? AND id=?',[$uid,$itemId]);
            $r=$this->db->executeQuery('SELECT * FROM *PREFIX*library_change_history WHERE user_id=? AND item_id=? AND id=?',[$uid,$itemId,$eventId]);$event=$r->fetch();$r->closeCursor();
            if (!$event || (int)$event['expires_at']<=time()) throw new \OutOfBoundsException('not_found');
            if (in_array($event['undone'],[true,1,'1','t','true'],true)) { $this->db->commit();return; }
            // Provider and operation-specific Undo remain with their original complete receipts.
            if (!in_array($event['kind'],['manual','organisation'],true)) throw new \DomainException('use_operation_receipt');
            $p=json_decode($event['payload'],true,64,JSON_THROW_ON_ERROR);$item=$items->findItem($uid,$itemId);
            if (!$item || (int)$item['fileId']!==(int)$p['fileId'] || !hash_equals($p['revision'],$item['metadataRevision']) || !hash_equals($p['sourceRevision'],$item['coverCacheRevision'])) throw new MetadataConflictException('metadata_changed');
            // The scanner's cached etag can lag behind a Files edit. Undo must check the live source too.
            $sourceUnchanged=false;
            try {
                foreach ($this->root->getUserFolder($uid)->getById((int)$item['fileId']) as $file) {
                    if ($file instanceof File && $file->isReadable() && hash_equals($p['sourceRevision'],ItemService::coverCacheRevisionFor($file->getEtag(),$item['coverRevision']))) { $sourceUnchanged=true;break; }
                }
            } catch (NotFoundException|NotPermittedException) {}
            if (!$sourceUnchanged) throw new MetadataConflictException('source_changed');
            $current=$this->snapshot($item);
            foreach ($p['after'] as $key=>$value) if ($current[$key]!==$value) throw new MetadataConflictException('relationships_changed');
            $links=null;$values=array_diff_key($p['before'],array_flip(['starred','workflowStatus','markedForDeletionAt','coverRevision']));
            if (isset($values['links'])) {
                $links=$values['links'];unset($values['links']);
                foreach ($current['links'] as $key=>$value) $links['before'.ucfirst($key)]=$value;
            }
            if ($links===null && array_keys($values)===['personalRating']) $items->setPersonalRating($uid,$itemId,$values['personalRating'],$item['metadataRevision'],'undo');
            else $items->updateItem($uid,$itemId,$values,$item['metadataRevision'],$links,$p['beforeSources'],'undo');
            $this->db->executeStatement('UPDATE *PREFIX*library_change_history SET undone=TRUE WHERE user_id=? AND id=?',[$uid,$eventId]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }
    public function expire(): int {
        $deleted = 0;
        $r=$this->db->executeQuery('SELECT id FROM *PREFIX*library_change_history WHERE expires_at<? ORDER BY id LIMIT 500',[time()]);$ids=$r->fetchAll();$r->closeCursor();
        foreach ($ids as $row) $deleted += $this->db->executeStatement('DELETE FROM *PREFIX*library_change_history WHERE id=? AND expires_at<?',[$row['id'],time()]);
        return $deleted;
    }
}
