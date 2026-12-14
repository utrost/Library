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
        if (!in_array($action,['assess','export'],true) || !$ids || count($ids)>2000 || strlen($language)>100) throw new \DomainException('Select between 1 and 2000 PDFs');
        $batch=bin2hex(random_bytes(12));
        $p=['language'=>trim($language)];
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
        $this->workQueue?->wake('OcrJob');
        return $this->show($uid,$batch);
    }
    public function recent(string $uid): array {
        return $this->rows('SELECT batch,action,MAX(created) AS started,COUNT(*) AS total FROM *PREFIX*library_ocr_tasks WHERE user_id=? GROUP BY batch,action ORDER BY started DESC,batch DESC LIMIT 50',[$uid]);
    }
    public function show(string $uid,string $batch,int $page=1): array {
        $skip=50*(max(1,min(40,$page))-1);
        $rows=$this->rows("SELECT id,item_id,status,payload FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND batch=? ORDER BY item_id LIMIT 50 OFFSET $skip",[$uid,$batch]);
        $counts=$this->rows('SELECT status,COUNT(*) AS n FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND batch=? GROUP BY status',[$uid,$batch]);
        foreach ($rows as &$row) {
            $p=json_decode($row['payload'],true);
            unset($row['payload']);
            $row['name']=$p['filename'] ?? '';
            $row['returnAs']=$p['returnAs'] ?? '';
            $row['error']=$p['error'] ?? '';
            $row['path']=isset($p['path'])?$p['path'].'/OCR-'.$batch:'';
            $row['returnedId']=$p['keptId'] ?? null;
            $row['tool']=$p['tool'] ?? '';
            $row['language']=$p['language'] ?? '';
            $row['decided']=$p['restored'] ?? $p['decided'] ?? null;
            if ($row['status']==='applying') $row['reviewId']=$p['reviewId'];
        }
        return ['batch'=>$batch,'rows'=>$rows,'counts'=>array_column($counts,'n','status')];
    }
    private function save(array $r,string $status,array $p): void {
        $this->db->executeStatement('UPDATE *PREFIX*library_ocr_tasks SET status=?,payload=?,file_id=?,etag=? WHERE id=? AND user_id=?',
            [$status,json_encode($p,JSON_THROW_ON_ERROR),$p['fileId'] ?? 0,$p['revision'] ?? '',$r['id'],$r['user_id']]);
    }
    public function cancel(string $uid,string $batch): array {
        return $this->locked($uid,function() use($uid,$batch) {
            $this->db->executeStatement("UPDATE *PREFIX*library_ocr_tasks SET status='cancelled' WHERE user_id=? AND batch=? AND status='pending'",[$uid,$batch]);
            return $this->show($uid,$batch);
        });
    }

    public function advance(): bool {
        $next=$this->rows("SELECT id,user_id FROM *PREFIX*library_ocr_tasks WHERE status='pending' ORDER BY created,id LIMIT 1",[])[0] ?? null;
        if (!$next) return false;
        return $this->locked($next['user_id'],function() use ($next) {
            $r=$this->rows("SELECT * FROM *PREFIX*library_ocr_tasks WHERE id=? AND status='pending'",[$next['id']])[0] ?? null;
            if (!$r) return true;
            $p=json_decode($r['payload'],true); unset($p['error']);
            $uid=$r['user_id']; $id=(int)$r['item_id'];
            try {
                $source=$this->workspace->source($uid,$this->access->require($uid,$id));
                if ($r['action']==='export') {
                    $active=$this->rows("SELECT id FROM *PREFIX*library_ocr_tasks WHERE user_id=? AND item_id=? AND etag=? AND file_id=? AND status IN ('sent','review','applying')",[$uid,$id,$source->getEtag(),$source->getId()]);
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
            } catch (\OutOfBoundsException $e) { $status='skipped'; $p['error']='PDF unavailable'; }
            catch (\Throwable $e) { $status='failed'; $p['error']=$e instanceof \DomainException?$e->getMessage():'File operation failed'; }
            $this->save($r,$status,$p);
            return true;
        });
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
            if ($command==='reject' && in_array($status,['sent','review'],true)) {
                $this->save($r,'rejected',$p+['decided'=>time()]);
                return $this->show($uid,$r['batch']);
            }
            if ($command==='restore' && $status==='replaced') {
                if (!$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('File locking is required to restore the original');
                $this->writer->apply($uid,$p['writeId'],true);
                $this->save($r,'restored',$p+['restored'=>time()]);
                return $this->show($uid,$r['batch']);
            }
            if (!in_array($status,['review','sent','applying'],true)) throw new \DomainException('Task is no longer pending review');
            $source=$this->workspace->source($uid,$item);
            if ($command==='replace' && !$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('File locking is required to replace the original');
            if ($status==='applying' && $command==='replace' && hash_equals($p['reviewId'],$reviewId)) {
                $this->writer->apply($uid,$p['writeId']);
                $this->save($r,'replaced',$p+['decided'=>time()]);
                return $this->show($uid,$r['batch']);
            }
            if ($status==='applying') throw new \DomainException('Resume the reviewed replacement');
            if ($source->getId()!==$p['fileId'] || $source->getEtag()!==$p['revision']) throw new \DomainException('Source revision changed');
            $returned=$this->workspace->returned($uid,$r,$p);
            if ($command==='review') {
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
                $this->save($r,'review',$p);
                return ['before'=>$before,'after'=>$after,'changed'=>array_merge($changed,$removed,$added),'canReplace'=>$p['canReplace'],'reviewId'=>$p['reviewId'],'removed'=>$removed];
            }
            if ($status!=='review' || !hash_equals($p['reviewId'],$reviewId) || $returned->getId()!==$p['returnedId'] ||
                $p['target']!==$this->workspace::digest($returned) || $p['sha256']!==$this->workspace::digest($source)) throw new \DomainException('Review the current files again');
            if ($command==='keep') {
                $p['keptId']=$this->workspace->keep($uid,$r,$p,$returned)->getId();
                $this->save($r,'kept',$p+['decided'=>time()]);
            } elseif ($command==='replace' && $p['canReplace']) {
                $p['writeId']=substr(hash('sha256',$task.$reviewId),0,32);
                $this->writer->preview($uid,$id,[],['id'=>$p['writeId'],'fileId'=>$p['fileId'],'etag'=>$p['revision'],'revision'=>$item['metadataRevision'],
                    'sourceHash'=>$p['sha256'],'targetHash'=>$p['target'],'ocrResult'=>$returned]);
                $this->save($r,'applying',$p);
                $this->writer->apply($uid,$p['writeId']);
                $this->save($r,'replaced',$p+['decided'=>time()]);
            } else throw new \InvalidArgumentException();
            return $this->show($uid,$r['batch']);
        });
    }
}
