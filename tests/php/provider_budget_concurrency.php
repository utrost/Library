<?php
declare(strict_types=1);
// Two independent Nextcloud processes contend for the last local request slot.
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('Disposable instance required');
use OCA\Library\Service\ProviderUsage;
use OCA\Library\Exception\MetadataProviderRetryException;
use OCP\{IConfig, Server};
$usage=Server::get(ProviderUsage::class);
if (($argv[1] ?? '')==='worker') {
    echo "ready\n"; fflush(STDOUT); fgets(STDIN);
    try { $usage->request('loc','test',static fn()=>['record']); echo "sent\n"; }
    catch (MetadataProviderRetryException $e) { echo $e->budgetExhausted ? "limited\n" : "unexpected\n"; }
    exit;
}
$config=Server::get(IConfig::class);
$initial=$usage->report()['loc']['today'];
$config->setAppValue('library','loc_daily_budget',(string)($initial+1));
try {
    $children=[];
    for ($i=0;$i<2;$i++) {
        $process=proc_open([PHP_BINARY,__FILE__,'worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
        if (!is_resource($process) || trim(fgets($pipes[1]))!=='ready') throw new RuntimeException('Worker startup failed');
        $children[]=[$process,$pipes];
    }
    foreach ($children as [$process,$pipes]) { fwrite($pipes[0],"start\n"); fclose($pipes[0]); }
    $out=[];
    foreach ($children as [$process,$pipes]) {
        $out[]=trim(stream_get_contents($pipes[1])); fclose($pipes[1]);
        if (proc_close($process)!==0) throw new RuntimeException('Worker failed');
    }
    sort($out);
    if ($out!==['limited','sent'] || $usage->report()['loc']['today']!==$initial+1) throw new RuntimeException('Budget race');
    echo "concurrent_workers=2 dispatched=1 rejected=1\n";
} finally { $config->deleteAppValue('library','loc_daily_budget'); }
