<?php
declare(strict_types=1);

namespace OCP { interface IDBConnection {} }

namespace OCA\Library\Service {
    // Drive the deadline without making the test sleep.
    function microtime(bool $asFloat): float { return $GLOBALS['quotaTime']; }
    function usleep(int $micros): void { $GLOBALS['quotaTime'] += $micros / 1000000; }
}
namespace {
    use OCA\Library\Service\ProviderQuota;
    use OCA\Library\Exception\MetadataProviderRetryException;
    require_once __DIR__.'/../../lib/Service/ProviderQuota.php';
    require_once __DIR__.'/../../lib/Exception/MetadataProviderRetryException.php';

    final class QuotaDatabase implements \OCP\IDBConnection {
        public array $slots = [];
        public bool $racing = false;
        public bool $unavailable = false;
        public bool $contended = false;

        public function executeStatement(string $sql, array $params): int {
            if ($this->unavailable) throw new RuntimeException('fixture database failure');
            if (str_starts_with($sql, 'INSERT')) {
                [$key, $next] = $params;
                if ($this->racing) {
                    $this->slots[$key] = $next;
                    $this->racing = false;
                    throw new RuntimeException('concurrent insert');
                }
                if (isset($this->slots[$key])) throw new RuntimeException('duplicate key');
                $this->slots[$key] = $next;
                return 1;
            }
            [$next, $key, $now] = $params;
            if ($this->contended) { $this->slots[$key] = $now + 1000; return 0; }
            if (!isset($this->slots[$key]) || $this->slots[$key] > $now) return 0;
            $this->slots[$key] = $next;
            return 1;
        }
        public function executeQuery(string $sql, array $params): object {
            return new class($this->slots[$params[0]] ?? false) {
                public function __construct(private int|false $next) {}
                public function fetchOne(): int|false { return $this->next; }
                public function closeCursor(): void {}
            };
        }
    }

    $GLOBALS['quotaTime'] = 1.0;
    $db = new QuotaDatabase();
    ProviderQuota::reserve($db, 'first');
    ProviderQuota::reserve($db, 'second');
    if ($db->slots !== ['first' => 2000, 'second' => 2000]) throw new RuntimeException('Buckets interfered');
    $db->racing = true;
    ProviderQuota::reserve($db, 'third');
    if ($db->slots['third'] < 3000) throw new RuntimeException('Concurrent first slot was reused');
    $db->slots['backoff'] = 12000;
    try {
        ProviderQuota::reserve($db, 'backoff');
        throw new LogicException('Expected provider retry');
    } catch (MetadataProviderRetryException $retry) {
        if ($retry->retryAfter < 9) throw new RuntimeException('Provider retry period was shortened');
    }
    $db->contended = true;
    try {
        ProviderQuota::reserve($db, 'first');
        throw new LogicException('Expected bounded wait');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'rate_limited') throw $error;
    }
    $db->contended = false;
    $db->unavailable = true;
    try {
        ProviderQuota::reserve($db, 'first');
        throw new LogicException('Expected failure');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'provider_unavailable' || !$error->getPrevious()) throw $error;
    }
    echo "provider quota contracts passed\n";
}
