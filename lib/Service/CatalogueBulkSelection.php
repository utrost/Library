<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class CatalogueBulkSelection {
    public function __construct(
        private IDBConnection $db,
        private Closure $selectionQuery,
        private Closure $matchesScannerMode,
    ) {}

    /** Freeze membership using the same joins and conflict test as the visible catalogue. */
    public function namingSelection(string $uid, array $filters, string $filename, ?array $ids = null): array {
        $matches = [];
        foreach ($this->namingRows($uid,$filters,$filename,$ids) as $row) $matches[(int)$row['id']] = true;
        return array_keys($matches);
    }

    public function namingRows(string $uid, array $filters, string $filename, ?array $ids = null): \Generator {
        if ($ids === []) return;
        if ($ids !== null && count($ids) > 400) {
            foreach (array_chunk($ids, 400) as $chunk) {
                yield from $this->namingRows($uid, $filters, $filename, $chunk);
            }
            return;
        }
        $scannerMode = ValuePresence::scannerMode($filters);
        $qb = ($this->selectionQuery)($uid, $filters, $scannerMode, true);
        if (!empty($filters['shelf']) && $ids === null) {
            // Resolve the small shelf list first so the files' owner/root index can bound a large search.
            $roots = $this->db->executeQuery("SELECT id FROM *PREFIX*library_roots WHERE user_id=? AND COALESCE(NULLIF(label,''),path)=?",
                [$uid,$filters['shelf']])->fetchFirstColumn();
            if (!$roots) return;
            $qb->andWhere($qb->expr()->in('f.root_id',$qb->createNamedParameter(array_map('intval',$roots),IQueryBuilder::PARAM_INT_ARRAY)));
        }
        if ($ids !== null) {
            $qb->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $qb->selectAlias('r.path','naming_root');
        $result = $qb->executeQuery();
        try {
            while ($row = $result->fetch()) {
                if ($filename !== '' && mb_stripos(basename($row['cached_path']), $filename) === false) continue;
                if ($scannerMode !== '' && !($this->matchesScannerMode)($row, $scannerMode)) continue;
                yield $row;
            }
        } finally { $result->closeCursor(); }
    }

    public function filingSelection(string $userId, array $filters): array {
        $scannerMode = ValuePresence::scannerMode($filters);
        if ($scannerMode !== '') {
            $qb = ($this->selectionQuery)($userId, $filters, $scannerMode, false);
            $result = $qb->executeQuery();
            $ids = [];
            try {
                while ($row = $result->fetch()) {
                    if (($this->matchesScannerMode)($row, $scannerMode)) $ids[] = (int)$row['id'];
                }
            } finally { $result->closeCursor(); }
            return array_values(array_unique($ids));
        }
        $result = ($this->selectionQuery)($userId, $filters, '', false)->selectDistinct('i.id')->executeQuery();
        try { return array_map('intval', array_column($result->fetchAll(), 'id')); }
        finally { $result->closeCursor(); }
    }

    /** @param ?list<int> $ids @return list<int> */
    public function scopedOcrSelection(string $userId, array $filters, ?array $ids, ?int $rootId): array {
        $qb = ($this->selectionQuery)($userId, $filters, '', false)->selectDistinct('i.id')->setMaxResults(2001);
        if ($ids !== null) {
            $qb->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        } elseif ($rootId !== null) {
            $qb->andWhere($qb->expr()->eq('f.root_id', $qb->createNamedParameter($rootId, IQueryBuilder::PARAM_INT)));
        }
        $result = $qb->executeQuery();
        try { return array_map('intval', array_column($result->fetchAll(), 'id')); }
        finally { $result->closeCursor(); }
    }

}
