<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IConfig;
use OCP\Server;

final class OperationRetention {
    /** Mark finished work for the existing bounded cleaners. Active approvals and retries remain usable. */
    public static function finishReviews(\OCP\IDBConnection $db): void {
        if (!self::workingOnly()) return;
        $db->executeStatement("UPDATE *PREFIX*library_curation_jobs SET expires_at=0 WHERE expires_at>0 AND status IN ('complete','cancelled','undone')");
        $db->executeStatement("UPDATE *PREFIX*library_inference_batches SET expires_at=0 WHERE expires_at>0 AND status IN ('applied','undone')");
        $db->executeStatement("UPDATE *PREFIX*library_infer_jobs SET expires_at=0 WHERE expires_at>0 AND (status IN ('cancelled','failed') OR
            (status IN ('completed','limited') AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_infer_results r
            WHERE r.job_id=*PREFIX*library_infer_jobs.id AND r.status IN ('ready','conflict'))))");
        $db->executeStatement("UPDATE *PREFIX*library_dup_jobs SET expires_at=0 WHERE expires_at>0 AND (status IN ('cancelled','failed') OR
            (status IN ('completed','limited') AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_dup_pairs p
            WHERE p.job_id=*PREFIX*library_dup_jobs.id AND p.decision='unreviewed')))");
    }

    /** Installed sites opt in explicitly because switching discards existing undo data. */
    public static function workingOnly(): bool {
        return Server::get(IConfig::class)->getAppValue('library','working_data_only','0') === '1';
    }
}
