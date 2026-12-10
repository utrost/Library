<?php

declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\ArchiveCoverService;
use OCA\Library\Service\EpubBook;
use OCA\Library\Service\RootShareService;
use OCA\Library\Service\SharedFileLease;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use ZipArchive;

/** Resolve one owned publication against the signed-in user's live Files tree. */
final class ReaderSource {
    public const MAX_LOCAL_BYTES = 2147483648;

    public function __construct(
        private IDBConnection $db,
        private IRootFolder $root,
        private ArchiveCoverService $archives,
        private RootShareService $sharing,
    ) {}

    public static function supports(File $file): bool {
        return in_array($file->getMountPoint()->getMountType(), ['', 'home', 'external', 'external-session'], true)
            && !$file->getStorage()->instanceOfStorage(\OCP\Files\Storage\ISharedStorage::class);
    }

    /** @return array{file:File,title:string,revision:string} */
    public function find(string $uid, int $itemId, int $grant = 0): array {
        if ($grant < 0) throw new NotFoundException();
        if ($grant > 0) {
            $access = $this->sharing->visibleGrant($uid,$grant);
            $lease = $access === null ? null : $this->sharing->leaseBookFile($uid,$grant,$itemId);
            if (!$lease || strtolower(pathinfo($lease->file->getName(),PATHINFO_EXTENSION))!=='epub') throw new NotFoundException();
            $file = $lease->file;
            $libraryOnly=($access['access_mode'] ?? 'files')==='library_only';
            return ['file'=>$file,'lease'=>$lease,'path'=>$libraryOnly ? null : $this->root->getUserFolder($uid)->getRelativePath($file->getPath()),'title'=>$file->getName(),'libraryOnly'=>$libraryOnly,
                'revision'=>hash('sha256',$file->getId() . ':' . $file->getEtag())];
        }
        $q = $this->db->getQueryBuilder();
        $result = $q->select('i.title', 'f.file_id', 'f.cached_path')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $q->expr()->eq('f.id', 'i.library_file_id'))
            ->where($q->expr()->eq('i.id', $q->createNamedParameter($itemId)))
            ->andWhere($q->expr()->eq('i.user_id', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('f.user_id', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->isNull('i.marked_for_deletion_at'))
            ->andWhere($q->expr()->neq('f.scan_status', $q->createNamedParameter('missing')))
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if (!$row) throw new NotFoundException();

        $folder = $this->root->getUserFolder($uid);
        $nodes = $folder->getById((int)$row['file_id']);
        if (!$nodes) $nodes = [$folder->get($row['cached_path'])];
        foreach ($nodes as $file) {
            if ($file instanceof File && (int)$file->getId() === (int)$row['file_id'] && self::supports($file) && $file->isReadable()
                && strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) === 'epub'
                && $file->getStorage()->file_exists($file->getInternalPath())) {
                try { $lease = new SharedFileLease($file); }
                catch (\RuntimeException) { throw new NotFoundException(); }
                return ['file' => $file, 'lease'=>$lease, 'path'=>$folder->getRelativePath($file->getPath()), 'libraryOnly'=>false, 'title' => (string)$row['title'],
                    'revision' => hash('sha256', $file->getId() . ':' . $file->getEtag())];
            }
        }
        throw new NotFoundException();
    }

    public function withBook(File $file, callable $read): mixed {
        $reported = $file->getSize();
        $copyLimit = ArchiveCoverService::MAX_SOURCE_BYTES;
        if ($reported > self::MAX_LOCAL_BYTES) throw new \LengthException();
        if ($reported > $copyLimit && (!$file->getStorage()->isLocal() || $file->isEncrypted())) throw new \LengthException();
        $deadline = hrtime(true) + 10_000_000_000;
        $source = $file->fopen('rb');
        if (!is_resource($source)) throw new \UnexpectedValueException();
        $local = $temporary = null;
        $zip = new ZipArchive();
        $opened = false;
        try {
            $local = $this->archives->openLocalEquivalent($file, $source, existingDescriptorOnly: true);
            $path = $this->archives->localDescriptorPath($local ?? $source);
            if ($path === null) {
                if ($reported > $copyLimit) throw new \LengthException();
                $temporary = tempnam(sys_get_temp_dir(), 'library-read-');
                if (!$temporary || !$this->archives->copyArchiveSource($source, $temporary,$deadline)) throw new \UnexpectedValueException();
                $path = $temporary;
            }
            clearstatcache(true, $path);
            $bytes = filesize($path);
            if ($bytes === false || $bytes <= 0 || $bytes > self::MAX_LOCAL_BYTES) throw new \LengthException();
            if ($bytes > $copyLimit || $reported > $copyLimit) {
                if ($temporary !== null || $bytes != $reported) {
                    throw new \LengthException();
                }
                LargeEpubDirectory::check($local ?? $source, $bytes);
            }
            $opened = $zip->open($path, ZipArchive::RDONLY) === true;
            if (!$opened) throw new \UnexpectedValueException();
            if ($zip->numFiles > ArchiveCoverService::MAX_ENTRY_COUNT) throw new \LengthException();
            if (hrtime(true)>=$deadline) throw new \LengthException();
            return $read(new EpubBook($this->archives, $zip, $bytes,$deadline));
        } finally {
            if ($opened) $zip->close();
            if (is_resource($local)) fclose($local);
            fclose($source);
            if (is_string($temporary)) unlink($temporary);
        }
    }
}
