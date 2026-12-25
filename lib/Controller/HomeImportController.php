<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\BackgroundJob\ScanJob;
use OCA\Library\Service\{LibraryScanner, RootService, ScanJobService};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\Files\{File, Folder, IRootFolder, NotFoundException, NotPermittedException};
use OCP\{IDBConnection, IRequest, IUserSession};

final class HomeImportController extends Controller {
    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private IRootFolder $files, private RootService $roots, private LibraryScanner $scanner,
        private ScanJobService $scans, private IJobList $jobs, private IDBConnection $db) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function add(string $path, string $kind, string $confirmedShelf = ''): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 401);
        if (!in_array($kind, ['book', 'folder'], true) || !str_starts_with($path, '/') || strlen($path) > 1024
            || preg_match('~[\x00-\x1f\\\\]|(?:^|/)\\.{1,2}(?:/|$)|//~', $path)) return new JSONResponse([], 422);
        try {
            $home = $this->files->getUserFolder($uid);
            $node = $path === '/' ? $home : $home->get(ltrim($path, '/'));
            if (!$node->isReadable() || $node->getMountPoint()->getMountType() === 'shared'
                || ($kind === 'folder' ? !($node instanceof Folder) : !($node instanceof File))
                || ($node instanceof File && !$this->scanner->isStandalonePublication($uid, $node))) {
                return new JSONResponse(['error' => 'unavailable'], 422);
            }
            $folder = $node instanceof Folder ? $node : $node->getParent();
            $folderPath = '/' . trim($home->getRelativePath($folder->getPath()), '/');
            $root = null;
            foreach ($this->roots->listRoots($uid) as $candidate) {
                if (($folderPath === $candidate['path'] || str_starts_with($folderPath, rtrim($candidate['path'], '/') . '/'))
                    && ($root === null || strlen($candidate['path']) > strlen($root['path']))) $root = $candidate;
            }
            if ($root === null) {
                if ($node instanceof File && $confirmedShelf !== $folderPath) return new JSONResponse(['confirmShelf' => $folderPath]);
                $root = $this->roots->createRootIfAbsent($uid, $folderPath);
            }
            if (!$root['enabled']) return new JSONResponse(['error' => 'disabled_shelf'], 409);
            $rootId = (int)$root['id'];
            if ($node instanceof File) {
                $this->scanner->indexSelectedBook($uid, $rootId, $node);
                $id = $this->db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND f.file_id=? AND i.marked_for_deletion_at IS NULL', [$uid, $node->getId()])->fetchOne();
                return $id ? new JSONResponse(['itemId' => (int)$id]) : new JSONResponse(['error' => 'unavailable'], 422);
            }

            $count = $this->indexSmallFolder($uid, $rootId, $folder);
            if ($count !== null) return new JSONResponse(['indexed' => $count, 'folder' => $folderPath]);
            $job = $folderPath === '/' ? $this->scans->queueJob($uid, 'root', $rootId) : $this->scans->queueFolder($uid, $rootId, $folderPath);
            $this->jobs->add(ScanJob::class, ['userId' => $uid, 'jobId' => $job['id']]);
            return new JSONResponse(['job' => $job, 'folder' => $folderPath], 202);
        } catch (NotFoundException|NotPermittedException) {
            return new JSONResponse(['error' => 'unavailable'], 404);
        }
    }

    private function indexSmallFolder(string $uid, int $rootId, Folder $folder): ?int {
        // Index a small flat folder in this request. Bound work even if the directory grows mid-scan.
        $entries = $this->db->executeQuery('SELECT c.name,c.size,m.mimetype FROM *PREFIX*filecache c JOIN *PREFIX*mimetypes m ON m.id=c.mimetype WHERE c.parent=? ORDER BY c.fileid LIMIT 21', [$folder->getId()])->fetchAllAssociative();
        if ($entries && count($entries) <= 20 && !in_array('httpd/unix-directory', array_column($entries, 'mimetype'), true)
            && min(array_column($entries, 'size')) >= 0 && array_sum(array_column($entries, 'size')) <= 64 * 1024 * 1024) {
            $count = 0;
            foreach ($entries as $entry) {
                $file = $folder->get($entry['name']);
                if ($file instanceof File && $file->isReadable() && $file->getMountPoint()->getMountType() !== 'shared'
                    && $this->scanner->isStandalonePublication($uid, $file)) {
                    $this->scanner->indexSelectedBook($uid, $rootId, $file);
                    $count++;
                }
            }
            return $count;
        }
        return null;
    }

}
