<?php
/** Disposable Nextcloud integration test. Only synthetic account keys are used. */
declare(strict_types=1);

use OCA\Library\Reader\ReaderPositions;
use OCA\Library\Reader\ReadingStateStore;
use OCP\Server;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

$store = Server::get(ReadingStateStore::class);
$legacy = Server::get(ReaderPositions::class);
$uid = 'reader-state-fixture-' . bin2hex(random_bytes(6));
$empty = hash('sha256', '');
$adapter = ReadingStateStore::EPUB;
$device = bin2hex(random_bytes(16));
$revision = hash('sha256', 'fixture revision');
function check(bool $result, string $test): void {
    if (!$result) throw new RuntimeException($test);
}

try {
    $old = json_encode(['revision' => $revision, 'chapter' => 3, 'block' => 2, 'fraction' => 85], JSON_THROW_ON_ERROR);
    check($legacy->save($uid, 10, $empty, $old), 'legacy fixture');
    $state = $store->read($uid, 10, $adapter);
    check(!$state['stored'] && $state['version'] === hash('sha256', $old), 'lazy migration');
    check($state['events'][0]['locator']['chapter'] === 3 && $state['events'][0]['receivedAt'] === null, 'legacy anchor');
    $token = $state['version'];
    $locator = ['chapter' => 1, 'block' => 0, 'fraction' => 0];
    $event = bin2hex(random_bytes(16));
    $write = fn ($expected, $id, $point) => $store->record($uid, 10, $adapter, $expected, 100, $revision, $point, $device, $id, 1);
    $first = $write($token, $event, $locator);
    check($first !== null && $first !== $token, 'backward move');
    check($write($token, $event, $locator) === $first, 'identical replay');
    check($write($first, $event, ['chapter' => 0]) === null, 'changed replay');
    check($write($token, bin2hex(random_bytes(16)), $locator) === null, 'out of order');
    check(count($store->read($uid, 10, $adapter)['events']) === 2, 'prior checkpoint retained');
    $token = $first;
    for ($i = 0; $i < 20; $i++) {
        $token = $write($token, bin2hex(random_bytes(16)), ['chapter' => $i]);
        check($token !== null, 'ordered save');
    }
    check(count($store->read($uid, 10, $adapter)['events']) === ReadingStateStore::HISTORY_LIMIT + 1, 'bounded history');
    check($store->read($uid, 11, $adapter)['events'] === [], 'other copy');
    check($store->read($uid, 10, 'another-adapter')['events'] === [], 'other adapter');
    check($store->read($uid . '-other', 10, $adapter)['events'] === [], 'other account');
    check($legacy->get($uid, 10) === $old, 'original preview position preserved');
} finally {
    $store->deleteUser($uid);
    $legacy->deleteUser($uid);
}
check($store->read($uid, 10, $adapter)['events'] === [], 'deletion');
echo "Reading-state migration, ordering, isolation and retention passed.\n";
