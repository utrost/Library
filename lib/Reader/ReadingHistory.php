<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\IL10N;

final class ReadingHistory {
    public function __construct(private ReaderSource $sources, private ReadingStateStore $store,
        private KoreaderHistory $koreader, private IL10N $l10n, private FixedPageSource $fixed) {}

    private function source(string $uid, int $item, int $grant, string $adapter): array {
        if ($adapter === ReadingStateStore::EPUB) return $this->sources->find($uid, $item, $grant);
        if ($adapter !== ReadingStateStore::FIXED) throw new \OutOfBoundsException();
        $lease = $this->fixed->lease($uid, $item, $grant);
        return ['file'=>$lease->file, 'lease'=>$lease, 'revision'=>FixedPageSource::revision($lease->file)];
    }

    public function checkpoints(string $uid, int $item, int $grant, string $adapter): array {
        if ($adapter === ReaderConnections::KOREADER) return $this->koreader->history($uid, $item, $grant);
        $source = $this->source($uid, $item, $grant, $adapter);
        try {
            $state = $this->store->read($uid, $item, $adapter);
            $entries = [];
            foreach ($state['events'] as $entry) {
                $point = $entry['locator'];
                if ($adapter === ReadingStateStore::FIXED) {
                    $entries[] = [
                        'id'=>ReadingStateStore::checkpointId($entry),
                        'summary'=>$this->l10n->t('Page %1$s of %2$s', [$point['page'], $point['total']]),
                        'device'=>$entry['device'], 'receivedAt'=>$entry['receivedAt'],
                        'sameRevision'=>$source['revision'] === $entry['revision'],
                    ];
                    continue;
                }
                $section = $point['chapter'] + 1;
                $block = $point['textBlock'] ?? $point['block'];
                $entries[] = [
                    'id'=>ReadingStateStore::checkpointId($entry), 'section'=>$section, 'block'=>$block,
                    'summary'=>$this->l10n->t('Section %s', [$section]) . ' · ' . $this->l10n->t('Block %s', [$block + 1]),
                    'character'=>$point['character'] ?? null, 'device'=>substr($entry['device'], 0, 8),
                    'receivedAt'=>$entry['receivedAt'], 'sameRevision'=>$source['revision'] === $entry['revision'],
                ];
            }
            return ['version'=>$state['version'], 'checkpoints'=>$entries];
        } finally { $source['lease']->close(); }
    }

    public function restore(string $uid, int $item, int $grant, string $adapter, string $version, string $checkpoint): string {
        if ($adapter === ReaderConnections::KOREADER) return $this->koreader->restore($uid, $item, $grant, $version, $checkpoint);
        $source = $this->source($uid, $item, $grant, $adapter);
        try {
            $state = $this->store->read($uid, $item, $adapter);
            foreach ($state['events'] as $entry) {
                if (!hash_equals(ReadingStateStore::checkpointId($entry), $checkpoint)) continue;
                if ($source['revision'] !== $entry['revision']) break;
                $point = $entry['locator'];
                unset($point['grant']);
                if ($grant > 0) $point['grant'] = $grant;
                $event = substr(hash('sha256', 'restore:' . $version . ':' . $checkpoint), 0, 32);
                $next = $this->store->record($uid, $item, $adapter, $version, $source['file']->getId(),
                    $entry['revision'], $point, '', $event, null);
                if ($next !== null) return $next;
                break;
            }
            throw new \DomainException();
        } finally { $source['lease']->close(); }
    }
}
