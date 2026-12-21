<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OC\Files\Storage\Local;
use OCP\Files\Cache\IScanner;
use OCP\Files\Folder;
use OCP\IConfig;

final class DirectDiskScan {
    public function __construct(private IConfig $config) {}

    /** @return list<int> Explicit, administrator-selected Library root IDs. */
    public function rootIds(): array {
        $ids = explode(',', $this->config->getAppValue('library', 'direct_disk_root_ids', ''));
        return array_map('intval', array_filter(array_map('trim', $ids),
            static fn (string $id): bool => ctype_digit($id) && (int)$id > 0));
    }

    public function configure(int $root, bool $enabled, \OCP\Lock\ILockingProvider $locks): void {
        $key = 'library/direct-disk-settings';
        $locks->acquireLock($key, $locks::LOCK_EXCLUSIVE);
        try {
            $ids = array_diff($this->rootIds(), [$root]);
            if ($enabled) $ids[] = $root;
            $this->config->setAppValue('library', 'direct_disk_root_ids', implode(',', $ids));
        } finally {
            $locks->releaseLock($key, $locks::LOCK_EXCLUSIVE);
        }
    }

    public function lastRefresh(int $root): int {
        return (int)$this->config->getAppValue('library', 'disk_refresh_'.$root, '0');
    }

    public function refreshed(int $root): void {
        $this->config->setAppValue('library', 'disk_refresh_'.$root, (string)time());
    }

    public function supports(Folder $folder): bool {
        return $folder->getMountPoint()->getMountType() === 'external'
            && $folder->getStorage()->instanceOfStorage(Local::class);
    }

    public function refresh(Folder $folder,array $excludedPaths=[]): void {
        $storage = $folder->getStorage();
        $path = $folder->getInternalPath();
        if (!$this->supports($folder)
            || !$storage->is_dir($path) || !$storage->isReadable($path)) {
            throw new \RuntimeException('Configured Local shelf is unavailable or unreadable');
        }
        $scanner = $storage->getScanner();
        $absolute = rtrim($folder->getPath(),'/');
        $nested = array_filter($excludedPaths,static fn($child)=>str_starts_with($child,$absolute.'/'));
        $depth = $nested ? IScanner::SCAN_SHALLOW : IScanner::SCAN_RECURSIVE;
        if ($scanner->scan($path, $depth, IScanner::REUSE_ETAG) === null
            || !$storage->is_dir($path) || !$storage->isReadable($path)) {
            throw new \RuntimeException('Configured Local shelf became unavailable during Files cache refresh');
        }
        if ($nested) foreach ($folder->getDirectoryListing() as $child) {
            if ($child instanceof Folder && !in_array($child->getPath(),$nested,true) && $child->getStorage()->getId()===$storage->getId()) {
                $this->refresh($child,$nested);
            }
        }
    }
}
