<?php

declare(strict_types=1);

use OCA\Library\Service\{GoogleBooksLookupService, InferenceBatchService, ItemService, MetadataBatchService, OpenLibraryLookupService};
use OCP\{ICache, ICacheFactory, IConfig, IDBConnection, IMemcache, IUserManager, IUserSession};
use OCP\Http\Client\{IClient, IClientService};
use OCP\Lock\ILockingProvider;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') {
    throw new RuntimeException('Disposable Nextcloud required');
}
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

function verifyRace(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$server = \OC::$server;
$uid = 'library-smoke';
$server->get(IUserSession::class)->setUser($server->get(IUserManager::class)->get($uid));
$db = $server->get(IDBConnection::class);
$config = $server->get(IConfig::class);
$mode = $argv[1] ?? '';
$cache = new class($mode) extends \OC\Memcache\ArrayCache {
    public function __construct(private string $mode) {}
    public function get($key) {
        if ($this->mode === 'hold') {
            echo "lease claimed\n";
            fflush(STDOUT);
            verifyRace(trim(fgets(STDIN)) === 'finish', 'worker was not released');
        }
        return [['editionId' => $this->mode === 'hold' ? 'OL1M' : 'OL2M', 'title' => 'Synthetic edition', 'match' => 'title_author']];
    }
};
$caches = new class($cache) implements ICacheFactory {
    public function __construct(private IMemcache $cache) {}
    public function isAvailable(): bool { return true; }
    public function isLocalCacheAvailable(): bool { return true; }
    public function createLocking(string $prefix = ''): IMemcache { return $this->cache; }
    public function createDistributed(string $prefix = ''): ICache { return $this->cache; }
    public function createLocal(string $prefix = ''): ICache { return $this->cache; }
    public function createInMemory(int $capacity = 512): ICache { return $this->cache; }
};
$http = new class implements IClientService {
    public function newClient(): IClient { throw new RuntimeException('Provider requests are disabled in this fixture'); }
};
$service = new MetadataBatchService($db, $server->get(ItemService::class), $server->get(InferenceBatchService::class),
    new OpenLibraryLookupService($http, $caches, $db, $config), new GoogleBooksLookupService($http, $caches, $db, $config,\OCP\Server::get(\OCA\Library\Service\PersonalProviderKeys::class)),
    $config, $server->get(ILockingProvider::class));
if (in_array($mode, ['hold', 'probe'], true)) {
    echo $service->advance() ? "processed\n" : "idle\n";
    return;
}

function readWorker(array $pipes, string $expected): void {
    stream_set_timeout($pipes[1], 20);
    $line = fgets($pipes[1]);
    verifyRace($line !== false && trim($line) === $expected, 'Expected worker response ' . $expected);
}

function startWorker(string $mode): array {
    $process = proc_open([PHP_BINARY, __FILE__, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    verifyRace(is_resource($process), 'Worker process did not start');
    return [$process, $pipes];
}

$active = $db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_lookup_jobs WHERE status = ?', ['running']);
verifyRace((int)$active->fetchOne() === 0, 'Fixture requires an idle disposable lookup queue');
$active->closeCursor();
$lookup = $db->executeQuery('SELECT MIN(id) FROM *PREFIX*library_items WHERE user_id = ?', [$uid]);
$itemId = (int)$lookup->fetchOne();
$lookup->closeCursor();
verifyRace($itemId > 0, 'Seed the 50-book batch fixture first');
$job = $service->create($uid, [$itemId], 'openlibrary', ['publisher'], 'review');
$workers = [];
try {
    $workers[] = startWorker('hold');
    [, $first] = $workers[0];
    readWorker($first, 'lease claimed');
    $workers[] = startWorker('probe');
    readWorker($workers[1][1], 'idle');
    verifyRace($service->get($uid, $job['id'])['rows'][0]['status'] === 'working', 'Competing process did not take the active lease');

    $db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET lease_until = ? WHERE user_id = ? AND id = ?', [time() - 1, $uid, $job['id']]);
    $workers[] = startWorker('probe');
    readWorker($workers[2][1], 'processed');
    fwrite($first[0], "finish\n");
    readWorker($first, 'processed');

    $row = $service->get($uid, $job['id'])['rows'][0];
    verifyRace($row['status'] === 'matches' && $row['attempts'] === 2
        && array_column($row['results'], 'editionId') === ['OL2M'], 'The reclaimer alone published its result');
    foreach ($workers as [$process, $pipes]) {
        fclose($pipes[0]);
        fclose($pipes[1]);
        verifyRace(proc_close($process) === 0, 'Worker exited successfully');
    }
    $workers = [];
    echo "lookup_worker_lease_race=passed active_lease_protected=true late_result_discarded=true public_network_requests=0\n";
} finally {
    foreach ($workers as [$process, $pipes]) {
        if (is_resource($process)) proc_terminate($process);
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($process)) proc_close($process);
    }
    $service->control($uid, $job['id'], 'delete');
}
