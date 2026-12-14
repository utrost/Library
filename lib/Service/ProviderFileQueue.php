<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\WriteBack\ProviderPatch;
use OCP\IDBConnection;

final class ProviderFileQueue {
    public function __construct(private IDBConnection $db,private WriteBackService $writer, private ?WorkerQueue $workQueue = null, private ?ChangeHistoryService $history = null) {}

    /** Caller holds the transaction committing the catalogue receipt. */
    public function enqueue(string $uid,array $row): string {
        $receipt=$row['receipt'];
        $id=bin2hex(random_bytes(16));
        $intent=['id'=>$id,'fileId'=>(int)$row['file']['id'],'etag'=>$row['file']['etag'],
            'revision'=>$receipt['afterRevision'],'patch'=>ProviderPatch::fromReceipt($receipt)];
        $this->db->executeStatement('INSERT INTO *PREFIX*library_provider_files (id,user_id,item_id,provider,status,reason,wake_at,created_at,payload) VALUES (?,?,?,?,?,?,?,?,?)',
            [$id,$uid,$row['id'],$receipt['provider'],'pending','',0,(int)(microtime(true)*1000000),json_encode($intent,JSON_THROW_ON_ERROR)]);
        $this->workQueue?->wake('MetadataLookupJob');
        return $id;
    }
    public function recent(string $uid,int $item): array {
        $result=$this->db->executeQuery('SELECT id,provider,status,reason,created_at FROM *PREFIX*library_provider_files WHERE user_id=? AND item_id=? ORDER BY created_at DESC,id DESC LIMIT 50',[$uid,$item]);
        try { return $result->fetchAll(); } finally { $result->closeCursor(); }
    }
    public function states(string $uid,array $ids): array {
        if (!$ids) return [];
        $slots=implode(',',array_fill(0,count($ids),'?'));
        $result=$this->db->executeQuery("SELECT id,status,reason FROM *PREFIX*library_provider_files WHERE user_id=? AND id IN ($slots)",array_merge([$uid],$ids));
        try { return array_column($result->fetchAll(),null,'id'); } finally { $result->closeCursor(); }
    }
    public function retry(string $uid,int $item,string $id): bool {
        $changed = $this->db->executeStatement("UPDATE *PREFIX*library_provider_files SET status='pending',wake_at=0,reason='' WHERE user_id=? AND item_id=? AND id=? AND status='failed'",[$uid,$item,$id])===1;
        if ($changed) $this->workQueue?->wake('MetadataLookupJob');
        return $changed;
    }
    public function advance(): bool {
        $now=time();
        $result=$this->db->executeQuery("SELECT * FROM *PREFIX*library_provider_files WHERE status='pending' AND wake_at<=? ORDER BY created_at,id LIMIT 1",[$now]);
        try { $row=$result->fetch(); } finally { $result->closeCursor(); }
        if (!$row) return false;
        $lease=$now+300;
        if ($this->db->executeStatement("UPDATE *PREFIX*library_provider_files SET wake_at=? WHERE id=? AND wake_at=? AND status='pending'",[$lease,$row['id'],$row['wake_at']])!==1) return false;
        $reason='';
        try {
            $intent=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            $this->writer->preview($row['user_id'],(int)$row['item_id'],array_keys($intent['patch']['values']),$intent);
            $job=$this->writer->apply($row['user_id'],$row['id']);
            $status=$job['status']==='applied' ? 'verified' : 'failed';
            if ($status==='failed') $reason=$job['status'];
        } catch (\Throwable $error) {
            $status='failed';
            $code=$error->getMessage();
            $reason=in_array($code,['backup_limit','source_changed','metadata_changed','protected_epub','protected_pdf','unsupported_epub','unsupported_pdf','complex_metadata','preview_expired','storage_not_supported','not_found','recovery_required'],true) ? $code : 'write_failed';
        }
        $this->db->beginTransaction();
        try {
            $logFailure = $status === 'failed' && isset($intent) && ($intent['historyFailure'] ?? null) !== $reason;
            if ($logFailure) $intent['historyFailure'] = $reason;
            $updated = $this->db->executeStatement("UPDATE *PREFIX*library_provider_files SET status=?,reason=?,payload=? WHERE id=? AND status='pending' AND wake_at=?",
                [$status,$reason,$logFailure ? json_encode($intent,JSON_THROW_ON_ERROR) : $row['payload'],$row['id'],$lease]);
            if ($updated && $logFailure) {
                $this->history?->sourceWrite($row['user_id'], (int)$row['item_id'], $row['id'], 'failed', [],
                    ['provider'=>$row['provider'], 'revision'=>$intent['revision'], 'fields'=>array_keys($intent['patch']['values']), 'reason'=>$reason], 'file_check');
            }
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return true;
    }
}
