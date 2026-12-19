<?php
declare(strict_types=1);

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, get_class($e).' in '.basename($e->getFile()).':'.$e->getLine().' '.$e->getMessage()."\n");
    exit(1);
});

use OCA\Library\Controller\ComicVineController;
use OCA\Library\Exception\MetadataProviderRetryException;
use OCA\Library\Service\{BookAccessService,ComicVineQuota,ComicVineReference,ComicVineReview,CurationPortabilityService,FileSyncRuns,ItemService,LibraryScanner,ProviderHistory,RootService};
use OCP\{ICache,IConfig,IDBConnection,IUserManager,IUserSession,Server};
use OCP\Diagnostics\IEventLogger;
use OCP\Files\IRootFolder;
use OCP\Http\Client\{IClient,IClientService,IResponse};
use OCP\Security\ICredentialsManager;

function verify(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function fails(callable $fn, string $expected): void {
    try { $fn(); } catch (Throwable $e) { verify($e->getMessage() === $expected, 'Wrong error for '.$expected); return; }
    throw new RuntimeException('Expected '.$expected);
}

final class FixtureClient extends \OC\Http\Client\Client implements IClientService {
    public int $calls = 0;
    public array $lastQuery = [];
    public function __construct() {}
    public function newClient(): IClient { return $this; }
    public function get(string $uri, array $options = []): IResponse {
        $this->calls++;
        $q = $options['query'];
        $this->lastQuery = array_diff_key($q, ['api_key'=>true]);
        verify($options['stream'] && !$options['allow_redirects'] && !$options['http_errors'] && isset($q['api_key']), 'bounded authenticated transport');
        $status = 200; $code = 1; $rows = []; $total = 0; $headers = [];
        if ($uri === 'https://comicvine.gamespot.com/api/search/') {
            verify($q['resources'] === 'volume' && !isset($q['offset']), 'volume search uses pages');
            switch ($q['query']) {
                case 'Meridian':
                    $total = 11;
                    foreach (($q['page'] ?? 1) === 1 ? [1970,2020] : [2024] as $year) {
                        $cover = $year === 1970 ? 'https://comicvine.gamespot.com/a/uploads/scale_small/1/1/meridian.jpg'
                            : 'https://other.invalid/a/uploads/scale_small/1/1/meridian.jpg';
                        $rows[] = ['id'=>$year, 'name'=>'Meridian', 'start_year'=>(string)$year, 'publisher'=>['name'=>'Reference Press'],
                            'site_detail_url'=>"https://comicvine.gamespot.com/meridian/4050-$year/", 'description'=>'omitted synopsis',
                            'image'=>['small_url'=>$cover]];
                    }
                    break;
                case 'Thanos Rising':
                    $total = 21;
                    $volumes = match ($q['page']) {
                        1 => [109808 => ['True Believers: Thanos Rising', 1], 95750 => ['Thanos', 18],
                            18214 => ['Wildstorm Rising', 2], 59511 => ['Thános Rising', 5],
                            68190 => ['Thanos Rising', 1], 90301 => ['Thanos UpRising', 1]],
                        2 => [513 => ['Rising Sun', 3]],
                        default => [666 => ['Rising: Thanos', 1]],
                    };
                    foreach ($volumes as $id => [$name, $count]) {
                        $rows[] = ['id'=>$id, 'name'=>$name, 'count_of_issues'=>$count, 'start_year'=>'2013',
                            'publisher'=>['name'=>'Marvel'], 'site_detail_url'=>"https://comicvine.gamespot.com/thanos-rising/4050-$id/"];
                    }
                    break;
                case 'invalid': $code = 100; break;
                case 'offline': throw new RuntimeException('synthetic private URL must be redacted');
                case 'slow': $status = 429; $headers['Retry-After'] = '40'; break;
                case 'oversize': return new \OC\Http\Client\Response(new \GuzzleHttp\Psr7\Response(200, [], str_repeat('x',131073)), true);
            }
        } elseif (preg_match('~\Ahttps://comicvine\.gamespot\.com/api/issue/4000-(61|7002)/\z~', $uri, $match)) {
            $id = (int)$match[1];
            verify(str_contains($q['field_list'], 'person_credits') && str_contains($q['field_list'], 'description'), 'review requests credits and description');
            $thanos = $id === 7002;
            $slug = $thanos ? 'thanos-rising' : 'meridian';
            $rows = ['id'=>$id, 'name'=>$thanos ? 'Synthetic issue' : null, 'volume'=>['id'=>$thanos ? 59511 : 1970],
                'issue_number'=>$thanos ? '2' : '1/2', 'cover_date'=>$thanos ? '2013-07' : '1971-11',
                'store_date'=>$thanos ? '2013-05-01' : '1971-08-08', 'site_detail_url'=>"https://comicvine.gamespot.com/$slug/4000-$id/",
                'description'=>'<p>A reviewed &amp; readable synopsis.</p><script>hidden evil()</script><p>A second paragraph.</p>',
                'person_credits'=>[['name'=>'Synthetic Writer','role'=>'writer'],['name'=>'Synthetic Artist','role'=>'artist'],
                    ['name'=>'Synthetic Artist','role'=>'cover'],['name'=>'Synthetic Editor','role'=>'editor']]];
            $total = 1;
        } elseif (preg_match('~\Ahttps://comicvine\.gamespot\.com/api/volume/4050-(1970|59511)/\z~', $uri, $match)) {
            $id = (int)$match[1];
            $thanos = $id === 59511;
            $slug = $thanos ? 'thanos-rising' : 'meridian';
            $rows = ['id'=>$id, 'name'=>$thanos ? 'Thanos Rising' : 'Meridian', 'publisher'=>['name'=>$thanos ? 'Marvel' : 'Reference Press'],
                'site_detail_url'=>"https://comicvine.gamespot.com/$slug/4050-$id/"];
            $total = 1;
        } else {
            verify($uri === 'https://comicvine.gamespot.com/api/issues/', 'fixed issue endpoint');
            if (str_starts_with($q['filter'], 'volume:59511')) {
                verify($q['filter'] === 'volume:59511,issue_number:2', 'zero-padded issue uses the canonical integer filter');
                foreach ([7002 => [59511, '2'], 7020 => [59511, '20'], 7102 => [68190, '02']] as $id => [$volume, $number]) {
                    $rows[] = ['id'=>$id, 'name'=>'Synthetic issue', 'volume'=>['id'=>$volume], 'issue_number'=>$number,
                        'site_detail_url'=>"https://comicvine.gamespot.com/thanos-rising/4000-$id/"];
                }
                $total = count($rows);
            } else {
                verify($q['filter'] === 'volume:1970' || str_starts_with($q['filter'], 'volume:1970,issue_number:'), 'issue scoped to chosen volume');
                verify(isset($q['offset']) && !isset($q['page']), 'issue listings use offsets');
                $number = $q['filter'] === 'volume:1970' ? '1:2' : substr($q['filter'], strlen('volume:1970,issue_number:'));
                foreach ([61=>null,62=>'Special edition'] as $id=>$name) {
                    $rows[] = ['id'=>$id,'name'=>$name,'volume'=>['id'=>1970],'issue_number'=>$number,'cover_date'=>'1971-11','store_date'=>'1971-08-08',
                        'site_detail_url'=>"https://comicvine.gamespot.com/meridian/4000-$id/",
                        'image'=>['thumb_url'=>"https://static.comicvine.com/a/uploads/scale_avatar/1/1/cover-$id.png"]];
                }
                $rows[] = array_merge($rows[0], ['volume'=>['id'=>2020]]);
                $total = count($rows);
            }
        }
        $json = json_encode(['status_code'=>$code,'results'=>$rows,'number_of_total_results'=>$total], JSON_THROW_ON_ERROR);
        return new \OC\Http\Client\Response(new \GuzzleHttp\Psr7\Response($status, $headers, $json), true);
    }
}

if (($argv[1] ?? '') === 'race-limit') {
    $config = Server::get(IConfig::class);
    if ($argv[2] === 'set') {
        $used = Server::get(\OCA\Library\Service\ProviderUsage::class)->providerReport('comicvine')['hour'];
        $config->setAppValue('library','comicvine_hourly_budget',(string)($used+1));
    } else {
        $config->deleteAppValue('library','comicvine_hourly_budget');
    }
    exit;
}

if (($argv[1] ?? '') === 'race') {
    $quota = Server::get(ComicVineQuota::class);
    $delay = (int)(((float)$argv[3] - microtime(true)) * 1000000);
    verify($delay > 0, 'quota workers started on time');
    usleep($delay);
    try {
        $quota->request($argv[2], 'test', fn()=>[]);
        echo "admitted\n";
    } catch (MetadataProviderRetryException) {
        echo "throttled\n";
    }
    exit;
}

$uid = 'library-smoke';
$db = Server::get(IDBConnection::class);
$config = Server::get(IConfig::class);
$items = Server::get(ItemService::class);
$session = Server::get(IUserSession::class);
$session->setUser(Server::get(IUserManager::class)->get($uid));
$home = Server::get(IRootFolder::class)->getUserFolder($uid);

function snapshot(int $id): string {
    global $uid, $items, $home;
    $entry = $items->findItem($uid,$id);
    $file = $home->getById((int)$entry['fileId'])[0];
    $portable = Server::get(CurationPortabilityService::class);
    $job = $portable->create($uid,'export')['id'];
    for ($i=0; $i<200 && $portable->show($uid,$job)['status'] === 'exporting'; $i++) $portable->advance();
    $records = iterator_to_array($portable->download($uid,$job),false);
    array_shift($records); // The archive header has a creation timestamp.
    $portable->control($uid,$job,'delete');
    $portable->expire();
    $state = [$entry, $items->exportCorrectedMetadata($uid)['items'], $items->exportCorrectedMetadataSidecarManifest($uid)['items'],
        $records, Server::get(ProviderHistory::class)->recent($uid,$id), hash('sha256',$file->getContent())];
    return hash('sha256',json_encode($state,JSON_THROW_ON_ERROR));
}
if (($argv[1] ?? '') === 'snapshot') { echo snapshot((int)$argv[2])."\n"; exit; }
if (($argv[1] ?? '') === 'verify-apply') {
    foreach (array_slice($argv, 2) as $fixtureId) {
        $fixtureId = (int)$fixtureId;
        $saved = $items->findItem($uid, $fixtureId);
        verify($saved['title'] === 'Local issue', 'unselected title stays as found');
        verify($saved['printedIssue'] === '2' && $saved['canonicalSeries'][0]['name'] === 'Thanos Rising' && $saved['canonicalSeries'][0]['part'] === '2', 'reviewed issue and series are saved together');
        verify(array_column($saved['canonicalAuthors'], 'name') === ['Synthetic Writer','Synthetic Artist','Synthetic Editor'], 'selected creator identities are linked');
        verify($saved['fieldSources']['description'] === 'provider:comicvine' && $saved['description'] === "A reviewed & readable synopsis.\nA second paragraph.", 'multi-line synopsis is normalized and attributed');
        verify($saved['publicationDate'] === '2013-05-01' && $saved['coverDateLabel'] === '2013-07', 'cover and in-store dates remain distinct');
        $comparison = Server::get(\OCA\Library\Service\FileSyncDocuments::class)->inspect($uid, $fixtureId, ['title','seriesNumber','publication','description']);
        $proposed = $comparison['destinations']['cbz']['review']['after'];
        verify($proposed['seriesNumber'] === ['2'] && $proposed['publication'] === ['Thanos Rising'] && $proposed['description'] === [$saved['description']], 'CBZ preview includes reviewed series, number and description');
        $file = $home->getById((int)$saved['fileId'])[0];
        $zip = new ZipArchive();
        $local = tempnam(sys_get_temp_dir(), 'cv-check'); file_put_contents($local, $file->getContent());
        $zip->open($local);
        verify(str_contains($zip->getFromName('ComicInfo.xml'), '<Number>1/2</Number>'), 'source file waits for explicit file sync');
        $zip->close();
        $runs = Server::get(FileSyncRuns::class);
        $run = $runs->syncManualEdits($uid, [], [$fixtureId]);
        for ($step = 0; $step < 12; $step++) {
            $state = $runs->detail($uid, $run, 1);
            if (!in_array($state['phase'], ['manual_compare', 'applying'], true)) break;
            $runs->advance($uid, $run);
        }
        $preview = $runs->detail($uid, $run, 1);
        verify($preview['phase'] === 'review' && $preview['rows'][0]['destinations'][0]['after']['seriesNumber'] === ['2'], 'Sync this book includes the corrected issue number');
        $runs->command($uid, $run, 'approve', [$fixtureId.':cbz']);
        for ($step = 0; $step < 12 && $runs->detail($uid, $run, 1)['phase'] === 'applying'; $step++) $runs->advance($uid, $run);
        $result = $runs->detail($uid, $run, 1);
        verify(($result['counts']['applied'] ?? 0) === 1, 'reviewed CBZ write completed ('.($result['rows'][0]['reason'] ?: $result['rows'][0]['status']).')');
        file_put_contents($local, $file->getContent());
        verify($zip->open($local) === true, 'reopen written comic');
        $metadata = simplexml_load_string($zip->getFromName('ComicInfo.xml'));
        verify((string)$metadata->Title === 'Local issue' && (string)$metadata->Series === 'Thanos Rising'
            && (string)$metadata->Number === '2' && (string)$metadata->Summary === $saved['description'], 'reviewed XML fields written');
        verify($zip->getFromName('01.png') === 'synthetic page', 'page bytes preserved');
        $zip->close(); unlink($local);
    }
    echo "Reviewed Comic Vine metadata and CBZ write verified\n";
    exit;
}

$client = new FixtureClient();
$quota = Server::get(ComicVineQuota::class);
$ref = new ComicVineReference(Server::get(\OCA\Library\Service\PersonalProviderKeys::class),Server::get(ICache::class),$quota,$client,Server::get(IEventLogger::class));
$config->setAppValue('library','comicvine_enabled','no');
fails(fn()=>$ref->lookup($uid,'Meridian',0,'',0),'disabled');
$config->setAppValue('library','comicvine_enabled','yes');
$config->setAppValue('library','google_books_lookup_enabled','yes');
$key = bin2hex(random_bytes(20));
$bucket = fn(string $resource) => 'cv'.substr(hash_hmac('sha256',$resource,$key),0,20);
function pace(): void { usleep(1010000); }
$ref->changeKey($uid,'',true);
fails(fn()=>$ref->lookup($uid,'Meridian',0,'',0),'missing_key');
$ref->changeKey($uid,'first-test-key',false);
$ref->changeKey($uid,$key,false);
$stored = $db->executeQuery('SELECT credentials FROM *PREFIX*storages_credentials WHERE identifier=? AND user=?',['library-comicvine',$uid])->fetchOne();
verify($stored && !str_contains($stored,$key),'encrypted personal key');
$other = 'library-comicvine-other';
$users = Server::get(IUserManager::class);
if (!$users->userExists($other)) $users->createUser($other, 'Disposable-comicvine-fixture');
$ref->changeKey($other,$key,false);
$runs = $ref->lookup($uid,'Meridian',0,'',0);
verify(array_column($runs['rows'],'year') === ['1970','2020'] && $runs['next'] === 10,'disambiguate runs and paginate');
verify($ref->lookup($uid,'Meridian',0,'',0) === $runs && $client->calls === 1,'private cache hit');
fails(fn()=>$ref->lookup($other,'Meridian',0,'',0),'rate_limited');
pace();
verify($ref->lookup($other,'Meridian',0,'',0) === $runs && $client->calls === 2,'shared key separate account cache');
$ref->changeKey($other,'',true);
fails(fn()=>$ref->lookup($other,'Meridian',0,'',0),'missing_key');
pace();
$next = $ref->lookup($uid,'Meridian',0,'',$runs['next']);
verify($next['rows'][0]['year'] === '2024' && $next['next'] === null && $client->lastQuery['page'] === 2,'next page advances even when the previous page has fewer valid rows');
verify($runs['rows'][0]['coverUrl'] === 'https://comicvine.gamespot.com/a/uploads/scale_small/1/1/meridian.jpg'
    && $runs['rows'][1]['coverUrl'] === null, 'only recognized source cover links are shown');
$issues = $ref->lookup($uid,'',1970,'1/2',0);
verify(count($issues['rows']) === 2 && $issues['rows'][0]['name'] === '' && $issues['rows'][1]['storeDate'] === '1971-08-08','unnamed and multiple issues and store date');
pace();
verify($ref->lookup($uid,'',1970,'1A',0)['rows'][0]['number'] === '1A','textual issue number');
verify($ref->lookup($uid,'none',0,'',0) === ['rows'=>[], 'next'=>null],'empty results');
$cache = Server::get(ICache::class);
$emptyKey = 'library-cv2-'.hash_hmac('sha256', json_encode([$uid,'search',$client->lastQuery]), $key);
$envelope = json_decode($cache->get($emptyKey), true);
verify(abs($envelope['expires'] - time() - 900) <= 1, 'fifteen-minute expiry');
$envelope['expires'] = time() - 1;
$cache->set($emptyKey, json_encode($envelope), 900);
pace();
$calls = $client->calls;
$ref->lookup($uid,'none',0,'',0);
verify($client->calls === $calls + 1, 'expired page fetched again');
verify($ref->lookup($uid,'',1970,'1:2',0)['rows'][0]['number'] === '1:2','literal filter delimiter');
pace();
$thanos = $ref->lookup($uid,'Thanos Rising',0,'02',0);
verify(array_column($thanos['rows'],'id') === [59511,68190,109808] && array_column($thanos['rows'],'issueCount') === [5,1,1],
    'all series words must match independently of case and accents and exact names come first');
verify($client->lastQuery['query'] === 'Thanos Rising' && $thanos['next'] === 10,'issue text is separate from the series query');
pace();
$thanosNext = $ref->lookup($uid,'Thanos Rising',0,'02',$thanos['next']);
verify($thanosNext === ['rows'=>[], 'next'=>20],'a filtered provider page does not hide later results');
pace();
verify($ref->lookup($uid,'Thanos Rising',0,'02',$thanosNext['next'])['rows'][0]['id'] === 666,'words may appear in a different order');
$thanosIssue = $ref->lookup($uid,'',59511,'02',0);
verify(array_column($thanosIssue['rows'],'id') === [7002] && $thanosIssue['rows'][0]['number'] === '2',
    'padded number is accepted without matching other issue numbers or runs');
foreach (['invalid'=>'invalid_key','offline'=>'unavailable','oversize'=>'unavailable','slow'=>'rate_limited'] as $query=>$error) {
    pace(); fails(fn()=>$ref->lookup($uid,$query,0,'',0),$error);
}
$before = $client->calls;
fails(fn()=>$ref->lookup($uid,'uncached',0,'',0),'rate_limited');
verify($before === $client->calls,'upstream backoff');
$testBucket = 'cv'.bin2hex(random_bytes(10));
for ($i=0;$i<200;$i++) {
    $db->executeStatement('INSERT INTO *PREFIX*library_lookup_quota (provider,next_at_ms) VALUES (?,?)',[$testBucket.'.'.$i, (time()+30)*1000]);
}
fails(fn()=>$quota->request($testBucket, 'test', fn()=>[]),'rate_limited');
$db->executeStatement('UPDATE *PREFIX*library_lookup_quota SET next_at_ms=0 WHERE provider=?',[$testBucket.'.0']);
$quota->request($testBucket, 'test', fn()=>[]);
$usage = Server::get(\OCA\Library\Service\ProviderUsage::class);
$report = $usage->providerReport('comicvine');
verify($report['budget'] === 200 && $report['hour'] > 0, 'default rolling instance limit and live calls');
$config->setAppValue('library','comicvine_hourly_budget',(string)$report['hour']);
$ref->changeKey($other, 'independent-test-key', false);
$before = $client->calls;
fails(fn()=>$ref->testConnection($other),'rate_limited');
verify($before === $client->calls && $usage->providerReport('comicvine')['today'] === $report['today'], 'instance limit shared across keys; denied test does not dispatch');
$receipt = $db->executeQuery('SELECT id FROM *PREFIX*library_provider_calls WHERE provider=? AND started>? ORDER BY started', ['comicvine',time()-3600])->fetchOne();
$db->executeStatement('UPDATE *PREFIX*library_provider_calls SET started=? WHERE id=?', [time()-3601, $receipt]);
$ref->testConnection($other);
verify($before+1 === $client->calls && $usage->providerReport('comicvine')['hour'] === $report['hour'], 'one expiring call opens one slot across accounts');
pace();
$config->setAppValue('library','comicvine_hourly_budget','0');
$ref->testConnection($other);
verify($before+2 === $client->calls && $usage->providerReport('comicvine')['hour'] === $report['hour']+1, 'zero permits a real uncached connection test');
$config->deleteAppValue('library','comicvine_hourly_budget');
$ref->changeKey($other,'',true);
foreach (['cbz','cbr','cb7'] as $ext) verify(ComicVineReference::eligible(['extension'=>$ext]),'comic archive eligibility');
verify(ComicVineReference::eligible(['extension'=>'pdf','publicationType'=>'comic']), 'classified comic');
verify(!ComicVineReference::eligible(['extension'=>'epub','publicationType'=>'book']), 'other publication');

foreach ([
    [['cachedPath'=>'/Comics/Meridian #001A (1971) (Scan team).cbz'], 'Meridian', '1A'],
    [['cachedPath'=>'/Magazines/Galaxy 2nd Series v02n02 [1995 03.IDHHB] (dtsg0318).cbr'], 'Galaxy 2nd Series', '2'],
    [['title'=>'Meridian 012 (1971)'], 'Meridian', '12'],
    [['cachedPath'=>'/Comics/Tintin 010 - The Shooting Star.cbz'], 'Tintin', '10'],
    [['title'=>'Meridian (2024)'], '', ''],
    [['title'=>'Meridian Volume 3'], '', ''],
    [['cachedPath'=>'/Comics/Other Comic #012.cbz','canonicalSeries'=>[['name'=>'Meridian','part'=>'6']],'printedIssue'=>'0'], 'Meridian', '0'],
    [['title'=>'Meridian #03', 'series'=>'Catalogue title', 'subtitle'=>'#1/2'], 'Catalogue title', '1/2'],
] as [$item, $series, $number]) {
    verify(ComicVineReference::lookupDefaults($item) === ['series'=>$series, 'number'=>$number], 'comic lookup defaults');
}

$folder = $home->newFolder('Comic Vine fixture '.bin2hex(random_bytes(4)));
$temp = tempnam(sys_get_temp_dir(),'cv');
$zip = new ZipArchive(); $zip->open($temp,ZipArchive::OVERWRITE);
$zip->addFromString('ComicInfo.xml','<ComicInfo><Series>Meridian</Series><Number>1/2</Number><Title>Local issue</Title></ComicInfo>');
$zip->addFromString('01.png','synthetic page'); $zip->close();
$comicBytes = file_get_contents($temp);
$file = $folder->newFile('issue.cbz', $comicBytes);
$applyChromium = $folder->newFile('apply-chromium.cbz', $comicBytes);
$applyFirefox = $folder->newFile('apply-firefox.cbz', $comicBytes);
unlink($temp);
$epubZip = new ZipArchive();
$epubZip->open($temp, ZipArchive::CREATE);
$epubZip->addFromString('mimetype', 'application/epub+zip');
$epubZip->setCompressionName('mimetype', ZipArchive::CM_STORE);
$epubZip->addFromString('META-INF/container.xml', '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="book.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
$epubZip->addFromString('book.opf', '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="id">fixture:lookup</dc:identifier><dc:title>Lookup fixture</dc:title><dc:creator>Example Writer</dc:creator><dc:language>en</dc:language></metadata><manifest><item id="page" href="page.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="page"/></spine></package>');
$epubZip->addFromString('page.xhtml', '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Fixture</title></head><body><p>Fixture</p></body></html>');
$epubZip->close();
$epub = $folder->newFile('lookup.epub', file_get_contents($temp));
$secondEpub = $folder->newFile('lookup-firefox.epub', file_get_contents($temp));
unlink($temp);
$root = Server::get(RootService::class)->saveRoot($uid,'/'.$folder->getName());
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$itemIdForFile = fn($node) => (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE f.root_id=? AND i.user_id=? AND f.file_id=?', [$root['id'], $uid, $node->getId()])->fetchOne();
$id = $itemIdForFile($file);
$epubId = $itemIdForFile($epub);
verify($epubId > 0, 'EPUB fixture indexed');
$entry = $items->findItem($uid,$id);
$items->updateItem($uid,$id,array_merge($entry,['title'=>'Local issue','series'=>'Meridian','printedIssue'=>'1/2','publisher'=>'Local Press']));
Server::get(\OCA\Library\Service\AuthorStorageService::class)->advance($uid);
Server::get(\OCA\Library\Service\SeriesStorageService::class)->advance($uid);
verify(Server::get(BookAccessService::class)->find($other,$id) === null,'owner scope');
$controller = Server::get(ComicVineController::class);
verify($controller->lookup($id,'Meridian')->getStatus() === 200,'owner endpoint cache hit');
verify($controller->lookup(PHP_INT_MAX,'Meridian')->getStatus() === 404,'unavailable item');
$review = new ComicVineReview($ref, $cache);
$current = $items->findItem($uid, $id);
$meridian = $review->prepare($uid, $current, 1970, 61);
verify($meridian['fields']['title'] === 'Meridian #1/2' && $meridian['fields']['printedIssue'] === '1/2', 'unnamed issue proposes series and textual number');
verify($meridian['fields']['description'] === "A reviewed & readable synopsis.\nA second paragraph.", 'safe plain-text synopsis');
verify($meridian['credits'][1]['roles'] === ['artist', 'cover'], 'credit roles are retained and deduplicated');
$approval = ['comicVineToken'=>$meridian['reviewToken'],'fields'=>['title','authors']];
[$sources,$source] = $review->accept($uid,$id,$current['metadataRevision'],$approval,['title'=>'Meridian #1/2'],['authors'=>['Synthetic Writer']]);
verify($sources === ['title'=>'provider:comicvine'] && $source['comicVineUrl'] === $meridian['url'],'accept authenticated review source');
[$sources] = $review->accept($uid,$id,$current['metadataRevision'],$approval,['title'=>'My edited title'],['authors'=>[]]);
verify($sources === [], 'edited values are manual');
fails(fn()=>$review->accept($uid,$id,$current['metadataRevision'],$approval,['title'=>'Meridian #1/2'],['authors'=>['Invented Creator']]),'lookup_approval');
fails(fn()=>$review->accept($other,$id,$current['metadataRevision'],$approval,[],[]),'lookup_changed');
fails(fn()=>$review->accept($uid,$id + 1,$current['metadataRevision'],$approval,[],[]),'lookup_changed');
fails(fn()=>$review->accept($uid,$id,str_repeat('0',64),$approval,[],[]),'metadata_changed');
fails(fn()=>$review->prepare($uid,$current,68190,61),'invalid');
pace();
$thanosReview = $review->prepare($uid, $current, 59511, 7002);
verify($thanosReview['fields']['title'] === 'Synthetic issue' && $thanosReview['fields']['series'] === 'Thanos Rising', 'review uses exact issue and volume details');
$quota->backoff($bucket('issue'),900);
$quota->backoff($bucket('volume'),900);
$quota->backoff($bucket('issues'),900);
$quota->backoff($bucket('search'),900); // Browser tests can only receive the warmed synthetic records.
Server::get(IEventLogger::class)->activate();
$before = $client->calls;
fails(fn()=>$ref->lookup($uid,'diagnostic fixture',0,'',0),'unavailable');
verify($before === $client->calls, 'profiling cannot capture an upstream query');
echo implode(" ", [$id, $epubId, $itemIdForFile($applyChromium), $itemIdForFile($applyFirefox), $itemIdForFile($secondEpub)])."\n";
