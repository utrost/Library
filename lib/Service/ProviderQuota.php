<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\MetadataProviderRetryException;
use OCP\IDBConnection;

final class ProviderQuota {
    public static function reserve(IDBConnection $db, string $bucket): void {
        $deadline = microtime(true) + 2.5;
        $triedInsert = false;
        $dbError = null;
        do {
            $now = (int)floor(microtime(true) * 1000);
            try {
                if ($db->executeStatement('UPDATE *PREFIX*library_lookup_quota SET next_at_ms=? WHERE provider=? AND next_at_ms<=?',
                    [$now + 1000, $bucket, $now]) === 1) {
                    return;
                }
                $slot = $db->executeQuery('SELECT next_at_ms FROM *PREFIX*library_lookup_quota WHERE provider=?', [$bucket]);
                $next = (int)$slot->fetchOne();
                $slot->closeCursor();
                if ($next > $now + 2500) {
                    throw new MetadataProviderRetryException((int)ceil(($next - $now) / 1000));
                }
                if (!$triedInsert) {
                    $triedInsert = true;
                    try {
                        $db->executeStatement('INSERT INTO *PREFIX*library_lookup_quota (provider,next_at_ms) VALUES (?,?)', [$bucket, $now + 1000]);
                        return;
                    } catch (\Throwable) {
                        // Another worker initialized the shared slot first.
                    }
                }
            } catch (MetadataProviderRetryException $error) {
                throw $error;
            } catch (\Throwable $error) {
                $dbError = $error;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        if ($dbError !== null) {
            throw new \RuntimeException('provider_unavailable', 0, $dbError);
        }
        throw new \RuntimeException('rate_limited');
    }
}
