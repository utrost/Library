<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Service\RootService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserSession;

/** Read-only, bounded data for the inference UX prototype. */
final class InferenceController extends Controller {
    public function __construct(string $appName, IRequest $request, private RootService $roots,
        private IUserSession $session, private IRootFolder $files, private IDBConnection $db, private \OCA\Library\Service\InferenceBatchService $batches) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function sample(): JSONResponse {
        $headers = ['Cache-Control' => 'private, no-store'];
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 401, $headers);
        $home = $this->files->getUserFolder($uid);
        $roots = [];
        foreach ($this->roots->listRoots($uid) as $root) {
            try {
                $node = $home->get(trim($root['path'], '/') ?: '/');
                if ($node instanceof Folder && $node->isReadable()) $roots[] = ['id' => $root['id'], 'label' => $root['label'] ?: $root['path'], 'path' => $root['path']];
            } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException $e) {}
        }
        $rootId = (int)$this->request->getParam('rootId', 0);
        $sourceId = $this->request->getParam('siblingsOf');
        $folder = $this->request->getParam('folder', '');
        if ($sourceId !== null) {
            if (!is_scalar($sourceId) || !ctype_digit((string)$sourceId) || (int)$sourceId < 1) return new JSONResponse([], 422, $headers);
            try { $file = $this->batches->snapshot($uid, (int)$sourceId)['file']; }
            catch (\OutOfBoundsException) { return new JSONResponse([], 404, $headers); }
            $rootId = $file['rootId'];
            $folder = ltrim(substr(dirname($file['path']), strlen(rtrim($file['rootPath'], '/'))), '/');
        }
        if (!$rootId) return new JSONResponse(['roots' => $roots], 200, $headers);
        $root = null;
        foreach ($roots as $candidate) if ($candidate['id'] === $rootId) $root = $candidate;
        if ($root === null) return new JSONResponse([], 404, $headers);
        if (!is_string($folder) || strlen($folder) > 2000 || preg_match('~(^|/)\.\.?(/|$)|[\x00-\x1f\\\\]~', $folder)) return new JSONResponse([], 422, $headers);
        $scope = rtrim($root['path'], '/') . '/' . trim($folder, '/');
        $scope = rtrim($scope, '/');
        try {
            $node = $home->get(ltrim($scope, '/') ?: '/');
            if (!$node instanceof Folder || !$node->isReadable()) return new JSONResponse([], 404, $headers);
        } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException $e) { return new JSONResponse([], 404, $headers); }
        $folderSearch = $this->request->getParam('folderSearch', '');
        if (!is_string($folderSearch) || mb_strlen($folderSearch) > 255) return new JSONResponse([], 422, $headers);
        $children = [];
        foreach ($node->getDirectoryListing('httpd/unix-directory') as $child) {
            if ($child instanceof Folder && $child->isReadable() && ($folderSearch === '' || mb_stripos($child->getName(), $folderSearch) !== false)) $children[] = $child->getName();
        }
        natcasesort($children);
        $hasMoreFolders = count($children) > 100;
        $children = array_slice(array_values($children), 0, 100);
        if ((string)$this->request->getParam('foldersOnly', '0') === '1') return new JSONResponse(['roots' => $roots, 'scope' => $scope ?: '/', 'folders' => $children, 'hasMoreFolders' => $hasMoreFolders], 200, $headers);
        $recursive = $sourceId === null && (string)$this->request->getParam('recursive', '1') === '1';
        $page = max(1, min(10000, (int)$this->request->getParam('page', 1)));
        $sort = (string)$this->request->getParam('sort', 'name');
        if (!in_array($sort, ['name', 'modified_oldest', 'modified_newest', 'type'], true)) return new JSONResponse([], 422, $headers);
        $prefix = $scope . '/';
        $qb = $this->db->getQueryBuilder();
        $qb->select('i.id', 'i.title', 'i.subtitle', 'i.creators', 'i.publication', 'i.series_name', 'i.series_number', 'i.genre', 'i.publication_date', 'i.language', 'i.publisher', 'i.subjects_json', 'f.file_id', 'f.cached_path', 'f.mtime', 'f.extension')
            ->from('library_items', 'i')->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->where($qb->expr()->eq('i.user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('f.user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('f.root_id', $qb->createNamedParameter($rootId)))
            ->andWhere($qb->expr()->like('f.cached_path', $qb->createNamedParameter(addcslashes($prefix, '%_') . '%')))
            ->andWhere($qb->expr()->neq('f.scan_status', $qb->createNamedParameter('missing')));
        if ($sourceId !== null) $qb->andWhere($qb->expr()->neq('i.id', $qb->createNamedParameter((int)$sourceId)));
        if (!$recursive) $qb->andWhere($qb->expr()->notLike('f.cached_path', $qb->createNamedParameter(addcslashes($prefix, '%_') . '%/%')));
        if ($sort === 'modified_oldest' || $sort === 'modified_newest') {
            $qb->orderBy('CASE WHEN f.mtime IS NULL THEN 1 ELSE 0 END', 'ASC')->addOrderBy('f.mtime', $sort === 'modified_oldest' ? 'ASC' : 'DESC')->addOrderBy('f.id', 'ASC');
        } elseif ($sort === 'type') {
            $qb->orderBy("CASE WHEN f.extension IS NULL OR f.extension = '' THEN 1 ELSE 0 END", 'ASC')->addOrderBy('f.extension', 'ASC')->addOrderBy('f.id', 'ASC');
        } else $qb->orderBy('f.cached_path', 'ASC')->addOrderBy('i.id', 'ASC');
        $result = $qb->setFirstResult(($page - 1) * 40)->setMaxResults(41)->executeQuery();
        $rows = $result->fetchAll(); $result->closeCursor();
        $hasNext = count($rows) > 40;
        $items = [];
        $snapshots = $this->batches->snapshots($uid,array_map('intval',array_column(array_slice($rows,0,40),'id')));
        foreach (array_slice($rows, 0, 40) as $row) {
            // Revalidate the live identity, location and permissions before exposing cached metadata.
            try {
                $file = $home->get(ltrim($row['cached_path'], '/'));
                if (!$file instanceof File || !$file->isReadable() || $file->getId() !== (int)$row['file_id']) continue;
            } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException $e) { continue; }
            $snapshot = $snapshots[(int)$row['id']] ?? null; if ($snapshot === null) continue;
            $row = array_replace($row, $snapshot['state']);
            $relative = substr($row['cached_path'], strlen(rtrim($snapshot['file']['rootPath'], '/')) + 1);
            $magazine = [];
            foreach (['literal','month','issue'] as $choice) {
                $magazine[$choice] = \OCA\Library\Metadata\MagazineIssue::read($relative, $choice);
            }
            $items[] = ['issueValues' => \OCA\Library\Metadata\MagazineIssue::pathSuggestions($relative, $magazine['literal']), 'magazine'=>$magazine,'revision' => \OCA\Library\Service\InferenceChangeSet::fingerprint($snapshot), 'id' => (int)$row['id'], 'path' => substr($row['cached_path'], strlen($prefix)), 'modifiedAt' => (int)$row['mtime'], 'fileType' => strtoupper((string)$row['extension']), 'current' => [
                'title' => $row['title'], 'subtitle' => $row['subtitle'], 'author' => $row['creators'], 'authors' => \OCA\Library\Service\AuthorNames::read($row['authors_json'] ?? null, $row['creators']),
                'printedIssue'=>$row['printed_issue'], 'coverDateEnd'=>$row['cover_date_end'], 'coverDateLabel'=>$row['cover_date_label'], 'publicationDate'=>$row['publication_date'],
                'series' => $row['series_name'], 'seriesNumber' => $row['series_number'], 'genre' => $row['genre'], 'year' => substr((string)$row['publication_date'], 0, 4),
                'language' => $row['language'], 'publisher' => $row['publisher'],
                'isbn' => implode('; ', array_column(array_values(array_filter(json_decode($row['identifiers_json'] ?: '[]', true) ?: [], static fn(array $entry): bool => $entry['scheme'] === 'isbn')), 'displayValue')),
                'subject' => implode('; ', json_decode($row['subjects_json'] ?: '[]', true) ?: []),
            ]];
        }
        return new JSONResponse(['roots' => $roots, 'scope' => $scope ?: '/', 'folders' => $children, 'hasMoreFolders' => $hasMoreFolders, 'rootId' => $rootId, 'sort' => $sort, 'items' => $items, 'page' => $page, 'hasNext' => $hasNext], 200, $headers);
    }
}
