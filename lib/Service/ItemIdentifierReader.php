<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class ItemIdentifierReader {
    public function __construct(private IDBConnection $db) {
    }

    /**
     * @return array<int, array{scheme:string,displayValue:string,normalizedValue:string,valid:bool,source:string,userEdited:bool}>
     */
    public function catalogueIdentifiers(string $uid, array $ids): array {
        if ($ids === []) return [];
        $qb = $this->db->getQueryBuilder();
        $r = $qb->select('item_id', 'scheme', 'display_value', 'normalized_value', 'valid', 'source', 'user_edited')
            ->from('library_item_identifiers')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('scheme', 'ASC')->addOrderBy('display_value', 'ASC')->executeQuery();
        $byItem = [];
        while ($row = $r->fetch()) $byItem[(int)$row['item_id']][] = [
            'scheme' => (string)$row['scheme'], 'displayValue' => (string)$row['display_value'],
            'normalizedValue' => (string)$row['normalized_value'], 'valid' => (bool)$row['valid'],
            'source' => (string)$row['source'], 'userEdited' => (bool)$row['user_edited'],
        ];
        $r->closeCursor(); return $byItem;
    }

    public function itemIdentifiers(int $itemId): array {
        if ($itemId <= 0) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('idn.scheme', 'idn.display_value', 'idn.normalized_value', 'idn.valid', 'idn.source', 'idn.user_edited')
            ->from('library_item_identifiers', 'idn')
            ->innerJoin('idn', 'library_items', 'i', $qb->expr()->andX(
                $qb->expr()->eq('i.id', 'idn.item_id'),
                $qb->expr()->eq('i.user_id', 'idn.user_id')
            ))
            ->where($qb->expr()->eq('idn.item_id', $qb->createNamedParameter($itemId)))
            ->orderBy('scheme', 'ASC')
            ->addOrderBy('display_value', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $result->fetch()) {
            $rows[] = [
                'scheme' => (string)$row['scheme'],
                'displayValue' => (string)$row['display_value'],
                'normalizedValue' => (string)$row['normalized_value'],
                'valid' => (bool)$row['valid'],
                'source' => (string)$row['source'],
                'userEdited' => (bool)$row['user_edited'],
            ];
        }
        $result->closeCursor();
        return $rows;
    }
}
