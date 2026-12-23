<?php
declare(strict_types=1);
namespace OCA\Library\Service;
use OCP\IDBConnection;
use OCP\IConfig;
use OCP\BackgroundJob\IJobList;
use OCA\Library\BackgroundJob\ScanJob;

final class LibraryCleanupService {
    public function __construct(private IDBConnection $db, private IConfig $config, private IJobList $jobs, private ?AuthorPhotoService $authorPhotos = null,private ?\OCP\Files\IAppData $appData = null) {}
    /** One-time, bounded repair for index rows left by older deletion and edit paths. */
    public function orphanRepairPending(): bool {
        return (int)$this->config->getAppValue('library', 'orphan_index_repair_table', '0') < 3;
    }

    public function repairOrphanIndexes(int $limit = 20000): int {
        $tables = ['library_item_identifiers', 'library_item_facets', 'library_item_search_grams'];
        $tableNumber = (int)$this->config->getAppValue('library', 'orphan_index_repair_table', '0');
        if ($tableNumber >= count($tables)) return 0;
        $table = $tables[max(0, $tableNumber)];
        $cursor = max(0, (int)$this->config->getAppValue('library', 'orphan_index_repair_cursor', '0'));
        $result = $this->db->executeQuery('SELECT id FROM *PREFIX*' . $table . ' WHERE id>? ORDER BY id LIMIT ' . max(1, min(20000, $limit)), [$cursor]);
        $ids = array_map('intval', array_column($result->fetchAll(), 'id'));
        $result->closeCursor();
        if ($ids === []) {
            $this->config->setAppValue('library', 'orphan_index_repair_table', (string)($tableNumber + 1));
            $this->config->setAppValue('library', 'orphan_index_repair_cursor', '0');
            return 0;
        }
        $end = max($ids);
        $result = $this->db->executeQuery('SELECT d.id FROM *PREFIX*' . $table . ' d LEFT JOIN *PREFIX*library_items i '
            . 'ON i.id=d.item_id AND i.user_id=d.user_id WHERE d.id>? AND d.id<=? AND i.id IS NULL', [$cursor, $end]);
        $orphans = array_map('intval', array_column($result->fetchAll(), 'id'));
        $result->closeCursor();
        foreach (array_chunk($orphans, 400) as $chunk) {
            $this->db->executeStatement('DELETE FROM *PREFIX*' . $table . ' WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk);
        }
        $this->config->setAppValue('library', 'orphan_index_repair_cursor', (string)$end);
        return count($ids);
    }
    public function legacyAuthorBackfillPending(): bool {
        return $this->config->getAppValue('library', 'legacy_author_json_done', '0') !== '1';
    }

    /** Inspect a bounded primary-key range once. Current writers always supply authors_json. */
    public function backfillLegacyAuthorPage(ItemService $items): int {
        $cursor = (int)$this->config->getAppValue('library', 'legacy_author_json_cursor', '0');
        $end = (int)$this->db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE id>? ORDER BY id LIMIT 1 OFFSET 4095', [$cursor])->fetchOne();
        if ($end === 0) {
            $end = (int)$this->db->executeQuery('SELECT MAX(id) FROM *PREFIX*library_items')->fetchOne();
        }
        if ($end <= $cursor) {
            $this->config->setAppValue('library', 'legacy_author_json_done', '1');
            return 0;
        }
        $processed = $items->backfillAuthors(200, null, $cursor, $end);
        if ($processed < 200) $this->config->setAppValue('library', 'legacy_author_json_cursor', (string)$end);
        return $processed;
    }

    /** At most 500 expired approvals per run. Recheck expiry so concurrent transitions survive. */
    public function expireHistory(int $limit = 500): int {
        $now = time(); $qb = $this->db->getQueryBuilder();
        $result = $qb->select('id')->from('library_inference_batches')
            ->where($qb->expr()->lte('expires_at', $qb->createNamedParameter($now)))
            ->orderBy('expires_at', 'ASC')->setMaxResults(max(1, min(500, $limit)))->executeQuery();
        $ids = []; while ($row = $result->fetch()) $ids[] = $row['id']; $result->closeCursor();
        $deleted = 0;
        foreach ($ids as $id) {
            $qb = $this->db->getQueryBuilder();
            $deleted += $qb->delete('library_inference_batches')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
                ->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($now)))->executeStatement();
        }
        return $deleted;
    }
    /** Expired folder results are removed in bounded chunks, without touching metadata. */
    public function expireAnalyses(): int {
        $deleted = 0;
        $q=$this->db->getQueryBuilder(); $r=$q->select('id','user_id')->from('library_infer_jobs')->where($q->expr()->lte('expires_at',$q->createNamedParameter(time())))->orderBy('expires_at','ASC')->setMaxResults(5)->executeQuery(); $jobs=$r->fetchAll(); $r->closeCursor();
        foreach ($jobs as $job) {
            $q=$this->db->getQueryBuilder(); $r=$q->select('item_id')->from('library_infer_results')->where($q->expr()->eq('job_id',$q->createNamedParameter($job['id'])))->setMaxResults(400)->executeQuery(); $ids=array_map('intval',array_column($r->fetchAll(),'item_id')); $r->closeCursor();
            if ($ids) { $q=$this->db->getQueryBuilder(); $deleted += $q->delete('library_infer_results')->where($q->expr()->eq('job_id',$q->createNamedParameter($job['id'])))->andWhere($q->expr()->in('item_id',$q->createNamedParameter($ids,\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement(); }
            $q=$this->db->getQueryBuilder(); $r=$q->select($q->func()->count('*','total'))->from('library_infer_results')->where($q->expr()->eq('job_id',$q->createNamedParameter($job['id'])))->executeQuery(); $count=$r->fetchOne(); $r->closeCursor();
            if (!(int)$count) { $q=$this->db->getQueryBuilder(); $deleted += $q->delete('library_infer_jobs')->where($q->expr()->eq('id',$q->createNamedParameter($job['id'])))->andWhere($q->expr()->lte('expires_at',$q->createNamedParameter(time())))->executeStatement(); }
        }
        return $deleted;
    }
    /** Bounded expiry of private duplicate snapshots. Decisions survive a discarded scan. */
    public function expireDuplicates(): int {
        $deleted = 0;
        $q=$this->db->getQueryBuilder(); $r=$q->select('id')->from('library_dup_jobs')->where($q->expr()->lte('expires_at',$q->createNamedParameter(time())))->orderBy('expires_at','ASC')->setMaxResults(3)->executeQuery(); $jobs=array_column($r->fetchAll(),'id'); $r->closeCursor();
        foreach ($jobs as $id) {
            $this->db->beginTransaction();
            try {
            // Wait for an in-flight worker before pruning its expired snapshots.
            $q=$this->db->getQueryBuilder();
            if ($this->db->getDatabaseProvider()==='sqlite') $q->update('library_dup_jobs')->set('id',$q->createFunction('id'))->where($q->expr()->eq('id',$q->createNamedParameter($id)))->executeStatement();
            $q=$this->db->getQueryBuilder(); $q->select('id')->from('library_dup_jobs')->where($q->expr()->eq('id',$q->createNamedParameter($id)))->andWhere($q->expr()->lte('expires_at',$q->createNamedParameter(time())));
            if ($this->db->getDatabaseProvider()!=='sqlite') $q->forUpdate();
            $r=$q->executeQuery(); $expired=$r->fetchOne(); $r->closeCursor();
            if (!$expired) { $this->db->commit(); continue; }
            $empty=true;
            foreach (['library_dup_keys'=>'item_id','library_dup_books'=>'item_id','library_dup_pairs'=>'pair_id'] as $table=>$column) {
                $q=$this->db->getQueryBuilder(); $r=$q->selectDistinct($column)->from($table)->where($q->expr()->eq('job_id',$q->createNamedParameter($id)))->setMaxResults(200)->executeQuery(); $ids=array_column($r->fetchAll(),$column); $r->closeCursor();
                if ($ids) { $empty=false; $q=$this->db->getQueryBuilder(); $deleted += $q->delete($table)->where($q->expr()->eq('job_id',$q->createNamedParameter($id)))->andWhere($q->expr()->in($column,$q->createNamedParameter($ids,\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement(); }
            }
            if ($empty) { $q=$this->db->getQueryBuilder(); $deleted += $q->delete('library_dup_jobs')->where($q->expr()->eq('id',$q->createNamedParameter($id)))->executeStatement(); }
            $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        }
        return $deleted;
    }
    /** Account deletion removes app data only; it never touches publication files. */
    public function deleteAccount(string $uid): void {
        if ($uid === '') throw new \InvalidArgumentException('missing_user');
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('DELETE FROM *PREFIX*library_shelf_sync WHERE user_id=?',[$uid]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_file_sync_rows WHERE run_id IN (SELECT id FROM *PREFIX*library_file_sync WHERE user_id=?)',[$uid]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_file_sync WHERE user_id=?',[$uid]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_naming_rows WHERE run_id IN (SELECT id FROM *PREFIX*library_naming_runs WHERE user_id=?)', [$uid]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_share_books WHERE grant_id IN '
                . '(SELECT id FROM *PREFIX*library_root_shares WHERE owner_user_id=? OR recipient_user_id=?)', [$uid, $uid]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_root_shares WHERE owner_user_id=? OR recipient_user_id=?', [$uid, $uid]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_shared_preferences WHERE user_id=? OR item_id IN '
                . '(SELECT id FROM *PREFIX*library_items WHERE user_id=?)', [$uid, $uid]);
            // Entries inherit ownership from their list, not from a user_id column.
            $qb = $this->db->getQueryBuilder();
            $result = $qb->select('id')->from('library_lists')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))->executeQuery();
            $ids = []; while ($row = $result->fetch()) $ids[] = (int)$row['id']; $result->closeCursor();
            foreach ($ids as $id) {
                $qb = $this->db->getQueryBuilder(); $qb->delete('library_list_entries')->where($qb->expr()->eq('list_id', $qb->createNamedParameter($id)))->executeStatement();
            }
            $this->db->executeStatement('DELETE FROM *PREFIX*library_filing_rows WHERE job_id IN (SELECT id FROM *PREFIX*library_filing_jobs WHERE user_id=?)', [$uid]);
            foreach (['library_quality_filing','library_naming_events','library_naming_runs','library_ocr_state','library_ocr_tasks','library_filing_paths','library_filing_jobs','library_portable_rows','library_portable_jobs','library_writeback_jobs','library_genre_tree', 'library_genre_tree_state', 'library_topic_decisions', 'library_topic_links', 'library_topic_nodes', 'library_subject_topics', 'library_change_history', 'library_book_notes', 'library_inbox_state', 'library_curation_rows', 'library_curation_jobs', 'library_provider_files','library_provider_runs','library_lookup_jobs', 'library_scan_changes', 'library_scan_schedule', 'library_dup_hints', 'library_dup_terms', 'library_dup_index', 'library_dup_state', 'library_dup_keys', 'library_dup_books', 'library_dup_pairs', 'library_dup_choices', 'library_dup_jobs', 'library_infer_results', 'library_infer_jobs', 'library_inference_batches', 'library_item_facets', 'library_phrase_docs', 'library_name_search', 'library_item_search_grams', 'library_item_identifiers', 'library_items', 'library_editions', 'library_item_authors', 'library_authors', 'library_author_state', 'library_author_operations', 'library_author_tasks', 'library_item_series', 'library_series', 'library_series_state', 'library_series_operations', 'library_item_genres', 'library_genre_candidates', 'library_genre_mappings', 'library_genres', 'library_language_candidates', 'library_language_mappings', 'library_value_mappings', 'library_files', 'library_roots', 'library_scan_jobs', 'library_saved_collections', 'library_lists'] as $table) {
                $qb = $this->db->getQueryBuilder(); $qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        $this->authorPhotos?->deleteUser($uid);
        try { $this->appData?->getFolder('writeback-'.hash('sha256',$uid))->delete(); } catch (\OCP\Files\NotFoundException) {}
        foreach ([ScanJob::class, \OCA\Library\BackgroundJob\InferenceAnalysisJob::class, \OCA\Library\BackgroundJob\DuplicateJob::class, \OCA\Library\BackgroundJob\DuplicateIndexJob::class] as $class) {
        $arguments = [];
        foreach ($this->jobs->getJobsIterator($class, null, 0) as $job) {
            $argument = $job->getArgument();
            if (is_array($argument) && ($argument['userId'] ?? null) === $uid) $arguments[] = $argument;
        }
        foreach ($arguments as $argument) $this->jobs->remove($class, $argument);
        }
        foreach ($this->config->getUserKeys($uid, 'library') as $key) $this->config->deleteUserValue($uid, 'library', $key);
    }
}
