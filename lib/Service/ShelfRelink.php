<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\Files\{File,IRootFolder};
use OCP\{IDBConnection,IConfig};
use OCP\Lock\ILockingProvider;

/** An owner can explicitly associate a missing source with a particular live revision.
 * A used or shared candidate retains its independent catalogue identity.
 */
final class ShelfRelink {
    public function __construct(private IDBConnection $db,private IRootFolder $files,private RootService $roots,
        private ItemService $items,private ItemDeletionService $deletion,private IConfig $config) {}

    private function inspect(string $uid,int $root,int $id,string $path): array {
        if (!str_starts_with($path,'/') || strlen($path)>1024 || preg_match('~[\x00-\x1f\\\\]|(?:^|/)\.{1,2}(?:/|$)|//~',$path)) throw new \InvalidArgumentException('invalid_path');
        $item=$this->items->findItem($uid,$id);
        $p=ManagedShelfEvents::policy($this->db,$uid,$id);
        if (!$item || !$p || (int)$p['id']!==$root || $item['scanStatus']!=='missing') throw new \OutOfBoundsException('book_unavailable');
        $home=$this->files->getUserFolder($uid);
        $oldPath=$home->getPath().$item['cachedPath'];
        $mount=$this->files->getMount($oldPath);
        $storage=$mount->getStorage();
        $row=$this->db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=? AND epoch=?',[$uid,$id,$p['sync_epoch']])->fetchOne();
        $e=json_decode($row ?: '{}',true);
        if (!$storage || !isset($e['storage']) || $e['storage']!==hash('sha256',$storage->getId()) || !$storage->is_dir('') || !$storage->isReadable('')) throw new \DomainException('storage_unavailable');
        foreach ($home->getById((int)$item['fileId']) as $n) if ($n->getStorage()->file_exists($n->getInternalPath())) throw new \DomainException('original_available');
        $target=$home->get(ltrim($path,'/'));
        if (!$target instanceof File || $target->getMountPoint()->getMountType()==='shared' || !$target->isReadable() || $target->getPath()!==$home->getPath().$path || $target->getId()===$item['fileId']
            || strtolower(pathinfo($target->getName(),PATHINFO_EXTENSION))!==strtolower($item['extension'])) throw new \DomainException('ineligible_source');
        $dest=null;
        foreach ($this->roots->listEnabledRoots($uid) as $r) {
            if (str_starts_with($path,rtrim($r['path'],'/').'/') && ($dest===null || strlen($r['path'])>strlen($dest['path']))) $dest=$r;
        }
        if (!$dest || $dest['syncMode']==='legacy') throw new \DomainException('outside_shelf');
        if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*library_root_shares WHERE owner_user_id=? AND root_id IN (?,?) AND revoked_at IS NULL',[$uid,$root,$dest['id']])->fetchOne()) throw new \DomainException('shared_shelf');
        if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*library_share_books WHERE item_id=? LIMIT 1',[$id])->fetchOne()) throw new \DomainException('shared_shelf');
        $candidate=$this->db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND i.user_id=? AND f.file_id=?',[$uid,$uid,$target->getId()])->fetchOne();
        if (!$candidate && $this->db->executeQuery('SELECT 1 FROM *PREFIX*library_files WHERE user_id=? AND file_id=?',[$uid,$target->getId()])->fetchOne()) throw new \DomainException('candidate_in_use');
        $other=$candidate ? $this->items->findItem($uid,(int)$candidate):null;
        if ($target->getSize()>FileSyncDocuments::PDF_LIMIT) throw new \LengthException('file_limit');
        $stream=$target->fopen('rb');
        if (!is_resource($stream)) throw new \DomainException('source_unavailable');
        $hash=hash_init('sha256');
        try { $bytes=hash_update_stream($hash,$stream,FileSyncDocuments::PDF_LIMIT+1); }
        finally { fclose($stream); }
        if ($bytes!==$target->getSize()) throw new \DomainException('source_changed');
        $digest=hash_final($hash);
        $token=hash('sha256',json_encode([$uid,$id,$p['sync_epoch'],$item['metadataRevision'],$item['fileId'],$item['cachedPath'],$dest['id'],$path,$target->getId(),$target->getEtag(),$digest,$other['id'] ?? null,$other['metadataRevision'] ?? null],JSON_THROW_ON_ERROR));
        return [$target,$item,$other,$dest,$token];
    }

    public function preview(string $uid,int $root,int $id,string $path): array {
        [$target,$item,$other,,$token]=$this->inspect($uid,$root,$id,$path);
        if ($other) $this->requireUnused($uid,$other);
        return ['old'=>$item['cachedPath'],'path'=>$path,'item'=>$id,'token'=>$token];
    }

    private function requireUnused(string $uid,array $book): void {
        if (!empty($book['userEdited']) || !empty($book['starred']) || !empty($book['personalRating']) || !empty($book['lastOpenedAt']) || !empty($book['workflowStatus'])) throw new \DomainException('candidate_in_use');
        $fresh=$this->db->executeQuery('SELECT created_at,cover_override_url,cover_revision FROM *PREFIX*library_items WHERE user_id=? AND id=?',[$uid,$book['id']])->fetchAssociative();
        if (!$fresh || (int)$fresh['created_at']<time()-86400 || !empty($fresh['cover_override_url']) || !empty($fresh['cover_revision'])) throw new \DomainException('candidate_in_use');
        if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*library_shelf_sync WHERE item_id=? AND (writes>0 OR imports>0 OR moves>0 OR local_only IS NOT NULL)',[$book['id']])->fetchOne()) throw new \DomainException('candidate_in_use');
        $baseline=json_decode($this->db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$book['id']])->fetchOne() ?: '{}',true);
        if (!empty($baseline['intent']) || !empty($baseline['decisions']) || !empty($baseline['job']) || !empty($baseline['custom'])) throw new \DomainException('candidate_in_use');
        foreach (['library_book_notes','library_curation_rows','library_file_sync_rows','library_filing_rows','library_inbox_state','library_list_entries','library_naming_rows','library_ocr_state','library_ocr_tasks','library_provider_files','library_provider_runs','library_read_documents','library_read_state','library_shared_preferences','library_share_books','library_writeback_jobs'] as $table) {
            if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*'.$table.' WHERE item_id=? LIMIT 1',[$book['id']])->fetchOne()) throw new \DomainException('candidate_in_use');
        }
        if ($this->db->executeQuery("SELECT 1 FROM *PREFIX*library_change_history WHERE user_id=? AND item_id=? AND kind<>'scan' LIMIT 1",[$uid,$book['id']])->fetchOne()) throw new \DomainException('candidate_in_use');
    }

    public function apply(string $uid,int $root,int $id,string $path,string $token): void {
        [$node]=$this->inspect($uid,$root,$id,$path);
        $node->lock(ILockingProvider::LOCK_SHARED);
        try {
            $this->db->beginTransaction();
            try {
                RootLifetimeGuard::lockFirst($this->db,$uid);
                RootLifetimeGuard::lock($this->db,$uid,$root);
                ItemWriteLock::lock($this->db,$uid,$id);
                [$target,$item,$other,$dest,$current]=$this->inspect($uid,$root,$id,$path);
                if (!hash_equals($current,$token) || $target->getId()!==$node->getId()) throw new \DomainException('decision_changed');
                RootLifetimeGuard::lock($this->db,$uid,(int)$dest['id']);
                if ($other) {
                    ItemWriteLock::lock($this->db,$uid,(int)$other['id']);
                    $this->requireUnused($uid,$this->items->findItem($uid,$other['id']));
                    if (!$this->deletion->deleteItem($uid,$other['id'],'indexed',true)) throw new \DomainException('candidate_in_use');
                    $this->db->executeStatement('DELETE FROM *PREFIX*library_files WHERE user_id=? AND id=? AND file_id=?',[$uid,$other['libraryFileId'],$target->getId()]);
                }
                $updated=$this->db->executeStatement("UPDATE *PREFIX*library_files SET file_id=?,root_id=?,cached_path=?,etag=?,mtime=?,size=?,scan_status='indexed',scan_error=NULL,local_identity=NULL,local_revision=NULL,local_sample=NULL,metadata_input_fingerprint=NULL WHERE user_id=? AND id=? AND file_id=? AND scan_status='missing'",[$target->getId(),$dest['id'],$path,$target->getEtag(),$target->getMTime(),$target->getSize(),$uid,$item['libraryFileId'],$item['fileId']]);
                if ($updated!==1) throw new \DomainException('decision_changed');
                $this->db->executeStatement('UPDATE *PREFIX*library_list_entries SET file_id=? WHERE item_id=? AND file_id=?',[$target->getId(),$id,$item['fileId']]);
                $p=ManagedShelfEvents::policy($this->db,$uid,$id);
                if (!$p) throw new \DomainException('shelf_changed');
                ManagedShelfEvents::changed($this->db,$uid,$id,$p);
                $this->db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=?,local_only=NULL,last_ok=0 WHERE user_id=? AND item_id=?',[json_encode(['custom'=>true,'path'=>$path],JSON_THROW_ON_ERROR),$uid,$id]);
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
            ShelfCountSnapshot::invalidate($this->config,$uid);
        } finally { $node->unlock(ILockingProvider::LOCK_SHARED); }
    }
}
