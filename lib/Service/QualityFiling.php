<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\{IDBConnection,IConfig};

/** Keep only confirmed path differences. All moves still use the normal live preview and approval. */
final class QualityFiling {
    public function __construct(private IDBConnection $db,private FilingTransfer $files,private SavedBookFiling $filing,private ItemService $items,private IConfig $config) {}

    public static function changed(array $before,array $after): bool {
        return $before['title']!==$after['title'] || substr((string)$before['publicationDate'],0,4)!==substr((string)$after['publicationDate'],0,4)
            || ($before['authors'] ?? [])!==($after['authors'] ?? [])
            || ($before['canonicalAuthors'] ?? [])!==($after['canonicalAuthors'] ?? []);
    }

    /** Caller holds the item lock, including during a bounded historical check. */
    public function assess(string $uid,array $item,?array $before=null,?string $syncRun=null): void {
        $id=(int)$item['id'];
        $root=$this->db->executeQuery('SELECT r.id,r.enabled,r.filing_generation,r.filing_rule FROM *PREFIX*library_roots r JOIN *PREFIX*library_files f ON f.root_id=r.id AND f.user_id=r.user_id WHERE r.user_id=? AND f.id=?',
            [$uid,$item['libraryFileId']])->fetchAssociative();
        $old=$this->db->executeQuery('SELECT * FROM *PREFIX*library_quality_filing WHERE user_id=? AND item_id=?',[$uid,$id])->fetchAssociative();
        $context=$old && $old['source_path']===$item['cachedPath'] && (int)$old['file_id']===(int)$item['fileId'] ? json_decode($old['context'],true,flags:JSON_THROW_ON_ERROR) : null;
        $ready=false;
        try {
            if ($root && $root['enabled']) {
                $previous=$context['previous'] ?? [];
                if ($before) $previous=array_merge($previous,$this->files->inlineOrigin($uid,$before));
                $sources=$this->db->executeQuery('SELECT source_name FROM *PREFIX*library_item_authors WHERE user_id=? AND item_id=? ORDER BY position',[$uid,$id])->fetchFirstColumn();
                $previous=array_values(array_unique(array_filter([...$previous,...$sources])));
                $filenameOnly=$context['filenameOnly'] ?? empty($previous);
                if ($before) {
                    $sameAuthors=array_column($before['canonicalAuthors'] ?? [],'id')===array_column($item['canonicalAuthors'] ?? [],'id');
                    $filenameOnly=$sameAuthors && ($context['filenameOnly'] ?? true);
                }
                $rename='current-shelf';
                $preview=$this->files->inlinePreview($uid,$id,[],$filenameOnly,$rename,$previous);
                if (($preview['reason'] ?? '')==='pattern' && !$root['filing_rule']) {
                    $rename='author-title-year';
                    $preview=$this->files->inlinePreview($uid,$id,[],$filenameOnly,$rename,$previous);
                }
                $ready=$preview['state']==='ready' && $preview['source']!==$preview['target'];
            }
        } catch (\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) {
            // Files can become unavailable between scan, edit and review.
        }
        if ($old) $this->db->executeStatement('DELETE FROM *PREFIX*library_quality_filing WHERE user_id=? AND item_id=?',[$uid,$id]);
        if (!$ready) return;
        $syncRun ??= $context['syncRun'] ?? null;
        $this->db->executeStatement('INSERT INTO *PREFIX*library_quality_filing (item_id,user_id,root_id,file_id,rule_generation,source_path,target_path,context) VALUES (?,?,?,?,?,?,?,?)',
            [$id,$uid,$root['id'],$item['fileId'],$root['filing_generation'],$preview['source'],$preview['target'],json_encode(compact('previous','filenameOnly','syncRun'),JSON_THROW_ON_ERROR)]);
    }

    public function checkBook(string $uid,int $id): void {
        $this->db->beginTransaction();
        try {
            ItemWriteLock::lock($this->db,$uid,$id);
            $item=$this->items->findItem($uid,$id);
            if ($item) $this->assess($uid,$item);
            $this->db->commit();
        } catch (\OutOfBoundsException) { $this->db->rollBack(); } // Deleted during discovery.
        catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** The shelf worker gradually checks old edits and filing convention changes without walking Files. */
    public function background(): void {
        if ((int)$this->config->getAppValue('library','quality_filing_next','0')>time()) return;
        $after=(int)$this->config->getAppValue('library','quality_filing_after','0');
        $rows=$this->db->executeQuery("SELECT i.id,i.user_id,i.user_edited,f.root_id,r.filing_rule,
                EXISTS (SELECT 1 FROM *PREFIX*library_item_authors l JOIN *PREFIX*library_authors a ON a.id=l.author_id AND a.user_id=l.user_id
                    WHERE l.item_id=i.id AND l.user_id=i.user_id AND a.display_name<>l.source_name) AS author_changed
            FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
            JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.user_id=i.user_id
            WHERE i.id>? AND r.enabled=TRUE AND i.marked_for_deletion_at IS NULL AND f.scan_status NOT IN ('missing','sidecar')
            ORDER BY i.id LIMIT 64",[$after])->fetchAllAssociative();
        $deadline=microtime(true)+2;
        foreach ($rows as $row) {
            $after=(int)$row['id'];
            if ($row['user_edited'] || $row['filing_rule'] || $row['author_changed']) $this->checkBook($row['user_id'],$after);
            if (microtime(true)>=$deadline) break;
        }
        if (!$rows) $this->config->setAppValue('library','quality_filing_next',(string)(time()+86400));
        $this->config->setAppValue('library','quality_filing_after',(string)($rows ? $after : 0));
    }

    public function offer(string $uid,array $book,array $context): array {
        return $this->filing->fromContext($uid,$book,$context['previous'],$context['filenameOnly'],$context['syncRun']);
    }
}
