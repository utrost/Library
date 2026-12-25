<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;

final class ItemFileLookup {
    public static function find(IDBConnection $db, string $userId, int $itemId): ?int {
        $qb = $db->getQueryBuilder();
        $result = $qb->select('f.file_id')
            ->from('library_items', 'i')
            ->innerJoin('i', 'library_files', 'f', $qb->expr()->eq('i.library_file_id', 'f.id'))
            ->andWhere($qb->expr()->eq('f.user_id', 'i.user_id'))
            ->andWhere($qb->expr()->eq('i.id', $qb->createNamedParameter($itemId)))
            ->andWhere($qb->expr()->eq('i.user_id', $qb->createNamedParameter($userId)))
            ->executeQuery();

        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }

        return (int)$row['file_id'];
    }
}
