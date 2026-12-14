<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OC\Files\Storage\Local;
use OCP\Files\File;
use OCP\Lock\ILockingProvider;

/** Observe authorized Local external files without hashing the entire collection. */
final class LocalPublicationIdentity {
    private const SAMPLE_BYTES = 4096;

    public function observe(File $file): ?array {
        return $this->observeLocal($file, false);
    }

    private function observeLocal(File $file, bool $alreadyLocked): ?array {
        $storage = $file->getStorage();
        if (!$storage->instanceOfStorage(Local::class) || $file->getMountPoint()->getMountType() !== 'external'
            || $file->isEncrypted() || !$file->isReadable()) return null;

        $path = $file->getInternalPath();
        $stat = $storage->stat($path);
        if (!is_array($stat) || !isset($stat['dev'], $stat['ino'], $stat['nlink'], $stat['ctime']) || !$stat['ino']) return null;
        // The authorized node opens under a shared lock in normal scans. During a
        // revision update we already hold the same node's exclusive lock.
        $stream = $alreadyLocked ? $storage->fopen($path, 'rb') : $file->fopen('rb');
        if (!is_resource($stream)) return null;
        try {
            $opened = fstat($stream);
            if (!$opened || !$this->sameStat($stat, $opened)) return null;
            $sample = hash_init('sha256');
            $bytes = (int)$stat['size'];
            hash_update($sample, (string)$bytes);
            $offsets = [0, max(0, intdiv($bytes - self::SAMPLE_BYTES, 2)), max(0, $bytes - self::SAMPLE_BYTES)];
            foreach (array_unique($offsets) as $offset) {
                if (fseek($stream, $offset) !== 0) return null;
                $length = min(self::SAMPLE_BYTES, $bytes - $offset);
                $part = $length === 0 ? '' : stream_get_contents($stream, $length);
                if (!is_string($part) || strlen($part) !== $length) return null;
                hash_update($sample, $part);
            }
            $current = $storage->stat($path);
            if (!is_array($current) || !$this->sameStat($stat, $current)) return null;
            $digest = hash_final($sample);
            return [
                'localSample' => $digest,
                'localIdentity' => (int)$stat['nlink'] === 1
                    ? hash('sha256', implode('|', [$storage->getId(), $stat['dev'], $stat['ino'], $digest]))
                    : null,
                'localRevision' => hash('sha256', implode('|', [$storage->getId(), $stat['dev'], $stat['ino'],
                    $stat['mtime'], $stat['ctime'], $digest])),
            ];
        } finally {
            fclose($stream);
        }
    }

    private function sameStat(array $a, array $b): bool {
        foreach (['dev', 'ino', 'size', 'mtime', 'ctime'] as $key) {
            if (!isset($a[$key], $b[$key]) || (int)$a[$key] !== (int)$b[$key]) return false;
        }
        return true;
    }

    /** Give downstream Nextcloud reads and Library write/OCR guards the same new ETag. */
    public function refreshRevision(File $file, string $revision, string $expectedEtag): string {
        $file->lock(ILockingProvider::LOCK_EXCLUSIVE);
        try {
            if (($this->observeLocal($file, true)['localRevision'] ?? null) !== $revision) {
                throw new \RuntimeException('Local publication changed during scan; retry');
            }
            $storage = $file->getStorage();
            $cache = $storage->getCache();
            $entry = $cache->get($file->getId());
            if (!$entry || $entry->getEtag() !== $expectedEtag) {
                throw new \RuntimeException('Nextcloud file revision changed during scan; retry');
            }
            $etag = substr(hash('sha256', $expectedEtag . '|' . $revision), 0, 32);
            $cache->update($file->getId(), ['etag' => $etag]);
            $storage->getPropagator()->propagateChange($file->getInternalPath(), time());
            return $etag;
        } finally {
            $file->unlock(ILockingProvider::LOCK_EXCLUSIVE);
        }
    }
}
