<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\Files\{File,IRootFolder};
use OCP\Files\Mount\IMountPoint;
use OCP\IDBConnection;

/** Files owns mount permissions. One probe can release every waiting book on the same mount. */
final class ShelfMountAccess {
    public function __construct(private IDBConnection $db,private IRootFolder $files) {}

    private function key(IMountPoint $mount): string {
        return hash('sha256',$mount->getMountPoint()."\0".$mount->getMountId()."\0".$mount->getStorage()->getId());
    }

    public function blocked(string $uid,string $rootPath,File $book): ?string {
        $mount=$book->getMountPoint();
        if (!filter_var($mount->getOption('readonly',false),FILTER_VALIDATE_BOOLEAN)) return null;
        $home=$this->files->getUserFolder($uid);
        $rootMount=$this->files->getMount($home->getPath().'/'.ltrim($rootPath,'/'));
        return $this->key($rootMount)===$this->key($mount) ? $this->key($mount) : null;
    }

    public function probeDue(): void {
        $rows=$this->db->executeQuery("SELECT s.user_id,s.root_id,MIN(s.due_at) AS probe FROM *PREFIX*library_shelf_sync s
            JOIN *PREFIX*library_roots r ON r.user_id=s.user_id AND r.id=s.root_id AND r.sync_epoch=s.epoch
            WHERE r.enabled=TRUE AND s.status='attention' AND s.attention_group='mount' AND s.due_at<=?
            GROUP BY s.user_id,s.root_id ORDER BY probe,s.root_id LIMIT 8",[time()])->fetchAllAssociative();
        foreach ($rows as $row) $this->probe($row['user_id'],(int)$row['root_id'],true);
    }

    public function probe(string $uid,int $root,bool $scheduled=false): void {
        $timing=$scheduled ? ' AND s.due_at<=?' : '';
        $sample=$this->db->executeQuery("SELECT s.evidence,r.path FROM *PREFIX*library_shelf_sync s
            JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.user_id AND r.sync_epoch=s.epoch
            WHERE s.user_id=? AND s.root_id=? AND r.enabled=TRUE AND s.status='attention' AND s.attention_group='mount'
             $timing ORDER BY s.due_at,s.item_id LIMIT 1",[$uid,$root,...($scheduled ? [time()] : [])])->fetchAssociative();
        if (!$sample) return;
        $key=json_decode($sample['evidence'],true)['blockedMount'] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/D',$key)) return;
        $available=false;
        try {
            $home=$this->files->getUserFolder($uid);
            $folder=trim($sample['path'],'/')==='' ? $home : $home->get(ltrim($sample['path'],'/'));
            $mount=$folder->getMountPoint();
            // A remount needs a normal per-book identity and permission check too.
            $available=$folder->isReadable() && $folder->getStorage()->is_dir($folder->getInternalPath())
                && ($this->key($mount)!==$key || !filter_var($mount->getOption('readonly',false),FILTER_VALIDATE_BOOLEAN));
        } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Files\ConnectionLostException) {}
        $set=$available ? "pending_since=COALESCE(pending_since,?),status='pending',due_at=0,generation=generation+1" : 'due_at=?';
        $args=$available ? [time()] : [time()+300];
        $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET $set WHERE user_id=? AND status='attention'
            AND attention_group='mount' AND evidence LIKE ?",[...$args,$uid,'%"blockedMount":"'.$key.'"%']);
    }
}
