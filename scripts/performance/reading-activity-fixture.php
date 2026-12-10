<?php
declare(strict_types=1);

use OCA\Library\Reader\KoreaderSync;
use OCA\Library\Reader\ReaderConnections;
use OCA\Library\Reader\ReaderSource;
use OCA\Library\Reader\ReadingStateStore;
use OCP\Server;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $e): void { fwrite(STDERR,$e->getMessage()."\n"); exit(1); });
$uid='library-smoke';
$item=(int)($argv[1] ?? 1);
$book=Server::get(ReaderSource::class)->find($uid,$item);
if ($book['file']->getName()!=='Reader-2.epub') throw new RuntimeException('Expected the synthetic Reader-2.epub');
$store=Server::get(ReadingStateStore::class);
$current=$store->read($uid,$item,ReadingStateStore::EPUB);
$store->record($uid,$item,ReadingStateStore::EPUB,$current['version'],$book['file']->getId(),$book['revision'],
    ['chapter'=>1,'total'=>2,'resource'=>hash('sha256','Book/Text/two.xhtml'),'block'=>10,'fraction'=>0],
    str_repeat('1',32),bin2hex(random_bytes(16)),null);
$book['lease']->close();
$devices=Server::get(ReaderConnections::class);
$ko=Server::get(KoreaderSync::class);
$d=$devices->create($uid,'Benchmark device',ReaderConnections::KOREADER,'');
try {
    $credential=$devices->koreader($d['login'],md5($d['password']));
    $digest=$ko->bind($uid,$item,0);
    $ko->exchange($credential,$digest,null);
    $ko->exchange($credential,$digest,['progress'=>'/body/DocFragment[1]/body/p[1].0','percentage'=>0.25,
        'device'=>'Benchmark device','device_id'=>'bench']);
    $ko->exchange($credential,$digest,['progress'=>'/body/DocFragment[2]/body/p[11].4','percentage'=>0.65,
        'device'=>'Benchmark device','device_id'=>'bench']);
} finally { $devices->revoke($uid,$d['login']); }
echo "Seeded native and KOReader checkpoints.\n";
