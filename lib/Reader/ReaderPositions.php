<?php

declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Lock\ILockingProvider;

/** One small, private location per visited publication. Opening a book never lists the user's history. */
final class ReaderPositions {
    public function __construct(private IAppData $data, private ILockingProvider $locks) {}

    private function folder(string $uid, bool $create = false): ISimpleFolder {
        $name = 'reader-positions-' . hash('sha256', $uid);
        try {
            return $this->data->getFolder($name);
        } catch (NotFoundException $e) {
            if (!$create) throw $e;
            return $this->data->newFolder($name);
        }
    }

    /** One folder lookup per archive worker. Avoid probing every book when no legacy store exists. */
    private array $archiveFolders = [];

    public function hasLegacyPosition(string $uid, int $itemId): bool {
        if (!array_key_exists($uid,$this->archiveFolders)) {
            try { $this->archiveFolders[$uid] = $this->folder($uid); }
            catch (NotFoundException) { $this->archiveFolders[$uid] = null; }
        }
        return $this->archiveFolders[$uid]?->fileExists($itemId . '.json') ?? false;
    }

    public function get(string $uid, int $itemId): string {
        try {
            return $this->folder($uid)->getFile($itemId . '.json')->getContent();
        } catch (NotFoundException) {
            return '';
        }
    }

    /** Compare and save under one short lock so an older browser cannot overwrite a more recent visit. */
    public function save(string $uid, int $itemId, string $expected, string $json): bool {
        $lock = 'library-reader/' . hash('sha256', $uid . ':' . $itemId);
        $this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $old = $this->get($uid, $itemId);
            if (!hash_equals(hash('sha256', $old), $expected)) return false;
            if ($old === $json) return true;
            $folder = $this->folder($uid, true);
            $name = $itemId . '.json';
            if ($old === '') $folder->newFile($name, $json);
            else $folder->getFile($name)->putContent($json);
            return true;
        } finally {
            $this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    public function deleteUser(string $uid): void {
        unset($this->archiveFolders[$uid]);
        try { $this->folder($uid)->delete(); } catch (NotFoundException) {}
    }
}
