<?php
declare(strict_types=1);
namespace OCA\Library\Search;
use OCA\Library\Service\CatalogueQueryService;
use OCA\Library\Service\BookAccessService;
use OCA\Library\Service\SharedCatalogue;
use OCP\Search\{IProvider,ISearchQuery,SearchResult,SearchResultEntry};
use OCP\{IUser,IL10N,IURLGenerator};
final class BookProvider implements IProvider {
    public function __construct(private CatalogueQueryService $catalogue,private BookAccessService $access,private IURLGenerator $urls,private IL10N $l10n,private ?SharedCatalogue $shared = null) {}
    public function getId(): string { return 'library-books'; }
    public function getName(): string { return $this->l10n->t('Library books'); }
    public function getOrder(string $route,array $routeParameters): ?int { return str_starts_with($route,'library.') ? 5 : 40; }
    public function search(IUser $user,ISearchQuery $query): SearchResult {
        $term=trim($query->getTerm());$page=max(1,min(100,(int)$query->getCursor()));$limit=max(1,min(20,$query->getLimit()));
        if (mb_strlen($term)<3 || mb_strlen($term)>200) return SearchResult::complete($this->getName(),[]);
        $uid = $user->getUID();
        $grants = $this->shared?->grants($uid) ?? [];
        $filters = ['q' => $term, 'sort' => 'title'];
        $rows = $grants === []
            ? $this->catalogue->queryCatalogue($uid, $filters, ['page' => $page, 'limit' => $limit, 'deferTotal' => true], false)
            : $this->shared->query($uid, $grants, $filters, ['page' => 1, 'limit' => $limit, 'cursor' => (string)$query->getCursor()]);
        $entries = [];
        foreach ($rows['items'] as $row) {
            if (!empty($row['shared'])) {
                $url = $this->urls->getAbsoluteURL($row['detailsUrl']);
            } else {
                if (!$this->access->find($uid, (int)$row['id'])) continue;
                $url = $this->urls->linkToRouteAbsolute('library.page.index') . '?details=' . (int)$row['id'];
            }
            $entries[] = new SearchResultEntry('', (string)$row['title'], (string)($row['creators'] ?? ''), $url, 'icon-library');
        }
        $next = $grants === [] ? $page + 1 : $rows['nextCursor'];
        return $rows['hasNext'] && ($grants !== [] || $page < 100) && $next !== ''
            ? SearchResult::paginated($this->getName(), $entries, $next) : SearchResult::complete($this->getName(), $entries);
    }
}
