<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\BackgroundJob\ScanJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use OCA\Library\Metadata\PublicationMetadataService;

/** A bounded scheduler; actual file traversal is performed by the existing scan worker. */
final class ScheduledScanService {
    public const INTERVALS = [0, 3600, 21600, 86400];
    public const FULL_RECONCILIATION_SECONDS = 7 * 86400;
    private const MAX_PAGE_CONTINUATIONS = 100;
    public function __construct(
        private IDBConnection $db,
        private ScanJobService $scans,
        private IJobList $jobs,
        private IUserManager $users,
        private ITimeFactory $time,
        private LoggerInterface $logger,
        private ?ScanChangeJournal $changeJournal = null,
    ) {}

    public function status(string $uid): array {
        $r = $this->db->executeQuery('SELECT interval_seconds, next_run_at, last_job_id, last_full_at, last_full_revision, last_full_roots_hash FROM *PREFIX*library_scan_schedule WHERE user_id = ?', [$uid]);
        $row = $r->fetch(); $r->closeCursor();
        return ['interval' => (int)($row['interval_seconds'] ?? 0), 'nextRunAt' => (int)($row['next_run_at'] ?? 0), 'lastJobId' => (int)($row['last_job_id'] ?? 0), 'lastFullAt' => (int)($row['last_full_at'] ?? 0), 'lastFullRevision' => $row['last_full_revision'] ?? null, 'lastFullRootsHash' => $row['last_full_roots_hash'] ?? null];
    }

    private function lock(string $uid): void {
        if ($this->db->getDatabaseProvider() === 'sqlite') {
            $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET next_run_at = next_run_at WHERE user_id = ?', [$uid]);
        } else {
            $r = $this->db->executeQuery('SELECT user_id FROM *PREFIX*library_scan_schedule WHERE user_id = ? FOR UPDATE', [$uid]);
            $r->fetch(); $r->closeCursor();
        }
    }

    private function ensureSchedule(string $uid): void {
        $this->db->insertIfNotExist('*PREFIX*library_scan_schedule', ['user_id' => $uid, 'interval_seconds' => 0, 'next_run_at' => 0, 'last_job_id' => 0, 'last_full_at' => 0, 'last_full_revision' => null, 'last_full_roots_hash' => null], ['user_id']);
    }

    private function mixed(string $uid): bool {
        return (bool)$this->db->executeQuery('SELECT id FROM *PREFIX*library_roots WHERE user_id=? AND scan_interval IS NOT NULL LIMIT 1', [$uid])->fetchOne();
    }

    private function cancelQueued(string $uid, int $job): bool {
        return $this->db->executeStatement("UPDATE *PREFIX*library_scan_jobs SET status='cancelled', summary=?, finished_at=? WHERE user_id=? AND id=? AND status='queued'",
            ['Queued scheduled scan cancelled', $this->time->getTime(), $uid, $job]) > 0;
    }

    public function configureShelf(string $uid, int $root, ?int $interval): void {
        if ($interval !== null && !in_array($interval, self::INTERVALS, true)) throw new \InvalidArgumentException();
        $this->ensureSchedule($uid);
        $this->db->beginTransaction();
        try {
            $this->lock($uid);
            $row = $this->db->executeQuery('SELECT scan_interval,scan_job_id FROM *PREFIX*library_roots WHERE user_id=? AND id=?', [$uid,$root])->fetch();
            if (!$row) throw new \OutOfBoundsException();
            $old = isset($row['scan_interval']) ? (int)$row['scan_interval'] : null;
            if ($old !== $interval) {
                $now = $this->time->getTime();
                $state = $this->status($uid);
                if (!$this->mixed($uid) && $this->cancelQueued($uid,$state['lastJobId']) && $state['interval']) {
                    // The aggregate job has surrendered its claim. Other inherited shelves are still due.
                    $this->postpone($uid,$now);
                }
                $this->cancelQueued($uid,(int)$row['scan_job_id']);
                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_interval=?,scan_due_at=?,scan_job_id=0,scan_full_at=0 WHERE user_id=? AND id=?',
                    [$interval,$interval ? $now+$interval : 0,$uid,$root]);
                if (!$this->mixed($uid)) {
                    $pending = $this->db->executeQuery('SELECT MIN(scan_due_at) FROM *PREFIX*library_roots WHERE user_id=? AND enabled=TRUE AND scan_due_at>0', [$uid])->fetchOne();
                    if ($pending && $state['interval']) $this->postpone($uid, min((int)$pending,$state['nextRunAt']));
                    $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=0 WHERE user_id=?', [$uid]);
                }
                $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET last_full_at=0 WHERE user_id=?', [$uid]);
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function configure(string $uid, int $interval): array {
        if ($uid === '' || !in_array($interval, self::INTERVALS, true)) throw new \InvalidArgumentException('invalid_scan_interval');
        $this->ensureSchedule($uid);
        $this->db->beginTransaction();
        try {
            $this->lock($uid); $old = $this->status($uid);
            if ($old['interval'] !== $interval) {
                $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET interval_seconds = ?, next_run_at = ? WHERE user_id = ?', [$interval, $interval ? $this->time->getTime() + $interval : 0, $uid]);
            }
            if ($interval !== $old['interval'] && $this->mixed($uid)) {
                $inherited = $this->db->executeQuery('SELECT scan_job_id FROM *PREFIX*library_roots WHERE user_id=? AND scan_interval IS NULL AND scan_job_id>0', [$uid])->fetchAll();
                foreach ($inherited as $row) $this->cancelQueued($uid,(int)$row['scan_job_id']);
                $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=0,scan_job_id=0 WHERE user_id=? AND scan_interval IS NULL', [$uid]);
            }
            // Turning off cancels only our queued scan. A running scan can be cancelled in scan history.
            if ($interval === 0 && $old['lastJobId'] > 0) {
                $this->db->executeStatement('UPDATE *PREFIX*library_scan_jobs SET status = ?, summary = ?, finished_at = ? WHERE user_id = ? AND id = ? AND status = ?', ['cancelled', 'Queued scheduled scan cancelled', $this->time->getTime(), $uid, $old['lastJobId'], 'queued']);
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        return $this->status($uid);
    }

    public function runDue(): array {
        $now = $this->time->getTime();
        $r = $this->db->executeQuery('SELECT user_id FROM *PREFIX*library_scan_schedule WHERE next_run_at > 0 AND next_run_at <= ? ORDER BY next_run_at, user_id LIMIT 50', [$now]);
        $users = array_column($r->fetchAll(), 'user_id'); $r->closeCursor();
        $result = ['considered' => count($users), 'queued' => 0, 'deferred' => 0, 'skipped' => 0, 'errors' => 0];
        foreach ($users as $uid) {
            $this->db->beginTransaction();
            try {
                $this->lock($uid); $state = $this->status($uid);
                if (!$state['interval'] || !$state['nextRunAt'] || $state['nextRunAt'] > $now) { $this->db->commit(); continue; }
                $user = $this->users->get($uid);
                $r = $this->db->executeQuery('SELECT id FROM *PREFIX*library_roots WHERE user_id = ? AND enabled = TRUE LIMIT 1', [$uid]);
                $hasRoots = (bool)$r->fetchOne(); $r->closeCursor();
                if (!$user || !$user->isEnabled() || !$hasRoots) {
                    $this->postpone($uid, $now + $state['interval']); $result['skipped']++;
                } elseif ($this->mixed($uid)) {
                    $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=? WHERE user_id=? AND enabled=TRUE AND scan_interval IS NULL AND scan_due_at=0', [$now,$uid]);
                    $this->postpone($uid,$now+$state['interval']);
                } else {
                    $this->scans->recoverStaleRunningJobs($uid);
                    $r = $this->db->executeQuery('SELECT id FROM *PREFIX*library_scan_jobs WHERE user_id = ? AND status IN (?, ?) LIMIT 1', [$uid, 'queued', 'running']);
                    $active = (bool)$r->fetchOne(); $r->closeCursor();
                    if ($active) {
                        $this->postpone($uid, $now + 300); $result['deferred']++;
                    } else {
                        $scope = $this->needsFullReconciliation($uid, $state['lastFullAt'], $state['lastFullRevision'], $state['lastFullRootsHash'], $now) ? 'all' : 'incremental';
                        $job = $this->scans->queueJob($uid, $scope);
                        $this->jobs->add(ScanJob::class, ['userId' => $uid, 'jobId' => (int)$job['id'], 'scheduled' => true]);
                        $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET next_run_at = ?, last_job_id = ? WHERE user_id = ?', [$now + $state['interval'], (int)$job['id'], $uid]);
                        $result['queued']++;
                    }
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack(); $result['errors']++;
                $this->logger->error('Library scheduled scan could not be queued', ['user_id' => $uid, 'exception' => $e]);
            }
        }
        $due = $this->db->executeQuery('SELECT user_id, MIN(scan_due_at) AS due FROM *PREFIX*library_roots WHERE enabled=TRUE AND scan_due_at>0 AND scan_due_at<=? GROUP BY user_id ORDER BY due,user_id LIMIT 50', [$now])->fetchAll();
        foreach ($due as $entry) {
            $uid = $entry['user_id'];
            if (!in_array($uid,$users,true)) $result['considered']++;
            $this->db->beginTransaction();
            try {
                $this->lock($uid);
                $outcome = $this->dispatchShelf($uid,$now);
                $this->db->commit();
                $result[$outcome]++;
            } catch (\Throwable $e) {
                $this->db->rollBack(); $result['errors']++;
                $this->logger->error('Library scheduled shelf scan could not be queued', ['user_id'=>$uid,'exception'=>$e]);
            }
        }
        return $result;
    }

    private function dispatchShelf(string $uid, int $now): string {
        if (!$this->mixed($uid)) {
            $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=0 WHERE user_id=? AND scan_due_at>0', [$uid]);
            return 'skipped';
        }
        $root = $this->db->executeQuery('SELECT id,path,scan_interval,scan_full_at,scan_full_revision FROM *PREFIX*library_roots WHERE user_id=? AND enabled=TRUE AND scan_due_at>0 AND scan_due_at<=? ORDER BY scan_due_at,id LIMIT 1', [$uid,$now])->fetch();
        if (!$root) return 'skipped';
        $id = (int)$root['id'];
        $this->scans->recoverStaleRunningJobs($uid);
        $active = $this->db->executeQuery("SELECT id FROM *PREFIX*library_scan_jobs WHERE user_id=? AND status IN ('queued','running') LIMIT 1", [$uid])->fetchOne();
        $enabled = $this->users->get($uid)?->isEnabled();
        if ($active || !$enabled) {
            $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=? WHERE user_id=? AND scan_due_at>0 AND scan_due_at<=?', [$now+300,$uid,$now]);
            return $active ? 'deferred' : 'skipped';
        }
        $job = $this->scans->queueJob($uid,'root',$id);
        $full = $root['scan_full_revision'] !== self::currentRevision() || (int)$root['scan_full_at'] <= $now-self::FULL_RECONCILIATION_SECONDS;
        $this->jobs->add(ScanJob::class, ['userId'=>$uid,'jobId'=>(int)$job['id'],'scheduled'=>true,'shelfFull'=>$full,'shelfPath'=>$root['path']]);
        $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_job_id=?,scan_due_at=? WHERE user_id=? AND id=?',
            [(int)$job['id'],$root['scan_interval'] ? $now+(int)$root['scan_interval'] : 0,$uid,$id]);
        return 'queued';
    }

    public function finishShelf(string $uid,int $id,int $job,string $path,bool $full): void {
        $journal = $this->changeJournal ??= \OC::$server->get(ScanChangeJournal::class);
        $more = $journal->page($uid,'',1,$id) || $journal->page($uid,'',1,0);
        $this->db->beginTransaction();
        try {
            $this->lock($uid);
            if ($full) $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_full_at=?,scan_full_revision=? WHERE user_id=? AND id=? AND path=? AND scan_job_id=?',
                [$this->time->getTime(),self::currentRevision(),$uid,$id,$path,$job]);
            if ($more && $this->mixed($uid)) $this->db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=? WHERE user_id=? AND id=? AND scan_job_id=?', [$this->time->getTime(),$uid,$id,$job]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** Queue the next bounded journal page after successful acknowledgement. */
    public function continuePending(string $uid, string $cursor, int $depth): bool {
        $journal = $this->changeJournal ??= \OC::$server->get(ScanChangeJournal::class);
        if (!$journal->hasPending($uid)) return false;
        $this->db->beginTransaction();
        try {
            $this->lock($uid);
            $state = $this->status($uid);
            if ($state['interval'] <= 0 || $this->mixed($uid)) { $this->db->commit(); return false; }
            if ($depth >= self::MAX_PAGE_CONTINUATIONS) {
                $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET next_run_at=? WHERE user_id=?',
                    [$this->time->getTime() + 60, $uid]);
                $this->db->commit();
                return false;
            }
            $r = $this->db->executeQuery('SELECT id FROM *PREFIX*library_scan_jobs WHERE user_id=? AND status IN (?,?) LIMIT 1',
                [$uid, 'queued', 'running']);
            $active = $r->fetchOne() !== false;
            $r->closeCursor();
            if ($active || !$journal->hasPending($uid)) { $this->db->commit(); return false; }
            $job = $this->scans->queueJob($uid, 'incremental');
            $this->jobs->add(ScanJob::class, [
                'userId' => $uid, 'jobId' => (int)$job['id'], 'scheduled' => true,
                'journalCursor' => $cursor, 'continuationDepth' => $depth + 1,
            ]);
            $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET last_job_id=?,next_run_at=? WHERE user_id=?',
                [(int)$job['id'], $this->time->getTime() + $state['interval'], $uid]);
            $this->db->commit();
            return true;
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    private function postpone(string $uid, int $until): void {
        $this->db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET next_run_at = ? WHERE user_id = ?', [$until, $uid]);
    }

    public static function currentRevision(): string {
        return PublicationMetadataService::PIPELINE_REVISION . ':' . ItemService::SCANNER_INDEX_REVISION;
    }

    public static function rootsDigest(IDBConnection $db, string $uid): string {
        $r = $db->executeQuery('SELECT id,path FROM *PREFIX*library_roots WHERE user_id = ? AND enabled = TRUE ORDER BY id', [$uid]);
        $hash = hash_init('sha256');
        while ($row = $r->fetch()) hash_update($hash, (int)$row['id'] . "\0" . (string)$row['path'] . "\n");
        $r->closeCursor();
        return hash_final($hash);
    }

    private function needsFullReconciliation(string $uid, int $lastFullAt, ?string $revision, ?string $rootsHash, int $now): bool {
        return $lastFullAt <= 0 || $revision !== self::currentRevision()
            || $rootsHash !== self::rootsDigest($this->db, $uid)
            || $now - $lastFullAt >= self::FULL_RECONCILIATION_SECONDS;
    }
}
