<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Exception\MetadataProviderRetryException;
use OCP\{IConfig, IDBConnection};

final class ProviderUsage {
    public const PROVIDERS = ['googlebooks'=>'Google Books','comicvine'=>'Comic Vine','loc'=>'Library of Congress','openlibrary'=>'Open Library','dnb'=>'DNB'];
    private int $dispatched = 0;
    public function __construct(private IDBConnection $db, private IConfig $config) {}
    public function dispatched(): int { return $this->dispatched; }

    public static function window(string $provider, int $at): array {
        $zone = new \DateTimeZone($provider === 'googlebooks' ? 'America/Los_Angeles' : 'UTC');
        $start = (new \DateTimeImmutable('@'.$at))->setTimezone($zone)->setTime(0,0);
        return [$start->getTimestamp(), $start->modify('+1 day')->getTimestamp()];
    }
    public static function budgetKey(string $provider): string {
        return $provider === 'comicvine' ? 'comicvine_hourly_budget' : $provider.'_daily_budget';
    }
    private function budget(string $provider): int {
        $default = match ($provider) {
            'comicvine' => '200',
            'googlebooks' => '1000',
            default => '0',
        };
        return (int)$this->config->getAppValue('library', self::budgetKey($provider), $default);
    }
    private function first(string $sql, array $params): mixed {
        $result = $this->db->executeQuery($sql,$params);
        try { return $result->fetchOne(); } finally { $result->closeCursor(); }
    }
    public function request(string $provider, string $operation, callable $send, ?string $keyBucket = null, ?callable $reserveQuota = null): array {
        $now = time();
        [$start,$reset] = self::window($provider,$now);
        $limit = $this->budget($provider);
        $id = bin2hex(random_bytes(16));
        $this->db->insertIgnoreConflict('library_provider_days',['provider'=>$provider,'window_start'=>$start,'calls'=>0]);
        if ($keyBucket !== null) {
            $this->db->insertIgnoreConflict('library_provider_days', ['provider'=>$keyBucket, 'window_start'=>$start, 'calls'=>0]);
        }
        $this->db->beginTransaction();
        try {
            if ($reserveQuota !== null) $reserveQuota($limit, $now);
            // Comic Vine's instance limit is reserved over a rolling hour.
            $dailyLimit = $provider === 'comicvine' ? 0 : $limit;
            $params = [$provider,$start];
            if ($dailyLimit > 0) $params[] = $dailyLimit;
            $changed = $this->db->executeStatement('UPDATE *PREFIX*library_provider_days SET calls=calls+1 WHERE provider=? AND window_start=?'.($dailyLimit > 0 ? ' AND calls<?' : ''),$params);
            if ($changed !== 1) throw new MetadataProviderRetryException(max(1,$reset-$now), true);
            if ($keyBucket !== null) {
                $reserved = $this->db->executeStatement(
                    'UPDATE *PREFIX*library_provider_days SET calls=calls+1 WHERE provider=? AND window_start=? AND calls<?',
                    [$keyBucket, $start, 1000]
                );
                if ($reserved !== 1) throw new MetadataProviderRetryException(max(1, $reset-$now), true);
            }
            $this->db->executeStatement('INSERT INTO *PREFIX*library_provider_calls (id,provider,operation,started,outcome) VALUES (?,?,?,?,?)',[$id,$provider,$operation,$now,'unconfirmed']);
            $this->db->commit();
        } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
        $this->dispatched++;
        try {
            $result = $send();
            $outcome = !$result || ($result['totalItems'] ?? null) === 0 || ($result['numFound'] ?? $result['number_of_total_results'] ?? null) === 0 ? 'no_results' : 'success';
            return $result;
        } catch (MetadataProviderRetryException $error) {
            $outcome = 'throttled';
            throw $error;
        } catch (\Throwable $error) {
            $outcome = 'request_failed';
            throw $error;
        } finally {
            $this->db->executeStatement("UPDATE *PREFIX*library_provider_calls SET outcome=? WHERE id=? AND outcome='unconfirmed'",[$outcome,$id]);
        }
    }

    public function report(): array {
        $report = [];
        foreach (array_keys(self::PROVIDERS) as $provider) {
            $report[$provider] = $this->providerReport($provider);
        }
        return $report;
    }
    public function providerReport(string $provider): array {
        $now = time();
        [$today,$reset] = self::window($provider,$now);
        $since = (new \DateTimeImmutable('@'.$today))->setTimezone(new \DateTimeZone($provider === 'googlebooks' ? 'America/Los_Angeles' : 'UTC'))->modify('-29 days')->getTimestamp();
        $report = ['name'=>self::PROVIDERS[$provider],'budget'=>$this->budget($provider),'reset'=>$reset,
            'today'=>(int)$this->first('SELECT calls FROM *PREFIX*library_provider_days WHERE provider=? AND window_start=?',[$provider,$today]),
            'month'=>(int)$this->first('SELECT SUM(calls) FROM *PREFIX*library_provider_days WHERE provider=? AND window_start>=?',[$provider,$since]),
            'lastError'=>$this->first("SELECT MAX(started) FROM *PREFIX*library_provider_calls WHERE provider=? AND outcome IN ('throttled','request_failed')",[$provider]) ?: null];
        if ($provider === 'comicvine') {
            $report['hour'] = (int)$this->first('SELECT COUNT(*) FROM *PREFIX*library_provider_calls WHERE provider=? AND started>?', [$provider, $now-3600]);
        }
        return $report;
    }
    public function prune(): int {
        $threshold = time()-32*86400;
        $deleted = $this->db->executeStatement('DELETE FROM *PREFIX*library_provider_calls WHERE started<?',[$threshold]);
        return $deleted + $this->db->executeStatement('DELETE FROM *PREFIX*library_provider_days WHERE window_start<?',[$threshold]);
    }
}
