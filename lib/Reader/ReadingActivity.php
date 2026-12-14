<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\RootShareService;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;

/** Private reading activity projected through the viewer's current access. */
final class ReadingActivity {
    public function __construct(private IDBConnection $db, private ReadingStateStore $store,
        private ReaderSource $sources, private IURLGenerator $urls, private IL10N $l10n,
        private KoreaderHistory $koreader, private RootShareService $sharing, private FixedPageSource $fixed) {}

    /** @return array<int,array> keyed by item ID, most recent accessible reader first */
    public function recent(string $uid, int $limit, bool $nativeOnly = false): array {
        $limit = max(1, min(12, $limit));
        $adapters=[ReadingStateStore::EPUB,ReadingStateStore::FIXED];
        if (!$nativeOnly) $adapters[]=ReaderConnections::KOREADER;
        $query = $this->db->getQueryBuilder();
        $result = $query->select('item_id', 'adapter', 'payload')->from('library_read_state')
            ->where($query->expr()->eq('user_id', $query->createNamedParameter($uid)))
            ->andWhere($query->expr()->in('adapter', $query->createNamedParameter($adapters, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('updated_at', 'DESC')->addOrderBy('item_id', 'DESC')->addOrderBy('adapter', 'DESC')
            ->setMaxResults($limit * 3)->executeQuery();
        try { $rows = $result->fetchAll(); } finally { $result->closeCursor(); }
        $out = [];
        foreach ($rows as $row) {
            $id = (int)$row['item_id'];
            if (isset($out[$id])) continue;
            $entry = json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR)[0] ?? null;
            if ($entry === null) continue;
            $state = $this->present($uid, $id, $row['adapter'], $entry, null);
            if ($state === null) continue;
            if ($state['grant']) {
                $grant = $state['grant'];
                $book = $this->sharing->book($uid, $grant, $id);
                if (!$book) continue;
                $args = ['grantId'=>$grant, 'itemId'=>$id];
                $details = $this->urls->linkToRouteAbsolute('library.page.index', ['details' => $id, 'grant' => $grant]);
                $state['sharedCard'] = ['id'=>$id, 'title'=>$book['title'], 'creators'=>$book['creators'],
                    'shared'=>true, 'shareGrant'=>$grant, 'detailsUrl'=>$details,
                    'openUrl'=>$this->urls->linkToRouteAbsolute('library.root_share.open', $args),
                    'recordOpenUrl'=>$this->urls->linkToRouteAbsolute('library.root_share.recordOpen', $args),
                    'coverUrl'=>$this->urls->linkToRouteAbsolute('library.root_share.cover', $args)];
            }
            $out[$id] = $state;
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** Return both readers on details, with a deterministic order for events in the same second. */
    public function readersForItem(string $uid, int $id, int $grant, string $format): array {
        $adapters = strtolower($format) === 'epub' ? [ReadingStateStore::EPUB, ReaderConnections::KOREADER] : [ReadingStateStore::FIXED, ReaderConnections::KOREADER];
        $places = [];
        foreach ($adapters as $adapter) {
            $entry = $this->store->read($uid, $id, $adapter)['events'][0] ?? null;
            if ($entry === null) continue;
            $value = $this->present($uid, $id, $adapter, $entry, $grant);
            if ($value !== null) $places[] = $value;
        }
        usort($places, static fn(array $a, array $b): int => ($b['receivedAt'] <=> $a['receivedAt']) ?: strcmp($b['adapter'], $a['adapter']));
        return $places;
    }

    public function forItem(string $uid, int $id): ?array {
        return $this->readersForItem($uid, $id, 0, 'epub')[0] ?? null;
    }

    private function present(string $uid, int $id, string $adapter, array $entry, ?int $grant): ?array {
        try {
            if ($adapter === ReaderConnections::KOREADER) return $this->koreader->latest($uid, $id, $entry, $grant);
            if ($adapter === ReadingStateStore::FIXED) {
                $grant ??= (int)($entry['locator']['grant'] ?? 0);
                $lease = $this->fixed->lease($uid, $id, $grant);
                $same = FixedPageSource::revision($lease->file) === $entry['revision'];
                return ['grant'=>$grant,'adapter'=>$adapter,'reader'=>$this->l10n->t('Library reader'),
                    'summary'=>$this->l10n->t('Page %1$s of %2$s', [$entry['locator']['page'],$entry['locator']['total']]),
                    'sameRevision'=>$same,'device'=>$entry['device'],'receivedAt'=>$entry['receivedAt'],
                    'resumeUrl'=>$same ? $this->urls->linkToRouteAbsolute('library.fixed_reader.show', ['itemId'=>$id,'grant'=>$grant]) : null];
            }
            if ($adapter !== ReadingStateStore::EPUB) return null;
            $grant ??= (int)($entry['locator']['grant'] ?? 0);
            $source = $this->sources->find($uid, $id, $grant);
        } catch (\OutOfBoundsException|NotFoundException|NotPermittedException|StorageNotAvailableException) {
            return null;
        }
        try {
            $same = $source['revision'] === $entry['revision'];
            $point = $entry['locator'];
            $section = $point['chapter'] + 1;
            $summary = isset($point['total']) ? $this->l10n->t('Section %1$s of %2$s', [$section, $point['total']])
                : $this->l10n->t('Section %s', [$section]);
            return ['grant'=>$grant, 'adapter'=>$adapter, 'reader'=>$this->l10n->t('Library reader'),
                'summary'=>$summary, 'sameRevision'=>$same, 'device'=>substr($entry['device'], 0, 8),
                'receivedAt'=>$entry['receivedAt'], 'resumeUrl'=>$same ? $this->urls->linkToRouteAbsolute('library.reader.show',
                    ['itemId'=>$id] + ($grant ? ['grant'=>$grant] : [])) : null];
        } finally { $source['lease']->close(); }
    }
}
