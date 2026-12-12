<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\IDBConnection;
use OCP\IL10N;

/** Present a person's native KOReader places under a current Files or selected-book grant. */
final class KoreaderHistory {
    public function __construct(private IDBConnection $db, private ReadingStateStore $store,
        private ReadingFileAccess $files, private IL10N $l10n) {}

    private function binding(string $uid, int $item, string $id, bool $lock = false): ?array {
        if ($id === '') return null;
        $query = $this->db->getQueryBuilder();
        $query->select('binding_id', 'file_id', 'grant_id', 'revision')->from('library_read_documents')
            ->where($query->expr()->eq('user_id', $query->createNamedParameter($uid)))
            ->andWhere($query->expr()->eq('item_id', $query->createNamedParameter($item)))
            ->andWhere($query->expr()->eq('binding_id', $query->createNamedParameter($id)));
        if ($lock) {
            if ($this->db->getDatabaseProvider() === 'sqlite') {
                // Acquire a write transaction before reading the binding, as a device push does.
                $this->db->executeStatement(
                    'UPDATE *PREFIX*library_read_documents SET revision=revision WHERE binding_id=? AND user_id=? AND item_id=?',
                    [$id, $uid, $item]
                );
            } else {
                $query->forUpdate();
            }
        }
        $result = $query->executeQuery();
        try { return $result->fetch() ?: null; } finally { $result->closeCursor(); }
    }

    private function resolve(string $uid, int $item, array $entry, ?int $grant): array {
        $binding = $this->binding($uid, $item, $entry['locator']['binding'] ?? '');
        $grant ??= (int)($binding['grant_id'] ?? 0);
        $lease = $this->files->lease($uid, $grant, $item);
        if (!$lease) throw new \OutOfBoundsException();
        $file = $lease->file;
        $revision = hash('sha256', $file->getId() . ':' . $file->getEtag());
        $paired = $binding && (int)$binding['grant_id'] === $grant && (int)$binding['file_id'] === $file->getId()
            && $binding['revision'] === $revision;
        return ['lease'=>$lease, 'grant'=>$grant, 'revision'=>$revision, 'binding'=>$paired ? $binding['binding_id'] : null,
            'format'=>strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION))];
    }

    private function checkpoint(array $entry, array $access): array {
        $point = $entry['locator'];
        $percentage = (string)round(100 * $point['percentage'], 1);
        $summary = $this->l10n->t('%s%% read', [$percentage]);
        if ($access['format'] === 'pdf' && preg_match('/^[1-9][0-9]{0,7}$/D', $point['progress'])) {
            $summary = $this->l10n->t('Page %s', [$point['progress']]) . ' · ' . $summary;
        }
        $same = $entry['revision'] === $access['revision'] && (int)$entry['fileId'] === $access['lease']->file->getId();
        return ['id'=>ReadingStateStore::checkpointId($entry), 'summary'=>$summary, 'device'=>$point['device'],
            'receivedAt'=>$entry['receivedAt'], 'sameRevision'=>$same,
            'paired'=>$same && $access['binding'] !== null && ($point['binding'] ?? '') === $access['binding']];
    }

    public function latest(string $uid, int $item, array $entry, ?int $grant): array {
        $access = $this->resolve($uid, $item, $entry, $grant);
        try {
            return $this->checkpoint($entry, $access) + ['grant'=>$access['grant'],
                'reader'=>'KOReader', 'adapter'=>ReaderConnections::KOREADER, 'resumeUrl'=>null];
        } finally { $access['lease']->close(); }
    }

    public function history(string $uid, int $item, int $grant): array {
        $state = $this->store->read($uid, $item, ReaderConnections::KOREADER);
        if (!$state['events']) throw new \OutOfBoundsException();
        $access = $this->resolve($uid, $item, $state['events'][0], $grant);
        try {
            return ['version'=>$state['version'], 'checkpoints'=>array_map(
                fn(array $entry): array => $this->checkpoint($entry, $access), $state['events'])];
        } finally { $access['lease']->close(); }
    }

    public function restore(string $uid, int $item, int $grant, string $version, string $checkpoint): string {
        $state = $this->store->read($uid, $item, ReaderConnections::KOREADER);
        if (!$state['events']) throw new \OutOfBoundsException();
        $access = $this->resolve($uid, $item, $state['events'][0], $grant);
        try {
            if (!$access['binding'] || !hash_equals($state['version'], $version)) throw new \DomainException();
            $this->db->beginTransaction();
            try {
                if (!$this->binding($uid, $item, $access['binding'], true)) throw new \DomainException();
                foreach ($state['events'] as $entry) {
                    $candidate = $this->checkpoint($entry, $access);
                    if (!$candidate['paired'] || !hash_equals($candidate['id'], $checkpoint)) continue;
                    $point = $entry['locator'];
                    $point['device'] = 'Library';
                    $point['device_id'] = 'library-restore';
                    $next = $this->store->record($uid, $item, ReaderConnections::KOREADER, $version, $entry['fileId'],
                        $entry['revision'], $point, '', bin2hex(random_bytes(16)), null);
                    if ($next === null) break;
                    $this->db->commit();
                    return $next;
                }
                throw new \DomainException();
            } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
        } finally { $access['lease']->close(); }
    }
}
