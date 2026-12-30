<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

final class ManagedShelfEvents {
    public static function policy(IDBConnection $db,string $uid,int $item,bool $includeFiling=false): ?array {
        $eligible=$includeFiling ? '('.ShelfDirection::MANAGED_SQL.' OR r.filing_rule<>0)' : ShelfDirection::MANAGED_SQL;
        return $db->executeQuery("SELECT r.id,r.sync_mode,r.sync_epoch,r.filing_rule,r.filing_generation FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id JOIN *PREFIX*library_roots r ON r.id=f.root_id WHERE i.user_id=? AND i.id=? AND r.user_id=i.user_id AND r.enabled=TRUE AND $eligible",[$uid,$item])->fetchAssociative() ?: null;
    }

    /** Preserve the previous workflow's narrower write scope on upgraded shelves. */
    public static function eligibleEdits(IDBConnection $db,string $uid,int $item): bool {
        return (bool)$db->executeQuery("SELECT r.shelf_edit_write FROM *PREFIX*library_items i
            JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
            JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.user_id=i.user_id
            WHERE i.id=? AND i.user_id=? AND r.enabled=TRUE AND r.sync_mode IN ('legacy','books-legacy','two-way','books-two-way')",[$item,$uid])->fetchOne();
    }

    /** A shelf can prohibit a file write even when the format has no managed worker. */
    public static function savePolicy(IDBConnection $db,string $uid,int $item): ?array {
        return $db->executeQuery("SELECT r.id,r.sync_mode,r.sync_epoch,r.filing_rule,r.filing_generation,f.extension
            FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id AND f.user_id=i.user_id
            JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.user_id=i.user_id
            WHERE i.user_id=? AND i.id=? AND r.enabled=TRUE AND (r.sync_mode IN ('books-import','import','catalogue','export','embedded-import','embedded-two-way') OR ".ShelfDirection::MANAGED_SQL.")",
            [$uid,$item])->fetchAssociative() ?: null;
    }

    /** Embedded file destinations are independent of whether the managed worker owns this workflow. */
    public static function embeddedEpoch(IDBConnection $db,string $uid,int $item): ?string {
        $p=self::embeddedPolicy($db,$uid,$item);
        return $p ? $p['id'].':'.$p['sync_epoch'] : null;
    }

    public static function embeddedPolicy(IDBConnection $db,string $uid,int $item): ?array {
        $p=$db->executeQuery('SELECT r.id,r.sync_epoch,r.sync_mode,r.enabled FROM *PREFIX*library_files f
            JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.user_id=f.user_id
            JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id
            WHERE i.id=? AND i.user_id=?',[$item,$uid])->fetchAssociative();
        if ($p && ShelfDirection::embedded($p['sync_mode']) && !$p['enabled']) throw new \DomainException('access_changed');
        return $p && ShelfDirection::embedded($p['sync_mode']) ? $p : null;
    }

    public static function edited(IDBConnection $db,string $uid,int $item,array $p,?array $before,array $after): void {
        $changes=$before===null ? null : ShelfFieldMerge::changes($before,$after);
        if ($changes===[] && empty($p['filing_rule'])) return;
        self::changed($db,$uid,$item,$p);
        if ($changes && ShelfDirection::publishes($p['sync_mode'])) {
            // Advance only a sleeping, registered shelf worker. Preserve reservations and the last-run timestamp.
            $now=time();
            $db->executeStatement('UPDATE *PREFIX*jobs SET last_checked=? WHERE class=? AND reserved_at=0 AND last_checked>?',
                [$now,\OCA\Library\BackgroundJob\ManagedShelfJob::class,$now]);
        }
        if ($changes && ShelfDirection::embedded($p['sync_mode']) && ShelfDirection::publishes($p['sync_mode'])) {
            // Before the first comparison there is no file baseline to tell a new edit from historical metadata.
            $row=$db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=? AND last_ok=0',[$uid,$item])->fetchAssociative();
            if ($row) {
                $saved=json_decode($row['local_only'] ?: '{}',true);
                $pending=$saved['firstEdit'] ?? [];
                foreach ($changes as $field=>[$previous,$next]) {
                    $pending[$field]??=hash('sha256',json_encode($previous,JSON_THROW_ON_ERROR));
                    if ($pending[$field]===hash('sha256',json_encode($next,JSON_THROW_ON_ERROR))) unset($pending[$field]);
                }
                if ($pending!==($saved['firstEdit'] ?? [])) {
                    if ($pending) $saved['firstEdit']=$pending;
                    else unset($saved['firstEdit']);
                    $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET local_only=? WHERE user_id=? AND item_id=?',
                        [$saved ? json_encode($saved,JSON_THROW_ON_ERROR) : null,$uid,$item]);
                }
            }
        }
        if (!empty($p['filing_rule']) && $before) self::markFilingChange($db,$uid,$item,$p,$before,$after);
    }

    public static function markFilingChange(IDBConnection $db,string $uid,int $item,array $p,array $before,array $after): void {
        $rules=\OCP\Server::get(FilingConventions::class);
        $rule=$rules->effective($uid,(int)$p['id']);
        if (!$rule) return;
        $renderer=\OCP\Server::get(FilingConvention::class);
        $keys=array_flip(FilingConvention::tags($rule['definition']));
        $old=array_intersect_key($renderer->values($before,$rule['definition']),$keys);
        $new=array_intersect_key($renderer->values($after,$rule['definition']),$keys);
        if ($old!==$new) $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET filing_dirty=? WHERE user_id=? AND item_id=?',[$p['filing_generation'],$uid,$item]);
    }

    /** The scanner holds the destination root lock and has confirmed the change of path and shelf. */
    public static function arrived(IDBConnection $db,string $uid,int $root,int $fileRow,bool $stableFile=false): void {
        $policy=$db->executeQuery('SELECT r.id,r.sync_mode,r.sync_epoch,r.filing_rule,r.filing_generation,i.id AS item_id,f.extension
            FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id
            JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.user_id=f.user_id
            WHERE r.id=? AND r.user_id=? AND r.enabled=TRUE AND f.id=?',[$root,$uid,$fileRow])->fetchAssociative();
        if (!$policy) return;
        $embedded=ShelfDirection::embedded($policy['sync_mode']) && ShelfDirection::supports($policy['sync_mode'],$policy['extension']);
        if (!$policy['filing_rule'] && !($stableFile && $embedded)) return;
        $item=(int)$policy['item_id'];
        ItemWriteLock::lock($db,$uid,$item);
        $next=$local=[];
        if ($stableFile && $embedded) {
            $prior=$db->executeQuery('SELECT s.evidence,s.local_only,r.sync_mode FROM *PREFIX*library_shelf_sync s
                JOIN *PREFIX*library_roots r ON r.user_id=s.user_id AND r.id=s.root_id AND r.sync_epoch=s.epoch
                WHERE s.user_id=? AND s.item_id=? AND s.root_id<>?',[$uid,$item,$root])->fetchAssociative();
            if ($prior && ShelfDirection::embedded($prior['sync_mode'])) {
                $saved=json_decode($prior['evidence'] ?: '{}',true,64,JSON_THROW_ON_ERROR);
                // Keep observations and interrupted receipts. Decisions and filing plans belong to the previous shelf.
                $next=array_intersect_key($saved,array_flip(['base','lastWrite','intent']));
                $overrides=json_decode($prior['local_only'] ?: '{}',true,16,JSON_THROW_ON_ERROR);
                $local=array_intersect_key($overrides,array_flip([...ShelfFieldMerge::FIELDS,'firstEdit']));
            }
        }
        self::changed($db,$uid,$item,$policy);
        $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET filing_job=NULL,evidence=?,local_only=?,filing_dirty=? WHERE user_id=? AND item_id=?',
            [$next ? json_encode($next,JSON_THROW_ON_ERROR) : null,$local ? json_encode($local,JSON_THROW_ON_ERROR) : null,
                $policy['filing_rule'] ? $policy['filing_generation'] : 0,$uid,$item]);
    }

    /** Called under the catalogue item or shelf lock in the originating transaction. */
    public static function changed(IDBConnection $db,string $uid,int $item,array $p): void {
        $db->insertIfNotExist('*PREFIX*library_shelf_sync',['user_id'=>$uid,'item_id'=>$item,'root_id'=>(int)$p['id'],'epoch'=>(int)$p['sync_epoch']],['item_id']);
        $db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET filing_job=NULL,evidence=NULL,local_only=NULL,pending_since=NULL,processed_at=NULL,attempts=0,last_ok=0,imports=0,writes=0,moves=0 WHERE user_id=? AND item_id=? AND (root_id<>? OR epoch<>?)",[$uid,$item,$p['id'],$p['sync_epoch']]);
        $db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET pending_since=COALESCE(pending_since,?),status='pending',due_at=0,generation=generation+1,root_id=?,epoch=? WHERE user_id=? AND item_id=?",[time(),$p['id'],$p['sync_epoch'],$uid,$item]);
    }

    public static function forgetChangedOverrides(IDBConnection $db,string $uid,int $item,array $before,array $after): void {
        $json=$db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$item])->fetchOne();
        if (!$json) return;
        $saved=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        $updated=array_diff_key($saved,ShelfFieldMerge::changes($before,$after));
        if ($updated===$saved) return;
        $saved=$updated;
        $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET local_only=? WHERE user_id=? AND item_id=?',[$saved ? json_encode($saved,JSON_THROW_ON_ERROR) : null,$uid,$item]);
    }

    /** Record the path decision in the same transaction as the single-book metadata edit. */
    public static function keepSavedPath(IDBConnection $db, string $uid, array $saved): void {
        $item = (int)$saved['id'];
        $row = $db->executeQuery('SELECT s.local_only,r.filing_generation FROM *PREFIX*library_shelf_sync s
            JOIN *PREFIX*library_roots r ON r.id=s.root_id WHERE s.user_id=? AND s.item_id=?', [$uid,$item])->fetchAssociative();
        if (!$row) return;
        $overrides = json_decode($row['local_only'] ?: '{}', true, 16, JSON_THROW_ON_ERROR);
        $overrides['savedPath'] = [$saved['metadataRevision'], (int)$row['filing_generation']];
        $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET local_only=? WHERE user_id=? AND item_id=?',
            [json_encode($overrides, JSON_THROW_ON_ERROR), $uid, $item]);
    }

    public static function localOnly(IDBConnection $db,string $uid,int $item,array $before,array $after): void {
        $p=self::policy($db,$uid,$item);
        $changes=ShelfFieldMerge::changes($before,$after);
        if (!$p || !$changes) return;
        self::changed($db,$uid,$item,$p);
        $saved=json_decode($db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$item])->fetchOne() ?: '{}',true);
        foreach ($changes as $field=>$pair) $saved[$field]=$pair[1];
        $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET local_only=? WHERE user_id=? AND item_id=?',[json_encode($saved,JSON_THROW_ON_ERROR),$uid,$item]);
    }
}
