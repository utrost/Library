<?php
declare(strict_types=1);

use OCA\Library\BackgroundJob\ScanJob;
use OCA\Library\Service\CatalogueQueryService;
use OCA\Library\Service\LibraryScanner;
use OCA\Library\Service\RootService;
use OCA\Library\Service\ScanJobService;
use OCP\BackgroundJob\IJobList;
use OCP\Server;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable Nextcloud required');
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

$uid = 'library-smoke';
$action = $argv[1] ?? '';
$run = $argv[2] ?? '';
if (!preg_match('/^[a-f0-9]{12}$/D', $run)) throw new RuntimeException('Invalid fixture id');
$disk = '/tmp/library-folder-actions-fixture/' . $run;
$shelf = '/FolderActionsFixture/' . $run;
$folder = $shelf . '/Magazines';
$scanner = Server::get(LibraryScanner::class);
$roots = Server::get(RootService::class);
$source = file_get_contents('/tmp/library-fixture.pdf');
$time = time() - 150;
if (!str_starts_with($source, '%PDF')) throw new RuntimeException('Fixture PDF is absent');
$put = static function (string $relative, string $contents, int $mtime) use ($disk): void {
    $target = $disk . '/' . $relative;
    if (file_put_contents($target, $contents) !== strlen($contents) || !touch($target, $mtime)) {
        throw new RuntimeException('Could not write folder fixture');
    }
};
$catalogue = Server::get(CatalogueQueryService::class);
$find = static function (string $path, string $status = '') use ($catalogue, $uid): array {
    $state = $catalogue->queryCatalogue($uid, ['folder' => $path, 'status' => $status], ['page' => 1, 'limit' => 20], false);
    return array_map(static fn(array $item): array => [$item['id'], basename($item['cachedPath']), $item['title']], $state['items']);
};

switch ($action) {
    case 'seed':
        if (!mkdir($disk)) throw new RuntimeException('Could not create independent fixture directory');
        foreach (['Magazines', 'Magazines/nested', 'MagazinesNext'] as $directory) {
            if (!is_dir("$disk/$directory")) mkdir("$disk/$directory");
        }
        foreach (['Retained' => 'Magazines/Retained.pdf', 'Missing' => 'Magazines/nested/Missing.pdf',
            'Sibling' => 'MagazinesNext/Sibling.pdf'] as $name => $path) {
            $put($path, $source . "\n% folder fixture: $name\n", $time);
        }
        $root = $roots->saveRoot($uid, $shelf, 'Folder actions fixture', true);
        $result = $scanner->scanDirectory($uid, $root['id'], $shelf);
        if ($result['errors']) throw new RuntimeException(implode("\n", $result['errors']));
        $missing = array_values(array_filter($find($folder), static fn(array $row): bool => $row[1] === 'Missing.pdf'));
        if (count($missing) !== 1) throw new RuntimeException('Fixture records did not seed');
        echo json_encode(['folder' => $folder, 'shelf' => $shelf, 'rootId' => $root['id'], 'id' => $missing[0][0]]);
        break;
    case 'wide':
        for ($i = 1; $i <= 24; $i++) {
            $put('Magazines/Volume-' . $i . '.pdf', $source . "\n% Volume $i\n", $time);
        }
        $root = $roots->saveRoot($uid, $shelf, 'Folder actions fixture', true);
        $result = $scanner->scanDirectory($uid, $root['id'], $shelf);
        if ($result['errors']) throw new RuntimeException(implode("\n", $result['errors']));
        echo json_encode(['folder' => $folder, 'rootId' => $root['id']]);
        break;
    case 'change':
        if (!unlink("$disk/Magazines/nested/Missing.pdf")) throw new RuntimeException('Could not remove fixture');
        $put('Magazines/Retained.pdf', $source . "\n% New scan revision\n", $time + 60);
        $put('Magazines/Added.pdf', $source . "\n% New publication\n", $time + 60);
        $put('MagazinesNext/NewSibling.pdf', $source . "\n% Outside folder scope\n", $time + 60);
        break;
    case 'replace':
        $put('Magazines/nested/Missing.pdf', $source . "\n% different publication at the same path\n", $time + 90);
        break;
    case 'run':
        $job = (int)($argv[3] ?? 0);
        $args = ['userId' => $uid, 'jobId' => $job];
        Server::get(ScanJob::class)->run($args);
        Server::get(IJobList::class)->remove(ScanJob::class, $args);
        $state = Server::get(ScanJobService::class)->getJob($uid, $job);
        echo json_encode(['job' => $state, 'visible' => $find($folder),
            'missing' => $find($folder, 'missing'), 'sibling' => $find("$shelf/MagazinesNext")]);
        break;
    case 'offline':
        if (!rename("$disk/Magazines", "$disk/Offline")) throw new RuntimeException('Could not detach fixture folder');
        break;
    case 'online':
        if (!rename("$disk/Offline", "$disk/Magazines")) throw new RuntimeException('Could not reconnect fixture folder');
        break;
    default:
        throw new RuntimeException('Unknown folder fixture action');
}
