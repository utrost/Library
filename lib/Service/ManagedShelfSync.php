<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Metadata\PublicationMetadataService;
use OCA\Library\WriteBack\EpubMetadataWriter;
use OCP\Files\{File,IRootFolder};
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;

/** Durable reconciliation for explicitly managed shelves. Source paths are always resolved in the owner's Files namespace. */
final class ManagedShelfSync {
    public function __construct(private IDBConnection $db, private IRootFolder $files, private ItemService $items,
        private PublicationMetadataService $metadata, private FileSyncDocuments $documents, private ILockingProvider $locks,
        private FilingTransfer $transfer, private FilingJobs $filing, private RootService $roots, private FilingFilename $filenames,private FilingConventions $conventions,private ConventionRollout $rollout) {}

    private function policy(string $uid, int $root): array {
        $p=$this->db->executeQuery('SELECT id,path,label,enabled,shelf_edit_write,sync_mode,sync_layout,conflict_policy,sync_epoch,sync_cursor,sync_plan,filing_rule,filing_generation,filing_cutoff,filing_batch FROM *PREFIX*library_roots WHERE user_id=? AND id=?',[$uid,$root])->fetchAssociative() ?: throw new \OutOfBoundsException('shelf_unavailable');
        $p['convention']=$p['filing_rule'] ? $this->conventions->effective($uid,$root) : null;
        return $p;
    }

    private function locked(string $key, int $type, callable $action): mixed {
        $key = hash('sha256','library-managed/'.$key);
        $this->locks->acquireLock($key,$type);
        try { return $action(); } finally { $this->locks->releaseLock($key,$type); }
    }

    public function configure(string $uid, int $root, string $mode, string $layout): void {
        if (!in_array($mode,['legacy','catalogue','import','export','two-way','embedded-import','embedded-two-way','books-legacy','books-import','books-two-way'],true) || !in_array($layout,['keep','current-shelf','author-title-year'],true)
            || (ShelfDirection::flow($mode) === 'legacy' && $layout !== 'keep')) throw new \InvalidArgumentException('invalid_policy');
        $this->changePolicy($uid,$root,$mode,$layout,true);
    }

    /** Preview by default. Migrating changes destinations while keeping the existing workflow permissions. */
    public function migrateEmbedded(string $uid,int $root,bool $apply=false): array {
        return $this->changePolicy($uid,$root,null,null,$apply);
    }

    private function changePolicy(string $uid,int $root,?string $mode,?string $layout,bool $apply): array {
        // Both scheduled and interactive File updates take this lock before inspecting or writing a destination.
        $worker='library-file-sync:worker';
        $this->locks->acquireLock($worker,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            return $this->locked("shelf/$root",ILockingProvider::LOCK_EXCLUSIVE,function () use($uid,$root,$mode,$layout,$apply) {
                $legacyWriter='library-writeback:'.substr(hash('sha256',$uid),0,46);
                $this->locks->acquireLock($legacyWriter,ILockingProvider::LOCK_EXCLUSIVE);
                try {
                    $this->db->beginTransaction();
                    try {
                        RootLifetimeGuard::lock($this->db,$uid,$root);
                        $p=$this->policy($uid,$root);
                        $old=$p['sync_mode'];
                        $target=$mode ?? (ShelfDirection::embedded($old) ? $old : 'books-'.$old);
                        // Older clients send the historical policy names. Keep their narrower format scope.
                        if (ShelfDirection::embedded($old) && in_array($target,['legacy','import','two-way'],true)) $target='books-'.$target;
                        $layout??=$p['sync_layout'];
                        $cutover=!ShelfDirection::embedded($old) && ShelfDirection::embedded($target);
                        $result=['root'=>$root,'from'=>$old,'to'=>$target,'epoch'=>(int)$p['sync_epoch'],'changed'=>false];
                        if ($mode!==null && $mode===$target && $old!==$target && str_starts_with($target,'books-') && $target!=='books-legacy') {
                            throw new \InvalidArgumentException('invalid_policy');
                        }
                        if (str_starts_with($old,'books-') && !ShelfDirection::embedded($target)) throw new \DomainException('embedded_shelf');
                        if ($old!==$target || $layout!==$p['sync_layout']) {
                            if ($mode!==null && (ShelfDirection::publishes($target) || $layout!=='keep') && !$this->writable($uid,$p)) throw new \DomainException('read_only_shelf');
                            $busy=$this->db->executeQuery('SELECT 1 FROM *PREFIX*library_shelf_sync WHERE user_id=? AND root_id=? AND epoch=? AND evidence LIKE ? LIMIT 1',[$uid,$root,$p['sync_epoch'],'%"intent":{%'])->fetchOne();
                            if ($cutover && !$busy) {
                                $busy=$this->db->executeQuery("SELECT 1 FROM *PREFIX*library_writeback_jobs w
                                    JOIN *PREFIX*library_items i ON i.id=w.item_id AND i.user_id=w.user_id
                                    JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
                                    LEFT JOIN *PREFIX*library_file_sync_rows sr ON sr.run_id=w.sync_run_id AND sr.item_id=i.id
                                    WHERE w.user_id=? AND f.root_id=? AND (w.status IN ('writing','recovery_required') OR
                                    sr.status IN ('restore_pending','restore_failed','recovery_required') OR
                                    (sr.status='pending' AND w.status IN ('preview','applied','rolled_back'))) LIMIT 1",[$uid,$root])->fetchOne();
                            }
                            if ($busy) {
                                if ($apply) throw new \DomainException('recovery_required');
                                $result['blocked']='recovery_required';
                            } elseif ($apply) {
                                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET sync_mode=?,sync_layout=?,sync_epoch=sync_epoch+1,sync_cursor=0,sync_plan=NULL WHERE user_id=? AND id=?',[$target,$layout,$uid,$root]);
                                if ($cutover) {
                                    // Wrap old observations so readers retire all old choices immediately. Rebind safe fields lazily under the book lock.
                                    $carry='NULL';
                                    if (in_array($target,['books-import','books-two-way'],true)) {
                                        $carry=$this->db->getDatabaseProvider()==='mysql' ? "CONCAT('{\"cutover\":',evidence,'}')"
                                            : "'{\"cutover\":' || evidence || '}'";
                                    }
                                    $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET epoch=epoch+1,generation=generation+1,
                                        pending_since=COALESCE(pending_since,?),status='pending',due_at=0,attempts=0,attention_group='',evidence=$carry,last_ok=0
                                        WHERE user_id=? AND root_id=? AND epoch=?",[time(),$uid,$root,$p['sync_epoch']]);
                                }
                                $result['changed']=true;
                                $result['epoch']++;
                            }
                        }
                        $this->db->commit();
                        return $result;
                    } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
                } finally { $this->locks->releaseLock($legacyWriter,ILockingProvider::LOCK_EXCLUSIVE); }
            });
        } finally { $this->locks->releaseLock($worker,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    public function setConflictPolicy(string $uid,int $root,string $policy): void {
        if (!in_array($policy,['review','catalogue'],true)) throw new \InvalidArgumentException('invalid_policy');
        $this->locked("shelf/$root", ILockingProvider::LOCK_EXCLUSIVE, function () use ($uid,$root,$policy) {
            $p=$this->policy($uid,$root);
            if (!ShelfDirection::publishes($p['sync_mode']) || !$p['enabled'] || !$this->writable($uid,$p)) throw new \DomainException('shelf_unavailable');
            if ($p['conflict_policy']===$policy) return;
            $this->db->beginTransaction();
            try {
                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET conflict_policy=? WHERE id=? AND user_id=?',[$policy,$root,$uid]);
                if ($policy==='catalogue') {
                    $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET due_at=1
                        WHERE user_id=? AND root_id=? AND epoch=? AND status='attention' AND attention_group='decision'",[$uid,$root,$p['sync_epoch']]);
                }
                $this->db->commit();
            } catch (\Throwable $err) { $this->db->rollBack(); throw $err; }
        });
    }

    /** Check the backing storage before dereferencing potentially stale Files cache entries. */
    private function storageAvailable(string $absolutePath): bool {
        $mount=$this->files->getMount($absolutePath);
        $storage=$mount->getStorage();
        return $storage!==null && $storage->is_dir('') && $storage->isReadable('');
    }

    private function writable(string $uid, array $p): bool {
        try {
            $home = $this->files->getUserFolder($uid);
            if (!$this->storageAvailable($home->getPath().'/'.ltrim($p['path'],'/'))) return false;
            $folder = trim($p['path'],'/') === '' ? $home : $home->get(trim($p['path'],'/'));
            return $folder->isUpdateable() && $folder->getMountPoint()->getMountType() !== 'shared';
        } catch (\OCP\Files\NotFoundException|\OCP\Files\StorageNotAvailableException|\OCP\Files\NotPermittedException) { return false; }
    }

    private function row(string $uid,int $item): array {
        return $this->db->executeQuery('SELECT s.*,i.title,f.cached_path,f.file_id,f.id AS source_row,f.extension,f.scan_status,f.scan_error,f.local_revision FROM *PREFIX*library_shelf_sync s JOIN *PREFIX*library_items i ON i.id=s.item_id AND i.user_id=s.user_id JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.root_id=s.root_id AND f.user_id=s.user_id JOIN *PREFIX*library_roots r ON r.id=s.root_id AND r.user_id=s.user_id AND r.sync_epoch=s.epoch WHERE s.user_id=? AND s.item_id=?',[$uid,$item])->fetchAssociative() ?: throw new \OutOfBoundsException('book_unavailable');
    }

    public function status(string $uid,int $root,string $filter='attention',int $after=0,bool $summaryOnly=false): array {
        $p = $this->policy($uid,$root);
        if (!in_array($filter,['all','pending','attention','synced','missing',...ShelfAttention::GROUPS],true)) throw new \InvalidArgumentException('invalid_filter');
        $args=[$uid,$root,$p['sync_epoch']];
        $from=' FROM *PREFIX*library_shelf_sync s JOIN *PREFIX*library_items i ON i.id=s.item_id AND i.user_id=s.user_id JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.root_id=s.root_id WHERE s.user_id=? AND s.root_id=? AND s.epoch=?';
        $groupTotals=implode(',',array_map(static fn(string $group): string =>
            "SUM(CASE WHEN attention_group='$group' THEN 1 ELSE 0 END) AS ".$group.'_books',ShelfAttention::GROUPS));
        $counts=$this->db->executeQuery('SELECT status,COUNT(*) AS books,SUM(imports) AS imports,SUM(writes) AS writes,SUM(moves) AS moves,MAX(last_ok) AS last_ok,MIN(pending_since) AS oldest,MAX(processed_at) AS latest_progress,SUM(CASE WHEN i.author_sync_status=1 OR i.series_sync_status=1 THEN 1 ELSE 0 END) AS indexing,'.$groupTotals.$from.' GROUP BY status',$args)->fetchAllAssociative();
        $attention=array_column($counts,null,'status')['attention'] ?? [];
        $groups=[];
        foreach (ShelfAttention::GROUPS as $group) $groups[$group]=(int)($attention[$group.'_books'] ?? 0);
        $batch=json_decode($p['filing_batch'] ?? '{}',true);
        $summary=['filingBatch'=>$batch,'filingCounts'=>$batch ? $this->rollout->counts($root,$batch):[],
            'policy'=>$p,'writable'=>$this->writable($uid,$p),'counts'=>$counts,'attentionCounts'=>$groups];
        if ($summaryOnly) return $summary;
        $condition = match (true) {
            $filter==='all' => '',
            in_array($filter,ShelfAttention::GROUPS,true) => " AND status='attention' AND attention_group=?",
            $filter==='attention' => " AND status='attention' AND (attention_group<>'mount' OR evidence LIKE '%\"otherAttention\":true%')",
            default => ' AND status=?',
        };
        $rows=$this->db->executeQuery('SELECT item_id,title,status,attention_group,evidence,last_ok,due_at,pending_since,processed_at,f.scan_status'.$from.' AND item_id>?'.$condition.' ORDER BY item_id LIMIT 51',[...$args,$after,...(in_array($filter,['all','attention'],true)?[]:[$filter])])->fetchAllAssociative();
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        foreach ($rows as &$r) {
            $e=json_decode($r['evidence'] ?? '{}',true);
            unset($r['evidence']);
            $r['fields'] = $r['status'] === 'attention' ? ($e['issues'] ?? []) : array_filter($e['issues'] ?? [], static fn (array $issue, string $field): bool =>
                !isset($e['decisions'][$field][1]) || $e['decisions'][$field][1] !== $issue['token'],
                ARRAY_FILTER_USE_BOTH);
            $r['differences']=ShelfDirection::embedded($p['sync_mode']) ? array_filter($e['base'] ?? [],
                static fn(array $pair, string $field): bool=>in_array($pair['state'] ?? '', ['external','keep'],true) && !ShelfFieldMerge::sameValues($field,$pair['catalogue'],$pair['file']), ARRAY_FILTER_USE_BOTH) : [];
            $r['error']=$e['error'] ?? null;
            $r['locate']=$r['scan_status']==='missing' && (!ShelfDirection::embedded($p['sync_mode']) || $r['error']==='locate_source');
            if ($r['status']==='missing' || $r['error']==='locate_source') $r['fields']=[];
            $r['retryExhausted']=!empty($e['retryExhausted']);
            $r['filingReason']=$e['filingReason'] ?? null;
            $r['custom']=!empty($e['custom']);
        }
        return $summary + ['books'=>$rows,'more'=>$more];
    }

    public function decide(string $uid,int $root,int $id,string $field,string $choice,string $token): void {
        $this->locked("book/$id", ILockingProvider::LOCK_EXCLUSIVE,function () use($uid,$root,$id,$field,$choice,$token) {
            $row=$this->row($uid,$id);
            if ((int)$row['root_id']!==$root) throw new \OutOfBoundsException();
            $e=json_decode($row['evidence'] ?? '{}',true);
            if ($choice === 'retry') unset($e['retryCause'], $e['retryExhausted']);
            if ($choice==='retry' && !empty($e['failedJob'])) {
                $e['filingNeeded']=true;
                $e['filingAttempt']=1+($e['filingAttempt'] ?? 0);
                unset($e['failedJob'],$e['filingReason']);
            }
            if ($choice==='layout') { $e['explicitLayout']=true; $e['custom']=false; $e['filingNeeded']=true; }
            elseif ($choice!=='retry') {
                $issue=$e['issues'][$field] ?? null;
                if (!$issue || !hash_equals($issue['token'],$token) || !in_array($choice,['file','catalogue','keep'],true)) throw new \DomainException('decision_changed');
                if ($choice==='catalogue' && ($issue['writable'] ?? true)===false) throw new \DomainException('decision_changed');
                $e['decisions'][$field]=[$choice,$token];
                if ($choice==='catalogue' && $issue['state']==='sidecar_disagrees') {
                    if (empty($e['revision'])) throw new \DomainException('decision_changed');
                    $e['decisions'][$field][]=$e['revision'];
                }
            }
            $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET evidence=?,pending_since=COALESCE(pending_since,?),due_at=0,status='pending',filing_state=CASE WHEN filing_state='attention' THEN 'pending' ELSE filing_state END,generation=generation+1 WHERE user_id=? AND item_id=?",[json_encode($e,JSON_THROW_ON_ERROR),time(),$uid,$id]);
        });
    }

    /** Only books with an observed baseline at the time of this explicit action are eligible. */
    public function applyConvention(string $uid,int $root,string $token,int $generation): void {
        $p=$this->policy($uid,$root);
        if (!$p['convention'] || $generation!=(int)$p['filing_generation'] || !$this->writable($uid,$p)) throw new \DomainException('Shelf assignment changed');
        $this->rollout->start($uid,$p,$token);
    }

    public function initialBatch(string $uid,int $root,string $action): void {
        if (!in_array($action,['file','catalogue','keep','layout'],true)) throw new \InvalidArgumentException();
        $this->locked("shelf/$root", ILockingProvider::LOCK_EXCLUSIVE, function () use($uid,$root,$action) {
            $p=$this->policy($uid,$root);
            if (!$p['enabled'] || ShelfDirection::flow($p['sync_mode'])==='legacy' || ($action==='catalogue' && !ShelfDirection::publishes($p['sync_mode'])) ||
                ($action==='layout' && ($p['convention'] || $p['sync_layout']==='keep')) || $p['sync_plan']!==null) throw new \DomainException('shelf_changed');
            $end=(int)$this->db->executeQuery('SELECT MAX(item_id) FROM *PREFIX*library_shelf_sync WHERE user_id=? AND root_id=? AND epoch=? AND evidence IS NOT NULL',[$uid,$root,$p['sync_epoch']])->fetchOne();
            if ($end) $this->db->executeStatement('UPDATE *PREFIX*library_roots SET sync_plan=? WHERE user_id=? AND id=?',[json_encode(['action'=>$action,'end'=>$end,'after'=>0,'at'=>microtime(true)],JSON_THROW_ON_ERROR),$uid,$root]);
        });
    }

    private function advanceInitial(string $uid,int $root): void {
        $this->locked("shelf/$root", ILockingProvider::LOCK_EXCLUSIVE,function () use($uid,$root) {
            $p=$this->policy($uid,$root);
            if (!$p['enabled'] || !$p['sync_plan']) return;
            $plan=json_decode($p['sync_plan'],true,16,JSON_THROW_ON_ERROR);
            if ($plan['action']==='layout' && $p['convention']) {
                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET sync_plan=NULL WHERE id=? AND user_id=?',[$root,$uid]);
                return;
            }
            $rows=$this->db->executeQuery('SELECT item_id,evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND root_id=? AND epoch=? AND item_id>? AND item_id<=? ORDER BY item_id LIMIT 64',[$uid,$root,$p['sync_epoch'],$plan['after'],$plan['end']])->fetchAllAssociative();
            foreach ($rows as $row) {
                $id=(int)$row['item_id'];
                $e=json_decode($row['evidence'] ?? '{}',true);
                if (($e['firstSeen'] ?? PHP_INT_MAX)>$plan['at']) continue;
                try {
                if ($plan['action']==='layout') {
                    if (empty($e['custom'])) $this->decide($uid,$root,$id,'','layout','');
                } else foreach ($e['issues'] ?? [] as $field=>$issue) {
                    if ($issue['state']==='initial') $this->decide($uid,$root,$id,$field,$plan['action'],$issue['token']);
                }
                } catch (\OutOfBoundsException|\DomainException) {
                    // A removed book or changed field no longer belongs to this snapshot.
                    continue;
                }
            }
            if ($rows) $plan['after']=(int)end($rows)['item_id'];
            $next=count($rows)===64 && $plan['after']<$plan['end'] ? json_encode($plan,JSON_THROW_ON_ERROR):null;
            $this->db->executeStatement('UPDATE *PREFIX*library_roots SET sync_plan=? WHERE user_id=? AND id=? AND sync_epoch=?',[$next,$uid,$root,$p['sync_epoch']]);
        });
    }

    /** Keyset by indexed shelf/file identity. The cursor and queue rows commit together. */
    public function discover(string $uid,int $root,int $limit=64): int {
        $this->db->beginTransaction();
        try {
            RootLifetimeGuard::lock($this->db,$uid,$root);
            $p=$this->policy($uid,$root);
            $books=[];
            if ($p['enabled'] && (ShelfDirection::flow($p['sync_mode'])!=='legacy' || $p['convention'])) {
                $limit=min(512,max(1,$limit));
                $formats=ShelfDirection::embedded($p['sync_mode']) ? "('epub','pdf','cbz','cbr','rar')" : "('epub','pdf','opf')";
                if (in_array($p['sync_mode'],['books-import','books-two-way'],true)) $formats="('epub','pdf')";
                $books=$this->db->executeQuery("SELECT f.id,i.id AS item FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id WHERE f.user_id=? AND f.root_id=? AND f.id>? ".($p['filing_rule'] ? (ShelfDirection::embedded($p['sync_mode']) ? " AND f.extension<>'opf'" : '') : " AND f.extension IN $formats")." ORDER BY f.id LIMIT $limit",[$uid,$root,(int)$p['sync_cursor']])->fetchAllAssociative();
                if ($books) {
                    $ids=array_map('intval',array_column($books,'item'));
                    $marks=implode(',',array_fill(0,count($ids),'?'));
                    $sql="INSERT INTO *PREFIX*library_shelf_sync (item_id,user_id,root_id,epoch,pending_since) SELECT i.id,i.user_id,?,?,? FROM *PREFIX*library_items i WHERE i.user_id=? AND i.id IN ($marks)";
                    $sql.=$this->db->getDatabaseProvider()==='mysql' ? ' ON DUPLICATE KEY UPDATE item_id=VALUES(item_id)' : ' ON CONFLICT(item_id) DO NOTHING';
                    $this->db->executeStatement($sql,[$root,$p['sync_epoch'],time(),$uid,...$ids]);
                    $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET root_id=?,epoch=?,filing_job=NULL,evidence=NULL,local_only=NULL,pending_since=?,processed_at=NULL,status='pending',due_at=0,last_ok=0,attempts=0,imports=0,writes=0,moves=0,generation=generation+1 WHERE user_id=? AND item_id IN ($marks) AND (root_id<>? OR epoch<>?)",[$root,$p['sync_epoch'],time(),$uid,...$ids,$root,$p['sync_epoch']]);
                }
                if ($books) $this->db->executeStatement('UPDATE *PREFIX*library_roots SET sync_cursor=? WHERE user_id=? AND id=?',[end($books)['id'],$uid,$root]);
            }
            $this->db->commit();
            return count($books);
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function background(int $limit = 24, int $drainSeconds = 0): int {
        $deadline = hrtime(true) + max(0, $drainSeconds) * 1_000_000_000;
        $limit=max(1,min(100,$limit));
        \OCP\Server::get(ShelfMountAccess::class)->probeDue();
        $this->rollout->discover();
        $roots=$this->db->executeQuery("SELECT r.user_id,r.id FROM *PREFIX*library_roots r WHERE r.enabled=TRUE AND (r.sync_mode NOT IN ('legacy','books-legacy') OR r.filing_rule<>0) AND EXISTS (SELECT 1 FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id WHERE f.root_id=r.id AND f.id>r.sync_cursor AND ((r.filing_rule<>0 AND (r.sync_mode NOT IN ('catalogue','export','embedded-import','embedded-two-way','books-legacy','books-import','books-two-way') OR f.extension<>'opf')) OR ".ShelfDirection::MANAGED_SQL.")) ORDER BY r.sync_cursor,r.id LIMIT 8")->fetchAllAssociative();
        $plans=$this->db->executeQuery('SELECT user_id,id FROM *PREFIX*library_roots WHERE enabled=TRUE AND sync_plan IS NOT NULL ORDER BY id LIMIT 8')->fetchAllAssociative();
        foreach ($plans as $plan) $this->advanceInitial($plan['user_id'],(int)$plan['id']);
        foreach ($roots as $r) $this->discover($r['user_id'],(int)$r['id']);
        $queue = new ShelfWorkQueue($this->db);
        $attempted = 0;
        $previousBatch = [];
        do {
            $rows = $queue->due($limit, time());
            $batch = [];
            $before = $attempted;
            foreach ($rows as $row) {
                if ($drainSeconds > 0 && hrtime(true) >= $deadline) return $attempted;
                $id = (int)$row['item_id'];
                $batch[$id] = true;
                // A locked or unchanged row may still be due in the next selection.
                if (isset($previousBatch[$id])) continue;
                $attempted++;
                try {
                    $this->process($row['user_id'], $id);
                } catch (\OCP\Lock\LockedException|\OutOfBoundsException) {
                    continue;
                }
            }
            $previousBatch = $batch;
        } while ($attempted > $before && count($rows) === $limit && hrtime(true) < $deadline);
        return $attempted;
    }

    public function process(string $uid,int $id): void {
        $root=(int)$this->row($uid,$id)['root_id'];
        $this->locked("shelf/$root", ILockingProvider::LOCK_SHARED, fn()=> $this->locked("book/$id", ILockingProvider::LOCK_EXCLUSIVE,function () use ($uid,$id,$root) {
            $row=$this->row($uid,$id);
            $p=$this->policy($uid,$root);
            if (!$p['enabled'] || (ShelfDirection::flow($p['sync_mode'])==='legacy' && !$p['convention']) || (int)$row['root_id']!==$root) return;
            if (ShelfDirection::embedded($p['sync_mode']) && $row['extension']==='opf') {
                $this->db->executeStatement('DELETE FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=? AND generation=?',[$uid,$id,$row['generation']]);
                return;
            }
            $e=json_decode($row['evidence'] ?? '{}',true,64,JSON_THROW_ON_ERROR);
            if ($row['scan_status']==='missing' && ShelfDirection::embedded($p['sync_mode'])) {
                $this->parkMissing($uid,$p,$row,$e);
                return;
            }
            $priorJob=$e['job'] ?? null;
            $ok=(int)$row['last_ok'];
            $attempts=0;
            $effects=['imports'=>0,'writes'=>0,'moves'=>0];
            try {
                unset($e['error'],$e['blockedMount'],$e['otherAttention']);
                if (ShelfDirection::supports($p['sync_mode'],$row['extension'])) {
                    $this->reconcile($uid,$id,$p,$row,$e,$effects);
                } else {
                    $this->source($uid,$p,$row);
                    $item=$this->items->findItem($uid,$id) ?? throw new \OutOfBoundsException();
                    $e['issues']=[];
                    $this->location($uid,$id,$p,$row,$item,$e,$effects,[]);
                    $e['path']=$row['cached_path'];
                }
                $status=empty($e['issues']) && empty($e['error']) ? 'synced':'attention';
                if ($status==='synced') $ok=time();
                $pending=!empty($e['job']) || !empty($e['waitingWrite']);
                $due=$pending ? time()+10 : time()+86400;
                if ($pending && empty($e['error'])) $status='pending';
            } catch (\Throwable $error) {
                if ($error instanceof \OCP\DB\Exception || $error instanceof \Doctrine\DBAL\Exception || $error instanceof \Error) throw $error;
                $e['error']=$this->reason($error);
                $status='attention';
                $due=-1;
            }
            if (!empty($e['blockedMount']) && (!empty($e['error']) || array_filter($e['issues'] ?? [],
                static fn(array $issue): bool => $issue['state']!=='mount_read_only'))) $e['otherAttention']=true;
            $cause = ShelfAttention::retryReason($e);
            if ($status === 'attention' && $cause !== null) {
                $sameAttempt = (int)$row['due_at'] !== 0 && ($e['retryCause'] ?? null) === $cause;
                $attempts = $sameAttempt ? min(6,(int)$row['attempts']+1) : 1;
                $due = ShelfAttention::nextAttempt($attempts,time());
                $e['retryCause'] = $cause;
                $e['retryExhausted'] = $due < 0;
            } else {
                unset($e['retryCause'],$e['retryExhausted']);
                if ($status === 'attention') $due = !empty($e['blockedMount']) ? time()+300 : -1;
            }
            $filingUpdate='';
            $filingArgs=[];
            if ($p['convention'] && $row['filing_run'] && in_array($row['filing_state'],['pending','attention'],true)) {
                // A new rollout may start after a verified move but before its acknowledgement.
                $job=$e['job'] ?? null;
                if ($job !== null && $job === $priorJob) $job=$row['filing_job'];
                $moved=$effects['moves'] && $priorJob === $row['filing_job'];
                $outcome=($e['custom'] ?? false) ? 'custom' : ($moved ? 'moved' : ($status==='attention' ? 'attention' : ($e['layoutOutcome'] ?? 'pending')));
                $filingUpdate='filing_state=CASE WHEN filing_run=? THEN ? ELSE filing_state END,
                    filing_job=CASE WHEN filing_run=? THEN ? ELSE filing_job END,';
                $filingArgs=[$row['filing_run'],$outcome,$row['filing_run'],$job];
            }
            // Commit the receipt link with the evidence. Preserve scans and edits acknowledged during this pass.
            $this->db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET '.$filingUpdate.'filing_dirty='.(($status === 'attention' && !empty($e['error'])) ? 'filing_dirty' : 'CASE WHEN generation=? THEN 0 ELSE filing_dirty END').',processed_at=?,pending_since=CASE WHEN generation=? AND ?=\'synced\' THEN NULL ELSE pending_since END,evidence=?,status=CASE WHEN generation=? THEN ? ELSE \'pending\' END,attention_group=CASE WHEN generation=? THEN ? ELSE \'\' END,due_at=CASE WHEN generation=? THEN ? ELSE 0 END,last_ok=?,attempts=?,imports=imports+?,writes=writes+?,moves=moves+? WHERE user_id=? AND item_id=? AND root_id=? AND epoch=?',
                [...$filingArgs,...(($status === 'attention' && !empty($e['error'])) ? [] : [$row['generation']]),time(),$row['generation'],$status,json_encode($e,JSON_THROW_ON_ERROR),$row['generation'],$status,$row['generation'],ShelfAttention::group($e),$row['generation'],$due,$ok,$attempts,...array_values($effects),$uid,$id,$root,$row['epoch']]);
        }));
    }

    private function writableFields(string $mode,string $extension): array {
        if (!ShelfDirection::embedded($mode)) return ShelfFieldMerge::FIELDS;
        return array_intersect(ShelfFieldMerge::FIELDS,\OCA\Library\WriteBack\EmbeddedMetadataFields::supported($extension,ShelfFieldMerge::FIELDS));
    }

    /** Keep the baseline and any recovery intent until discovery can establish an identity again. */
    private function parkMissing(string $uid,array $policy,array $row,array $e): void {
        $locate=false;
        if ($row['scan_error']===ShelfRelink::MISSING_AFTER_DISCOVERY) {
            $locate=!empty($e['intent']) || !empty($e['job']) || !empty($e['waitingWrite']);
            if (!$locate && ShelfDirection::publishes($policy['sync_mode'])) {
                $item=ShelfFieldMerge::catalogue($this->items->findItem($uid,(int)$row['item_id']) ?? throw new \OutOfBoundsException());
                $local=json_decode($row['local_only'] ?: '{}',true);
                $observed=isset($e['cutover']) ? $this->embeddedObservations($e['cutover'],(int)$row['file_id']) : $e;
                foreach ($this->writableFields($policy['sync_mode'],$row['extension']) as $field) {
                    $value=ShelfFieldMerge::values($field,$item[$field] ?? null);
                    if (isset($local[$field]) && ShelfFieldMerge::sameValues($field,$local[$field],$value)) continue;
                    $base=$observed['base'][$field] ?? null;
                    if (!$base && isset($local['firstEdit'][$field])) { $locate=true; break; }
                    if (!$base) continue;
                    if (!ShelfFieldMerge::sameValues($field,$base['catalogue'],$value) || ($observed['decisions'][$field][0] ?? '')==='catalogue'
                        || isset($observed['issues'][$field]) && !in_array($observed['issues'][$field]['state'],['initial','conflict'],true)) {
                        $locate=true;
                        break;
                    }
                }
            }
        }
        unset($e['error'],$e['retryCause'],$e['retryExhausted'],$e['blockedMount'],$e['otherAttention']);
        if ($locate) $e['error']=!empty($e['intent']) || !empty($e['job']) ? 'recovery_required' : 'locate_source';
        $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET evidence=?,status=?,processed_at=?,pending_since=CASE WHEN ?='missing' THEN NULL ELSE pending_since END,attention_group='blocked',due_at=-1,attempts=0
            WHERE user_id=? AND item_id=? AND generation=? AND root_id=? AND epoch=?",
            [json_encode($e,JSON_THROW_ON_ERROR),$locate ? 'attention' : 'missing',time(),$locate ? 'attention' : 'missing',$uid,$row['item_id'],$row['generation'],$row['root_id'],$row['epoch']]);
    }

    private function reason(\Throwable $error): string {
        if ($error instanceof \OCP\Lock\LockedException) return 'busy';
        if ($error instanceof \OCP\Files\NotFoundException) return 'source_unavailable';
        if ($error instanceof \OCP\Files\StorageNotAvailableException || $error instanceof \OCP\Files\ConnectionLostException) return 'storage_unavailable';
        if ($error instanceof \OCP\Files\NotPermittedException) return 'read_only';
        return preg_match('/^[a-z_]{2,64}$/D',$error->getMessage()) ? $error->getMessage() : 'source_or_operation_unavailable';
    }

    private function source(string $uid,array $p,array $row): File {
        $home=$this->files->getUserFolder($uid);
        $path='/'.trim($row['cached_path'],'/');
        $prefix='/'.trim($p['path'],'/');
        foreach ($this->roots->listEnabledRoots($uid) as $candidate) {
            $nested=rtrim($candidate['path'],'/');
            if (strlen($nested)>strlen(rtrim($prefix,'/')) && str_starts_with($path,$nested.'/')) throw new \DomainException('outside_shelf');
        }
        if ($prefix!=='/' && !str_starts_with($path,$prefix.'/')) throw new \DomainException('outside_shelf');
        if (!$this->storageAvailable($home->getPath().$path)) throw new \DomainException('storage_unavailable');
        $node=$home->get(ltrim($path,'/'));
        if (!$node instanceof File || $node->getPath()!==$home->getPath().$path || !$node->isReadable() || (int)$node->getId()!==(int)$row['file_id']) throw new \DomainException('source_identity_changed');
        return $node;
    }

    /** Carry only observations attributable to the publication identified by the old Files row. */
    private function embeddedObservations(array $prior,int $fileId): array {
        if ((int)($prior['fileId'] ?? 0)!==$fileId || empty($prior['storage'])) return [];
        $e=array_intersect_key($prior,array_flip(['lastWrite','contentSha256','digestEtag','digestLocalRevision']));
        foreach ($prior['base'] ?? [] as $field=>$pair) {
            if (isset($prior['issues'][$field]) || !in_array($pair['state'] ?? '', ['agree','keep','external'],true)) continue;
            if (empty($prior['embeddedBaseline']) && empty($pair['pairedWith']) && !array_key_exists('embedded',$pair)) continue;
            $e['base'][$field]=['catalogue'=>$pair['catalogue'],'file'=>$pair['embedded'] ?? $pair['file'],'state'=>$pair['state']];
        }
        return $e;
    }

    private function reconcile(string $uid,int $id,array $p,array $row,array &$e,array &$effects): void {
        $node=$this->source($uid,$p,$row);
        if (isset($e['cutover'])) {
            $prior=$e['cutover'];
            $e=($prior['storage'] ?? null)===hash('sha256',$node->getStorage()->getId())
                ? $this->embeddedObservations($prior,(int)$node->getId()) : [];
        }
        $root=(int)$p['id'];
        $embeddedOnly=ShelfDirection::embedded($p['sync_mode']);
        $flow=ShelfDirection::flow($p['sync_mode']);
        $revision=$this->metadata->metadataInputFingerprint($node,$root,embeddedOnly:$embeddedOnly);
        if (!$revision) throw new \DomainException('source_unavailable');
        $item=$this->items->findItem($uid,$id) ?? throw new \OutOfBoundsException();
        // Re-open the immutable plan after an interrupted write. The writer verifies every destination
        // hash and recognises already-applied receipts before touching another source byte.
        if (isset($e['intent'])) {
            $intent=$e['intent'];
            try {
                if (!ShelfDirection::publishes($p['sync_mode']) || $intent['plan']['revision']!==$item['metadataRevision']) throw new \DomainException('metadata_changed');
                $this->completeWrite($uid,$id,$row,$e);
            } catch (\DomainException $error) {
                if (!in_array($error->getMessage(),['source_changed','metadata_changed','content_changed','review_changed'],true)) throw $error;
                if ($this->documents->hasWritten($uid,$intent['run'],$id,$intent['plan'])) {
                    $this->documents->verifyInstalled($uid,$intent['run'],$id,$intent['plan']);
                    $this->acknowledgeWrite($uid,$id,$row,$e);
                } else {
                    unset($e['intent']);
                    $this->checkpoint($uid,$id,$row,$e);
                }
            }
            $node=$this->source($uid,$p,$row);
            $revision=$this->metadata->metadataInputFingerprint($node,$root,embeddedOnly:$embeddedOnly);
            if (!$revision) throw new \DomainException('source_unavailable');
        }
        $item=ShelfFieldMerge::catalogue($item);
        $pdf=strtolower(pathinfo($node->getName(),PATHINFO_EXTENSION))==='pdf';
        $meta=$pdf ? \OCA\Library\Metadata\DocumentReader::pdf($node,true) : $this->metadata->extract($node);
        if (!$meta || isset($meta['error']) || (!$pdf && $this->metadata->getLastError()!==null)) throw new \DomainException('metadata_unreadable');
        $side=$embeddedOnly ? null : $this->metadata->findOpfSidecar($node);
        $other=null;
        if ($side && $side->getId()!==$node->getId()) {
            if ($side->getSize()>2097152) throw new \DomainException('unsupported_sidecar');
            $other=(new \OCA\Library\Metadata\OpfEpubMetadataExtractor())->parseOpfMetadata($side->getContent(),'sidecar-opf');
            if (!$other) throw new \DomainException('sidecar_unreadable');
        }
        $this->checkRevision($uid,$p,$row,$revision);
        $e['firstSeen'] ??= microtime(true);
        $issues=[]; $imports=[]; $writes=[];
        $layoutFields=$this->layoutFields($uid,$p,$row);
        $previous=$e['base'] ?? [];
        $localOnly=json_decode($row['local_only'] ?? '{}',true);
        $catalogueWins=$flow==='two-way' && $p['conflict_policy']==='catalogue';
        $writableFields=$this->writableFields($p['sync_mode'],$row['extension']);
        foreach (ShelfFieldMerge::FIELDS as $field) {
            $c=ShelfFieldMerge::values($field,$item[$field] ?? null);
            $f=ShelfFieldMerge::values($field,$meta[$field] ?? null);
            $s=$other===null ? [] : ShelfFieldMerge::values($field,$other[$field] ?? null);
            $embedded=$f;
            $separate=$other!==null && !ShelfFieldMerge::sameValues($field,$s,$embedded);
            $divergent=$other!==null && $s && $f && !ShelfFieldMerge::sameValues($field,$s,$f);
            if ($s) $f=$s;
            $variants=$divergent ? ['embedded'=>ShelfFieldMerge::values($field,$meta[$field])] : [];
            $variants+=$meta['_ambiguous'][$field] ?? [];
            if (isset($other['_ambiguous'][$field])) $variants['sidecarVariants']=$other['_ambiguous'][$field];
            $stamp=$embeddedOnly ? ['sourceRevision'=>$revision,'catalogueRevision'=>$item['metadataRevision']] : [];
            $token=$this->fieldToken($row,$field,$c,$f,$variants+$stamp);
            [$choice,$expected]=$e['decisions'][$field] ?? [null,null];
            $choice=$expected===$token ? $choice : null;
            // The last observed conflicting pair can be newer than the last successful sync.
            $observed = $previous[$field] ?? null;
            $review = $e['issues'][$field] ?? null;
            if (isset($review['catalogue'], $review['file']) && in_array($review['state'], ['initial','conflict'], true)) {
                $observed = $review;
            }
            $action=ShelfFieldMerge::decide($field,$observed,$c,$f,$flow,$choice);
            if ($embeddedOnly && $choice===null && $flow!=='catalogue' && $action!=='agree' &&
                ($observed===null || (($observed['state'] ?? '')==='initial' && ShelfFieldMerge::sameValues($field,$observed['catalogue'],$c)
                    && ShelfFieldMerge::sameValues($field,$observed['file'],$f)))) $action='initial';
            if ($choice === null && (!$embeddedOnly || ($flow!=='catalogue' && $action==='initial')) && (in_array($action, ['initial','conflict'], true) || ($action === 'import' && $c === []))) {
                $editOrder ??= \OCP\Server::get(ChangeHistoryService::class)->shelfEdits($uid, $id, (int)$node->getId(), (int)$row['epoch']);
                $edit = $editOrder[$field] ?? null;
                if ($edit && ShelfFieldMerge::sameValues($field, ShelfFieldMerge::values($field, $edit['value']), $c)) {
                    if ($edit['revision'] === $revision) {
                        $action = ShelfDirection::publishes($p['sync_mode']) ? 'write' : 'keep';
                    } elseif (!$embeddedOnly && $observed && $edit['revision'] === ($e['revision'] ?? null)
                        && $f !== [] && !ShelfFieldMerge::sameValues($field, $observed['file'], $f)) {
                        $action = 'import';
                    }
                }
            }
            $requested=false;
            if ($divergent || ($catalogueWins && $separate)) {
                $requested = $choice === 'catalogue' && ($e['decisions'][$field][2] ?? null) === $revision;
                if ($choice === null && $p['sync_mode'] === 'two-way') {
                    $editOrder ??= \OCP\Server::get(ChangeHistoryService::class)->shelfEdits($uid, $id, (int)$node->getId(), (int)$row['epoch']);
                    $edit = $editOrder[$field] ?? null;
                    $requested = !empty($edit['writeRequested']) && $edit['revision'] === $revision
                        && ShelfFieldMerge::sameValues($field, ShelfFieldMerge::values($field,$edit['value']), $c);
                }
                if ($requested && $p['sync_mode'] === 'two-way') $action='write';
                elseif ($choice === 'keep') $action='keep';
                elseif ($action !== 'keep') $action='sidecar_disagrees';
            }
            if ($choice===null && $separate && ($observed['state'] ?? '')==='keep'
                && ShelfFieldMerge::sameValues($field,$observed['catalogue'],$c)
                && ShelfFieldMerge::sameValues($field,$observed['file'],$f)
                && (!isset($observed['embedded']) || ShelfFieldMerge::sameValues($field,$observed['embedded'],$embedded))) $action='keep';
            $importSource=$s ? $other : $meta;
            $repairAfterImport=false;
            if ($catalogueWins && $choice===null && $action!=='keep' && (!$embeddedOnly || $action!=='initial')) {
                if ($separate) {
                    // After a verified agreement, an edit to just one representation has a known source.
                    $base=$previous[$field] ?? [];
                    $knownAgreement=($base['pairedWith'] ?? null)===$side->getId() && ($base['state'] ?? '')==='agree'
                        && ShelfFieldMerge::sameValues($field,$base['catalogue'],$c);
                    $primaryMatches=ShelfFieldMerge::sameValues($field,$embedded,$c);
                    $sideMatches=ShelfFieldMerge::sameValues($field,$s,$c);
                    if ($knownAgreement && $primaryMatches!==$sideMatches && empty($requested)) {
                        $importSource=$primaryMatches ? $other : $meta;
                        $repairAfterImport=true;
                        $action='import';
                    } else {
                        $action='write';
                    }
                } elseif ($action==='conflict' && ($observed['state'] ?? '')==='agree'
                    && ShelfFieldMerge::sameValues($field,$observed['catalogue'],$c)
                    && !ShelfFieldMerge::sameValues($field,$observed['file'],$f)) {
                    $action='import';
                } elseif (in_array($action,['initial','conflict','sidecar_disagrees'],true) || ($action==='import' && $c===[] && ($observed===null || (($observed['state'] ?? '')==='initial' && ShelfFieldMerge::sameValues($field,$observed['file'],$f))))) {
                    $action='write';
                }
            }
            if ($p['sync_mode']==='export' && $choice===null && $action==='conflict' && $p['conflict_policy']==='catalogue') $action='write';
            $pdfSources=$meta['_ambiguous'][$field] ?? [];
            $exportPdfField=$pdf && $flow==='export' && in_array($field,['authors','title','publisher'],true);
            if ($exportPdfField && $choice===null && ($pdfSources || $action==='agree')) {
                // A scan can report agreement with just one representation. Select only a field
                // with a catalogue edit, including an edit made before its first baseline.
                $changed=$observed!==null && !ShelfFieldMerge::sameValues($field,$observed['catalogue'],$c);
                if (!$changed && ($pdfSources || isset($localOnly['firstEdit'][$field]))) {
                    $editOrder ??= \OCP\Server::get(ChangeHistoryService::class)->shelfEdits($uid,$id,(int)$node->getId(),(int)$row['epoch']);
                    $edit=$editOrder[$field] ?? null;
                    $changed=$edit && $edit['revision']===$revision && ShelfFieldMerge::sameValues($field,ShelfFieldMerge::values($field,$edit['value']),$c);
                }
                if ($changed) $action='write';
            }
            if ($choice === null && $action !== 'agree' && isset($localOnly[$field]) && ShelfFieldMerge::sameValues($field, $localOnly[$field], $c)) {
                $action = 'keep';
            }
            if (((!$exportPdfField && $pdfSources) || isset($other['_ambiguous'][$field])) && !in_array($action,['keep','external'],true)) $action=$pdf && !isset($other['_ambiguous'][$field]) ? 'pdf_sources_disagree' : 'source_values_disagree';
            $importValues=ShelfFieldMerge::values($field,$importSource[$field] ?? null);
            if ($action==='import' && $importValues===[] && $field==='title') $action='required_title';
            if ($action==='write' && $field==='authors' && !ShelfFieldMerge::sameValues('authors',$c,array_column($item['canonicalAuthors'] ?? [],'name'))) $action='credit_identity_changed';
            $canWrite=in_array($field,$writableFields,true);
            if (!$canWrite && ($action==='write' || ($action==='initial' && ($flow==='export' || $f===[]))
                || ($flow==='export' && $action==='conflict'))) $action='keep';
            $pair=['catalogue'=>$c,'file'=>$f,'state'=>$action];
            if (in_array($action,['agree','keep','external'],true)) {
                if ($action==='agree' && isset($previous[$field]) && !ShelfFieldMerge::sameValues($field,$previous[$field]['catalogue'],$c) && in_array($field,$layoutFields,true)) $e['filingNeeded']=true;
                if ($action==='agree' && $other!==null && !$separate) $pair['pairedWith']=$side->getId();
                if ($action==='keep' && $separate) $pair['embedded']=$embedded;
                $e['base'][$field]=$pair;
                unset($e['decisions'][$field]);
            } elseif ($action==='import') {
                $imports[$field]=match($field) {
                    'identifiers'=>$importSource[$field] ?? [],
                    'authors','subjects','classifications','genres'=>$importValues,
                    'language'=>implode('; ',$importValues),
                    default=>$importValues[0] ?? '',
                };
                if ($repairAfterImport) $writes[$field]=['catalogue'=>$importValues,'file'=>$s,'embedded'=>$embedded,'state'=>'write'];
            } elseif ($action==='write') {
                $writes[$field]=$divergent || ($catalogueWins && $separate)
                    ? ['catalogue'=>$c,'file'=>$s,'embedded'=>$embedded,'state'=>'write'] : $pair;
                if ($exportPdfField && $pdfSources) $writes[$field]['pdfSources']=$pdfSources;
            }
            else {
                $e['base'][$field] ??= $pair;
                $issues[$field]=$pair+['token'=>$token];
                if (!$canWrite) $issues[$field]['writable']=false;
                if ($divergent) $issues[$field]['embedded']=ShelfFieldMerge::values($field,$meta[$field]);
                if (isset($meta['_ambiguous'][$field])) $issues[$field]+=$meta['_ambiguous'][$field];
                if (isset($other['_ambiguous'][$field])) $issues[$field]['sidecar']=$other['_ambiguous'][$field]['embedded'] ?? [];
            }
        }
        $e['issues']=$issues;
        if ($imports) {
            $this->checkRevision($uid,$p,$row,$revision);
            $beforeImport=$e;
            $this->db->beginTransaction();
            try {
                $links=$this->importLinks($uid,$id,$item,$imports);
                $fields=$imports;
                if (isset($fields['genres'])) {
                    $fields['genre']=$fields['genres'][0] ?? '';
                    unset($fields['genres']);
                }
                $item=$this->items->updateItem($uid,$id,$fields,$item['metadataRevision'],$links,null,'scan') ?? throw new \DomainException('metadata_changed');
                if (array_intersect(['series','seriesNumber'],array_keys($imports))) {
                    if ($links!==null && $links['series']!==null) {
                        $this->db->executeStatement('UPDATE *PREFIX*library_item_series SET source_name=?,source_number=? WHERE user_id=? AND item_id=? AND slot=0 AND series_id=?',
                            [(string)($item['series'] ?? ''),$item['seriesNumber'] ?? null,$uid,$id,$links['series']]);
                    }
                    \OCP\Server::get(SeriesStorageService::class)->synchronize($uid,$id);
                    $item=$this->items->findItem($uid,$id);
                }
                $item=ShelfFieldMerge::catalogue($item);
                foreach ($imports as $field=>$_) {
                    $v=ShelfFieldMerge::values($field,$item[$field] ?? null);
                    $e['base'][$field]=['catalogue'=>$v,'file'=>ShelfFieldMerge::values($field,$other[$field] ?? $meta[$field] ?? null),'state'=>'agree'];
                    if ($other!==null && !isset($writes[$field]) && ShelfFieldMerge::sameValues($field,$v,ShelfFieldMerge::values($field,$meta[$field] ?? null))
                        && ShelfFieldMerge::sameValues($field,$v,ShelfFieldMerge::values($field,$other[$field] ?? null))) $e['base'][$field]['pairedWith']=$side->getId();
                    unset($e['decisions'][$field]);
                }
                if (array_intersect($layoutFields,array_keys($imports))) $e['filingNeeded']=true;
                $this->checkpoint($uid,$id,$row,$e,0,1);
                $this->db->commit();
            } catch (\Throwable $err) { $this->db->rollBack(); $e=$beforeImport; throw $err; }
        }
        $completed = [];
        if ($writes && !$node->isUpdateable()) {
            $mount=\OCP\Server::get(ShelfMountAccess::class)->blocked($uid,$p['path'],$node);
            if ($mount!==null) $e['blockedMount']=$mount;
            foreach ($writes as $field=>$pair) {
                $e['issues'][$field]=array_replace($pair,['state'=>$mount===null ? 'read_only':'mount_read_only',
                    'token'=>$this->fieldToken($row,$field,$pair['catalogue'],$pair['file'],$embeddedOnly ? ['sourceRevision'=>$revision,'catalogueRevision'=>$item['metadataRevision']] : [])]);
            }
            $writes=[];
        }
        $groups = $writes ? [$writes] : [];
        while ($groups) {
            $group = array_pop($groups);
            $fields = array_keys($group);
            try {
                $this->checkRevision($uid,$p,$row,$revision);
                $oldSubjects = $previous['subjects']['catalogue'] ?? [];
                $plan = $this->documents->inspect($uid,$id,$fields,managed:true,removedSubjects:$oldSubjects,embeddedOnly:$embeddedOnly,operation:\OCA\Library\WriteBack\FileWriteOperation::UpdateRar);
                if (($plan['status'] ?? '')==='unsupported') throw new \DomainException('unrepresentable_field');
                if ($plan['revision'] !== $item['metadataRevision']) throw new \DomainException('metadata_changed');
                $entries = [];
                foreach ($group as $field => $pair) {
                    $fileValue = $this->verifyPlannedField($node,$side,$plan,$field,$pair,$oldSubjects);
                    $entries[$field] = ['value'=>$pair['catalogue'],'fileValue'=>$fileValue];
                }
                $this->checkRevision($uid,$p,$row,$revision);
            } catch (\DomainException|\InvalidArgumentException|\LengthException|\OCP\Files\NotPermittedException $error) {
                $reason = $this->reason($error);
                // Split only an uninstalled plan. An interrupted replacement must keep its original receipt.
                if (count($group)>1 && !in_array($reason,['metadata_changed','source_changed','source_identity_changed','read_only',
                    'source_unavailable','storage_unavailable','insufficient_space','file_limit','protected_pdf','protected_epub'],true)) {
                    $parts = array_chunk($group,(int)ceil(count($group)/2),true);
                    array_push($groups,...array_reverse($parts));
                    continue;
                }
                foreach ($group as $field => $pair) {
                    $e['issues'][$field] = array_replace($pair,['state'=>$reason,'token'=>$this->fieldToken($row,$field,$pair['catalogue'],$pair['file'],$embeddedOnly ? ['sourceRevision'=>$revision,'catalogueRevision'=>$item['metadataRevision']] : [])]);
                }
                continue;
            }
            $run = substr(hash('sha256',json_encode([$uid,$id,$p['sync_epoch'],$revision,$group],JSON_THROW_ON_ERROR)),0,32);
            $e['intent'] = ['fields'=>$entries,'plan'=>$plan,'run'=>$run,'affectsLayout'=>(bool)array_intersect($fields,$layoutFields)];
            $this->checkpoint($uid,$id,$row,$e);
            $this->completeWrite($uid,$id,$row,$e);
            $revision = $this->metadata->metadataInputFingerprint($this->source($uid,$p,$row),$root,embeddedOnly:$embeddedOnly);
            if (!$revision) throw new \DomainException('source_unavailable');
            array_push($completed,...$fields);
        }
        // A metadata write can replace the source. Its previous Files node still describes the old size and ETag.
        if ($completed) $node=$this->source($uid,$p,$row);
        if ($node->getSize()<=FileSyncDocuments::PDF_LIMIT && ($revision!==($e['revision'] ?? null) || empty($e['contentSha256'])
            || ($e['digestLocalRevision'] ?? null)!==$row['local_revision'])) {
            $digest=ShelfRelink::digest($node);
            $this->checkRevision($uid,$p,$row,$revision);
            $e['contentSha256']=$digest;
            $e['digestEtag']=$node->getEtag();
            $e['digestLocalRevision']=$row['local_revision'];
        }
        $this->location($uid,$id,$p,$row,$item,$e,$effects,array_merge(array_keys($imports),$completed));
        $e['revision']=$revision;
        $e['checkedAt']=time();
        $e['embeddedBaseline'] = $other === null;
        $e['storage']=hash('sha256',$node->getStorage()->getId());
        $e['fileId']=(int)$row['file_id'];
        $e['path']=$row['cached_path'];
    }

    private function importLinks(string $uid,int $id,array $item,array $imports): ?array {
        if (!array_intersect(['genres','series','seriesNumber'],array_keys($imports))) return null;
        ItemWriteLock::lock($this->db,$uid,$id);
        $authors=array_column($item['canonicalAuthors'] ?? [],'id');
        $series=$item['canonicalSeries'][0] ?? [];
        $genres=array_column($item['canonicalGenres'] ?? [],'id');
        $links=['authors'=>$authors,'beforeAuthors'=>$authors,'series'=>$series['id'] ?? null,'beforeSeries'=>$series['id'] ?? null,
            'part'=>(string)($series['part'] ?? ''),'beforePart'=>(string)($series['part'] ?? ''),'beforeGenres'=>$genres,'genres'=>$genres];
        if (isset($imports['genres'])) {
            $links['genres']=[];
            $service=\OCP\Server::get(GenreService::class);
            foreach ($imports['genres'] as $name) $links['genres'][]=(int)$service->create($uid,$name)['id'];
            $links['genres']=array_values(array_unique($links['genres']));
        }
        if (array_key_exists('series',$imports) || array_key_exists('seriesNumber',$imports)) {
            // Pending scanner assignments are built by the series indexer from the scalar fields.
            if ($item['seriesSyncStatus']===SeriesStorageService::SYNCED) {
                $name=$imports['series'] ?? $item['series'] ?? '';
                $links['series']=$name==='' ? null : \OCP\Server::get(SeriesStorageService::class)->resolveReviewedName($uid,$name);
                $links['part']=$links['series']===null ? '' : (string)($imports['seriesNumber'] ?? $item['seriesNumber'] ?? '');
            } elseif (!isset($imports['genres'])) return null;
        }
        return $links;
    }

    private function checkpoint(string $uid,int $id,array $row,array $e,int $writes=0,int $imports=0): int {
        return $this->db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=?,writes=writes+?,imports=imports+? WHERE user_id=? AND item_id=? AND root_id=? AND epoch=?',
            [json_encode($e,JSON_THROW_ON_ERROR),$writes,$imports,$uid,$id,$row['root_id'],$row['epoch']]);
    }

    private function subjectDifference(array $values, array $removed): array {
        $keys = array_flip(array_map(\OCA\Library\Metadata\UnicodeText::nfc(...), $removed));
        return array_values(array_filter($values, static fn(string $value): bool =>
            !isset($keys[\OCA\Library\Metadata\UnicodeText::nfc($value)])));
    }

    private function verifyPlannedField(File $node, ?File $side, array $plan, string $field, array $pair, array $oldSubjects): array {
        $fileValue = $pair['catalogue'];
        foreach ($plan['destinations'] as $destination) {
            $primary = $destination['fileId'] === $node->getId();
            $expected = $primary ? $node : $side;
            if (!$expected || $destination['fileId'] !== $expected->getId() || $destination['path'] !== $expected->getPath()) {
                throw new \DomainException('source_identity_changed');
            }
            $review = $destination['review'];
            if (!array_key_exists($field,$review['after'])) throw new \DomainException('unrepresentable_field');
            $before = ShelfFieldMerge::values($field,$review['before'][$field] ?? null);
            $after = ShelfFieldMerge::values($field,$review['after'][$field]);
            $expectedAfter = $pair['catalogue'];
            if ($field === 'subjects') {
                $before = $this->subjectDifference($before,$review['before']['inheritedSubjects'] ?? []);
                $after = $this->subjectDifference($after,$review['after']['inheritedSubjects'] ?? []);
                if ($plan['subjectPolicy']['parents'] || !empty($review['before']['inheritedSubjects'])) {
                    $expectedAfter = ShelfFieldMerge::values('subjects',array_merge($pair['catalogue'],$this->subjectDifference($before,$oldSubjects)));
                }
                if ($primary || $after) $fileValue = $after;
            }
            $observed = $primary ? ($pair['embedded'] ?? $pair['file']) : $pair['file'];
            // An export PDF review may display the stale Info value or the stale XMP value.
            $observedAlternative=false;
            foreach ($pair['pdfSources'] ?? [] as $sourceValues) {
                if (ShelfFieldMerge::sameValues($field,[implode('; ',$before)],$sourceValues)) {
                    $observedAlternative=true;
                    break;
                }
            }
            if ((!$observedAlternative && ($before !== [] || isset($pair['embedded'])) && !ShelfFieldMerge::sameValues($field,$before,$observed)) ||
                !ShelfFieldMerge::sameValues($field,$after,$expectedAfter)) throw new \DomainException('unrepresentable_field');
        }
        return $fileValue;
    }

    private function completeWrite(string $uid,int $id,array $row,array &$e): void {
        $intent=$e['intent'];
        $verified=[];
        $this->documents->execute($uid,$intent['run'],$id,$intent['plan'],false,$destination,$verified);
        $e['intent']['plan']['verifiedFiles']=$verified;
        $this->acknowledgeWrite($uid,$id,$row,$e);
    }

    private function acknowledgeWrite(string $uid,int $id,array $row,array &$e): void {
        $intent=$e['intent'];
        // Earlier releases checkpointed one field and may already have installed its destination.
        $fields = $intent['fields'] ?? [$intent['field']=>$intent];
        foreach ($fields as $field => $entry) {
            $fileValue=$entry['fileValue'] ?? $entry['value'];
            $e['base'][$field]=['catalogue'=>$entry['value'],'file'=>$fileValue,'state'=>ShelfFieldMerge::sameValues($field,$fileValue,$entry['value']) ? 'agree' : 'keep'];
            if ($intent['affectsLayout'] ?? in_array($field,['title','authors','publicationDate'],true)) $e['filingNeeded']=true;
            if (count($intent['plan']['destinations'])===2 && isset($intent['plan']['destinations']['opf']) && $e['base'][$field]['state']==='agree') {
                $e['base'][$field]['pairedWith']=$intent['plan']['destinations']['opf']['fileId'];
            }
            unset($e['decisions'][$field],$e['issues'][$field]);
        }
        foreach ($intent['plan']['destinations'] as $format=>$part) {
            if ((int)$part['fileId']!==(int)$row['file_id'] || $part['review']['before']===$part['review']['after']) continue;
            $written=[];
            foreach ($fields as $field=>$entry) {
                if (($part['review']['before'][$field] ?? null)!==($part['review']['after'][$field] ?? null)) $written[$field]=true;
            }
            if ($written) $e['lastWrite']=['at'=>time(),'format'=>$format,'revision'=>$intent['plan']['revision'],'fields'=>$written];
        }
        $settled=$e;
        unset($settled['intent']);
        $this->db->beginTransaction();
        try {
            if (!$this->checkpoint($uid,$id,$row,$settled,1)) throw new \DomainException('review_changed');
            $release=$this->documents->acknowledgeRecovery($uid,$intent['run'],$id,$intent['plan']);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        $e=$settled;
        if ($release) $this->documents->releaseAcknowledged($uid,$release);
    }

    private function fieldToken(array $row,string $field,array $catalogue,array $file,array $embedded=[]): string {
        return hash('sha256',json_encode([$row['item_id'],$row['file_id'],$row['epoch'],$field,$catalogue,$file,$embedded],JSON_THROW_ON_ERROR));
    }

    private function checkRevision(string $uid,array $p,array $row,string $expected): void {
        if ($this->metadata->metadataInputFingerprint($this->source($uid,$p,$row),(int)$p['id'],embeddedOnly:ShelfDirection::embedded($p['sync_mode']))!==$expected) throw new \DomainException('source_changed');
    }

    private function layoutFields(string $uid,array $p,array $row): array {
        if ($rule=$p['convention']) {
            $map=['author'=>'authors','author_sort'=>'authors','author_surname_initial'=>'authors','author_last_initial'=>'authors','author_given_family'=>'authors','year'=>'publicationDate','subject'=>'subjects','genre'=>'genres','dewey'=>'classifications','lcc'=>'classifications','series_number'=>'seriesNumber'];
            return array_map(static fn($tag)=>$map[$tag] ?? $tag,FilingConvention::tags($rule['definition']));
        }
        return $p['sync_layout']==='current-shelf' ? $this->filenames->dependencies($uid,(int)$p['id'],dirname($row['cached_path'])) : ['title','authors','publicationDate'];
    }

    private function location(string $uid,int $id,array $p,array $row,array $item,array &$e,array &$effects,array $changed): void {
        $path=$row['cached_path'];
        $explicit=!empty($e['explicitLayout']);
        $e['layoutOutcome']='pending';
        if ($rule=$p['convention']) {
            $tags=array_flip(FilingConvention::tags($rule['definition']));
            $values=array_intersect_key($this->transfer->conventionValues($uid,$item,$rule['definition']),$tags);
            $fingerprint=hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
            $same=($e['ruleGeneration'] ?? null)===(int)$p['filing_generation'];
            if (!$same) {
                $e['filingNeeded']=false;
                unset($e['failedJob']);
            }
            if (($same && $fingerprint!==($e['filingValues'] ?? null)) || (!$same && (int)$row['source_row']>(int)$p['filing_cutoff']) ||
                (int)$row['filing_dirty']===(int)$p['filing_generation']) $e['filingNeeded']=true;
            if (!empty($e['explicitLayout'])) { $e['filingNeeded']=true; unset($e['explicitLayout']); }
            $e['ruleGeneration']=(int)$p['filing_generation'];
            $e['filingValues']=$fingerprint;
            $p['sync_layout']='convention';
        }
        if (!empty($e['job'])) {
            $job=$this->filing->show($uid,$e['job']);
            $result=$job['rows'][0] ?? [];
            if (isset($e['path']) && $e['path']!==$path && $path!==($result['target'] ?? null)) $e['custom']=true;
            if (($result['status'] ?? '')==='moved') { $effects['moves']++; $e['path']=$result['target']; unset($e['job']); }
            elseif (($result['status'] ?? '')==='already') { $e['layoutOutcome']='already'; unset($e['job']); }
            elseif (in_array($result['status'] ?? '', ['attention','cleanup','blocked','failed','skipped','conflict','collision','excluded'],true)) { $e['error']='filing_blocked'; $e['filingReason']=$result['error'] ?? null; $e['failedJob']=$e['job']; unset($e['job']); }
            else return;
        }
        if (isset($e['path']) && $e['path']!==$path) $e['custom']=true;
        if (!empty($e['failedJob'])) $e['error']='filing_blocked';
        $layoutFields=$this->layoutFields($uid,$p,$row);
        if (array_intersect($layoutFields,$changed)) $e['filingNeeded']=true;
        if ($p['sync_layout']==='keep' || empty($e['filingNeeded']) || !empty($e['custom']) || !empty($e['job'])
            || array_intersect($layoutFields,array_keys($e['issues'] ?? []))) return;
        // A metadata save can finish after the worker reads its initial row.
        $overrides = $this->db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?', [$uid,$id])->fetchOne();
        $keepPath = json_decode($overrides ?: '{}', true, 16, JSON_THROW_ON_ERROR)['savedPath'] ?? null;
        if (!$explicit && $keepPath === [$item['metadataRevision'], (int)$p['filing_generation']]) {
            unset($e['filingNeeded'], $e['waitingWrite']);
            $e['layoutOutcome'] = 'custom';
            return;
        }
        if (!$this->writable($uid,$p)) { $e['error']='read_only'; return; }
        // Keep a newly discovered matching file eligible until its owner can recover the original record.
        if ($p['convention'] && !$explicit && (!$row['last_ok'] || !empty($e['awaitingRelink']))
            && !empty($e['contentSha256']) && \OCP\Server::get(ShelfRelink::class)->hasMissingCopy($uid,$item,$e['contentSha256'])) {
            $e['awaitingRelink']=true;
            $e['error']='possible_relink';
            return;
        }
        unset($e['awaitingRelink']);
        if ($rule && ShelfDirection::flow($p['sync_mode'])==='legacy') {
            $writer=\OCP\Server::get(FileSyncRuns::class)->latestForBook($uid,$id);
            if ($writer && in_array($writer['status'],['pending','queued','ready','paused'],true)) {
                $e['waitingWrite']=$writer['id'];
                return;
            }
            if (!empty($e['waitingWrite']) && ($writer['id'] ?? null)===$e['waitingWrite'] && !in_array($writer['status'],['applied','unchanged'],true)) {
                $e['error']='file_write_failed';
                return;
            }
        }
        unset($e['waitingWrite']);
        $filenameOnly=$p['sync_layout']!=='author-title-year';
        $preview=$this->transfer->inlinePreview($uid,$id,[],$filenameOnly,$p['sync_layout'],numberCollisions:false);
        if ($preview['state']==='already') { $e['layoutOutcome']='already'; unset($e['filingNeeded']); return; }
        if ($preview['state']!=='ready' || !empty($preview['accessChanges'])) { $e['error']='filing_blocked'; $e['filingReason']=$preview['reason'] ?? 'access_change'; return; }
        $job=$this->filing->queueInline($uid,$id,$this->transfer->inlineOrigin($uid,$item),$filenameOnly,$p['sync_layout'],$preview['approval'],null,['root'=>(int)$p['id'],'epoch'=>(int)$p['sync_epoch'],'filingGeneration'=>(int)$p['filing_generation'],'revision'=>$item['metadataRevision'],'request'=>hash('sha256',json_encode([$uid,$id,$p['sync_epoch'],$preview['approval'],$item['metadataRevision'],$e['filingAttempt'] ?? 0],JSON_THROW_ON_ERROR))]);
        $e['job']=$job['id'];
        unset($e['filingNeeded']);
    }
}
