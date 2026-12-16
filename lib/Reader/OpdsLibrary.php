<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\ItemService;
use OCA\Library\Service\RootShareService;
use OCA\Library\Service\SharedFileLease;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;

final class OpdsLibrary {
    public const FORMATS = ReadingFileAccess::FORMATS;

    private const DIRECTORIES = [
        'authors' => ['library_authors', 'display_name', 'authorId'],
        'series' => ['library_series', 'display_name', 'seriesId'],
        'genres' => ['library_genres', 'display_name', 'genreId'],
        'lists' => ['library_lists', 'name', 'list'],
    ];
    public function __construct(private IDBConnection $db, private ItemService $items, private RootShareService $sharing,
        private ReadingFileAccess $files, private IURLGenerator $urls, private IL10N $l10n) {}

    public function url(array $query = []): string {
        return $this->urls->linkToRouteAbsolute('library.opds.index', $query);
    }

    private function searchLink(string $view, int $group): string {
        return $this->url(['view'=>$view] + ($group ? ['group'=>$group] : [])) . '&q={searchTerms}';
    }

    /** Preserve the selected shelf, list or author when a client discovers OpenSearch inside it. */
    public function searchTemplate(string $uid, string $view, int $group): string {
        if ($group === 0 && $view === 'books') return $this->searchLink($view, $group);
        if ($group < 1 || ($view !== 'shared' && !isset(self::DIRECTORIES[$view]))) throw new \InvalidArgumentException();
        if ($view === 'shared' && !$this->sharing->visibleGrant($uid, $group)) throw new \OutOfBoundsException();
        return $this->searchLink($view, $group);
    }

    public function lease(string $uid, int $grant, int $item): ?SharedFileLease {
        return $this->files->lease($uid, $grant, $item);
    }

    public function feed(string $uid, string $view, int $group, int|string $after, string $q): array {
        if (is_string($after) && ctype_digit($after)) $after = (int)$after;
        if ((is_string($after) && ($view !== 'shared' || $group < 1 || strlen($after) > 1024)) || (is_int($after) && $after < 0) || $group < 0 || mb_strlen($q) > 100 || !mb_check_encoding($q, 'UTF-8') || preg_match('/[\p{C}]/u',$q)) {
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
                if (!in_array($key, ['root', 'genres'], true)) $entries[] = $this->directory($label, ['view'=>$key], $key==='books');
            }
        } elseif (!$acquisition && $view === 'shared') {
            $grants = $this->sharing->receivedPage($uid, $after);
            $next = $grants['nextCursor'];
            foreach ($grants['items'] as $grant) {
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
                if ($entry !== null && $this->files->node($uid, (int)$row['file_id'])) $entries[] = $entry;
            }
            $next = $page['next'];
        }
        $query = array_filter(compact('view','group','after','q'), static fn($v) => $v !== '' && $v !== 0);
        return ['title'=>$labels[$view], 'self'=>$this->url($query), 'acquisition'=>$acquisition, 'entries'=>$entries,
            'searchTemplate'=>$this->searchLink($group > 0 ? $view : 'books', $group),
            'searchLabel'=>$this->l10n->t('Search'), 'next'=>$next === null ? null : $this->url(array_merge($query,['after'=>$next]))];
    }

    private function directory(string $title, array $query, bool $acquisition): array {
        return ['title'=>$title, 'url'=>$this->url($query), 'acquisition'=>$acquisition];
    }

    private function book(int $grant, int $item, string $format, array $row): ?array {
        $mime = ReadingFileAccess::FORMATS[strtolower($format)] ?? null;
        if ($mime === null) return null;
        $params = ['grant'=>$grant,'itemId'=>$item];
        return ['title'=>(string)$row['title'], 'author'=>(string)$row['creators'], 'publisher'=>(string)($row['publisher'] ?? ''),
            'updated'=>(int)($row['updated_at'] ?? 0), 'mime'=>$mime,
            'url'=>$this->urls->linkToRouteAbsolute('library.opds.download',$params),
            'cover'=>$this->urls->linkToRouteAbsolute('library.opds.cover',$params)];
    }
}
