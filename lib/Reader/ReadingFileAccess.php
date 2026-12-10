<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\RootShareService;
use OCA\Library\Service\SharedFileLease;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;

/** Resolve an owned or explicitly shared publication without loading its detail record. */
final class ReadingFileAccess {
    public const FORMATS = ['epub' => 'application/epub+zip', 'pdf' => 'application/pdf',
        'cbz' => 'application/vnd.comicbook+zip', 'cbr' => 'application/vnd.comicbook-rar', 'cb7' => 'application/x-7z-compressed'];

    public function __construct(private IDBConnection $db, private IRootFolder $root, private RootShareService $sharing) {}

    public function node(string $uid, int $fileId): ?File {
        try {
            foreach ($this->root->getUserFolder($uid)->getById($fileId) as $node) {
                if ($node instanceof File && $node->isReadable() && $node->getStorage()->file_exists($node->getInternalPath())) return $node;
            }
        } catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {}
        return null;
    }

    public function lease(string $uid, int $grant, int $item): ?SharedFileLease {
        if ($grant > 0) return $this->sharing->leaseBookFile($uid, $grant, $item);
        if ($grant !== 0 || $item < 1) return null;
        $r = $this->db->executeQuery('SELECT f.file_id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f '
            . 'ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND i.id=? '
            . "AND i.marked_for_deletion_at IS NULL AND f.scan_status NOT IN ('missing','sidecar')", [$uid,$item]);
        try { $id = $r->fetchOne(); } finally { $r->closeCursor(); }
        $file = $id ? $this->node($uid, (int)$id) : null;
        if (!$file || !isset(self::FORMATS[strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION))])) return null;
        try { return new SharedFileLease($file); } catch (\RuntimeException|NotFoundException|NotPermittedException|StorageNotAvailableException) { return null; }
    }
}
