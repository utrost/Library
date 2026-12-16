<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class LibraryStatisticsService {
    public function __construct(private IDBConnection $db, private CatalogueQueryService $catalogue) {}

    public function overview(string $uid, ?\DateTimeImmutable $now = null): array {
        $now = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
        $current = $now->modify('first day of this month')->setTime(0, 0);
        $query = $this->catalogue->statisticsScope($uid);
        $months = [];
        $cases = [];
        $limit = $query->createNamedParameter($current->modify('+1 month')->getTimestamp(), IQueryBuilder::PARAM_INT);
        for ($offset = 0; $offset < 12; $offset++) {
            $month = $current->modify("-$offset months");
            $start = $query->createNamedParameter($month->getTimestamp(), IQueryBuilder::PARAM_INT);
            $cases[] = "WHEN f.created_at >= $start THEN $offset";
            $months[$offset] = ['month'=>$month->format('Y-m'),'count'=>0,'firstIndex'=>false];
        }
        // Group the three catalogue distributions and months in one pass over the owned rows.
        $bucket = "CASE WHEN f.created_at >= $limit THEN -1 " . implode(' ', $cases) . ' ELSE -1 END';
        $query->select('r.id')
            ->selectAlias($query->createFunction("COALESCE(NULLIF(r.label,''),r.path)"), 'shelf_label')
            ->selectAlias($query->createFunction(LibraryStatisticsFilter::FORMAT), 'format_bucket')
            ->selectAlias($query->createFunction(LibraryStatisticsFilter::LANGUAGE), 'language_bucket')
            ->selectAlias($query->createFunction($bucket), 'month_bucket')
            ->selectAlias($query->createFunction('COUNT(*)'), 'book_count')
            ->selectAlias($query->createFunction('SUM(CASE WHEN ' . LibraryStatisticsFilter::OPENED . ' THEN 1 ELSE 0 END)'), 'opened')
            ->selectAlias($query->createFunction('SUM(CASE WHEN ' . LibraryStatisticsFilter::FINISHED . ' THEN 1 ELSE 0 END)'), 'finished')
            ->selectAlias($query->createFunction('MIN(CASE WHEN f.created_at>0 THEN f.created_at ELSE NULL END)'), 'first_indexed')
            ->groupBy('r.id','r.label','r.path','format_bucket','language_bucket','month_bucket');

        $counts = ['total'=>0,'opened'=>0,'finished'=>0];
        $totals = ['format'=>[],'shelf'=>[],'language'=>[]];
        $labels = [];
        $first = PHP_INT_MAX;
        $result = $query->executeQuery();
        try {
            while ($row = $result->fetch()) {
                $count = (int)$row['book_count'];
                $counts['total'] += $count;
                $counts['opened'] += (int)$row['opened'];
                $counts['finished'] += (int)$row['finished'];
                $first = min($first, (int)($row['first_indexed'] ?? PHP_INT_MAX));
                $offset = (int)$row['month_bucket'];
                if (isset($months[$offset])) $months[$offset]['count'] += $count;
                $id = (int)$row['id'];
                $labels[$id] = $row['shelf_label'];
                foreach (['format'=>$row['format_bucket'],'language'=>$row['language_bucket'],'shelf'=>$id] as $kind=>$key) {
                    $totals[$kind][$key] = ($totals[$kind][$key] ?? 0) + $count;
                }
            }
        } finally { $result->closeCursor(); }
        $firstMonth = $first !== PHP_INT_MAX ? gmdate('Y-m', $first) : null;
        foreach ($months as &$month) $month['firstIndex'] = $month['month'] === $firstMonth;
        unset($month);
        return [
            'counts'=>$counts, 'additions'=>array_values(array_reverse($months)),
            'formats'=>$this->distribution($totals['format'], 'format', 4),
            'shelves'=>$this->distribution($totals['shelf'], 'shelf', LibraryStatisticsFilter::SHELF_LIMIT, 'otherShelves',$labels),
            'languages'=>$this->distribution($totals['language'], 'language', LibraryStatisticsFilter::SHELF_LIMIT,'otherLanguages'),
            'fiction'=>$this->fiction($uid),
        ];
    }

    private function distribution(array $counts, string $kind, int $limit, ?string $other = null, array $labels = []): array {
        $unknown = $counts['@unknown'] ?? 0;
        unset($counts['@unknown']);
        uksort($counts, static fn($a,$b): int => ($counts[$b] <=> $counts[$a]) ?: strnatcmp((string)$a,(string)$b));
        $rows = array_slice($counts, 0, $limit, true);
        $remaining = array_sum($counts) - array_sum($rows);
        if ($unknown) $rows['@unknown'] = $unknown;
        $entries = [];
        foreach ($rows as $key => $count) {
            $value = $kind === 'shelf' ? (int)$key : (string)$key;
            $entries[] = ['key'=>$value, 'label'=>$labels[$key] ?? '', 'count'=>$count, 'filter'=>[$kind,$value]];
        }
        if ($other !== null && $remaining > 0) {
            $entries[] = ['key'=>'@other','label'=>'','count'=>$remaining,'filter'=>[$other,array_column($entries,'key')]];
        }
        return $entries;
    }

    private function fiction(string $uid): array {
        $result = $this->db->executeQuery('SELECT id FROM *PREFIX*library_genres WHERE user_id=? AND comparison_key=?',
            [$uid, hash('sha256','genre-v1:fiction')]);
        try { $root = (int)$result->fetchOne(); }
        finally { $result->closeCursor(); }
        if (!$root) return ['root'=>null, 'genres'=>[]];

        $qb = $this->catalogue->statisticsScope($uid);
        $parent = $qb->createNamedParameter($root, IQueryBuilder::PARAM_INT);
        $qb->innerJoin('i','library_item_genres','sg','sg.user_id=i.user_id AND sg.item_id=i.id AND sg.active=1')
            ->innerJoin('sg','library_genres','g', "g.user_id=sg.user_id AND g.parent_id=$parent AND
                (g.id=sg.genre_id OR EXISTS (SELECT 1 FROM *PREFIX*library_genre_tree t
                    WHERE t.user_id=sg.user_id AND t.ancestor_id=g.id AND t.descendant_id=sg.genre_id))")
            ->select('g.id','g.display_name')
            ->selectAlias($qb->createFunction('COUNT(DISTINCT i.id)'), 'book_count')
            ->groupBy('g.id','g.display_name')->orderBy('book_count','DESC')->addOrderBy('g.display_name','ASC')
            ->addOrderBy('g.id','ASC')->setMaxResults(10);
        $genres = array_map(static fn(array $row): array => [
            'id'=>(int)$row['id'], 'label'=>$row['display_name'], 'count'=>(int)$row['book_count'],
        ], $this->rows($qb));
        $only = $this->catalogue->statisticsScope($uid);
        $rootGenre = $only->createNamedParameter($root, IQueryBuilder::PARAM_INT);
        $only->innerJoin('i', 'library_item_genres','direct',
            "direct.user_id=i.user_id AND direct.item_id=i.id AND direct.active=1 AND direct.genre_id=$rootGenre")
            ->selectAlias($only->createFunction('COUNT(*)'), 'book_count')
            ->andWhere(LibraryStatisticsFilter::fictionOnly($only,$root));
        $unclassified = (int)$this->rows($only)[0]['book_count'];
        return ['root'=>$root,'genres'=>$genres,'unclassified'=>$unclassified];
    }

    private function rows(IQueryBuilder $qb): array {
        $result = $qb->executeQuery();
        try { return $result->fetchAll(); }
        finally { $result->closeCursor(); }
    }
}
