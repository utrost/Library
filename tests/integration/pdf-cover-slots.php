<?php
declare(strict_types=1);
// Run on disposable Nextcloud to check contention across independent PHP workers.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable fixture required');
if (($argv[1] ?? '') === 'worker') {
    define('OC_CONSOLE', true);
    require '/var/www/html/lib/base.php';
    $cache = \OCP\Server::get(\OCA\Library\Service\CoverThumbnailService::class);
    $slot = $cache->acquirePdfRenderSlot();
    if ($slot === null) exit(1);
    try {
        $start = hrtime(true);
        usleep(650000);
        echo json_encode([$start,hrtime(true)]);
    } finally {
        $cache->releaseBuildLock($slot);
    }
    exit;
}
$workers = [];
for ($i=0; $i<6; $i++) {
    $process = proc_open([PHP_BINARY, __FILE__, 'worker'], [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Worker launch failed');
    $workers[] = [$process,$pipes[1]];
}
$events = [];
foreach ($workers as [$process,$pipe]) {
    $output = stream_get_contents($pipe);
    fclose($pipe);
    if (proc_close($process)!==0) throw new RuntimeException('Worker failed');
    [$start,$end] = json_decode($output,true,4,JSON_THROW_ON_ERROR);
    $events[] = [$start,1];
    $events[] = [$end,-1];
}
sort($events);
$active=0; $peak=0;
foreach ($events as [, $change]) { $active+=$change; $peak=max($peak,$active); }
$expected = (int)(getenv('LIBRARY_EXPECT_PDF_SLOTS') ?: 2);
if (!in_array($expected, [1, 2], true) || $active !== 0 || $peak !== $expected) throw new RuntimeException("Unexpected peak: $peak");
echo "PASS six workers completed with a peak of $peak simultaneous PDF renders\n";
