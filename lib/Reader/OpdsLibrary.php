<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\ItemService;
use OCA\Library\Service\RootShareService;
use OCA\Library\Service\SharedFileLease;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;

final class OpdsLibrary {
    private const DIRECTORIES = [
        'authors' => ['library_authors', 'display_name', 'authorId'],
        'series' => ['library_series', 'display_name', 'seriesId'],
        'genres' => ['library_genres', 'display_name', 'genreId'],
        'lists' => ['library_lists', 'name', 'list'],
    ];
    public const FORMATS = ['epub' => 'application/epub+zip', 'pdf' => 'application/pdf',
        'cbz' => 'application/vnd.comicbook+zip', 'cbr' => 'application/vnd.comicbook-rar'];

    public function __construct(private IDBConnection $db, private ItemService $items, private RootShareService $sharing,
        private IRootFolder $root, private IURLGenerator $urls, private IL10N $l10n) {}

    public function url(array $query = []): string {
        return $this->urls->linkToRouteAbsolute('library.opds.index', $query);
    }

    private function node(string $uid, int $fileId): ?File {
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

    public function feed(string $uid, string $view, int $group, int $after, string $q): array {
        if ($after < 0 || $group < 0 || mb_strlen($q) > 100 || !mb_check_encoding($q, 'UTF-8') || preg_match('/[\p{C}]/u',$q)) {
            throw new \InvalidArgumentException();
        }
        $labels = ['root' => $this->l10n->t('Library'), 'books' => $this->l10n->t('Books'),
            'authors' => $this->l10n->t('Authors'), 'series' => $this->l10n->t('Series'), 'genres' => $this->l10n->t('Genres'),
            'lists' => $this->l10n->t('Lists'), 'shared' => $this->l10n->t('Shared with me')];
        if (!isset($labels[$view]) || ($group && !isset(self::DIRECTORIES[$view]) && $view !== 'shared')) throw new \InvalidArgumentException();
        $entries = [];
        $next = null;
        $acquisition = $view === 'books' || $group > 0;
        if ($view === 'root') {
            foreach ($labels as $key => $label) {
                if ($key !== 'root') $entries[] = $this->directory($label, ['view'=>$key], $key==='books');
            }
        } elseif (!$acquisition && $view === 'shared') {
            foreach ($this->sharing->received($uid) as $grant) {
                if ($grant['status'] === 'ready') $entries[] = $this->directory($grant['scopeName'] ?: $grant['rootLabel'],
                    ['view'=>'shared','group'=>$grant['id']], true);
            }
        } elseif (!$acquisition) {
            [$table,$column] = self::DIRECTORIES[$view];
            $qb = $this->db->getQueryBuilder();
            $result = $qb->select('id',$column)->from($table)->where($qb->expr()->eq('user_id',$qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->gt('id',$qb->createNamedParameter($after)))->orderBy('id','ASC')->setMaxResults(25)->executeQuery();
            try { $rows = $result->fetchAll(); } finally { $result->closeCursor(); }
            foreach (array_slice($rows,0,24) as $row) {
                $entries[] = $this->directory($row[$column], ['view'=>$view,'group'=>(int)$row['id']], true);
            }
            if (count($rows)>24) $next = (int)$rows[23]['id'];
        } elseif ($view === 'shared') {
            $page = $this->sharing->books($uid,$group,$after,$q);
            foreach ($page['items'] as $row) {
                $entry = $this->book($group, $row['id'], $row['format'], $row);
                if ($entry !== null) $entries[] = $entry;
            }
            $next = $page['nextCursor'];
        } else {
            $filters = ['q'=>$q];
            if ($group && $view !== 'lists') $filters[self::DIRECTORIES[$view][2]] = (string)$group;
            $page = $this->items->acquisitionPage($uid,$filters,$view==='lists' ? $group : 0,$after);
            foreach ($page['rows'] as $row) {
                $entry = $this->book(0, (int)$row['id'], $row['extension'], $row);
                if ($entry !== null && $this->node($uid, (int)$row['file_id'])) $entries[] = $entry;
            }
            $next = $page['next'];
        }
        $query = array_filter(compact('view','group','after','q'), static fn($v) => $v !== '' && $v !== 0);
        return ['title'=>$labels[$view], 'self'=>$this->url($query), 'acquisition'=>$acquisition, 'entries'=>$entries,
            'next'=>$next === null ? null : $this->url(array_merge($query,['after'=>$next]))];
    }

    private function directory(string $title, array $query, bool $acquisition): array {
        return ['title'=>$title, 'url'=>$this->url($query), 'acquisition'=>$acquisition];
    }

    private function book(int $grant, int $item, string $format, array $row): ?array {
        $mime = self::FORMATS[strtolower($format)] ?? null;
        if ($mime === null) return null;
        $params = ['grant'=>$grant,'itemId'=>$item];
        return ['title'=>(string)$row['title'], 'author'=>(string)$row['creators'], 'publisher'=>(string)($row['publisher'] ?? ''),
            'updated'=>(int)($row['updated_at'] ?? 0), 'mime'=>$mime,
            'url'=>$this->urls->linkToRouteAbsolute('library.opds.download',$params),
            'cover'=>$this->urls->linkToRouteAbsolute('library.opds.cover',$params)];
    }
}
