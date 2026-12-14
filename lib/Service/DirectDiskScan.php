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

    public function supports(Folder $folder): bool {
        return $folder->getMountPoint()->getMountType() === 'external'
            && $folder->getStorage()->instanceOfStorage(Local::class);
    }

    public function refresh(Folder $folder): void {
        $storage = $folder->getStorage();
        $path = $folder->getInternalPath();
        if (!$this->supports($folder)
            || !$storage->is_dir($path) || !$storage->isReadable($path)) {
            throw new \RuntimeException('Configured Local shelf is unavailable or unreadable');
        }
        $scanner = $storage->getScanner();
        if ($scanner->scan($path, IScanner::SCAN_RECURSIVE, IScanner::REUSE_ETAG) === null
            || !$storage->is_dir($path) || !$storage->isReadable($path)) {
            throw new \RuntimeException('Configured Local shelf became unavailable during Files cache refresh');
        }
    }
}
