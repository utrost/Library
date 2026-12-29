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
if ($action==='interactive') {
    if (!in_array($current['phase'],['previewing','applying'],true)) throw new RuntimeException('An active historical run is required');
    $owner=$uid.'-live-'.bin2hex(random_bytes(3));
    $users->createUser($owner,bin2hex(random_bytes(24)));
    $home=Server::get(IRootFolder::class)->getUserFolder($owner);
    $folder=$home->newFolder('Interactive');
    $source=Server::get(IConfig::class)->getSystemValue('datadirectory').'/'.$uid.'/files/Books/0000/00000.epub';
    $bytes=file_get_contents($source);
    if ($bytes===false) throw new RuntimeException('EPUB fixture unavailable');
    $book=$folder->newFile('Edit.epub',$bytes);
    $shelf=(int)$roots->saveRoot($owner,'/Interactive')['id'];
    $scanner=Server::get(LibraryScanner::class);
    $scanner->scan($owner,$shelf);
    $bookId=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=?',[$owner])->fetchOne();
    $items=Server::get(\OCA\Library\Service\ItemService::class);
    $saved=$items->updateItem($owner,$bookId,['publisher'=>'Interactive press'],afterSave:function(array $before,array $after) use($owner,$bookId,$runs) {
        if (!$runs->queueEdit($owner,$bookId,$before,$after)) throw new RuntimeException('Ordinary save did not queue');
    });
    if (!$saved) throw new RuntimeException('Save unavailable');
    $committed=microtime(true);
    $incoming=$folder->newFolder('Incoming');
    $incoming->newFile('Scanned.epub',$bytes);
    $scan=$scanner->scanDirectory($owner,$shelf,'/Interactive/Incoming');
    if ($scan['errors'] || $scan['indexed']!==1) throw new RuntimeException('Concurrent discovery failed');
    $scanSeconds=microtime(true)-$committed;
    $deadline=microtime(true)+120;
    do {
        $runs->background(1);
        $result=$runs->latestForBook($owner,$bookId);
        if (($result['status'] ?? '')==='applied') break;
        usleep(10000);
    } while (microtime(true)<$deadline);
    if (($result['status'] ?? '')!=='applied' || Server::get(\OCA\Library\Metadata\PublicationMetadataService::class)->extract($book)['publisher']!=='Interactive press') {
        throw new RuntimeException('Ordinary save was not verified during historical work');
    }
    report(['stage'=>'interactive','book'=>$bookId,'historicalPhase'=>$current['phase'],'scanSeconds'=>round($scanSeconds,3),
        'saveToVerificationSeconds'=>round(microtime(true)-$committed,3)]);
    exit;
}
if ($action === 'advance') {
    // Each invocation is a fresh PHP worker. No in-memory cursor survives the boundary.
    $formats=[]; $contention=0; $startingPhase=$current['phase'];
    for ($i=0; $i<500; $i++) {
        $current=state($uid,$run);
        if ($current['paused']) throw new RuntimeException('Paused: '.$current['reason']);
        if (!in_array($current['phase'],['previewing','applying'],true)) break;
        $status=$current['phase']==='previewing' ? 'queued':'pending';
        $next=$db->executeQuery('SELECT s.item_id,f.extension FROM *PREFIX*library_file_sync_rows s
            JOIN *PREFIX*library_items i ON i.id=s.item_id JOIN *PREFIX*library_files f ON f.id=i.library_file_id
            WHERE s.run_id=? AND s.status=? AND i.user_id=? ORDER BY s.item_id LIMIT 1',[$run,$status,$uid])->fetchAssociative();
        $began=hrtime(true);
        try { $runs->advance($uid,$run); }
        catch (\OCP\Lock\LockedException) { $contention++; usleep(10000); continue; }
        if ($next) {
            $settled=$db->executeQuery('SELECT status FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND item_id=?',[$run,$next['item_id']])->fetchOne();
            if ($settled===$status) continue;
            $format=$next['extension'];
            $formats[$format]??=['books'=>0,'seconds'=>0];
            $formats[$format]['books']++;
            $formats[$format]['seconds']+=(hrtime(true)-$began)/1e9;
        }
    }
    report(['stage'=>'advanced','steps'=>$i,'at'=>time(),'fromPhase'=>$startingPhase,'contention'=>$contention,
        'formatWork'=>$formats]+state($uid,$run));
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
    $required=$argv[4] ?? '';
    $measurements=[];
    if ($required!=='') {
        $books=array_sum(array_column($summary,'books'));
        if ($current['phase']!=='complete' || $books!==$count || array_diff(array_column($summary,'status'),[$required])
            || ($required==='unchanged' && $retained)) throw new RuntimeException('Unexpected terminal outcomes');
        // Observe the actual fixture publications, independently of the write receipt.
        $home=Server::get(IRootFolder::class)->getUserFolder($uid);
        $local=Server::get(IConfig::class)->getSystemValue('datadirectory').'/'.$uid.'/files';
        $reader=Server::get(\OCA\Library\Metadata\PublicationMetadataService::class);
        $manifest=dirname($local).'/.library-benchmark-installed.jsonl';
        $record=$required==='applied';
        if (!$record && !is_file($manifest)) throw new RuntimeException('Missing installed-publication manifest');
        $stream=fopen($record ? $manifest.'.partial' : $manifest,$record ? 'wb' : 'rb');
        if (!$stream) throw new RuntimeException('Manifest unavailable');
        $last=0; $known=[];
        try {
            do {
                $rows=$db->executeQuery('SELECT i.id,f.cached_path,f.extension,s.payload FROM *PREFIX*library_file_sync_rows s
                    JOIN *PREFIX*library_items i ON i.id=s.item_id JOIN *PREFIX*library_files f ON f.id=i.library_file_id
                    WHERE s.run_id=? AND i.user_id=? AND i.id>? ORDER BY i.id LIMIT 256',[$run,$uid,$last])->fetchAllAssociative();
                foreach ($rows as $book) {
                    $last=(int)$book['id'];$format=$book['extension'];$path=$book['cached_path'];
                    if (!preg_match('~^/Books/[0-9]{4}/[0-9]{5}\.(epub|pdf|cbz|cbr)$~D',$path)) throw new RuntimeException('Unexpected fixture path');
                    $payload=json_decode($book['payload'],true,64,JSON_THROW_ON_ERROR);
                    $dest=$payload['destinations'][$format] ?? throw new RuntimeException('Unverified fixture format');
                    $bytes=filesize($local.$path); $hash=hash_file('sha256',$local.$path);
                    if ($bytes===false || $hash===false) throw new RuntimeException('Missing publication');
                    // A fresh digest for every publication. Identical bytes of the same format have identical metadata.
                    if (!isset($known[$format][$hash])) {
                        $node=$home->get(ltrim($path,'/'));
                        if (($reader->extract($node)['publisher'] ?? '')!=='Workload press') throw new RuntimeException('Incorrect embedded publisher: '.$path);
                        $known[$format][$hash]=true;
                    }
                    $expectedEtag=$record ? ($payload['verifiedFiles'][$dest['fileId']]['etag'] ?? null) : $dest['etag'];
                    $line=json_encode([$last,$path,$bytes,$hash,$expectedEtag,filemtime($local.$path)],JSON_THROW_ON_ERROR)."\n";
                    if ($record ? fwrite($stream,$line)!==strlen($line) : fgets($stream)!==$line) throw new RuntimeException('Unexpected replacement: '.$path);
                    $m=&$measurements[$format];
                    $m??=['booksVerified'=>0,'comparisonSourceBytes'=>0,'installationSourceBytes'=>0,'installedBytes'=>0];
                    $m['booksVerified']++;
                    $m['comparisonSourceBytes']+=(int)$dest['size'];
                    if ($record) {
                        $m['installationSourceBytes']+=(int)$dest['size'];
                        $m['installedBytes']+=$bytes;
                    }
                    unset($m);
                }
            } while (count($rows)===256);
            if (!$record && fgets($stream)!==false) throw new RuntimeException('Extra installed publications');
        } finally { fclose($stream); }
        if ($record && !rename($manifest.'.partial',$manifest)) throw new RuntimeException('Manifest commit failed');
    }
    report(['stage'=>'result','run'=>$run,'phase'=>$current['phase'],'formatOutcomes'=>$summary,'recovery'=>$retained,'measured'=>$measurements]);
    exit;
}
throw new InvalidArgumentException('Unknown benchmark action');
