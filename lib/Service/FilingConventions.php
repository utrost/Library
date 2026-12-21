<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;

final class FilingConventions {
    public const LOCK='library-filing-conventions';
    public function __construct(private IDBConnection $db, private ILockingProvider $locks, private FilingConvention $renderer) {}

    public function assignmentOptions(): array {
        return $this->db->executeQuery('SELECT id,name,revision FROM *PREFIX*library_filing_rules ORDER BY name,id')->fetchAllAssociative();
    }

    /** Admin callers see only shelf identifiers and user-supplied labels. */
    public function inventory(string $owner='',int $after=0): array {
        $rules=$this->db->executeQuery('SELECT c.*, (SELECT COUNT(*) FROM *PREFIX*library_roots r WHERE r.filing_rule=c.id) AS assignments FROM *PREFIX*library_filing_rules c ORDER BY c.name,c.id')->fetchAllAssociative();
        foreach ($rules as &$r) $r['definition']=json_decode($r['definition'],true,16,JSON_THROW_ON_ERROR);
        $shelves=$this->db->executeQuery('SELECT id,user_id,label,enabled,filing_rule,filing_generation FROM *PREFIX*library_roots WHERE id>?'.($owner!==''?' AND user_id=?':'').' ORDER BY id LIMIT 51',$owner!=='' ? [$after,$owner] : [$after])->fetchAllAssociative();
        $more=count($shelves)>50;
        if ($more) array_pop($shelves);
        return ['rules'=>$rules,'shelves'=>$shelves,'more'=>$more];
    }

    private function mutate(callable $fn): mixed {
        $this->locks->acquireLock(self::LOCK,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $this->db->beginTransaction();
            try { $result=$fn(); $this->db->commit(); return $result; }
            catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        } finally { $this->locks->releaseLock(self::LOCK,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    public function save(int $id,int $revision,string $name,array $definition): int {
        $name=trim($name);
        if ($name==='' || mb_strlen($name)>120) throw new \InvalidArgumentException('Enter a convention name');
        $json=json_encode($this->renderer->validate($definition),JSON_THROW_ON_ERROR);
        return $this->mutate(function() use ($id,$revision,$name,$json) {
            if (!$id) {
                $qb=$this->db->getQueryBuilder();
                $qb->insert('library_filing_rules')->values(['name'=>$qb->createNamedParameter($name),'definition'=>$qb->createNamedParameter($json),'revision'=>$qb->createNamedParameter(1)])->executeStatement();
                return (int)$qb->getLastInsertId();
            }
            if ($this->db->executeStatement('UPDATE *PREFIX*library_filing_rules SET name=?,definition=?,revision=revision+1 WHERE id=? AND revision=?',[$name,$json,$id,$revision])!==1) throw new \DomainException('Convention changed. Reload and try again.');
            $this->invalidate('filing_rule=?',[$id]);
            return $id;
        });
    }

    private function invalidate(string $where,array $args): void {
        // Existing files establish a fresh filing baseline. Preserve independent metadata and custom-location evidence.
        $this->db->executeStatement('UPDATE *PREFIX*library_roots SET filing_generation=filing_generation+1,sync_cursor=0,filing_batch=NULL,filing_discover=0,filing_cutoff=(SELECT COALESCE(MAX(f.id),0) FROM *PREFIX*library_files f WHERE f.root_id=*PREFIX*library_roots.id) WHERE '.$where,$args);
    }

    public function remove(int $id,int $revision): void {
        $this->mutate(function() use($id,$revision) {
            if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*library_roots WHERE filing_rule=? LIMIT 1',[$id])->fetchOne()) throw new \DomainException('Unassign this convention before deleting it.');
            if ($this->db->executeStatement('DELETE FROM *PREFIX*library_filing_rules WHERE id=? AND revision=?',[$id,$revision])!==1) throw new \DomainException('Convention changed. Reload and try again.');
        });
    }

    public function assign(int $root,int $generation,int $rule,int $revision): void {
        $this->mutate(function() use($root,$generation,$rule,$revision) {
            if ($rule && !$this->db->executeQuery('SELECT 1 FROM *PREFIX*library_filing_rules WHERE id=? AND revision=?',[$rule,$revision])->fetchOne()) throw new \DomainException('Convention changed. Reload and try again.');
            $old=$this->db->executeQuery('SELECT filing_rule FROM *PREFIX*library_roots WHERE id=? AND filing_generation=?',[$root,$generation])->fetchOne();
            if ($old===false) throw new \DomainException('Shelf assignment changed. Reload and try again.');
            if ((int)$old===$rule) return;
            $this->db->executeStatement('UPDATE *PREFIX*library_roots SET filing_rule=? WHERE id=?',[$rule,$root]);
            $this->invalidate('id=?',[$root]);
        });
    }

    public function effective(string $uid,int $root): ?array {
        $r=$this->db->executeQuery('SELECT c.id,c.name,c.revision,c.definition,r.filing_generation,r.filing_cutoff,r.path FROM *PREFIX*library_roots r JOIN *PREFIX*library_filing_rules c ON c.id=r.filing_rule WHERE r.enabled=TRUE AND r.user_id=? AND r.id=?',[$uid,$root])->fetchAssociative();
        if (!$r) return null;
        $r['definition']=json_decode($r['definition'],true,16,JSON_THROW_ON_ERROR);
        return $r;
    }
}
