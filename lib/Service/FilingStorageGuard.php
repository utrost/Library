<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\Files\Storage\IStorage;

/** Called by Nextcloud View after it locks both paths. Never replace a racing target. */
final class FilingStorageGuard extends \OC\Files\Storage\Wrapper\Wrapper {
    public function __construct(IStorage $storage, private string $target, private \Closure $check) {
        parent::__construct(['storage'=>$storage]);
    }
    private function write(string $path, callable $operation): bool {
        if ($path !== $this->target) return $operation();
        if ($this->file_exists($path)) throw new \DomainException('Destination already exists');
        return ($this->check)($operation);
    }
    public function rename(string $source, string $target): bool {
        return $this->write($target, fn() => parent::rename($source, $target));
    }
    public function copy(string $source, string $target): bool {
        return $this->write($target, fn() => parent::copy($source, $target));
    }
    public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
        if ($sourceStorage === $this) return $this->rename($sourceInternalPath, $targetInternalPath);
        return $this->write($targetInternalPath, fn() => parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath));
    }
    public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
        if ($sourceStorage === $this) return $this->copy($sourceInternalPath, $targetInternalPath);
        return $this->write($targetInternalPath, fn() => parent::copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath));
    }
    public function mkdir(string $path): bool {
        $created = $this->write($path, fn() => parent::mkdir($path));
        if ($path === $this->target && !$created) throw new \DomainException('Folder creation failed');
        return $created;
    }
}
