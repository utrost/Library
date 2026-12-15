<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Metadata\DocumentReader;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;

final class OcrWorkflow {
    public const QUALITIES=['unchecked','needs_ocr','needs_review','looks_usable'];
    public function __construct(private \OCP\IConfig $config,private IDBConnection $db,private BookAccessService $access,private OcrWorkspace $workspace,
        private WriteBackService $writer,private ILockingProvider $locks, private ?WorkerQueue $workQueue = null) {}

    private function rows(string $sql,array $args): array {
        $r=$this->db->executeQuery($sql,$args);
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    }
    private function locked(string $uid,callable $fn): mixed {
        // Nextcloud's database lock provider stores keys in a 64-character column.
        $key='library-ocr-'.substr(hash('sha256',$uid),0,52);
        $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE);
        try { return $fn(); } finally { $this->locks->releaseLock($key,ILockingProvider::LOCK_EXCLUSIVE); }
    }
    private function state(string $uid,int $item): ?array {
        return $this->rows('SELECT * FROM *PREFIX*library_ocr_state WHERE user_id=? AND item_id=?',[$uid,$item])[0] ?? null;
    }
    private function current(?array $state,File $source): bool {
        return $state && (int)$state['file_id']===$source->getId() && $state['etag']===$source->getEtag();
    }
    private function record(string $uid,int $item,File $source,string $quality,bool $manual,array $evidence): void {
        $args=[$source->getId(),$source->getEtag(),$quality,(int)$manual,json_encode($evidence,JSON_THROW_ON_ERROR),$uid,$item];
        if ($this->state($uid,$item)) {
            $this->db->executeStatement('UPDATE *PREFIX*library_ocr_state SET file_id=?,etag=?,quality=?,manual=?,evidence=? WHERE user_id=? AND item_id=?',$args);
        } else {
            $this->db->executeStatement('INSERT INTO *PREFIX*library_ocr_state (file_id,etag,quality,manual,evidence,user_id,item_id) VALUES (?,?,?,?,?,?,?)',$args);
        }
    }

    public function detail(string $uid,int $id): array {
        $source=$this->workspace->source($uid,$this->access->require($uid,$id));
        $state=$this->state($uid,$id);
        $current=$this->current($state,$source);
        return ['quality'=>$current?$state['quality']:'unchecked','manual'=>$current && (bool)$state['manual'],
            'etag'=>$source->getEtag(),'stale'=>(bool)$state && !$current,'evidence'=>$current?json_decode($state['evidence'],true):[],
            'history'=>$this->rows("SELECT id,batch,status,created FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND item_id=? ORDER BY created DESC,id DESC LIMIT 20",[$uid,$id])];
    }
    public function mark(string $uid,int $id,string $etag,string $quality): array {
        return $this->locked($uid,function() use ($uid,$id,$etag,$quality) {
            if (!in_array($quality,['needs_ocr','looks_usable'],true)) throw new \InvalidArgumentException();
            $source=$this->workspace->source($uid,$this->access->require($uid,$id));
            if ($etag!==$source->getEtag()) throw new \DomainException('Source revision changed');
            $old=$this->state($uid,$id);
            $this->record($uid,$id,$source,$quality,true,$this->current($old,$source)?json_decode($old['evidence'],true):[]);
            return $this->detail($uid,$id);
        });
    }

    public function start(string $uid,array $ids,string $action,string $path,string $language): array {
        $ids=array_values(array_unique(array_map('intval',$ids)));
        $onlyNeeded=$action==='export-needed';
        if ($onlyNeeded) $action='export';
        if (!in_array($action,['assess','export'],true) || !$ids || count($ids)>2000 || strlen($language)>100) throw new \DomainException('Select between 1 and 2000 PDFs');
        $batch=bin2hex(random_bytes(12));
        $p=['language'=>trim($language)];
        if ($onlyNeeded) $p['onlyNeeded']=true;
        if ($action==='export') $p['tool']='ABBYY FineReader';
        if ($action==='export') $p+=$this->workspace->create($uid,$path,$batch);
        $body=json_encode($p,JSON_THROW_ON_ERROR);
        $this->db->beginTransaction();
        try {
            foreach ($ids as $id) {
                $this->db->executeStatement('INSERT INTO *PREFIX*library_ocr_tasks (id,user_id,item_id,batch,action,status,created,payload) VALUES (?,?,?,?,?,?,?,?)',
                    [bin2hex(random_bytes(16)),$uid,$id,$batch,$action,'pending',time(),$body]);
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        if ($action==='export') {
            $this->config->setUserValue($uid,'library','ocr_path',$p['path']);
            $this->config->setUserValue($uid,'library','ocr_language',$p['language']);
        }
        $this->workQueue?->wake('OcrJob');
        return $this->show($uid,$batch);
    }
    public function preferences(string $uid): array {
        return ['path'=>$this->config->getUserValue($uid,'library','ocr_path',''),
            'language'=>$this->config->getUserValue($uid,'library','ocr_language','')];
    }

    public function recent(string $uid): array {
        return $this->rows('SELECT batch,action,MAX(created) AS started,COUNT(*) AS total FROM *PREFIX*library_ocr_tasks WHERE user_id=? GROUP BY batch,action ORDER BY started DESC,batch DESC LIMIT 50',[$uid]);
    }
    public function nextReview(string $uid,string $batch,int $after): array {
        $next=$this->rows("SELECT id,item_id FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND batch=? AND item_id>? AND status IN ('ready','review','attention') ORDER BY item_id LIMIT 1",[$uid,$batch,$after])[0] ?? null;
        if ($next===null) return [];
        $prior=(int)$this->rows('SELECT COUNT(*) AS n FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND batch=? AND item_id<?',[$uid,$batch,$next['item_id']])[0]['n'];
        return ['task'=>$next['id'],'page'=>intdiv($prior,50)+1];
    }

    public function show(string $uid,string $batch,int $page=1): array {
        $skip=50*(max(1,min(40,$page))-1);
        $rows=$this->rows("SELECT id,item_id,status,payload FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND batch=? ORDER BY item_id LIMIT 50 OFFSET $skip",[$uid,$batch]);
        $counts=$this->rows('SELECT status,COUNT(*) AS n FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND batch=? GROUP BY status',[$uid,$batch]);
        $ready=$this->rows("SELECT id,review_token FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND batch=? AND status='ready' ORDER BY item_id",[$uid,$batch]);
        $folders=[];
        foreach ($rows as &$row) {
            $p=json_decode($row['payload'],true);
            unset($row['payload']);
            if (isset($p['input'],$p['results'])) $folders=['input'=>$p['input'],'results'=>$p['results']];
            $row['name']=$p['filename'] ?? '';
            $row['returnAs']=$p['returnAs'] ?? '';
            $row['error']=$p['error'] ?? '';
            $row['path']=isset($p['path'])?$p['path'].'/OCR-'.$batch:'';
            $row['returnedId']=$p['keptId'] ?? null;
            $row['tool']=$p['tool'] ?? '';
            $row['language']=$p['language'] ?? '';
            $row['decided']=$p['restored'] ?? $p['decided'] ?? null;
            if ($row['status']==='applying') $row['reviewId']=$p['reviewId'];
            if ($row['status']==='recovery_required') $row['backupId']=$p['writeId'];
        }
        return ['batch'=>$batch,'rows'=>$rows,'ready'=>array_column($ready,'review_token','id'),'folders'=>$folders,'counts'=>array_column($counts,'n','status')];
    }
    private function save(array $r,string $status,array $p): void {
        $this->db->executeStatement('UPDATE *PREFIX*library_ocr_tasks SET status=?,payload=?,file_id=?,etag=?,review_token=?,check_after=? WHERE id=? AND user_id=?',
            [$status,json_encode($p,JSON_THROW_ON_ERROR),$p['fileId'] ?? 0,$p['revision'] ?? '',$p['reviewId'] ?? null,0,$r['id'],$r['user_id']]);
    }
    public function cancel(string $uid,string $batch): array {
        return $this->locked($uid,function() use($uid,$batch) {
            $this->db->executeStatement("UPDATE *PREFIX*library_ocr_tasks SET status='cancelled' WHERE user_id=? AND batch=? AND status='pending'",[$uid,$batch]);
            return $this->show($uid,$batch);
        });
    }

    /** Freeze exactly the versions rendered in the batch summary. */
    public function keepReady(string $uid,string $batch,array $reviews): array {
        return $this->queueReady($uid,$batch,$reviews,'keeping');
    }

    public function replaceReady(string $uid,string $batch,array $reviews): array {
        return $this->queueReady($uid,$batch,$reviews,'replacing');
    }

    private function queueReady(string $uid,string $batch,array $reviews,string $status): array {
        if (!$reviews || count($reviews)>2000) throw new \InvalidArgumentException();
        $this->locked($uid,function() use($uid,$batch,$reviews,$status) {
            $this->db->beginTransaction();
            try {
                foreach ($reviews as $id=>$token) {
                    if (!is_string($token) || !is_string($id)) throw new \InvalidArgumentException();
                    $this->db->executeStatement("UPDATE *PREFIX*library_ocr_tasks SET status=?, check_after=0 WHERE user_id=? AND batch=? AND id=? AND review_token=? AND status='ready'",[$status,$uid,$batch,$id,$token]);
                }
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        });
        $this->workQueue?->wake('OcrJob');
        return $this->show($uid,$batch);
    }

    public function copyId(string $uid,int $item): ?int {
        $source=$this->workspace->source($uid,$this->access->require($uid,$item));
        $rows=$this->rows("SELECT payload FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND item_id=? AND status='kept' AND file_id=? AND etag=? ORDER BY created DESC,id DESC",[$uid,$item,$source->getId(),$source->getEtag()]);
        foreach ($rows as $row) {
            $payload=json_decode($row['payload'],true);
            if ($this->workspace->readableCopy($uid,(int)$payload['keptId'])) return (int)$payload['keptId'];
        }
        return null;
    }

    public function advance(): bool {
        $next=$this->rows("SELECT id,user_id FROM *PREFIX*library_ocr_tasks WHERE status IN ('pending','keeping') OR (status='replacing' AND check_after<=?) ORDER BY created,id LIMIT 1",[time()])[0] ?? null;
        if (!$next) {
            $next=$this->rows("SELECT id,user_id FROM *PREFIX*library_ocr_tasks WHERE status='sent' AND check_after<=? ORDER BY check_after,created,id LIMIT 1",[time()])[0] ?? null;
        }
        if (!$next) return false;
        return $this->advanceTask($next['user_id'],$next['id']);
    }

    public function advanceTask(string $uid,string $task): bool {
        return $this->locked($uid,function() use ($uid,$task) {
            $r=$this->rows("SELECT * FROM *PREFIX*library_ocr_tasks WHERE id=? AND user_id=? AND (status IN ('pending','keeping') OR (status IN ('sent','replacing') AND check_after<=?))",[$task,$uid,time()])[0] ?? null;
            if (!$r) return false;
            $p=json_decode($r['payload'],true); unset($p['error']);
            $uid=$r['user_id']; $id=(int)$r['item_id'];
            try {
                if ($r['status']==='replacing') {
                    $this->replaceQueued($r,$p);
                    return true;
                }
                if ($r['status']==='sent') $returned=$this->workspace->detectReturned($uid,$r,$p);
                $source=$this->workspace->source($uid,$this->access->require($uid,$id));
                if (in_array($r['status'],['sent','keeping'],true)) {
                    if ($r['status']==='keeping') $returned=$this->workspace->returned($uid,$r,$p);
                    if ($source->getId()!==$p['fileId'] || $source->getEtag()!==$p['revision']) throw new \DomainException('Source revision changed');
                    if ($r['status']==='keeping') {
                        $this->verifyReview($source,$returned,$p,$r['review_token']);
                        $p['keptId']=$this->workspace->keep($uid,$r,$p,$returned)->getId();
                        $p['decided']=time();
                        $this->save($r,'kept',$p);
                    } else {
                        $this->compare($uid,$r,$p,$source,$returned);
                    }
                    return true;
                }
                if ($r['action']==='export') {
                    $active=$this->rows("SELECT id FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND item_id=? AND etag=? AND file_id=? AND status IN ('sent','ready','review','attention','keeping','replacing','applying','recovery_required')",[$uid,$id,$source->getEtag(),$source->getId()]);
                    if (!empty($p['onlyNeeded'])) {
                        $state=$this->state($uid,$id);
                        $accepted=$this->rows("SELECT id FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND item_id=? AND file_id=? AND etag=? AND status IN ('kept','replaced') LIMIT 1",[$uid,$id,$source->getId(),$source->getEtag()]);
                        if ($active || $accepted || !$this->current($state,$source) || $state['quality']!=='needs_ocr') {
                            $this->save($r,'skipped',$p);
                            return true;
                        }
                    }
                    if ($active) throw new \DomainException('This revision is already awaiting review');
                    $p=$this->workspace->dispatch($uid,$r,$p,$source);
                    $status='sent';
                } else {
                    $p['filename']=$source->getName();
                    if (!$this->current($this->state($uid,$id),$source)) {
                        $etag=$source->getEtag();
                        $evidence=DocumentReader::quality($source);
                        if ($etag!==$source->getEtag()) throw new \DomainException('Source revision changed');
                        $this->record($uid,$id,$source,$evidence['quality'],false,$evidence);
                    }
                    $status='assessed';
                }
            } catch (\OutOfBoundsException $e) { $status=$r['status']==='replacing' ? 'attention' : 'skipped'; $p['error']='PDF unavailable'; }
            catch (\Throwable $e) {
                if ($r['status']==='sent' && $e instanceof OcrReturnMissing) {
                    $this->db->executeStatement('UPDATE *PREFIX*library_ocr_tasks SET check_after=? WHERE id=?',[time()+300,$r['id']]);
                    return true;
                }
                if ($r['status']==='replacing' && $e instanceof \OCP\Lock\LockedException) {
                    $this->db->executeStatement('UPDATE *PREFIX*library_ocr_tasks SET check_after=? WHERE id=?',[time()+60,$r['id']]);
                    return true;
                }
                $status=in_array($r['status'],['keeping','sent','replacing'],true)?'attention':'failed';
                $p['error']=$e instanceof \DomainException || $e instanceof \OCA\Library\Exception\MetadataConflictException ? $e->getMessage() : 'File operation failed';
            }
            $this->save($r,$status,$p);
            return true;
        });
    }

    private function verifyReview(File $source,File $returned,array $p,string $reviewId): void {
        if (!hash_equals($p['reviewId'],$reviewId) || $source->getId()!==$p['fileId'] || $source->getEtag()!==$p['revision'] ||
            $returned->getId()!==$p['returnedId'] || $returned->getEtag()!==$p['returnedRevision'] ||
            $p['target']!==$this->workspace::digest($returned) || $p['sha256']!==$this->workspace::digest($source))
            throw new \DomainException('Review the current files again');
    }

    private function compare(string $uid,array $r,array $p,File $source,File $returned): array {
        $before=DocumentReader::quality($source,true);
        $after=DocumentReader::quality($returned,true,array_column($before['samples'],'page'));
        if (!hash_equals($before['sha256'],$p['sha256'])) throw new \DomainException('Original no longer matches export');
        $originalFields = $before['fields'];
        $resultFields = $after['fields'];
        // A field absent from an incomplete extraction cannot be confirmed missing.
        $removed = $after['incomplete'] ? [] : array_keys(array_diff_key($originalFields, $resultFields));
        $added = $before['incomplete'] ? [] : array_keys(array_diff_key($resultFields, $originalFields));
        $changed = array_keys(array_diff_assoc(array_intersect_key($originalFields, $resultFields), $resultFields));
        unset($before['fields'],$after['fields']);
        $p['target']=$after['sha256']; $p['returnedId']=$returned->getId();
        $p['returnedRevision']=$returned->getEtag();
        $p['canReplace']=$this->config->getSystemValueBool('filelocking.enabled',true) && !$before['protected'] && !$after['protected'] && !$before['incomplete'] && !$after['incomplete'] && $before['pages']===$after['pages'] && $this->writer->eligible($uid,$source->getId());
        $p['reviewId']=bin2hex(random_bytes(16));
        $p['error']=match(true) {
            $before['protected'] || $after['protected'] => 'ocr_protected',
            $before['incomplete'] || $after['incomplete'] => 'ocr_incomplete',
            $before['pages']!==$after['pages'] => 'ocr_page_count',
            !$p['canReplace'] => 'ocr_source_not_writable',
            $changed!==[] || $removed!==[] || $added!==[] => 'ocr_document_changed',
            $after['quality']!=='looks_usable' || $before['sha256']===$after['sha256'] => 'ocr_result_needs_review',
            default => '',
        };
        $p['batchReplace']=$p['error']==='';
        unset($p['writeId']);
        $this->save($r,$p['batchReplace']?'ready':'review',$p);
        return ['before'=>$before,'after'=>$after,'changed'=>array_merge($changed,$removed,$added),'canReplace'=>$p['canReplace'],'reviewId'=>$p['reviewId'],'removed'=>$removed];
    }

    private function replaceQueued(array $row,array &$payload): void {
        $uid=$row['user_id'];
        if (empty($payload['batchReplace'])) throw new \DomainException('ocr_document_changed');
        $receipt=isset($payload['writeId']) ? $this->writer->syncReceipt($uid,$payload['writeId']) : null;
        if ($receipt !== null && $receipt['status']!=='preview') {
            $this->finishReplacement($row,$payload);
            return;
        }
        $item=$this->access->require($uid,(int)$row['item_id']);
        $source=$this->workspace->source($uid,$item);
        $returned=$this->workspace->returned($uid,$row,$payload);
        $this->verifyReview($source,$returned,$payload,(string)$row['review_token']);
        $this->startReplacement($row,$payload,$item,$returned,'replacing');
    }

    private function startReplacement(array $row,array &$payload,array $item,File $returned,string $status): void {
        if (!$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('ocr_source_not_writable');
        $payload['writeId']=substr(hash('sha256',$row['id'].$payload['reviewId']),0,32);
        $this->writer->preview($row['user_id'],(int)$row['item_id'],[],['id'=>$payload['writeId'],'fileId'=>$payload['fileId'],
            'etag'=>$payload['revision'],'revision'=>$item['metadataRevision'],'sourceHash'=>$payload['sha256'],
            'targetHash'=>$payload['target'],'ocrResult'=>$returned]);
        $this->save($row,$status,$payload);
        $this->finishReplacement($row,$payload);
    }

    private function finishReplacement(array $row,array $payload): void {
        if (!$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('ocr_source_not_writable');
        $uid=$row['user_id'];
        $receipt=$this->writer->syncReceipt($uid,$payload['writeId']);
        $status=$receipt['status'] ?? '';
        if (in_array($status,['preview','writing','applied'],true)) $status=$this->writer->apply($uid,$payload['writeId'])['status'];
        $payload['decided']=time();
        $payload['error']='';
        $jobStatus=match($status) {
            'applied' => 'replaced',
            'recovery_required' => 'recovery_required',
            default => 'attention',
        };
        if ($jobStatus==='attention') $payload['error']='ocr_write_incomplete';
        $this->save($row,$jobStatus,$payload);
    }

    public function decision(string $uid,string $task,string $command,string $reviewId=''): array {
        return $this->locked($uid,function() use ($uid,$task,$command,$reviewId) {
            $r=$this->rows('SELECT * FROM *PREFIX*library_ocr_tasks WHERE id=? AND user_id=?',[$task,$uid])[0] ?? throw new \OutOfBoundsException();
            $p=json_decode($r['payload'],true);$status=$r['status'];$id=(int)$r['item_id'];
            if ($command==='retry' && in_array($status,['failed','cancelled'],true)) {
                unset($p['error']); $this->save($r,'pending',$p);
                return $this->show($uid,$r['batch']);
            }
            $item=$this->access->require($uid,$id);
            if ($command==='reject' && in_array($status,['sent','ready','review','attention'],true)) {
                $this->save($r,'rejected',$p+['decided'=>time()]);
                return $this->show($uid,$r['batch']);
            }
            if ($command==='restore' && in_array($status,['replaced','recovery_required'],true)) {
                if (!$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('File locking is required to restore the original');
                if ($this->writer->apply($uid,$p['writeId'],true)['status']!=='restored') throw new \DomainException('ocr_write_incomplete');
                $this->save($r,'restored',$p+['restored'=>time()]);
                return $this->show($uid,$r['batch']);
            }
            if (!in_array($status,['review','ready','sent','attention','applying'],true)) throw new \DomainException('Task is no longer pending review');
            $source=$this->workspace->source($uid,$item);
            if ($command==='replace' && !$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('File locking is required to replace the original');
            if ($status==='applying' && $command==='replace' && hash_equals($p['reviewId'],$reviewId)) {
                $this->finishReplacement($r,$p);
                return $this->show($uid,$r['batch']);
            }
            if ($status==='applying') throw new \DomainException('Resume the reviewed replacement');
            if ($source->getId()!==$p['fileId'] || $source->getEtag()!==$p['revision']) throw new \DomainException('Source revision changed');
            $returned=$this->workspace->returned($uid,$r,$p);
            if ($command==='review') {
                return $this->compare($uid,$r,$p,$source,$returned);
            }
            if (!in_array($status,['ready','review'],true)) throw new \DomainException('Review the current files again');
            $this->verifyReview($source,$returned,$p,$reviewId);
            if ($command==='keep') {
                $p['keptId']=$this->workspace->keep($uid,$r,$p,$returned)->getId();
                $this->save($r,'kept',$p+['decided'=>time()]);
            } elseif ($command==='replace' && $p['canReplace']) {
                $this->startReplacement($r,$p,$item,$returned,'applying');
            } else throw new \InvalidArgumentException();
            return $this->show($uid,$r['batch']);
        });
    }
}
