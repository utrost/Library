<?php
declare(strict_types=1);

namespace OCP {
    interface IConfig { public function getSystemValueString(string $key, string $fallback): string; }
}

namespace {
    use OCA\Library\Reader\RenderedResourceCache;
    require dirname(__DIR__,2).'/lib/Reader/RenderedResourceCache.php';

    function check(bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); }

    $base = sys_get_temp_dir().'/library-test-cache-'.bin2hex(random_bytes(6));
    mkdir($base,0700);
    $config = new class($base) implements \OCP\IConfig {
        public function __construct(private string $base) {}
        public function getSystemValueString(string $key,string $fallback): string {
            return $key==='tempdirectory' ? $this->base : 'synthetic-instance';
        }
    };
    $cache = new RenderedResourceCache($config);
    $calls = 0;
    $render = static function () use (&$calls): array { return ['markup'=>'chapter '.++$calls]; };
    try {
        $key=['account-a',1,'revision',0];
        $first=$cache->remember($key,false,$render);
        check($first===$cache->remember($key,false,$render) && $calls===1,'Warm read must reuse the chapter');
        foreach ([['account-b',1,'revision',0],['account-a',1,'changed',0],['account-a',1,'revision',5]] as $i=>$other) {
            check($cache->remember($other,false,$render)!==$first && $calls===$i+2,'A different caller, revision or scope must miss');
        }
        $dir=glob($base.'/*')[0];
        foreach (glob($dir.'/*') as $path) file_put_contents($path,'incomplete');
        check($cache->remember($key,false,$render)!==$first,'Interrupted writes must be recoverable');
        foreach (glob($dir.'/*') as $path) touch($path,time()-90000);
        clearstatcache();
        $cache->remember($key,false,$render);
        check($calls===6,'Expired resources must be regenerated');
        $large=static function () use (&$calls): array { ++$calls; return [str_repeat('x',RenderedResourceCache::MAX_BYTES+1),'image/png']; };
        $cache->remember($key,true,$large);
        $cache->remember($key,true,$large);
        check($calls===8,'Large resources should stream without entering the cache');
        for ($i=0;$i<400;$i++) $cache->remember(['account-a',$i],false,$render);
        $files=glob($dir.'/*');
        check(count($files)<=RenderedResourceCache::SLOTS,'Cache grew with catalogue size');
        foreach ($files as $file) check(filesize($file)<=RenderedResourceCache::MAX_BYTES+80,'Cache slot exceeded its byte limit');
        echo "bounded reader resource cache: OK\n";
    } finally {
        foreach (glob($base.'/*/*') as $path) unlink($path);
        foreach (glob($base.'/*') as $dir) rmdir($dir);
        rmdir($base);
    }
}
