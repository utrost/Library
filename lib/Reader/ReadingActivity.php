<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;

/** Present only activity the requester can still resolve in Files. */
final class ReadingActivity {
    public function __construct(private IDBConnection $db, private ReadingStateStore $store,
        private ReaderSource $sources, private IURLGenerator $urls, private IL10N $l10n) {}

    /** @return array<int,array> keyed by item ID, most recent first */
    public function recent(string $uid, int $limit): array {
        $limit = max(1, min(12, $limit));
        $query = $this->db->getQueryBuilder();
        $result = $query->select('item_id', 'payload')->from('library_read_state')
            ->where($query->expr()->eq('user_id', $query->createNamedParameter($uid)))
            ->andWhere($query->expr()->eq('adapter', $query->createNamedParameter(ReadingStateStore::EPUB)))
            ->orderBy('updated_at', 'DESC')->addOrderBy('item_id', 'DESC')
            ->setMaxResults($limit * 2)->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        $out = [];
        foreach ($rows as $row) {
            $id = (int)$row['item_id'];
            $entry = json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR)[0] ?? null;
            $value = $entry === null ? null : $this->present($uid, $id, $entry);
            if ($value !== null) $out[$id] = $value;
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    public function forItem(string $uid, int $id): ?array {
        $first = $this->store->read($uid, $id, ReadingStateStore::EPUB)['events'][0] ?? null;
        return $first === null ? null : $this->present($uid, $id, $first);
    }

    private function present(string $uid, int $id, array $entry): ?array {
        try {
            $grant=(int)($entry['locator']['grant'] ?? 0);
            $source = $this->sources->find($uid, $id, $grant);
        } catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
            return null;
        }
        $same = $source['revision'] === $entry['revision'];
        $point = $entry['locator'];
        $section = $point['chapter'] + 1;
        $summary = isset($point['total'])
            ? $this->l10n->t('Section %1$s of %2$s', [$section, $point['total']])
            : $this->l10n->t('Section %s', [$section]);
        return [
            'reader' => $this->l10n->t('Library reader'), 'summary' => $summary, 'sameRevision' => $same,
            'device' => substr($entry['device'], 0, 8), 'receivedAt' => $entry['receivedAt'],
            'resumeUrl' => $same ? $this->urls->linkToRouteAbsolute('library.reader.show', ['itemId' => $id] + ($grant ? ['grant'=>$grant] : [])) : null,
        ];
    }
}
