<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\MetadataProviderRetryException;
use OCP\DB\Exception as DatabaseException;
use OCP\IDBConnection;

/** A pacing row serializes reservations. Expiring rows count requests in the preceding hour. */
final class ComicVineQuota {
    public function __construct(private IDBConnection $db) {}

    public function reserve(string $bucket): void {
        $now = (int)floor(microtime(true) * 1000);
        $exists = $this->db->executeQuery('SELECT 1 FROM *PREFIX*library_lookup_quota WHERE provider=?', [$bucket])->fetchOne();
        if (!$exists) {
            // A plain insert allows the unique index to arbitrate concurrent first requests on MariaDB.
            try {
                $this->db->executeStatement('INSERT INTO *PREFIX*library_lookup_quota (provider,next_at_ms) VALUES (?,?)', [$bucket, 0]);
            } catch (DatabaseException $e) {
                if ($e->getReason() !== DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) throw $e;
            }
        }
        $this->db->beginTransaction();
        try {
            $reserved = $this->db->executeStatement(
                'UPDATE *PREFIX*library_lookup_quota SET next_at_ms=? WHERE provider=? AND next_at_ms<=?',
                [$now + 1000, $bucket, $now]
            );
            if (!$reserved) {
                $next = $this->db->executeQuery('SELECT next_at_ms FROM *PREFIX*library_lookup_quota WHERE provider=?', [$bucket])->fetchOne();
                throw new MetadataProviderRetryException(max(1, (int)ceil(((int)$next - $now) / 1000)));
            }
            $pattern = $bucket . '.%';
            $this->db->executeStatement('DELETE FROM *PREFIX*library_lookup_quota WHERE provider LIKE ? AND next_at_ms<=?', [$pattern, $now]);
            $window = $this->db->executeQuery('SELECT COUNT(*) AS used, MIN(next_at_ms) AS first_expiry FROM *PREFIX*library_lookup_quota WHERE provider LIKE ?', [$pattern])->fetch();
            if ((int)$window['used'] >= 200) {
                throw new MetadataProviderRetryException(max(1, (int)ceil(((int)$window['first_expiry'] - $now) / 1000)));
            }
            $slot = $bucket . '.' . dechex(intdiv($now, 1000));
            $this->db->executeStatement('INSERT INTO *PREFIX*library_lookup_quota (provider,next_at_ms) VALUES (?,?)', [$slot, $now + 3600000]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function backoff(string $bucket, int $seconds): void {
        $until = (int)ceil(microtime(true) * 1000) + $seconds * 1000;
        $this->db->executeStatement('UPDATE *PREFIX*library_lookup_quota SET next_at_ms=? WHERE provider=? AND next_at_ms<?', [$until, $bucket, $until]);
    }
}
