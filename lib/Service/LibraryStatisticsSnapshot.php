<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\BackgroundJob\LibraryStatisticsJob;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/** Keep whole-catalogue aggregation off the Statistics request path. */
final class LibraryStatisticsSnapshot {
    private const SNAPSHOT = 'statistics_snapshot_v1';
    private const REQUESTED = 'statistics_requested';
    private const FAILED = 'statistics_failed';
    private const TTL = 900;

    public function __construct(private IConfig $config, private IJobList $jobs, private ILockingProvider $locks,
        private LibraryStatisticsService $statistics, private LoggerInterface $logger) {}

    public function read(string $uid): array {
        $snapshot = json_decode($this->config->getUserValue($uid,'library',self::SNAPSHOT,'{}'),true);
        $at = (int)($snapshot['updatedAt'] ?? 0);
        $data = $snapshot['data'] ?? null;
        $now = time();
        if ($data !== null && $at > $now-self::TTL && gmdate('Y-m',$at) === gmdate('Y-m',$now)) {
            return ['data'=>$data,'updatedAt'=>$at,'pending'=>false,'failed'=>false];
        }
        $failed = (int)$this->config->getUserValue($uid,'library',self::FAILED,'0');
        if ($failed > $now-60) return ['data'=>$data,'updatedAt'=>$at,'pending'=>false,'failed'=>true];

        $key = self::lockKey($uid);
        try {
            $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE);
            try {
                $requested = (int)$this->config->getUserValue($uid,'library',self::REQUESTED,'0');
                if ($requested <= $now-self::TTL) {
                    $this->config->setUserValue($uid,'library',self::REQUESTED,(string)$now);
                    try {
                        $this->jobs->add(LibraryStatisticsJob::class,['uid'=>$uid]);
                    } catch (\Throwable $error) {
                        $this->config->deleteUserValue($uid,'library',self::REQUESTED);
                        throw $error;
                    }
                }
            } finally { $this->locks->releaseLock($key,ILockingProvider::LOCK_EXCLUSIVE); }
        } catch (LockedException) {
            // Another request is scheduling the same refresh.
        } catch (\Throwable $error) {
            $this->logger->warning('Library statistics refresh could not be queued',['exception_class'=>$error::class]);
            return ['data'=>$data,'updatedAt'=>$at,'pending'=>false,'failed'=>true];
        }
        return ['data'=>$data,'updatedAt'=>$at,'pending'=>true,'failed'=>false];
    }

    private static function lockKey(string $uid): string {
        return 'library-statistics-' . hash('sha256',$uid);
    }

    public function refresh(string $uid): array {
        $key = self::lockKey($uid);
        $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $start = time();
            $data = $this->statistics->overview($uid,new \DateTimeImmutable('@'.$start));
            $this->config->setUserValue($uid,'library',self::SNAPSHOT,
                json_encode(['updatedAt'=>$start,'data'=>$data],JSON_THROW_ON_ERROR));
            $this->config->deleteUserValue($uid,'library',self::FAILED);
            return $data;
        } catch (\Throwable $error) {
            $this->config->setUserValue($uid,'library',self::FAILED,(string)time());
            throw $error;
        } finally {
            try { $this->config->deleteUserValue($uid,'library',self::REQUESTED); }
            finally { $this->locks->releaseLock($key,ILockingProvider::LOCK_EXCLUSIVE); }
        }
    }
}
