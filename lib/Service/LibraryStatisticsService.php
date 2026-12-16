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
        $summary = $this->catalogue->statisticsScope($uid);
        $summary->selectAlias($summary->createFunction('COUNT(*)'), 'total')
            ->selectAlias($summary->createFunction('MIN(CASE WHEN f.created_at > 0 THEN f.created_at ELSE NULL END)'), 'first_indexed')
            ->selectAlias($summary->createFunction('SUM(CASE WHEN ' . LibraryStatisticsFilter::OPENED . ' THEN 1 ELSE 0 END)'), 'opened')
            ->selectAlias($summary->createFunction('SUM(CASE WHEN ' . LibraryStatisticsFilter::FINISHED . ' THEN 1 ELSE 0 END)'), 'finished');
        $months = [];
        for ($offset = 11; $offset >= 0; $offset--) {
            $month = $current->modify("-$offset months");
            $range = LibraryStatisticsFilter::indexRange($summary, $month);
            $summary->selectAlias($summary->createFunction("SUM(CASE WHEN $range THEN 1 ELSE 0 END)"), 'month_' . $offset);
            $months[$offset] = $month->format('Y-m');
        }
        $row = $this->rows($summary)[0];
        $firstMonth = $row['first_indexed'] ? gmdate('Y-m', (int)$row['first_indexed']) : null;
        $additions = [];
        foreach ($months as $offset => $month) {
            $additions[] = ['month'=>$month, 'count'=>(int)$row['month_' . $offset], 'firstIndex'=>$firstMonth === $month];
        }
        $counts = ['total'=>(int)$row['total'], 'opened'=>(int)$row['opened'], 'finished'=>(int)$row['finished']];
        return [
            'counts'=>$counts, 'additions'=>$additions,
            'formats'=>$this->distribution($uid, LibraryStatisticsFilter::FORMAT, 'format', 4),
            'shelves'=>$this->distribution($uid, 'r.id', 'shelf', LibraryStatisticsFilter::SHELF_LIMIT, 'otherShelves'),
            'languages'=>$this->distribution($uid, LibraryStatisticsFilter::LANGUAGE, 'language', LibraryStatisticsFilter::SHELF_LIMIT, 'otherLanguages'),
            'fiction'=>$this->fiction($uid),
        ];
    }

    private function distribution(string $uid, string $expression, string $kind, int $limit, ?string $other = null): array {
        $qb = $this->catalogue->statisticsScope($uid);
        $qb->selectAlias($qb->createFunction($expression), 'bucket')
            ->selectAlias($qb->createFunction('COUNT(*)'), 'book_count')
            ->selectAlias($qb->createFunction('SUM(COUNT(*)) OVER ()'), 'distribution_total')
            ->groupBy($qb->createFunction($expression));
        if ($kind === 'shelf') {
            $qb->selectAlias($qb->createFunction("COALESCE(NULLIF(r.label,''),r.path)"), 'display_label')
                ->addGroupBy('r.label','r.path');
        }
        // Keep unknown language metadata visible even when the collection has many languages.
        if ($kind === 'language') {
            $qb->selectAlias($qb->createFunction("CASE WHEN ($expression)='@unknown' THEN 0 ELSE 1 END"), 'unknown_rank')
                ->orderBy('unknown_rank', 'ASC');
        }
        $rows = $this->rows($qb->addOrderBy('book_count','DESC')->addOrderBy('bucket','ASC')
            ->setMaxResults($limit + ($kind === 'language' ? 1 : 0)));
        if ($kind === 'language' && ($rows[0]['bucket'] ?? null) !== '@unknown') $rows = array_slice($rows, 0, $limit);
        $entries = [];
        $remaining = (int)($rows[0]['distribution_total'] ?? 0);
        $included = [];
        foreach ($rows as $row) {
            $key = $kind === 'shelf' ? (int)$row['bucket'] : (string)$row['bucket'];
            $included[] = $key;
            $count = (int)$row['book_count'];
            $remaining -= $count;
            $entries[] = ['key'=>$key, 'label'=>$row['display_label'] ?? '', 'count'=>$count, 'filter'=>[$kind,$key]];
        }
        if ($other !== null && $remaining > 0) {
            $entries[] = ['key'=>'@other','label'=>'','count'=>$remaining,'filter'=>[$other,$included]];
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
        $only->selectAlias($only->createFunction('COUNT(*)'), 'book_count')->andWhere(LibraryStatisticsFilter::fictionOnly($only,$root));
        $unclassified = (int)$this->rows($only)[0]['book_count'];
        return ['root'=>$root,'genres'=>$genres,'unclassified'=>$unclassified];
    }

    private function rows(IQueryBuilder $qb): array {
        $result = $qb->executeQuery();
        try { return $result->fetchAll(); }
        finally { $result->closeCursor(); }
    }
}
