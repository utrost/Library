<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\WriteBack\FileWriteOperation;
use OCA\Library\WriteBack\EpubMetadataWriter;
use OCP\Files\{File,IAppData,IRootFolder,NotFoundException};
use OCP\Files\SimpleFS\{ISimpleFolder,ISimpleFile};
use OCP\{IDBConnection,ITempManager,IURLGenerator};
use OCP\Lock\ILockingProvider;
use OCA\Library\Exception\MetadataConflictException;
use OCA\Library\Metadata\PublicationMetadataService;

/** Reviewed source writes with retained originals and identity checks on a locked r+ stream. */
final class WriteBackService {

    public function __construct(private IDBConnection $db,private IAppData $appData,private IRootFolder $root,private ITempManager $temps,private BookAccessService $access,private ItemService $items,private EpubMetadataWriter $writer,private ILockingProvider $locks,private ScanChangeJournal $journal,private IURLGenerator $urls,private ChangeHistoryService $history,private PublicationMetadataService $metadata, private SubjectTopics $topics) {}
    private function rows(string $sql,array $params=[]): array { $r=$this->db->executeQuery($sql,$params);try { return $r->fetchAll(); } finally { $r->closeCursor(); } }
    private function folder(string $uid): ISimpleFolder {
        $name='writeback-'.hash('sha256',$uid);
        try { return $this->appData->getFolder($name); } catch (NotFoundException) { try { return $this->appData->newFolder($name); } catch (\Throwable) { return $this->appData->getFolder($name); } }
    }
    public function writableFile(string $uid,int $id): File {
        foreach ($this->root->getUserFolder($uid)->getById($id) as $file) if ($file instanceof File && $file->isReadable() && $file->isUpdateable()) {
            // Seekability alone is insufficient: DAV/object-store/encryption wrappers can
            // buffer locally and commit on fclose, after verification/rollback has ended.
            // Refuse them before even opening r+ (which itself may upload on close).
            if (!$file->getStorage()->isLocal() || $file->isEncrypted()) throw new \DomainException('storage_not_supported');
            return $file;
        }
        throw new \OutOfBoundsException('not_found');
    }
    private function job(string $uid,string $id): array {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new \OutOfBoundsException();
        $row=$this->rows('SELECT * FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND id=?',[$uid,$id])[0] ?? null;
        if (!$row) throw new \OutOfBoundsException();$row['data']=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);return $row;
    }
    private function save(array $job,string $status,array $data): void {
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET id=id WHERE user_id=? AND id=?',[$job['user_id'],$job['id']]);
            $current=$this->job($job['user_id'],$job['id']);
            $expiresAt=!empty($data['releaseVerified']) && (int)$current['retained_bytes']>0 ? time()-1 : time()+604800;
            $this->db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET status=?,payload=?,expires_at=? WHERE user_id=? AND id=?',[$status,json_encode($data,JSON_THROW_ON_ERROR),$expiresAt,$job['user_id'],$job['id']]);
            if ($status==='restored') $this->db->executeStatement("UPDATE *PREFIX*library_provider_files SET status='restored',reason='' WHERE id=? AND user_id=?",[$job['id'],$job['user_id']]);
            if ($current['status']!==$status && in_array($status,['applied','restored','rolled_back','recovery_required'],true)) $this->history->sourceWrite($job['user_id'],(int)$job['item_id'],$job['id'],$status,$data['review'], [
                'name'=>$data['name'], 'format'=>strtolower(pathinfo($data['name'], PATHINFO_EXTENSION)),
                'revision'=>$data['revision'], 'runId'=>$data['syncRun'] ?? null, 'catalogueEventId'=>$data['catalogueEventId'] ?? null,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }
    /** Copy an already-authorized stream; never buffer an entire book in PHP memory. */
    private function copy($source,$target,int $limit=EpubMetadataWriter::MAX_BYTES): int {
        if (!is_resource($source) || !is_resource($target)) throw new \RuntimeException('stream_unavailable');
        $bytes=stream_copy_to_stream($source,$target,$limit+1);
        if ($bytes===false) throw new \RuntimeException('read_failed');
        if ($bytes>$limit) throw new \LengthException('file_limit');
        // Optimized file-to-file copies need not set EOF until another read.
        $tail=fread($source,1);
        if ($tail===false) throw new \RuntimeException('read_failed');
        if ($tail!=='' || !feof($source)) throw new \LengthException('file_limit');
        if (!fflush($target)) throw new \RuntimeException('write_failed');return $bytes;
    }
    private function keep(string $uid,string $name,string $path,int $limit=EpubMetadataWriter::MAX_BYTES): void {
        $file=$this->folder($uid)->newFile($name);$source=fopen($path,'rb');$target=$file->write();
        try { $this->copy($source,$target,$limit); } finally { if (is_resource($source)) fclose($source);if (is_resource($target)) fclose($target); }
    }
    public function subjectPolicy(string $uid, array $direct, array $remove = []): array {
        return ['parents'=>$this->topics->fileParents($uid,$direct),'remove'=>array_values(array_diff($remove,$direct))];
    }

    public function eligible(string $uid,int $fileId): bool {
        try {
            $file=$this->writableFile($uid,$fileId);
            return in_array(strtolower(pathinfo($file->getName(),PATHINFO_EXTENSION)),['epub','pdf'],true)
                && $file->getSize()<=EpubMetadataWriter::MAX_BYTES;
        } catch (\OutOfBoundsException|\DomainException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) { return false; }
    }

    public function preview(string $uid,int $itemId,array $fields,?array $intent=null): array {
        $lock='library-writeback:'.substr(hash('sha256',$uid),0,46);$this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        $id=$intent['id'] ?? bin2hex(random_bytes(16));$original=$this->temps->getTemporaryFile('.epub');$candidate=$this->temps->getTemporaryFile('.epub');
        $stagingStarted=false; $insertStarted=false;
        try {
            if ($intent !== null) {
                try { return $this->publicJob($this->job($uid,$id)); } catch (\OutOfBoundsException) {
                    // A worker can stop after staging but before inserting its job. Only
                    // a confirmed missing job authorizes removing its private staging files.
                    foreach (['original','candidate'] as $kind) {
                        try { $this->folder($uid)->getFile($id.'-'.$kind.'.epub')->delete(); } catch (NotFoundException) {}
                    }
                }
            }
            if ((int)$this->rows('SELECT COUNT(*) AS n FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND sync_run_id IS NULL AND retained_bytes IS NULL',[$uid])[0]['n']>=5) {
                throw new \DomainException('backup_limit');
            }
            $item=$this->access->require($uid,$itemId);$file=$this->writableFile($uid,(int)$item['fileId']);
            if (in_array('authors',$fields,true) && !in_array($item['authorSyncStatus'],[0,2],true)) throw new \DomainException('authors_not_ready');
            $format=strtolower(pathinfo($file->getName(),PATHINFO_EXTENSION));
            if ($intent !== null && ($item['metadataRevision']!==$intent['revision'] || (int)$file->getId()!==$intent['fileId'] || $file->getEtag()!==$intent['etag'])) throw new MetadataConflictException('source_changed');
            if (!($format==='epub' || ($intent !== null && $format==='pdf')) || $file->getSize()>EpubMetadataWriter::MAX_BYTES) throw new \DomainException('unsupported_epub');
            $etag=$file->getEtag();
            if ($intent !== null && $etag!==$intent['etag']) throw new MetadataConflictException('source_changed');
            $release=\OCP\Server::get(SyncStaging::class)->reserve($original,(int)$file->getSize(),true);
            $source=$file->fopen('rb');$target=fopen($original,'wb');
            try { $this->copy($source,$target); } finally { if (is_resource($source)) fclose($source);fclose($target); }
            $patch=$intent['patch'] ?? null;
            $retainedBytes = null;
            $direct = $patch['values']['subjects'] ?? (in_array('subjects',$fields,true) ? ($item['subjects'] ?? []) : null);
            if ($direct !== null) {
                $subjectPolicy = $this->subjectPolicy($uid,$direct);
                $item['subjectPolicy'] = $subjectPolicy;
                if ($patch !== null) $patch['subjectPolicy'] = $subjectPolicy;
            }
            if (!copy($original,$candidate)) throw new \RuntimeException('staging_failed');
            $review=$format==='pdf' ? \OCA\Library\WriteBack\PdfMetadataWriter::prepare($candidate,$patch) : $this->writer->prepare($candidate,$item,$fields,$patch);
            if (($review['before'] ?? null) === ($review['after'] ?? null) && !copy($original,$candidate)) throw new \RuntimeException('staging_failed');
            $stagingStarted=true;
            try {
                $this->keep($uid,$id.'-original.epub',$original);$this->keep($uid,$id.'-candidate.epub',$candidate);
                $payload=['fileId'=>(int)$file->getId(),'name'=>$file->getName(),'etag'=>$etag,'revision'=>$item['metadataRevision'],'sourceHash'=>hash_file('sha256',$original),'targetHash'=>hash_file('sha256',$candidate),'review'=>$review,'confirmUntil'=>time()+($intent ? 604800 : 900)];
                if (isset($subjectPolicy)) $payload['subjectPlan'] = ['direct'=>$direct,'parents'=>$subjectPolicy['parents']];
                $insertStarted=true;
                $q=$this->db->getQueryBuilder();$q->insert('library_writeback_jobs')->values(array_map(fn($v)=>$q->createNamedParameter($v),['id'=>$id,'user_id'=>$uid,'item_id'=>$itemId,'status'=>'preview','payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'created_at'=>time(),'expires_at'=>time()+604800,'retained_bytes'=>$retainedBytes]))->executeStatement();
                return $this->publicJob($this->job($uid,$id));
            } catch (\Throwable $e) {
                if ($stagingStarted && $insertStarted) {
                    try { $this->job($uid,$id); }
                    catch (\OutOfBoundsException) { $insertStarted=false; }
                    catch (\Throwable) { /* An uncertain commit must retain its recovery copy. */ }
                }
                if ($stagingStarted && !$insertStarted) foreach (['original','candidate'] as $kind) try { $this->folder($uid)->getFile($id.'-'.$kind.'.epub')->delete(); } catch (NotFoundException) {}
                throw $e;
            } catch (\Throwable $e) {
                if (!$this->syncReceipt($uid,$id)) foreach (['original','candidate'] as $kind) {
                    try { $this->folder($uid)->getFile($id.'-'.$kind.'.epub')->delete(); } catch (NotFoundException) {}
                }
                throw $e;
            }
        } finally { @unlink($original);@unlink($candidate);if (isset($release)) $release();$this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
    }
    private function publicJob(array $job): array {
        $p = $job['data'];
        $format = strtolower(pathinfo($p['name'], PATHINFO_EXTENSION));
        $operation = isset($p['review']['ocr']) ? 'ocr' : 'metadata';
        return ['format'=>$format,'operation'=>$operation,'id'=>$job['id'],'status'=>$job['status'],'name'=>$p['name'],'review'=>$p['review'],'confirmUntil'=>$p['confirmUntil'],'reconciliationPending'=>$p['reconciliationPending'] ?? false,'itemId'=>(int)$job['item_id'],'expiresAt'=>(int)$job['expires_at'],'backupUrl'=>$this->urls->linkToRoute('library.write_back.backup',['id'=>$job['id']])];
    }
    public function list(string $uid,int $itemId): array {
        return $this->listPage($uid, $itemId, 1)['jobs'];
    }

    public function listPage(string $uid, int $itemId, int $page): array {
        if ($itemId > 0 && !$this->items->findItem($uid, $itemId)) throw new \OutOfBoundsException();
        $query = $this->db->getQueryBuilder();
        $query->select('w.*')->selectAlias('p.provider', 'provider')->from('library_writeback_jobs', 'w')
            ->leftJoin('w', 'library_provider_files', 'p', $query->expr()->andX(
                $query->expr()->eq('p.user_id', 'w.user_id'), $query->expr()->eq('p.item_id', 'w.item_id'),
                $query->expr()->eq('p.id', 'w.id')))
            ->where($query->expr()->eq('w.user_id', $query->createNamedParameter($uid)))
            ->andWhere($query->expr()->isNull('w.sync_run_id'));
        if ($itemId > 0) $query->andWhere($query->expr()->eq('w.item_id', $query->createNamedParameter($itemId)));
        $result = $query->orderBy('w.created_at', 'DESC')->addOrderBy('w.id', 'DESC')
            ->setFirstResult(($page - 1) * 5)->setMaxResults(6)->executeQuery();
        try {
            $rows = $result->fetchAll();
        } finally {
            $result->closeCursor();
        }
        $jobs = [];
        foreach (array_slice($rows, 0, 5) as $row) {
            $row['data'] = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
            $jobs[] = $this->publicJob($row) + ['source' => $row['provider'] ?? (isset($row['data']['review']['ocr']) ? 'ocr' : '')];
        }
        return ['jobs'=>$jobs, 'more'=>count($rows) > 5];
    }
    private function digest($stream,int $limit=EpubMetadataWriter::MAX_BYTES): string { if (fseek($stream,0)!==0) throw new \DomainException('storage_not_seekable');$hash=hash_init('sha256');$count=hash_update_stream($hash,$stream,$limit+1);if ($count>$limit || !feof($stream)) throw new \LengthException('file_limit');return hash_final($hash); }
    /** A stopped in-place copy consists of a prefix of the new bytes and the untouched old suffix. */
    private function interruptedArchiveWrite(string $uid,string $id,array $p,$live,int $limit): bool {
        $folder = $this->folder($uid);
        $old = $folder->getFile($id.'-original.epub')->read();
        $new = $folder->getFile($id.'-candidate.epub')->read();
        if (!is_resource($old) || !is_resource($new)) throw new \DomainException('backup_unavailable');
        try {
            if ($this->digest($old,$limit) !== $p['sourceHash'] || $this->digest($new,$limit) !== $p['targetHash']) throw new \DomainException('backup_changed');
            if ($p['conversionRestore']) [$old,$new] = [$new,$old];
            $oldLength = ftell($old);
            rewind($old); rewind($new); rewind($live);
            $prefix = 0;
            $suffix = false;
            while (!feof($live)) {
                $bytes = fread($live,65536);
                if ($bytes === false || ($bytes === '' && !feof($live))) return false;
                $length = strlen($bytes);
                if (!$length) break;
                $before = stream_get_contents($old,$length);
                $after = stream_get_contents($new,$length);
                if ($before === false || $after === false) return false;
                if (!$suffix && $bytes === $after) { $prefix += $length; continue; }
                $cut = 0;
                if (!$suffix) {
                    $common = min($length,strlen($after));
                    while ($cut < $common && $bytes[$cut] === $after[$cut]) $cut++;
                    $prefix += $cut;
                    $suffix = true;
                }
                if (substr($bytes,$cut) !== substr($before,$cut)) return false;
            }
            return ftell($live) === max($oldLength,$prefix);
        } finally { fclose($old); fclose($new); }
    }

    /** Both Apply and recovery keep one exclusive file stream open through compare/write/verification. */
    public function apply(string $uid,string $id,bool $restore=false,bool $batch=false): array {
        $lock='library-writeback:'.substr(hash('sha256',$uid),0,46);$this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);$stream=null;$file=null;$mutated=false;
        try {
            $job=$this->job($uid,$id);$p=$job['data'];$status=$job['status'];
            if (!$restore && $status === 'preview' && isset($p['review']['ocr'])) throw new \DomainException('retired_operation');
            $operation=FileWriteOperation::fromReceipt($p);
            if (isset($p['sync']) && !$batch) throw new \DomainException('use_sync_run');
            $limit=$p['limit'] ?? EpubMetadataWriter::MAX_BYTES;
            if (!$restore && $status==='applied' || $restore && $status==='restored') return $batch ? ['id'=>$id,'status'=>$status] : $this->publicJob($job);
            if ($batch && !$restore && $status==='rolled_back' && $p['confirmUntil']>=time()) $status='writing';
            if ($restore ? !in_array($status,['applied','writing','recovery_required'],true) : !in_array($status,['preview','writing'],true)) throw new \DomainException('invalid_transition');
            if (!$restore && $status==='preview' && $p['confirmUntil']<time()) throw new MetadataConflictException('preview_expired');
            $item=$this->access->require($uid,(int)$job['item_id']);
            if ((int)$item['fileId']!==($p['primaryId'] ?? $p['fileId']) || (!$restore && $status==='preview' && !hash_equals($item['metadataRevision'],$p['revision']))) throw new MetadataConflictException('metadata_changed');
            if (!$restore && $status === 'preview' && isset($p['subjectPlan']) &&
                $this->topics->fileParents($uid,$p['subjectPlan']['direct']) !== $p['subjectPlan']['parents']) throw new MetadataConflictException('review_changed');
            $file=$this->writableFile($uid,$p['fileId']);
            if (!$restore && strtolower(pathinfo($file->getName(),PATHINFO_EXTENSION))==='opf'
                && ManagedShelfEvents::embeddedEpoch($this->db,$uid,(int)$job['item_id'])!==null) {
                throw new MetadataConflictException('review_changed');
            }
            if (!$restore && $status==='preview' && $file->getEtag()!==$p['etag'] && ($p['conversionPath'] ?? null)!==$file->getPath()) throw new MetadataConflictException('source_changed');
            // Nextcloud holds an exclusive mandatory lock for the lifetime of r+.
            // r+ does not truncate, so all checks precede the first changed byte.
            $stream=$file->fopen('r+');if (!is_resource($stream) || !stream_get_meta_data($stream)['seekable']) throw new \DomainException('storage_not_seekable');
            $fresh=$this->writableFile($uid,$p['fileId']);
            if ((isset($p['path']) && $p['path']!==$fresh->getPath() && ($p['conversionPath'] ?? null)!==$fresh->getPath()) || $fresh->getId()!==$file->getId() || $fresh->getPath()!==$file->getPath()) throw new MetadataConflictException('source_changed');
            $actual=$this->digest($stream,$limit);$desired=$restore ? $p['sourceHash'] : $p['targetHash'];
            if ($actual===$desired && ($status!=='preview' || $actual===$p['sourceHash'])) { $mutated=$status!=='preview';$this->save($job,$restore ? 'restored' : 'applied',$p);return $batch ? ['id'=>$id,'status'=>$this->job($uid,$id)['status']] : $this->publicJob($this->job($uid,$id)); }
            if (!$restore && $status==='writing' && !hash_equals($item['metadataRevision'],$p['revision'])) throw new MetadataConflictException('metadata_changed');
            $expected=$restore ? $p['targetHash'] : $p['sourceHash'];
            // Interrupted writes never authorize overwriting unexplained bytes; backup download remains available.
            if (!hash_equals($expected,$actual) && !(isset($p['conversionRestore']) && ($operation !== FileWriteOperation::Metadata)
                && in_array($status,['writing','recovery_required'],true) && $this->interruptedArchiveWrite($uid,$id,$p,$stream,$limit))) throw new MetadataConflictException('source_changed');
            $input=$this->folder($uid)->getFile($id.($restore ? '-original.epub' : '-candidate.epub'))->read();
            if (!is_resource($input)) throw new \RuntimeException('backup_unavailable');
            try {
                // Verify retained bytes before touching the live source, including our recovery copy.
                if (!hash_equals($desired,$this->digest($input,$limit))) throw new \DomainException('backup_changed');
                if (fseek($input,0)!==0) throw new \DomainException('backup_changed');
                if (!$restore) {
                    $original=$this->folder($uid)->getFile($id.'-original.epub')->read();
                    try { if (!is_resource($original) || !hash_equals($p['sourceHash'],$this->digest($original,$limit))) throw new \DomainException('backup_changed'); }
                    finally { if (is_resource($original)) fclose($original); }
                }
                if (!$restore && isset($p['sync'])) {
                    $current=$this->access->require($uid,(int)$job['item_id']);
                    $current['_historicalFields']=!empty($p['historicalFields']);
                    if (!empty($p['managed'])) {
                        $current=ShelfFieldMerge::catalogue($current);
                        $current['_managedShelf']=true;
                    }
                    if ($current['metadataRevision']!==$p['revision'] ||
                        array_intersect_key($this->writer->proposed($current),$p['values'])!==$p['values']) throw new MetadataConflictException('metadata_changed');
                    $this->writableFile($uid,$p['fileId']);
                }
                if ($operation !== FileWriteOperation::Metadata) $p['conversionRestore'] = $restore;
                $this->save($job,'writing',$p);
                if (fseek($stream,0)!==0) throw new \DomainException('storage_not_seekable');
                $mutated=true;$bytes=$this->copy($input,$stream,$limit);
                if (!ftruncate($stream,$bytes) || !fflush($stream) || !hash_equals($desired,$this->digest($stream,$limit))) throw new \RuntimeException('write_failed');
            } finally { fclose($input); }
            $this->save($job,$restore ? 'restored' : 'applied',$p);
            return $batch ? ['id'=>$id,'status'=>$this->job($uid,$id)['status']] : $this->publicJob($this->job($uid,$id));
        } catch (\Throwable $e) {
            if ($mutated && isset($job,$p)) {
                // Best-effort rollback uses the same locked stream, never a path-based replacement.
                try {
                    $backup=$this->folder($uid)->getFile($id.'-original.epub')->read();
                    try { if (!is_resource($backup) || !hash_equals($p['sourceHash'],$this->digest($backup,$limit)) || fseek($backup,0)!==0 || fseek($stream,0)!==0) throw new \RuntimeException();$bytes=$this->copy($backup,$stream,$limit);if (!ftruncate($stream,$bytes) || !fflush($stream) || $this->digest($stream,$limit)!==$p['sourceHash']) throw new \RuntimeException(); }
                    finally { if (is_resource($backup)) fclose($backup); }
                    $this->save($job,'rolled_back',$p);
                } catch (\Throwable) { $this->save($job,'recovery_required',$p); }
                return $batch ? ['id'=>$id,'status'=>$this->job($uid,$id)['status']] : $this->publicJob($this->job($uid,$id));
            }
            throw $e;
        } finally {
            try {
            if (is_resource($stream)) fclose($stream);
            if ($file && $mutated) {
                try { $file->getStorage()->getUpdater()->update($file->getInternalPath());$this->journal->recordNodePath($file->getPath(),false,$file->getMimeType()); }
                catch (\Throwable) { if (isset($job,$p)) { $current=$this->job($uid,$id);$p['reconciliationPending']=true;$this->save($job,$current['status'],$p); } }
            }
            } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
        }
    }
    public function syncReceipt(string $uid,string $id): ?array {
        try { $job=$this->job($uid,$id); } catch (\OutOfBoundsException) { return null; }
        return $job;
    }

    public function remainingSyncBudget(string $uid,int $budget): int {
        $used=(int)$this->rows('SELECT SUM(COALESCE(retained_bytes,268435456)) AS n FROM *PREFIX*library_writeback_jobs WHERE user_id=?',[$uid])[0]['n'];
        return max(0,$budget-$used);
    }

    /** Serialize staging and budget decisions with all other writes for this owner. */
    public function retainSync(string $uid,int $item,string $id,array $payload,string $original,string $candidate,int $budget): void {
        $lock='library-writeback:'.substr(hash('sha256',$uid),0,46);
        $this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            if ($this->syncReceipt($uid,$id)) return;
            // Freeze the policy with the receipt. Existing originals retain their restore contract.
            $payload['temporaryRecovery'] = OperationRetention::workingOnly() || FileWriteOperation::fromReceipt($payload) !== FileWriteOperation::ConvertToCbz
                && \OCP\Server::get(\OCP\IConfig::class)->getUserValue($uid,'library','keep_verified_sync_originals','0') !== '1';
            $bytes=filesize($original)+filesize($candidate);
            if ($bytes>$this->remainingSyncBudget($uid,$budget)) throw new \OCA\Library\Exception\SyncCapacityException('backup_budget',$bytes,true);
            foreach (['original','candidate'] as $kind) {
                try { $this->folder($uid)->getFile($id.'-'.$kind.'.epub')->delete(); } catch (NotFoundException) {}
            }
            $this->keep($uid,$id.'-original.epub',$original,$payload['limit']);
            $this->keep($uid,$id.'-candidate.epub',$candidate,$payload['limit']);
            $this->db->executeStatement('INSERT INTO *PREFIX*library_writeback_jobs (id,user_id,item_id,status,payload,created_at,expires_at,retained_bytes,sync_run_id) VALUES (?,?,?,?,?,?,?,?,?)',
                [$id,$uid,$item,'preview',json_encode($payload,JSON_THROW_ON_ERROR),time(),time()+604800,$bytes,$payload['syncRun']]);
        } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    /** Commit cleanup eligibility with the verified book checkpoint, for all its changed destinations. */
    public function acknowledgeRecovery(string $uid,array $ids,bool $restored): array {
        $temporary=[];
        foreach ($ids as $id) {
            $job=$this->syncReceipt($uid,$id);
            if (!$job || !in_array($job['status'],$restored ? ['restored','rolled_back','preview'] : ['applied'],true)) return [];
            if (OperationRetention::workingOnly() || !empty($job['data']['temporaryRecovery'])) $temporary[]=$job;
        }
        // A group interrupted across an upgrade must remain restorable as a whole.
        $release=count($temporary)===count($ids);
        foreach ($temporary as $job) {
            $data=$job['data'];
            $data['temporaryRecovery']=$release;
            $data['releaseVerified']=$release;
            $this->db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET expires_at=?,payload=? WHERE user_id=? AND id=?',
                [$release ? time()-1 : $job['expires_at'],json_encode($data,JSON_THROW_ON_ERROR),$uid,$job['id']]);
        }
        return $release ? $ids : [];
    }

    /** Interrupted post-commit cleanup leaves a due receipt for the scheduled sweep. */
    public function releaseAcknowledged(string $uid,array $ids): void {
        foreach ($ids as $id) {
            try { $this->delete($uid,$id,true); }
            catch (\OCP\Lock\LockedException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Files\ConnectionLostException) { continue; }
        }
    }

    public function releaseSyncCandidate(string $uid,string $id): void {
        $job=$this->job($uid,$id);
        if (!isset($job['data']['sync']) || !empty($job['data']['temporaryRecovery']) || !in_array($job['status'],['applied','restored'],true)) return;
        try { $this->folder($uid)->getFile($id.'-candidate.epub')->delete(); } catch (NotFoundException) {}
        $this->db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET retained_bytes=? WHERE id=? AND user_id=?',
            [$job['data']['sourceBytes'],$id,$uid]);
    }

    public function backupFormat(string $uid,string $id): string { $ext=strtolower(pathinfo($this->job($uid,$id)['data']['name'],PATHINFO_EXTENSION));return in_array($ext,['pdf','opf','cbz','cbr','rar'],true)?$ext:'epub'; }
    public function backup(string $uid,string $id): ISimpleFile { $job=$this->job($uid,$id);if (isset($job['data']['sync'])) $this->writableFile($uid,$job['data']['fileId']);return $this->folder($uid)->getFile($id.'-original.epub'); }
    /** Candidate selection and the final locked check use the same recovery criteria. */
    private function expirable(): string {
        $due = 'w.expires_at<?';
        $abandoned = '';
        if (OperationRetention::workingOnly()) {
            // The managed writer persists its intent before staging, and marks a receipt writing
            // before touching the destination. Discard only groups still entirely at preview.
            $abandoned = " OR (w.status='preview' AND w.sync_run_id IS NOT NULL AND w.payload LIKE '%\"managed\":true%'
                AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_file_sync b WHERE b.id=w.sync_run_id)
                AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_file_sync_rows b WHERE b.run_id=w.sync_run_id)
                AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_writeback_jobs part WHERE part.user_id=w.user_id
                    AND part.item_id=w.item_id AND part.sync_run_id=w.sync_run_id AND (part.status<>'preview'
                    OR part.payload NOT LIKE '%\"operation\":\"update_metadata\"%' OR part.payload NOT LIKE '%\"managed\":true%'
                    OR part.payload LIKE '%\"reconciliationPending\":true%'))
                AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_shelf_sync active JOIN *PREFIX*library_roots root
                    ON root.id=active.root_id AND root.user_id=active.user_id AND root.sync_epoch=active.epoch
                    WHERE active.user_id=w.user_id AND active.item_id=w.item_id AND active.evidence LIKE '%\"intent\":{%'))";
            // A completed book can release its old undo artifacts even if their timer has days left.
            // A preview belonging to an unfinished run may still be needed to resume it.
            $due = "($due OR ((w.status IN ('applied','restored','rolled_back') OR (w.status='preview' AND w.sync_run_id IS NOT NULL AND
                (EXISTS (SELECT 1 FROM *PREFIX*library_file_sync b WHERE b.id=w.sync_run_id AND b.phase='complete')
                OR NOT EXISTS (SELECT 1 FROM *PREFIX*library_file_sync b WHERE b.id=w.sync_run_id))))
                AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_writeback_jobs sibling WHERE sibling.user_id=w.user_id
                    AND sibling.sync_run_id=w.sync_run_id AND sibling.item_id=w.item_id AND sibling.status IN ('writing','recovery_required'))
                AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_file_sync_rows active WHERE active.run_id=w.sync_run_id
                    AND active.item_id=w.item_id AND active.status NOT IN ('applied','restored','failed','skipped','unsupported','unchanged'))))";
        }
        return " FROM *PREFIX*library_writeback_jobs w WHERE $due
        AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_provider_files p WHERE p.user_id=w.user_id AND p.id=w.id AND p.status='pending')
        AND w.status NOT IN ('writing','recovery_required') AND w.payload NOT LIKE '%\"reconciliationPending\":true%'
        AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_file_sync_rows sr WHERE sr.run_id=w.sync_run_id
            AND sr.item_id=w.item_id AND sr.status IN ('recovery_required','restore_failed','restore_pending','pending'))
        AND (((w.payload NOT LIKE '%\"temporaryRecovery\":true%' OR w.payload LIKE '%\"releaseVerified\":true%' OR w.status='restored')
        AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_shelf_sync s WHERE s.user_id=w.user_id AND s.item_id=w.item_id
            AND s.evidence LIKE '%\"intent\":{%' AND (
                w.sync_run_id IS NULL OR w.payload NOT LIKE '%\"releaseVerified\":true%'
                OR REPLACE(s.evidence,w.sync_run_id,'')<>s.evidence
                OR NOT EXISTS (SELECT 1 FROM *PREFIX*library_file_sync_rows done WHERE done.run_id=w.sync_run_id
                    AND done.item_id=w.item_id AND done.status IN ('applied','restored') AND done.payload LIKE '%\"verifiedWithoutUndo\":true%')
                OR s.evidence NOT LIKE '%\"run\":\"%'))) $abandoned)";

    }

    private function forgetObsoleteIntent(string $uid,int $item,string $run): void {
        $row=$this->db->executeQuery('SELECT s.evidence,s.epoch,s.generation FROM *PREFIX*library_shelf_sync s
            JOIN *PREFIX*library_roots r ON r.user_id=s.user_id AND r.id=s.root_id
            WHERE s.user_id=? AND s.item_id=? AND s.epoch<r.sync_epoch AND NOT EXISTS
            (SELECT 1 FROM *PREFIX*library_writeback_jobs w WHERE w.user_id=s.user_id AND w.item_id=s.item_id AND w.sync_run_id=?)',
            [$uid,$item,$run])->fetchAssociative();
        if (!$row) return;
        $evidence=json_decode($row['evidence'] ?? '{}',true,64,JSON_THROW_ON_ERROR);
        if (($evidence['intent']['run'] ?? null)!==$run) return;
        unset($evidence['intent']);
        $this->db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET evidence=?,generation=generation+1
            WHERE user_id=? AND item_id=? AND epoch=? AND generation=? AND evidence=?',
            [json_encode($evidence,JSON_THROW_ON_ERROR),$uid,$item,$row['epoch'],$row['generation'],$row['evidence']]);
    }

    public function delete(string $uid,string $id,bool $expired=false): bool {
        $lock='library-writeback:'.substr(hash('sha256',$uid),0,46);
        $this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            if ($expired && !$this->db->executeQuery('SELECT 1'.$this->expirable().' AND w.user_id=? AND w.id=?',[time(),$uid,$id])->fetchOne()) return false;
            $job=$this->job($uid,$id);
            // A legacy shelf intent may have no identifiable owner. Keep its recovery in that case.
            if ($expired && !empty($job['data']['releaseVerified'])) {
                $saved=$this->db->executeQuery('SELECT evidence FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',
                    [$uid,$job['item_id']])->fetchOne();
                $evidence=$saved ? json_decode($saved,true,64) : [];
                if (!is_array($evidence)) return false;
                if (isset($evidence['intent'])) {
                    $owner=$evidence['intent']['run'] ?? null;
                    if (!is_string($owner) || !preg_match('/^[0-9a-f]{32}$/D',$owner) || $owner===$job['sync_run_id']) return false;
                }
            }
            if (isset($job['data']['sync']) && !$expired) throw new \DomainException('use_sync_run');
            if (in_array($job['status'],['writing','recovery_required'],true) || !empty($job['data']['reconciliationPending'])) throw new \DomainException('recovery_required');
            if ($job['retained_bytes']===null || (int)$job['retained_bytes']!==0 || empty($job['data']['releaseVerified'])) {
                foreach (['original','candidate'] as $kind) {
                    try { $this->folder($uid)->getFile($id.'-'.$kind.'.epub')->delete(); } catch (NotFoundException) {}
                }
            }
            if (!OperationRetention::workingOnly() && !empty($job['data']['releaseVerified']) && (int)$job['retained_bytes']>0) {
                // Keep the verification receipt without retaining either file.
                $this->db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET retained_bytes=0,expires_at=? WHERE user_id=? AND id=?',
                    [time()+604800,$uid,$id]);
                return true;
            }
            $this->db->beginTransaction();
            try {
                $this->db->executeStatement('DELETE FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND id=?',[$uid,$id]);
                if ($expired && $job['status']==='preview' && !empty($job['data']['managed']) && $job['sync_run_id']!==null && OperationRetention::workingOnly()) {
                    $this->forgetObsoleteIntent($uid,(int)$job['item_id'],$job['sync_run_id']);
                }
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
            return true;
        } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    /** A failed Files notification retains its original until the installed bytes can be identified. */
    private function retryNotification(?string $owner): void {
        $params=[time()];
        $scope='';
        if ($owner!==null) { $scope=' AND user_id=?'; $params[]=$owner; }
        $rows=$this->rows("SELECT id,user_id FROM *PREFIX*library_writeback_jobs WHERE expires_at<?
            AND status IN ('applied','restored','rolled_back') AND payload LIKE '%\"reconciliationPending\":true%'".$scope.' ORDER BY expires_at,id LIMIT 1',$params);
        foreach ($rows as $row) {
            $uid=$row['user_id']; $id=$row['id'];
            $lock='library-writeback:'.substr(hash('sha256',$uid),0,46);
            try { $this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
            catch (\OCP\Lock\LockedException) { return; }
            try {
                $job=$this->syncReceipt($uid,$id);
                if (!$job || (int)$job['expires_at']>=time() || empty($job['data']['reconciliationPending'])
                    || !in_array($job['status'],['applied','restored','rolled_back'],true)) return;
                $p=$job['data'];
                // Delay this receipt first so another unavailable mount cannot starve the next notification.
                $this->db->executeStatement('UPDATE *PREFIX*library_writeback_jobs SET expires_at=? WHERE user_id=? AND id=?',[time()+3600,$uid,$id]);
                $file=$this->writableFile($uid,(int)$p['fileId']);
                $expected=$job['status']==='applied' ? $p['targetHash'] : $p['sourceHash'];
                $etag=$file->getEtag();
                $stream=$file->fopen('rb');
                if (!is_resource($stream)) return;
                try { $actual=$this->digest($stream,$p['limit'] ?? EpubMetadataWriter::MAX_BYTES); }
                finally { fclose($stream); }
                if (!hash_equals($expected,$actual) || $etag!==$file->getEtag()) return;
                $file->getStorage()->getUpdater()->update($file->getInternalPath());
                $this->journal->recordNodePath($file->getPath(),false,$file->getMimeType());
                unset($p['reconciliationPending']);
                $this->save($job,$job['status'],$p);
            } catch (\DomainException|\LengthException|\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Files\ConnectionLostException|\OCP\Lock\LockedException) {
                // Retry the notification on a later pass while keeping both files available for recovery.
            } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
        }
    }

    /** At most five originals per sweep. A restore command and expiry serialize on the same run lock. */
    public function expire(?string $owner=null): int {
        $this->retryNotification($owner);
        $params=[time()];
        $scope='';
        if ($owner!==null) { $scope=' AND w.user_id=?'; $params[]=$owner; }
        $expired=$this->rows('SELECT w.id,w.user_id,w.sync_run_id'.$this->expirable().$scope.' ORDER BY w.expires_at,w.id LIMIT 5',$params);
        $deleted=0;
        foreach ($expired as $job) {
            $runLock=$job['sync_run_id']!==null ? 'library-file-sync:'.$job['sync_run_id'] : null;
            try {
                if ($runLock!==null) $this->locks->acquireLock($runLock,ILockingProvider::LOCK_EXCLUSIVE);
                try { $deleted+=(int)$this->delete($job['user_id'],$job['id'],true); }
                finally { if ($runLock!==null) $this->locks->releaseLock($runLock,ILockingProvider::LOCK_EXCLUSIVE); }
            } catch (\OCP\Lock\LockedException) { continue; }
        }
        return $deleted;
    }
    public function deleteAccount(string $uid): void { try { $this->folder($uid)->delete(); } catch (NotFoundException) {} }
}
