<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\SyncCapacityException;
use OCP\IConfig;
use OCP\Lock\{ILockingProvider,LockedException};

/** Shared admission for publication staging across owners, app servers and workers. */
final class SyncStaging {
    private const LOCK='library-publication-staging';
    private const LANES=2;
    private const GROWTH=8388608;

    public function __construct(private ILockingProvider $locks,private IConfig $config) {}

    public function volumes(string $temp): array {
        $directory=dirname($temp);
        $data=$this->config->getSystemValueString('datadirectory');
        clearstatcache();
        return ['temp'=>disk_free_space($directory),'backup'=>disk_free_space($data),
            'shared'=>stat($directory)['dev']===stat($data)['dev'],
            'floor'=>max(0,(int)$this->config->getAppValue('library','file_sync_min_free_bytes','1073741824'))];
    }

    public function fits(array $volumes,int $size,bool $retain,int $lanes=1): bool {
        $need=$lanes*(2*$size+self::GROWTH);
        $requiredTemp=$retain && $volumes['shared'] ? 2*$need : $need;
        return $volumes['temp']!==false && $volumes['temp']-$volumes['floor']>=$requiredTemp
            && (!$retain || ($volumes['backup']!==false && $volumes['backup']-$volumes['floor']>=$need));
    }

    /** Return a release callback held until temporary copies and retained candidates have been accounted for. */
    public function reserve(string $temp,int $size,bool $retain): \Closure {
        $volumes=$this->volumes($temp);
        $parallel=$this->fits($volumes,$size,$retain,self::LANES);
        $type=$parallel ? ILockingProvider::LOCK_SHARED : ILockingProvider::LOCK_EXCLUSIVE;
        $this->locks->acquireLock(self::LOCK,$type);
        $lane=null;
        try {
            if (!$this->fits($this->volumes($temp),$size,$retain,$parallel ? self::LANES : 1)) {
                throw new SyncCapacityException('insufficient_space',$size,$retain);
            }
            if ($parallel) {
                for ($i=0;$i<self::LANES;$i++) {
                    $key=self::LOCK.'-'.$i;
                    try { $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE); $lane=$key; break; }
                    catch (LockedException $error) { if ($i===self::LANES-1) throw $error; }
                }
            }
        } catch (\Throwable $error) {
            $this->locks->releaseLock(self::LOCK,$type);
            throw $error;
        }
        return function() use($lane,$type): void {
            try { if ($lane!==null) $this->locks->releaseLock($lane,ILockingProvider::LOCK_EXCLUSIVE); }
            finally { $this->locks->releaseLock(self::LOCK,$type); }
        };
    }
}
