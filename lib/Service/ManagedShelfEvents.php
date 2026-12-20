<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

final class ManagedShelfEvents {
    public static function policy(IDBConnection $db,string $uid,int $item): ?array {
        return $db->executeQuery("SELECT r.id,r.sync_mode,r.sync_epoch FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id JOIN *PREFIX*library_roots r ON r.id=f.root_id WHERE i.user_id=? AND i.id=? AND r.user_id=i.user_id AND r.enabled=1 AND r.sync_mode<>'legacy' AND f.extension IN ('epub','pdf','opf')",[$uid,$item])->fetchAssociative() ?: null;
    }

    /** Called under the catalogue item or shelf lock in the originating transaction. */
    public static function changed(IDBConnection $db,string $uid,int $item,array $p): void {
        $db->insertIfNotExist('*PREFIX*library_shelf_sync',['user_id'=>$uid,'item_id'=>$item,'root_id'=>(int)$p['id'],'epoch'=>(int)$p['sync_epoch']],['item_id']);
        $db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET evidence=NULL,local_only=NULL,attempts=0,last_ok=0,imports=0,writes=0,moves=0 WHERE user_id=? AND item_id=? AND (root_id<>? OR epoch<>?)",[$uid,$item,$p['id'],$p['sync_epoch']]);
        $db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET status='pending',due_at=0,generation=generation+1,root_id=?,epoch=? WHERE user_id=? AND item_id=?",[$p['id'],$p['sync_epoch'],$uid,$item]);
    }

    public static function forgetChangedOverrides(IDBConnection $db,string $uid,int $item,array $before,array $after): void {
        $json=$db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$item])->fetchOne();
        if (!$json) return;
        $saved=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        foreach (array_keys($saved) as $field) {
            if (ShelfFieldMerge::values($field,$before[$field] ?? null)!==ShelfFieldMerge::values($field,$after[$field] ?? null)) unset($saved[$field]);
        }
        $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET local_only=? WHERE user_id=? AND item_id=?',[$saved ? json_encode($saved,JSON_THROW_ON_ERROR) : null,$uid,$item]);
    }

    public static function localOnly(IDBConnection $db,string $uid,int $item,array $before,array $after): void {
        $p=self::policy($db,$uid,$item);
        if (!$p) return;
        self::changed($db,$uid,$item,$p);
        $saved=json_decode($db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$item])->fetchOne() ?: '{}',true);
        foreach (ShelfFieldMerge::FIELDS as $field) {
            $value=ShelfFieldMerge::values($field,$after[$field] ?? null);
            if ($value!==ShelfFieldMerge::values($field,$before[$field] ?? null)) $saved[$field]=$value;
        }
        $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET local_only=? WHERE user_id=? AND item_id=?',[json_encode($saved,JSON_THROW_ON_ERROR),$uid,$item]);
    }
}
