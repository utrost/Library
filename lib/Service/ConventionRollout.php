<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

/** A bounded, owner-scoped file-ID snapshot. The existing book worker performs each actual move. */
final class ConventionRollout {
    public function __construct(private IDBConnection $db) {}

    public function start(string $uid,array $root,string $token): void {
        if (!preg_match('/^[a-f0-9]{32}$/D',$token)) throw new \InvalidArgumentException('Invalid batch');
        $this->db->beginTransaction();
        try {
            RootLifetimeGuard::lock($this->db,$uid,(int)$root['id']);
            $live=$this->db->executeQuery('SELECT filing_generation,filing_rule,filing_batch FROM *PREFIX*library_roots WHERE user_id=? AND id=? AND enabled=TRUE',[$uid,$root['id']])->fetchAssociative();
            if (!$live || !$live['filing_rule'] || $live['filing_generation']!=$root['filing_generation']) throw new \DomainException('Shelf assignment changed');
            $old=json_decode($live['filing_batch'] ?? '{}',true);
            if (($old['id'] ?? '')!==$token) {
                if ($old && $old['generation']==$live['filing_generation'] && (!$old['discovered'] ||
                    !empty($this->counts((int)$root['id'],$old)['pending']))) throw new \DomainException('Batch in progress');
                $last=$this->db->executeQuery('SELECT MAX(id) FROM *PREFIX*library_files WHERE user_id=? AND root_id=?',[$uid,$root['id']])->fetchOne();
                $plan=['id'=>$token,'after'=>0,'end'=>(int)$last,'generation'=>(int)$live['filing_generation'],'enrolled'=>0,'discovered'=>false];
                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET filing_batch=?,filing_discover=1 WHERE user_id=? AND id=?',[json_encode($plan,JSON_THROW_ON_ERROR),$uid,$root['id']]);
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function discover(): void {
        $roots=$this->db->executeQuery('SELECT id,user_id FROM *PREFIX*library_roots WHERE filing_discover=1 AND enabled=TRUE ORDER BY id LIMIT 8')->fetchAllAssociative();
        foreach ($roots as $r) {
            $uid=$r['user_id']; $root=(int)$r['id'];
            $this->db->beginTransaction();
            try {
                RootLifetimeGuard::lock($this->db,$uid,$root);
                $p=$this->db->executeQuery('SELECT sync_epoch,filing_generation,filing_rule,filing_batch FROM *PREFIX*library_roots WHERE id=? AND user_id=?',[$root,$uid])->fetchAssociative();
                $plan=json_decode($p['filing_batch'] ?? '{}',true);
                if ($plan && $p['filing_rule'] && $plan['generation']==$p['filing_generation'] && !$plan['discovered']) {
                    $rows=$this->db->executeQuery('SELECT f.id,i.id AS item FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id WHERE f.root_id=? AND f.user_id=? AND i.user_id=? AND f.id>? AND f.id<=? ORDER BY f.id LIMIT 64',[$root,$uid,$uid,$plan['after'],$plan['end']])->fetchAllAssociative();
                    foreach ($rows as $row) {
                        ManagedShelfEvents::changed($this->db,$uid,(int)$row['item'],['id'=>$root,'sync_epoch'=>$p['sync_epoch']]);
                        $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET filing_dirty=?,filing_run=?,filing_job=NULL,filing_state='pending' WHERE user_id=? AND item_id=?",[$p['filing_generation'],$plan['id'],$uid,$row['item']]);
                    }
                    $plan['enrolled']=($plan['enrolled'] ?? 0)+count($rows);
                    if ($rows) $plan['after']=(int)end($rows)['id'];
                    $plan['discovered']=count($rows)<64 || $plan['after']>=$plan['end'];
                    $this->db->executeStatement('UPDATE *PREFIX*library_roots SET filing_batch=?,filing_discover=? WHERE id=?',[json_encode($plan,JSON_THROW_ON_ERROR),(int)!$plan['discovered'],$root]);
                } else $this->db->executeStatement('UPDATE *PREFIX*library_roots SET filing_discover=0 WHERE id=?',[$root]);
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        }
    }

    public function counts(int $root,array $plan): array {
        $rows=$this->db->executeQuery("SELECT CASE
                WHEN f.id IS NULL AND s.filing_state='pending' THEN 'skipped'
                WHEN s.filing_state='pending' AND receipt.status IN ('moved','already') THEN receipt.status
                WHEN s.filing_state='pending' AND receipt.status IN ('attention','cleanup','blocked','failed','skipped','conflict','collision','excluded') THEN 'attention'
                ELSE s.filing_state END AS outcome, COUNT(*) AS n
            FROM *PREFIX*library_shelf_sync s LEFT JOIN *PREFIX*library_items i ON i.id=s.item_id AND i.user_id=s.user_id
            LEFT JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.root_id=s.root_id AND f.user_id=s.user_id
            LEFT JOIN *PREFIX*library_filing_jobs job ON job.id=s.filing_job AND job.user_id=s.user_id
            LEFT JOIN *PREFIX*library_filing_rows receipt ON receipt.job_id=job.id AND receipt.item_id=s.item_id
            WHERE s.root_id=? AND s.filing_run=? GROUP BY outcome",[$root,$plan['id']])->fetchAllAssociative();
        $counts=array_map('intval',array_column($rows,'n','outcome'));
        // Items removed or transferred to another managed shelf no longer have a row in this cohort.
        $departed=max(0,($plan['enrolled'] ?? 0)-array_sum($counts));
        if ($departed) $counts['skipped']=($counts['skipped'] ?? 0)+$departed;
        return $counts;
    }
}
