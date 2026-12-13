<?php

declare(strict_types=1);

use OCA\Library\Service\RootService;
use OCP\IDBConnection;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') {
    throw new RuntimeException('Disposable Nextcloud required');
}
define('OC_CONSOLE', true);
require ($argv[1] ?? '/var/www/html') . '/lib/base.php';

function verifyRootPath(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$roots = \OC::$server->get(RootService::class);
$db = \OC::$server->get(IDBConnection::class);
$uid = 'library-root-migration';
// Longer than MySQL can index directly under utf8mb4, with short enough individual path segments.
$prefix = '/Root migration/' . str_repeat(str_repeat('📚', 55) . '/', 15);
$firstPath = $prefix . 'First';
$secondPath = $prefix . 'Second';
$fixture = __DIR__ . '/library-root-migration.json';

if (($argv[2] ?? '') === 'seed') {
    $first = $roots->saveRoot($uid, $firstPath, 'Before upgrade', false);
    verifyRootPath($first['id'] > 0, 'Legacy root was stored');
    $roots->markScanned($first['id']);
    file_put_contents($fixture, json_encode($roots->findRoot($uid, $first['id']), JSON_THROW_ON_ERROR));
    return;
}

if (is_file($fixture)) {
    $old = json_decode(file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
    verifyRootPath($roots->findRoot($uid, $old['id']) === $old, 'Upgrade preserved the existing root and scan timestamp');
}

$first = $roots->saveRoot($uid, $firstPath, 'First');
$second = $roots->saveRoot($uid, $secondPath, 'Second');
verifyRootPath($first['id'] > 0 && $second['id'] > 0 && $first['id'] !== $second['id'], 'Roots can share a long prefix');
verifyRootPath($first['path'] === $firstPath && $second['path'] === $secondPath, 'Full Unicode paths round trip');
verifyRootPath(!isset($old) || $old['id'] === $first['id'], 'An upgraded root can be found by the full path');
$firstAgain = $roots->saveRoot($uid, '  ' . $firstPath . '/  ', 'Reused');
verifyRootPath($firstAgain['id'] === $first['id'] && $firstAgain['label'] === 'Reused', 'Saving a normalized duplicate reuses the root');
$anotherOwner = $roots->saveRoot($uid . '-other', $firstPath);
verifyRootPath($anotherOwner['id'] > 0 && $anotherOwner['id'] !== $first['id'], 'Roots are unique per owner');

try {
    $roots->updateRoot($uid, $second['id'], $firstPath);
    throw new RuntimeException('Renaming onto another root unexpectedly succeeded');
} catch (\OCP\DB\Exception $e) {
    verifyRootPath($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, 'The path uniqueness constraint rejected the rename');
}
verifyRootPath($roots->findRoot($uid, $second['id'])['path'] === $secondPath, 'Failed rename preserved the previous path');

$newPath = $prefix . 'Renamed';
$roots->updateRoot($uid, $second['id'], $newPath);
$renamed = $roots->saveRoot($uid, $newPath, 'After rename');
verifyRootPath($renamed['id'] === $second['id'] && $renamed['path'] === $newPath, 'Rename updates the digest and full path together');
$hash = $db->executeQuery('SELECT path_hash FROM *PREFIX*library_roots WHERE id = ?', [$renamed['id']])->fetchOne();
verifyRootPath($hash === hash('sha256', $newPath), 'Stored digest matches the exact path');
foreach ([$first, $second, $anotherOwner] as $root) {
    $roots->deleteRoot($root['userId'], $root['id']);
}
echo 'root_path_migration=passed existing_root=' . (isset($old) ? 'preserved' : 'fresh_install') . "\n";
