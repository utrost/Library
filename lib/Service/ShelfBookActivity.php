<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

/** Owner-scoped read model over the same durable observations used by reconciliation. */
final class ShelfBookActivity {
    public static function forBook(IDBConnection $db,string $uid,array $item,array $policy): array {
        $mode=$policy['sync_mode'];
        $format=strtolower($policy['extension']);
        $group=['mode'=>ShelfDirection::flow($mode),'format'=>$format==='rar' ? 'cbr' : $format];
        if (!ShelfDirection::supports($mode,$format)) return $group+['status'=>'catalogue_only','fields'=>[]];
        $row=$db->executeQuery('SELECT status,attention_group,evidence,local_only,last_ok,due_at,pending_since,processed_at FROM *PREFIX*library_shelf_sync
            WHERE user_id=? AND item_id=? AND root_id=? AND epoch=?',[$uid,$item['id'],$policy['id'],$policy['sync_epoch']])->fetchAssociative();
        if (!$row) return $group+['status'=>$mode==='catalogue' ? 'catalogue_only':'pending','fields'=>[]];
        $e=json_decode($row['evidence'] ?: '{}',true);
        $local=json_decode($row['local_only'] ?: '{}',true);
        $book=ShelfFieldMerge::catalogue($item);
        $writable=\OCA\Library\WriteBack\EmbeddedMetadataFields::supported($format,ShelfFieldMerge::FIELDS);
        $fields=[];
        foreach (ShelfFieldMerge::FIELDS as $field) {
            $value=ShelfFieldMerge::values($field,$book[$field] ?? null);
            $base=$e['base'][$field] ?? null;
            $issue=$e['issues'][$field] ?? null;
            if (!$value && !$issue && empty($base['file']) && empty($base['catalogue']) && !isset($e['lastWrite']['fields'][$field])) continue;
            $status=match(true) {
                isset($local[$field]) && ShelfFieldMerge::sameValues($field,$local[$field],$value)=>'catalogue_only',
                $mode==='catalogue' || ($mode==='export' && !in_array($field,$writable,true))=>'catalogue_only',
                $row['status']==='pending' && (!$base || !ShelfFieldMerge::sameValues($field,$base['catalogue'],$value))=>'pending',
                ($issue['state'] ?? null)==='mount_read_only'=>'mount',
                $issue!==null=>ShelfAttention::group(['issues'=>[$field=>$issue]])==='retry' && empty($e['retryExhausted']) ? 'retry' : 'review',
                !$base=>'pending',
                ($base['state'] ?? '')==='agree'=>'matching',
                ($base['state'] ?? '')==='external'=>'external',
                default=>'catalogue_only',
            };
            $fields[$field]=$status;
        }
        $status=$row['status'];
        if ($status==='attention') $status=in_array($row['attention_group'],['mount','retry'],true) ? $row['attention_group'] : 'attention';
        if ($mode==='catalogue' && $status!=='attention' && $status!=='retry') $status='catalogue_only';
        return $group+['status'=>$status,'fields'=>$fields,'pendingSince'=>(int)$row['pending_since'],'processedAt'=>(int)$row['processed_at'],'checkedAt'=>(int)($e['checkedAt'] ?? $row['last_ok']),
            'nextAttempt'=>$status==='retry' ? max(0,(int)$row['due_at']) : 0,'lastWrite'=>$e['lastWrite'] ?? null];
    }
}
