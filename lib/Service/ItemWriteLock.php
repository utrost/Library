<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IDBConnection;

final class ItemWriteLock {
    /** Lock the owned publication before reading its revision or changing derived rows. */
    public static function lock(IDBConnection $db, string $userId, int $itemId): void {
        if ($db->getDatabaseProvider() === 'sqlite') {
            $db->executeStatement('UPDATE *PREFIX*library_items SET id=id WHERE user_id=? AND id=?', [$userId, $itemId]);
        }
        $qb = $db->getQueryBuilder();
        $qb->select('id')->from('library_items')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($itemId)));
        if ($db->getDatabaseProvider() !== 'sqlite') $qb->forUpdate();
        $result = $qb->executeQuery();
        $found = $result->fetch() !== false;
        $result->closeCursor();
        if (!$found) throw new \OutOfBoundsException('item_not_found');
    }
}
