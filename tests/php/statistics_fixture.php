<?php

declare(strict_types=1);

use OCA\Library\BackgroundJob\LibraryStatisticsJob;
use OCA\Library\Service\CatalogueQueryService;
use OCA\Library\Service\GenreService;
use OCA\Library\Service\LibraryScanner;
use OCA\Library\Service\LibraryStatisticsService;
use OCA\Library\Service\LibraryStatisticsSnapshot;
use OCP\BackgroundJob\IJobList;
use OCA\Library\Service\RootService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

function check(bool $passed, string $message): void {
    if (!$passed) throw new RuntimeException($message);
}
function publication(string $title): string {
    $path = tempnam(sys_get_temp_dir(), 'statistics-epub-');
    try {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->addFromString('META-INF/container.xml', '<container><rootfile full-path="package.opf"/></container>');
        $zip->addFromString('package.opf', '<package xmlns:dc="http://purl.org/dc/elements/1.1/">
            <metadata><dc:title>' . $title . '</dc:title></metadata>
            <manifest><item id="text" href="one.xhtml" media-type="application/xhtml+xml"/></manifest>
            <spine><itemref idref="text"/></spine></package>');
        $zip->addFromString('one.xhtml','<html><body><p>' . $title . '</p></body></html>');
        $zip->close();
        return file_get_contents($path);
    } finally { unlink($path); }
}

$uid = 'library-smoke';
$users = Server::get(IUserManager::class);
Server::get(IUserSession::class)->setUser($users->get($uid));
$home = Server::get(IRootFolder::class)->getUserFolder($uid);
$db = Server::get(IDBConnection::class);
$roots = Server::get(RootService::class);
$scanner = Server::get(LibraryScanner::class);
$current = (new DateTimeImmutable('first day of this month', new DateTimeZone('UTC')))->setTime(0,0);
$seed = [
    ['Aster','epub','en',0,1,'finished'],
    ['Bridge','pdf','de',0,1,''],
    ['Coast','cbz','und',1,0,'finished'],
    ['Dusk','cbr','de; en',1,0,''],
    ['Echo','epub','fr',2,0,''],
    ['Fern','azw','it',2,0,''],
    ['Grove','pdf','es',0,0,''],
    ['Harbor','cb7','pt',1,0,''],
    ['Iris','epub','nl',0,0,''],
    ['Juniper','pdf','',0,0,'finished'],
    ['Kestrel','pdf','en',0,0,'finished'],
];
$files = [];
for ($shelf = 0; $shelf < 7; $shelf++) {
    $name = 'Statistics shelf ' . ($shelf + 1);
    $folder = $home->newFolder($name);
    foreach ($seed as $index => [$title]) {
        if ($index % 7 === $shelf) $files[$title] = $folder->newFile($title . '.epub',publication($title))->getId();
    }
    $root = $roots->saveRoot($uid,'/'.$name,$name,true);
    $scanner->scan($uid,(int)$root['id']);
}
$items = [];
foreach ($seed as [$title,$extension,$language,$monthsAgo,$opened,$status]) {
    $file = $files[$title];
    $db->executeStatement('UPDATE *PREFIX*library_files SET extension=?,created_at=?,scan_status=? WHERE user_id=? AND file_id=?',
        [$extension,$current->modify("-$monthsAgo months")->getTimestamp(),$title === 'Kestrel' ? 'missing' : 'indexed',$uid,$file]);
    $result = $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',
        [$uid,$file]);
    try { $item = (int)$result->fetchOne(); } finally { $result->closeCursor(); }
    check($item > 0,'Missing fixture book');
    $items[$title] = $item;
    $db->executeStatement('UPDATE *PREFIX*library_items SET title=?,language=?,last_opened_at=?,workflow_status=?,marked_for_deletion_at=? WHERE user_id=? AND id=?',
        [$title,$language,$opened ? time() : null,$status,$title === 'Juniper' ? time() : null,$uid,$item]);
}
$genres = Server::get(GenreService::class);
$fantasy = (int)$genres->starter($uid,'fantasy')['id'];
$highFantasy = (int)$genres->starter($uid,'high-fantasy')['id'];
$mystery = (int)$genres->starter($uid,'mystery')['id'];
$fiction = (int)$genres->starter($uid,'fiction')['id'];
$genres->assign($uid,$items['Aster'],$fantasy,true);
$genres->assign($uid,$items['Aster'],$highFantasy,true);
$genres->assign($uid,$items['Bridge'],$highFantasy,true);
$genres->assign($uid,$items['Bridge'],$mystery,true);
$genres->assign($uid,$items['Coast'],$fiction,true);

$service = Server::get(LibraryStatisticsService::class);
$snapshots = Server::get(LibraryStatisticsSnapshot::class);
$pending = $snapshots->read($uid);
$jobs = Server::get(IJobList::class);
check($pending['pending'] && $pending['data'] === null && $jobs->has(LibraryStatisticsJob::class,['uid'=>$uid]), 'First request queues a refresh');
$queued = $jobs->getJobs(LibraryStatisticsJob::class,1,0)[0] ?? null;
check($queued instanceof LibraryStatisticsJob, 'Statistics job can be loaded');
$queued->start($jobs);
$cached = $snapshots->read($uid);
$data = $cached['data'];
check(!$cached['pending'] && $data !== null && $cached['updatedAt'] > 0, 'Background job produces the cached response');
check($data['counts'] === ['total'=>9,'opened'=>2,'finished'=>2],'Private distinct book totals');
check(count($data['additions']) === 12 && array_column(array_slice($data['additions'],-3),'count') === [2,3,4], 'Monthly index history');
check($data['additions'][9]['firstIndex'] && !$data['additions'][11]['firstIndex'], 'First indexing month');
check(array_column($data['formats'],'count','key') == ['comics'=>3,'epub'=>3,'pdf'=>2,'other'=>1], 'Format buckets');
check(in_array('@other',array_column($data['shelves'],'key'),true), 'Grouped shelves');
check(array_column($data['languages'],'count','key')['@unknown'] === 1, 'Unknown language');
check(end($data['languages'])['key'] === '@other', 'Grouped languages');
check(array_column($data['fiction']['genres'],'count','label') === ['Fantasy'=>2,'Mystery'=>1] && $data['fiction']['unclassified'] === 1, 'Fiction counts and descendant deduplication');

$catalogue = Server::get(CatalogueQueryService::class);
$bookCount = static fn(array $filter): int => $catalogue->countCatalogue($uid,['statistic'=>json_encode($filter,JSON_THROW_ON_ERROR)]);
foreach (['formats','shelves','languages'] as $group) {
    $rows = $data[$group];
    check(array_sum(array_column($rows,'count')) === 9, $group . ' has an exclusive bucket per book');
    foreach ($rows as $row) check($bookCount($row['filter']) === $row['count'], $group . ' drill-down matches counted books');
}
check($bookCount(['month',$current->format('Y-m')]) === 4 && $bookCount(['fictionOnly',$fiction]) === 1, 'Month and uncategorized fiction links');
check($bookCount(['format',[]]) === 0 && $bookCount(['otherShelves',['invalid']]) === 0, 'Invalid filters fail closed');
check($service->overview('library-statistics-other')['counts'] === ['total'=>0,'opened'=>0,'finished'=>0], 'Other accounts see empty statistics');
echo "Library statistics fixtures passed.\n";
