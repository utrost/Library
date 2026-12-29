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
    public const MISSING_AFTER_DISCOVERY='No safe replacement found during complete shelf discovery';
    public function __construct(private IDBConnection $db,private IRootFolder $files,private RootService $roots,
        private ItemService $items,private ItemDeletionService $deletion,private IConfig $config,private ILockingProvider $locks) {}

    private function validatePath(string $path): void {
        if (!str_starts_with($path,'/') || strlen($path)>1024 || preg_match('~[\x00-\x1f\\\\]|(?:^|/)\.{1,2}(?:/|$)|//~',$path)) throw new \InvalidArgumentException('invalid_path');
    }

    private function inspect(string $uid,int $root,int $id,string $path, ?string $expectedDigest=null,bool $useIndexedDigest=false): array {
        $this->validatePath($path);
        $item=$this->items->findItem($uid,$id);
        $p=ManagedShelfEvents::policy($this->db,$uid,$id);
        if (!$item || !$p || (int)$p['id']!==$root || $item['scanStatus']!=='missing') throw new \OutOfBoundsException('book_unavailable');
        $home=$this->files->getUserFolder($uid);
        $oldPath=$home->getPath().$item['cachedPath'];
        $mount=$this->files->getMount($oldPath);
        $storage=$mount->getStorage();
        $row=$this->db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=? AND epoch=?',[$uid,$id,$p['sync_epoch']])->fetchOne();
        $e=json_decode($row ?: '{}',true);
        if (!empty($e['intent']) || !empty($e['job'])) throw new \DomainException('recovery_required');
        if (!$storage || !isset($e['storage']) || $e['storage']!==hash('sha256',$storage->getId()) || !$storage->is_dir('') || !$storage->isReadable('')) throw new \DomainException('storage_unavailable');
        foreach ($home->getById((int)$item['fileId']) as $n) if ($n->getStorage()->file_exists($n->getInternalPath())) throw new \DomainException('original_available');
        $target=$home->get(ltrim($path,'/'));
        if (!$target instanceof File || $target->getMountPoint()->getMountType()==='shared' || !$target->isReadable() || $target->getPath()!==$home->getPath().$path || $target->getId()===$item['fileId']
            || strtolower(pathinfo($target->getName(),PATHINFO_EXTENSION))!==strtolower($item['extension'])) throw new \DomainException('ineligible_source');
        $dest=null;
        foreach ($this->roots->listEnabledRoots($uid) as $r) {
            if (str_starts_with($path,rtrim($r['path'],'/').'/') && ($dest===null || strlen($r['path'])>strlen($dest['path']))) $dest=$r;
        }
        if (!$dest || (ShelfDirection::flow($dest['syncMode'])==='legacy' && !\OCP\Server::get(FilingConventions::class)->effective($uid,(int)$dest['id']))) throw new \DomainException('outside_shelf');
        if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*library_root_shares WHERE owner_user_id=? AND root_id IN (?,?) AND revoked_at IS NULL',[$uid,$root,$dest['id']])->fetchOne()) throw new \DomainException('shared_shelf');
        if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*library_share_books WHERE item_id=? LIMIT 1',[$id])->fetchOne()) throw new \DomainException('shared_shelf');
        $candidate=$this->db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND i.user_id=? AND f.file_id=?',[$uid,$uid,$target->getId()])->fetchOne();
        if (!$candidate && $this->db->executeQuery('SELECT 1 FROM *PREFIX*library_files WHERE user_id=? AND file_id=?',[$uid,$target->getId()])->fetchOne()) throw new \DomainException('candidate_in_use');
        $other=$candidate ? $this->items->findItem($uid,(int)$candidate):null;
        // Batch previews only display indexed evidence. Always read the locked live bytes on Apply.
        $digest=$useIndexedDigest && $expectedDigest!==null ? $expectedDigest : self::digest($target);
        if ($expectedDigest!==null && !hash_equals($expectedDigest,$digest)) throw new \DomainException('source_changed');
        $token=hash('sha256',json_encode([$uid,$id,$p['sync_epoch'],$item['metadataRevision'],$item['fileId'],$item['cachedPath'],$dest['id'],$path,$target->getId(),$target->getEtag(),$digest,$other['id'] ?? null,$other['metadataRevision'] ?? null],JSON_THROW_ON_ERROR));
        return [$target,$item,$other,$dest,$token,$e,$digest];
    }

    public static function digest(File $target): string {
        if ($target->getSize()>FileSyncDocuments::PDF_LIMIT) throw new \LengthException('file_limit');
        $stream=$target->fopen('rb');
        if (!is_resource($stream)) throw new \DomainException('source_unavailable');
        $hash=hash_init('sha256');
        try { $bytes=hash_update_stream($hash,$stream,FileSyncDocuments::PDF_LIMIT+1); }
        finally { fclose($stream); }
        if ($bytes!==$target->getSize()) throw new \DomainException('source_changed');
        return hash_final($hash);
    }

    public function hasMissingCopy(string $uid,array $item,string $digest): bool {
        $rows=$this->db->executeQuery("SELECT s.evidence FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id
            JOIN *PREFIX*library_shelf_sync s ON s.item_id=i.id AND s.root_id=f.root_id WHERE f.user_id=? AND f.size=? AND f.scan_status='missing' LIMIT 65",
            [$uid,$item['fileSize']])->fetchFirstColumn();
        foreach ($rows as $raw) if ((json_decode($raw ?? '{}',true)['contentSha256'] ?? null)===$digest) return true;
        return false;
    }

    /** Search by size first, then require exactly one missing and one live book with these bytes. */
    private function match(string $uid,int $root,int $id): ?array {
        $size=$this->db->executeQuery("SELECT f.size FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id WHERE i.user_id=? AND f.user_id=? AND f.root_id=? AND i.id=? AND f.scan_status='missing'",[$uid,$uid,$root,$id])->fetchOne();
        if ($size===false) return null;
        $rows=$this->db->executeQuery("SELECT i.id,f.scan_status,f.cached_path,f.etag,f.local_revision,s.evidence
            FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id
            LEFT JOIN *PREFIX*library_shelf_sync s ON s.item_id=i.id AND s.root_id=f.root_id
            WHERE f.user_id=? AND f.size=? AND f.scan_status IN ('indexed','missing') LIMIT 65",[$uid,$size])->fetchAllAssociative();
        if (count($rows)>64) return null;
        $missing=[]; $live=[];
        foreach ($rows as $row) {
            $e=json_decode($row['evidence'] ?? '{}',true);
            if (empty($e['contentSha256']) || ($e['digestEtag'] ?? null)!==$row['etag'] || ($e['digestLocalRevision'] ?? null)!==$row['local_revision']) return null;
            if ($row['scan_status']==='missing') $missing[$e['contentSha256']][]=(int)$row['id'];
            else $live[$e['contentSha256']][]=$row['cached_path'];
        }
        foreach ($missing as $digest=>$ids) {
            if ($ids===[$id] && count($live[$digest] ?? [])===1) return [$live[$digest][0],$digest];
        }
        return null;
    }

    /** Run only after an error-free full inventory across this owner's enabled shelves. */
    public function afterDiscovery(string $uid,string $rootsHash,array $refreshedRoots): int {
        $cursor=(int)$this->config->getUserValue($uid,'library','auto_relink_cursor','0');
        $rows=$this->db->executeQuery("SELECT i.id,f.root_id,f.id AS source_row,f.file_id,r.sync_mode FROM *PREFIX*library_files f
            JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id
            JOIN *PREFIX*library_shelf_sync s ON s.item_id=i.id AND s.root_id=f.root_id
            JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.enabled=TRUE AND r.sync_epoch=s.epoch
            WHERE f.user_id=? AND f.scan_status='missing' AND i.id>? AND s.evidence IS NOT NULL
            ORDER BY i.id LIMIT 32",[$uid,$cursor])->fetchAllAssociative();
        if (!$rows && !$cursor) return 0;
        if ($rootsHash!==ScheduledScanService::rootsDigest($this->db,$uid)) return 0;
        $home=$this->files->getUserFolder($uid);
        foreach ($this->roots->listEnabledRoots($uid) as $shelf) {
            try { $folder=$shelf['path']==='/' ? $home : $home->get(ltrim($shelf['path'],'/')); }
            catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException) { return 0; }
            if (!$folder->isReadable() || !$folder->getStorage()->is_dir($folder->getInternalPath())) return 0;
            if ($folder->getMountPoint()->getMountType()==='external' && !in_array((int)$shelf['id'],$refreshedRoots,true)) return 0;
        }
        $count=0;
        foreach ($rows as $row) {
            $id=(int)$row['id'];$root=(int)$row['root_id'];
            try {
                $match=$this->automaticMatch($uid,$root,$id);
                if (!$match) {
                    if (ShelfDirection::embedded($row['sync_mode'])) $this->confirmMissing($uid,$row);
                    continue;
                }
                [$path,$hash]=$match;
                [,,$candidate,,$token]=$this->inspect($uid,$root,$id,$path,$hash,true);
                if (!$candidate) continue;
                $this->requireUnused($uid,$candidate);
                $this->apply($uid,$root,$id,$path,$token,$hash,$rootsHash);
                ++$count;
            } catch (\DomainException $error) {
                if (ShelfDirection::embedded($row['sync_mode']) && in_array($error->getMessage(),
                    ['source_changed','outside_shelf','shared_shelf','ineligible_source','candidate_in_use','recovery_required'],true)) $this->confirmMissing($uid,$row);
            } catch (\OutOfBoundsException|\LengthException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Lock\LockedException) {
                // Inconclusive access or an in-flight change awaits another complete discovery.
            }
        }
        $this->config->setUserValue($uid,'library','auto_relink_cursor',count($rows)===32 ? (string)end($rows)['id'] : '0');
        return $count;
    }

    private function confirmMissing(string $uid,array $row): void {
        $this->db->beginTransaction();
        try {
            $changed=$this->db->executeStatement("UPDATE *PREFIX*library_files SET scan_error=? WHERE user_id=? AND id=? AND root_id=?
                AND file_id=? AND scan_status='missing' AND (scan_error IS NULL OR scan_error<>?)",
                [self::MISSING_AFTER_DISCOVERY,$uid,$row['source_row'],$row['root_id'],$row['file_id'],self::MISSING_AFTER_DISCOVERY]);
            if ($changed) $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET pending_since=COALESCE(pending_since,?),status='pending',due_at=0,generation=generation+1
                WHERE user_id=? AND item_id=? AND root_id=?",[time(),$uid,$row['id'],$row['root_id']]);
            $this->db->commit();
        } catch (\Throwable $err) { $this->db->rollBack(); throw $err; }
    }

    /** Unknown or non-indexed observations can never establish uniqueness. */
    private function automaticMatch(string $uid,int $root,int $id): ?array {
        $original=$this->db->executeQuery("SELECT f.size,f.extension,f.etag,f.local_revision,s.evidence
            FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id
            JOIN *PREFIX*library_shelf_sync s ON s.item_id=i.id AND s.root_id=f.root_id
            WHERE f.user_id=? AND f.root_id=? AND i.id=? AND f.scan_status='missing'",[$uid,$root,$id])->fetchAssociative();
        if (!$original) return null;
        $e=json_decode($original['evidence'] ?: '{}',true);
        if (empty($e['contentSha256']) || ($e['digestEtag'] ?? null)!==$original['etag']
            || ($e['digestLocalRevision'] ?? null)!==$original['local_revision']) return null;
        $rows=$this->db->executeQuery("SELECT f.scan_status,f.cached_path FROM *PREFIX*library_files f
            WHERE f.user_id=? AND f.size=? AND f.extension=? ORDER BY f.id LIMIT 3",[$uid,$original['size'],$original['extension']])->fetchAllAssociative();
        if (count($rows)!==2) return null;
        foreach ($rows as $candidate) if ($candidate['scan_status']==='indexed') return [$candidate['cached_path'],$e['contentSha256']];
        return null;
    }

    private function assertUnsharedPaths(string $uid,array $item,File $target): void {
        $home=$this->files->getUserFolder($uid);
        $ids=[(int)$item['fileId'],$target->getId()];
        $parent=dirname($item['cachedPath']);
        if ($home->nodeExists(ltrim($item['cachedPath'],'/'))) throw new \DomainException('original_available');
        foreach ([$home->get(ltrim($parent,'/')),$target->getParent()] as $folder) {
            while ($folder->getPath()!==$home->getPath()) {
                if (!str_starts_with($folder->getPath(),$home->getPath().'/') || !$folder->isReadable()
                    || !$folder->getStorage()->isReadable($folder->getInternalPath()) || $folder->getMountPoint()->getMountType()==='shared') throw new \DomainException('ineligible_source');
                $ids[]=$folder->getId();
                $folder=$folder->getParent();
            }
        }
        $ids=array_values(array_unique($ids));
        $marks=implode(',',array_fill(0,count($ids),'?'));
        if ($this->db->executeQuery("SELECT 1 FROM *PREFIX*share WHERE file_source IN ($marks) LIMIT 1",$ids)->fetchOne()) throw new \DomainException('shared_shelf');
    }

    public function batch(string $uid,int $root,array $rows,bool $apply): array {
        if (count($rows)>50) throw new \InvalidArgumentException('batch_limit');
        $matches=[]; $applied=0; $skipped=0;
        foreach ($rows as $id=>$token) {
            try {
                if (!is_int($id) || $id<1 || !is_string($token)) { ++$skipped; continue; }
                $match=$this->match($uid,$root,$id);
                if (!$match) { ++$skipped; continue; }
                [$path,$digest]=$match;
                if ($apply) {
                    $this->apply($uid,$root,$id,$path,(string)$token,$digest);
                    ++$applied;
                } else {
                    [, $item,$other,,$current]=$this->inspect($uid,$root,$id,$path,$digest,true);
                    if (!$other) throw new \DomainException('candidate_changed');
                    $this->requireUnused($uid,$other);
                    $matches[]=['item'=>$id,'old'=>$item['cachedPath'],'path'=>$path,'token'=>$current];
                }
            } catch (\DomainException|\OutOfBoundsException|\LengthException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Lock\LockedException) {
                ++$skipped;
            }
        }
        return ['matches'=>$matches,'applied'=>$applied,'skipped'=>$skipped];
    }

    public function preview(string $uid,int $root,int $id,string $path): array {
        [$target,$item,$other,,$token]=$this->inspect($uid,$root,$id,$path);
        if ($other) $this->requireUnused($uid,$other);
        return ['old'=>$item['cachedPath'],'path'=>$path,'item'=>$id,'token'=>$token];
    }

    private function requireUnused(string $uid,array $book): void {
        if (!empty($book['userEdited']) || !empty($book['starred']) || !empty($book['personalRating']) || !empty($book['lastOpenedAt']) || !empty($book['workflowStatus'])) throw new \DomainException('candidate_in_use');
        if (\OCP\Server::get(\OCA\Library\Reader\ReaderPositions::class)->get($uid,(int)$book['id'])!=='') throw new \DomainException('candidate_in_use');
        $fresh=$this->db->executeQuery('SELECT created_at,cover_override_url,cover_revision FROM *PREFIX*library_items WHERE user_id=? AND id=?',[$uid,$book['id']])->fetchAssociative();
        if (!$fresh || (int)$fresh['created_at']<time()-86400 || !empty($fresh['cover_override_url']) || !empty($fresh['cover_revision'])) throw new \DomainException('candidate_in_use');
        if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*library_shelf_sync WHERE item_id=? AND (writes>0 OR imports>0 OR moves>0 OR local_only IS NOT NULL)',[$book['id']])->fetchOne()) throw new \DomainException('candidate_in_use');
        $baseline=json_decode($this->db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$book['id']])->fetchOne() ?: '{}',true);
        if (!empty($baseline['intent']) || !empty($baseline['decisions']) || !empty($baseline['job']) || !empty($baseline['custom'])) throw new \DomainException('candidate_in_use');
        foreach (['library_book_notes','library_curation_rows','library_file_sync_rows','library_filing_rows','library_inbox_state','library_list_entries','library_naming_rows','library_provider_files','library_provider_runs','library_read_documents','library_read_state','library_shared_preferences','library_share_books','library_writeback_jobs'] as $table) {
            if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*'.$table.' WHERE item_id=? LIMIT 1',[$book['id']])->fetchOne()) throw new \DomainException('candidate_in_use');
        }
        if ($this->db->executeQuery("SELECT 1 FROM *PREFIX*library_change_history WHERE user_id=? AND item_id=? AND kind<>'scan' LIMIT 1",[$uid,$book['id']])->fetchOne()) throw new \DomainException('candidate_in_use');
    }

    public function apply(string $uid,int $root,int $id,string $path,string $token,?string $expectedDigest=null,?string $discoveryRoots=null): void {
        $this->validatePath($path);
        // Resolve through the owner's namespace, then inspect the locked candidate before mutating any row.
        $node=$this->files->getUserFolder($uid)->get(ltrim($path,'/'));
        if (!$node instanceof File) throw new \DomainException('ineligible_source');
        $candidate=$this->db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND i.user_id=? AND f.file_id=?',[$uid,$uid,$node->getId()])->fetchOne();
        $ids=[$id];
        if ($candidate && (int)$candidate!==$id) $ids[]=(int)$candidate;
        sort($ids,SORT_NUMERIC);
        $held=[];
        try {
            foreach ($ids as $book) {
                $key=hash('sha256','library-managed/book/'.$book);
                $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE);
                $held[]=$key;
            }
            $this->applyLocked($uid,$root,$id,$path,$token,$expectedDigest,$node,(int)$candidate,$discoveryRoots);
        } finally {
            foreach (array_reverse($held) as $key) $this->locks->releaseLock($key,ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    private function applyLocked(string $uid,int $root,int $id,string $path,string $token,?string $expectedDigest,File $node,int $candidate,?string $discoveryRoots): void {
        $node->lock(ILockingProvider::LOCK_SHARED);
        try {
            $this->db->beginTransaction();
            try {
                RootLifetimeGuard::lockFirst($this->db,$uid);
                RootLifetimeGuard::lock($this->db,$uid,$root);
                ItemWriteLock::lock($this->db,$uid,$id);
                if ($discoveryRoots!==null) {
                    if ($discoveryRoots!==ScheduledScanService::rootsDigest($this->db,$uid) || $this->automaticMatch($uid,$root,$id)!==[$path,$expectedDigest]) throw new \DomainException('candidate_changed');
                } elseif ($expectedDigest!==null && $this->match($uid,$root,$id)!==[$path,$expectedDigest]) throw new \DomainException('candidate_changed');
                [$target,$item,$other,$dest,$current,$baseline,$digest]=$this->inspect($uid,$root,$id,$path,$expectedDigest);
                if ($discoveryRoots!==null) $this->assertUnsharedPaths($uid,$item,$target);
                if (!hash_equals($current,$token) || $target->getId()!==$node->getId() || (int)($other['id'] ?? 0)!==$candidate) throw new \DomainException('decision_changed');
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
                $p=ManagedShelfEvents::policy($this->db,$uid,$id,true);
                if (!$p) throw new \DomainException('shelf_changed');
                $changedShelf=$root!==(int)$dest['id'];
                $applyConvention=$changedShelf && $p['filing_rule'];
                $carry=!empty($baseline['embeddedBaseline']) && ($baseline['contentSha256'] ?? null)===$digest
                    && (ShelfDirection::embedded($p['sync_mode']) || (!$changedShelf &&
                        \OCP\Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)->findOpfSidecar($target)===null));
                $overrides=[];
                if ($changedShelf && $carry) {
                    $raw=$this->db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$id])->fetchOne();
                    $overrides=json_decode($raw ?: '{}',true);
                    unset($overrides['savedPath']);
                }
                if ($applyConvention) ManagedShelfEvents::arrived($this->db,$uid,(int)$dest['id'],(int)$item['libraryFileId']);
                else ManagedShelfEvents::changed($this->db,$uid,$id,$p);
                $next=$applyConvention ? [] : ['custom'=>true,'path'=>$path];
                if ($carry) $next['base']=$baseline['base'] ?? [];
                $this->db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=?,last_ok=0 WHERE user_id=? AND item_id=?',
                    [$next ? json_encode($next,JSON_THROW_ON_ERROR) : null,$uid,$id]);
                if ($overrides) $this->db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET local_only=? WHERE user_id=? AND item_id=?',
                    [json_encode($overrides,JSON_THROW_ON_ERROR),$uid,$id]);
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
            ShelfCountSnapshot::invalidate($this->config,$uid);
        } finally { $node->unlock(ILockingProvider::LOCK_SHARED); }
    }
}
