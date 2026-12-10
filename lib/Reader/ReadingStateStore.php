<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\IDBConnection;

/** Indexed, account-private state. A revision and adapter identify the meaning of each locator. */
final class ReadingStateStore {
    public const EPUB = 'library-epub';
    public const FIXED = 'library-fixed';
    public const HISTORY_LIMIT = 12;

    public function __construct(private IDBConnection $db, private ReaderPositions $legacy) {}

    public static function checkpointId(array $entry): string {
        return hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR));
    }

    /** Reading an old installation never rewrites data or enumerates the catalogue. */
    public function read(string $uid, int $item, string $adapter): array {
        $result = $this->db->executeQuery(
            'SELECT generation,payload FROM *PREFIX*library_read_state WHERE user_id=? AND item_id=? AND adapter=?',
            [$uid, $item, $adapter]
        );
        try {
            $row = $result->fetch();
        } finally {
            $result->closeCursor();
        }
        if ($row) {
            $events = json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR);
            return ['version' => $row['generation'], 'stored' => true, 'events' => $events];
        }

        $raw = $adapter === self::EPUB ? $this->legacy->get($uid, $item) : '';
        $old = json_decode($raw, true);
        $events = [];
        if (is_array($old) && isset($old['revision'], $old['chapter'], $old['block'], $old['fraction'])) {
            $revision = $old['revision'];
            unset($old['revision']);
            $events[] = ['format' => 1, 'event' => '', 'device' => '', 'fileId' => null, 'revision' => $revision,
                'locator' => $old, 'clientTime' => null, 'receivedAt' => null];
        }
        return ['version' => hash('sha256', $raw), 'stored' => false, 'events' => $events];
    }

    /**
     * Caller resolves current access and normalizes adapter input before recording. An atomic
     * compare-and-swap accepts intentional backward moves and rejects stale or reordered writes.
     * Return null for a conflict. Retrying the latest accepted event returns its existing token.
     */
    public function record(string $uid, int $item, string $adapter, string $expected, int $fileId,
        string $revision, array $locator, string $device, string $event, ?int $clientTime, int $history = self::HISTORY_LIMIT): ?string {
        $state = $this->read($uid, $item, $adapter);
        $entry = ['format' => 1, 'event' => $event, 'device' => $device, 'fileId' => $fileId,
            'revision' => $revision, 'locator' => $locator, 'clientTime' => $clientTime];
        foreach ($state['events'] as $index => $past) {
            if ($past['event'] !== $event || $past['device'] !== $device) continue;
            unset($past['receivedAt']);
            return $index === 0 && $entry === $past ? $state['version'] : null;
        }
        if (!hash_equals($state['version'], $expected)) return null;

        $entry['receivedAt'] = time();
        $history = array_slice($state['events'], 0, $history);
        array_unshift($history, $entry);
        $payload = json_encode($history, JSON_THROW_ON_ERROR);
        $version = bin2hex(random_bytes(32));
        $values = ['generation' => $version, 'updated_at' => $entry['receivedAt'], 'payload' => $payload];
        $saved = $state['stored']
            ? $this->db->executeStatement(
                'UPDATE *PREFIX*library_read_state SET generation=?,updated_at=?,payload=? '
                . 'WHERE user_id=? AND item_id=? AND adapter=? AND generation=?',
                [$version, $entry['receivedAt'], $payload, $uid, $item, $adapter, $expected])
            : $this->db->insertIgnoreConflict('library_read_state', $values + ['user_id' => $uid, 'item_id' => $item, 'adapter' => $adapter]);
        if ($saved === 1) return $version;

        // A simultaneous identical retry may have won the write.
        $winner = $this->read($uid, $item, $adapter);
        $current = $winner['events'][0] ?? [];
        unset($current['receivedAt'], $entry['receivedAt']);
        return $current === $entry ? $winner['version'] : null;
    }

    /** Restore into an empty namespace or acknowledge the exact same history. Existing reading always wins. */
    public function restore(string $uid, int $item, string $adapter, string $expected, array $events): void {
        $state = $this->read($uid,$item,$adapter);
        if ($state['events'] === $events) return;
        if ($state['stored'] || $state['events'] || !hash_equals($expected,$state['version'])) {
            throw new \DomainException('reading_activity_changed');
        }
        $inserted = $this->db->insertIgnoreConflict('library_read_state',[
            'user_id'=>$uid, 'item_id'=>$item, 'adapter'=>$adapter, 'generation'=>bin2hex(random_bytes(32)),
            'updated_at'=>min(time(),$events[0]['receivedAt'] ?? 0), 'payload'=>json_encode($events,JSON_THROW_ON_ERROR),
        ]);
        if ($inserted !== 1 && $this->read($uid,$item,$adapter)['events'] !== $events) {
            throw new \DomainException('reading_activity_changed');
        }
    }

    public function clearPositions(string $uid): void {
        $this->db->executeStatement('DELETE FROM *PREFIX*library_read_state WHERE user_id=? AND adapter IN (?,?,?)',
            [$uid,self::EPUB,self::FIXED,ReaderConnections::KOREADER]);
    }

    public function deleteUser(string $uid): void {
        $this->db->executeStatement('DELETE FROM *PREFIX*library_read_state WHERE user_id=?', [$uid]);
    }
}
