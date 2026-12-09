<?php
declare(strict_types=1);

namespace OCP\Files { interface IAppData {} }
namespace OCP\Lock { interface ILockingProvider { public const LOCK_EXCLUSIVE = 2; } }
namespace OCP\DB {
    class Exception extends \Exception {
        public const REASON_LOCK_WAIT_TIMEOUT = 15;
        public function getReason(): ?int { return $this->getCode(); }
    }
}

namespace {
    use OCA\Library\Service\CoverThumbnailService;
    use OCP\DB\Exception as DatabaseException;
    use OCP\Lock\ILockingProvider;
    require_once __DIR__ . '/../../lib/Service/CoverThumbnailService.php';

    $provider = new class implements ILockingProvider {
        public ?string $owner = null;
        public array $acquireFailures = [];
        public array $releaseFailures = [];
        public int $releaseCalls = 0;
        public function acquireLock(string $key, int $type): void {
            if ($failure = array_shift($this->acquireFailures)) throw $failure;
            if ($this->owner !== null || $type !== self::LOCK_EXCLUSIVE) throw new \RuntimeException('Already locked');
            $this->owner = $key;
        }
        public function releaseLock(string $key, int $type): void {
            $this->releaseCalls++;
            if ($this->owner !== $key || $type !== self::LOCK_EXCLUSIVE) throw new \RuntimeException('Not owned');
            if ($failure = array_shift($this->releaseFailures)) throw $failure;
            $this->owner = null;
        }
    };
    $service = new CoverThumbnailService(new class implements \OCP\Files\IAppData {}, $provider);
    $timeout = new DatabaseException('lock timeout', DatabaseException::REASON_LOCK_WAIT_TIMEOUT);
    $provider->acquireFailures = [$timeout];
    $lock = $service->acquireBuildLock('reader', 12);
    if (!$lock['waited']) throw new \RuntimeException('Waited acquisition was reported as immediate');
    $provider->releaseFailures = array_fill(0, 5, $timeout);
    $service->releaseBuildLock($lock['key']);
    $next = $service->acquireBuildLock('reader', 12);
    if ($next['waited'] || $next['key'] !== $lock['key']) throw new \RuntimeException('Cover lock was stranded');

    foreach ([[new DatabaseException('unrelated database error', 6), 1], [$timeout, 60]] as [$error, $failures]) {
        $provider->releaseCalls = 0;
        $provider->releaseFailures = array_fill(0, $failures, $error);
        try {
            $service->releaseBuildLock($next['key']);
            throw new \RuntimeException('Expected release to fail');
        } catch (DatabaseException $actual) {
            $calls = $provider->releaseCalls;
            $bounded = $error === $timeout ? $calls > 1 && $calls < $failures : $calls === 1;
            if ($actual !== $error || !$bounded || $provider->owner !== $next['key']) {
                throw new \RuntimeException('Unexpected release retry or loss of lock ownership');
            }
        }
    }
    $provider->releaseFailures = [];
    $service->releaseBuildLock($next['key']);
    echo "Thumbnail lock contention and release recovery passed\n";
}
