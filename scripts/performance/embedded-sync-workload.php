<?php
declare(strict_types=1);

use OCA\Library\Service\{FileSyncRuns,LibraryScanner,RootService};
use OCP\{IConfig,IDBConnection,IUserManager,Server};
use OCP\Files\IRootFolder;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
});

$uid = getenv('LIBRARY_BENCHMARK_USER') ?: '';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1' || !preg_match('/^library-perf-[a-f0-9]{12}$/D', $uid)) {
    throw new RuntimeException('Use a disposable benchmark account.');
}
$action = $argv[1] ?? '';
$count = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>4,'max_range'=>50000]]);
if ($count === false) throw new InvalidArgumentException('Choose between 4 and 50000 books.');
$db = Server::get(IDBConnection::class);
$roots = Server::get(RootService::class);
$users = Server::get(IUserManager::class);
$start = microtime(true);

function report(array $values): void {
    global $start;
    echo json_encode(['seconds'=>round(microtime(true)-$start,3)]+$values, JSON_THROW_ON_ERROR), PHP_EOL;
}
function archive(array $entries): string {
    $path = tempnam(sys_get_temp_dir(), 'library-scale-');
    try {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create archive');
        foreach ($entries as $name=>$content) {
            $zip->addFromString($name,$content);
            if ($name==='mimetype') $zip->setCompressionName($name,ZipArchive::CM_STORE);
        }
        $zip->close();
        return file_get_contents($path);
    } finally { unlink($path); }
}
function fixtures(string $cbr): array {
    $epub = archive([
        'mimetype'=>'application/epub+zip',
        'META-INF/container.xml'=>'<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container" version="1.0"><rootfiles><rootfile full-path="package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
        'package.opf'=>'<package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="id"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="id">urn:example:scale</dc:identifier><dc:title>Fixture</dc:title><dc:language>en</dc:language></metadata><manifest><item id="page" href="page.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="page"/></spine></package>',
        'page.xhtml'=>'<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Fixture</title></head><body>Fixture</body></html>',
    ]);
    $pdf = "%PDF-1.4\n";
    $xref = "0000000000 65535 f \n";
    foreach (['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>','<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>'] as $i=>$object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($i+1)." 0 obj\n$object\nendobj\n";
    }
    $offset=strlen($pdf);
    $pdf.="xref\n0 4\n".$xref."trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n$offset\n%%EOF\n";
    $cbz = archive(['ComicInfo.xml'=>'<ComicInfo><Title>Fixture</Title></ComicInfo>',
        '001.png'=>base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9SigAAAABJRU5ErkJggg==',true)]);
    return ['epub'=>$epub,'pdf'=>$pdf,'cbz'=>$cbz,'cbr'=>file_get_contents($cbr)];
}

if ($action === 'create') {
    if ($users->userExists($uid)) throw new RuntimeException('Benchmark account already exists');
    $files = fixtures($argv[3] ?? throw new InvalidArgumentException('Pass Fixture4.cbr'));
    $users->createUser($uid,bin2hex(random_bytes(24)));
    $home = Server::get(IRootFolder::class)->getUserFolder($uid);
    $folder = $home->newFolder('Books');
    $local = Server::get(IConfig::class)->getSystemValue('datadirectory').'/'.$uid.'/files/Books';
    if (!is_dir($local) || !is_writable($local)) throw new RuntimeException('Local fixture storage required');
    $formats = array_keys($files);
    for ($i=0; $i<$count; $i++) {
        $batch=$local.'/'.sprintf('%04d',intdiv($i,100));
        if ($i%100 === 0 && !mkdir($batch,0700)) throw new RuntimeException('Cannot create fixture folder');
        $format=$formats[$i%4];
        if (file_put_contents($batch.'/'.sprintf('%05d',$i).'.'.$format,$files[$format])!==strlen($files[$format])) throw new RuntimeException('Short fixture write');
    }
    $root=$roots->saveRoot($uid,'/Books');
    report(['stage'=>'created','root'=>$root['id'],'books'=>$count,'fixtureBytes'=>array_map('strlen',$files)]);
    exit;
}
if (!$users->userExists($uid)) throw new RuntimeException('Benchmark account missing');
$shelves=$roots->listEnabledRoots($uid);
if (count($shelves)!==1 || $shelves[0]['path']!=='/Books') throw new RuntimeException('Benchmark shelf missing');
$root=(int)$shelves[0]['id'];
if ($action === 'index') {
    $last=0;
    $result=Server::get(LibraryScanner::class)->scan($uid,$root,static function(array $progress) use (&$last) {
        $indexed = $progress['indexed'];
        if (is_int($indexed) && $indexed >= $last+500) {
            $last=$indexed;
            report(['stage'=>'indexing','books'=>$indexed]);
        }
    });
    if ($result['errors']) throw new RuntimeException(json_encode($result['errors'],JSON_THROW_ON_ERROR));
    $total=(int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne();
    if ($total!==$count) throw new RuntimeException("Indexed $total of $count");
    report(['stage'=>'indexed','books'=>$total]);
    exit;
}
if ($action === 'edits') {
    // Reproduce historical protected edits. The benchmark separately times comparison and installation.
    $db->executeStatement('UPDATE *PREFIX*library_items SET publisher=?,user_edited=TRUE,protected_fields_json=? WHERE user_id=?',['Workload press','["publisher"]',$uid]);
    report(['stage'=>'seeded','books'=>$count]);
    exit;
}
if ($action === 'compare') {
    $runs=Server::get(FileSyncRuns::class);
    $run=$runs->compareEdited($uid,['manuallyEdited'=>'1'],null);
    report(['stage'=>'frozen','run'=>$run]);
    exit;
}
$run = $argv[3] ?? '';
if (!preg_match('/^[0-9a-f]{32}$/D',$run)) throw new InvalidArgumentException('Pass the frozen run ID');
$runs = Server::get(FileSyncRuns::class);
function state(string $uid,string $run): array {
    global $db;
    return $db->executeQuery('SELECT phase,paused,reason FROM *PREFIX*library_file_sync WHERE user_id=? AND id=?',[$uid,$run])->fetchAssociative()
        ?: throw new RuntimeException('Run does not belong to fixture account');
}
$current = state($uid,$run);
if ($action === 'advance') {
    // Each invocation is a fresh PHP worker. No in-memory cursor survives the boundary.
    for ($i=0; $i<500; $i++) {
        $current=state($uid,$run);
        if ($current['paused']) throw new RuntimeException('Paused: '.$current['reason']);
        if (!in_array($current['phase'],['previewing','applying'],true)) break;
        $runs->advance($uid,$run);
    }
    report(['stage'=>'advanced','steps'=>$i]+state($uid,$run));
    exit;
}
if ($action === 'approve') {
    $choices = [];
    $rows = $db->executeQuery("SELECT item_id,payload FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND status='conflict'",[$run]);
    while ($row=$rows->fetchAssociative()) {
        $data=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        if ($data['fields']!==['publisher'] || empty($data['embeddedOnly']) || count($data['destinations'])!==1) throw new RuntimeException('Unexpected fixture approval');
        $choices[]=$row['item_id'].':'.array_key_first($data['destinations']);
    }
    $rows->closeCursor();
    $runs->command($uid,$run,'approve',$choices);
    report(['stage'=>'approved','conflicts'=>count($choices)]);
    exit;
}
if ($action === 'results') {
    $summary=$db->executeQuery("SELECT f.extension,s.status,COUNT(*) AS books,SUM(s.backup_bytes) AS estimated_original_bytes,
        MAX(s.stage_bytes) AS largest_stage_estimate FROM *PREFIX*library_file_sync_rows s JOIN *PREFIX*library_items i ON i.id=s.item_id
        JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE s.run_id=? AND i.user_id=? GROUP BY f.extension,s.status ORDER BY f.extension,s.status",[$run,$uid])->fetchAllAssociative();
    $retained=$db->executeQuery("SELECT f.extension,COUNT(*) AS receipts,SUM(w.retained_bytes) AS retained_bytes
        FROM *PREFIX*library_writeback_jobs w JOIN *PREFIX*library_items i ON i.id=w.item_id JOIN *PREFIX*library_files f ON f.id=i.library_file_id
        WHERE w.user_id=? AND w.sync_run_id=? GROUP BY f.extension ORDER BY f.extension",[$uid,$run])->fetchAllAssociative();
    report(['stage'=>'result','run'=>$run,'phase'=>$current['phase'],'formatOutcomes'=>$summary,'recovery'=>$retained]);
    $required=$argv[4] ?? '';
    if ($required!=='') {
        $books=array_sum(array_column($summary,'books'));
        if ($current['phase']!=='complete' || $books!==$count || array_diff(array_column($summary,'status'),[$required])
            || ($required==='unchanged' && $retained)) throw new RuntimeException('Unexpected terminal outcomes');
    }
    exit;
}
throw new InvalidArgumentException('Unknown benchmark action');
