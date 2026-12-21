<?php
declare(strict_types=1);

use OCA\Library\Controller\RootShareController;
use OCA\Library\Service\{CurationInboxService,FilingJobs,GoogleBooksLookupService,InferenceBatchService,ItemService,LibraryScanner,LocLookupService,MetadataBatchService,OpenLibraryLookupService,RootService,RootShareService};
use OCP\{IAppConfig,ICache,ICacheFactory,IConfig,IDBConnection,IMemcache,IUserManager,IUserSession};
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClientService;
use OCP\Lock\ILockingProvider;
use OCP\Share\{IManager,IShare};

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable installation required');
set_exception_handler(static function(Throwable $e): void { fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n".$e->getTraceAsString()."\n"); exit(1); });
function service(string $class): object { return \OCP\Server::get($class); }
function check(bool $value,string $message): void { if (!$value) throw new RuntimeException($message); echo "$message\n"; }
$resume=$argv[1] ?? '';
if ($resume && !preg_match('/^macro-[a-f0-9]{10}$/D',$resume)) exit(2);
$uid=$resume ?: 'macro-'.bin2hex(random_bytes(5));
$users=service(IUserManager::class);
$user=$resume ? $users->get($uid) : $users->createUser($uid,bin2hex(random_bytes(16)));
service(IUserSession::class)->setUser($user);
$home=service(IRootFolder::class)->getUserFolder($uid);
$items=service(ItemService::class);
$db=service(IDBConnection::class);
$config=service(IConfig::class);
$roots=service(RootService::class);
if (!$resume) {
$intake=$home->newFolder('Intake');
$source=$roots->saveRoot($uid,'/Intake','Intake');
$destinations=[];
foreach (['One','Four','Seven'] as $name) {
    $home->newFolder($name);
    $destinations[]=$roots->saveRoot($uid,'/'.$name,$name);
}
$count=(int)(getenv('LIBRARY_MACRO_BOOKS') ?: 300);
$isbn='9780306406157';
$tmp=tempnam(sys_get_temp_dir(),'shelf');
$zip=new ZipArchive(); $zip->open($tmp,ZipArchive::OVERWRITE);
$zip->addFromString('META-INF/container.xml','<container><rootfiles><rootfile full-path="book.opf"/></rootfiles></container>');
$zip->addFromString('book.opf','<package xmlns="http://www.idpf.org/2007/opf" xmlns:dc="http://purl.org/dc/elements/1.1/"><metadata><dc:title>Morning</dc:title><dc:creator>Example Writer</dc:creator><dc:identifier opf:scheme="ISBN" xmlns:opf="http://www.idpf.org/2007/opf">urn:isbn:9780306406157</dc:identifier></metadata></package>');
$zip->close(); $bytes=file_get_contents($tmp); unlink($tmp);
for ($i=0;$i<$count;$i++) $intake->newFile("book-$i.epub",$bytes);
$scan=service(LibraryScanner::class)->scan($uid,$source['id']);
check($scan['indexed']===$count,'Scanned '.$count.' generated books');
$ids=array_map('intval',$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? ORDER BY id',[$uid])->fetchFirstColumn());
service(\OCA\Library\Service\AuthorStorageService::class)->advance($uid,1000,30);
foreach ($ids as $id) $items->updateItem($uid,$id,['identifiers'=>[['scheme'=>'isbn','displayValue'=>$isbn]]]);
$first=$items->findItem($uid,$ids[0]);
$query=\OCA\Library\Service\ProviderHistory::queryForItem($first);
check($query['isbn']===$isbn,'Scanned ISBN available for exact lookup');
$cache=new class extends \OC\Memcache\ArrayCache {
    public function get($key) { return parent::get($key) ?? throw new RuntimeException('Unseeded provider request'); }
};
$caches=new class($cache) implements ICacheFactory {
    public function __construct(private IMemcache $cache) {}
    public function isAvailable(): bool { return true; }
    public function isLocalCacheAvailable(): bool { return true; }
    public function createLocking(string $prefix=''): IMemcache { return $this->cache; }
    public function createDistributed(string $prefix=''): ICache { return $this->cache; }
    public function createLocal(string $prefix=''): ICache { return $this->cache; }
    public function createInMemory(int $capacity=512): ICache { return $this->cache; }
};
$key='ShelfFixtureKey';
$config->setAppValue('library','google_books_lookup_enabled','yes');
\OCP\Server::get(\OCA\Library\Service\PersonalProviderKeys::class)->change('google-books',$uid,$key,false);
$http=service(IClientService::class);
$loc=new LocLookupService($http,$caches,$db,$config);
$google=new GoogleBooksLookupService($http,$caches,$db,$config,\OCP\Server::get(\OCA\Library\Service\PersonalProviderKeys::class));
$lookup=new MetadataBatchService($db,$items,service(InferenceBatchService::class),service(OpenLibraryLookupService::class),$google,$config,service(ILockingProvider::class),null,null,$loc);
foreach (['loc','googlebooks'] as $provider) {
    $locSource=$provider==='loc';
    $prefix=$uid."\0".($locSource ? '' : hash('sha256',$key)."\0");
    $record=$locSource ? '2025000001' : 'ABCdefGHI123';
    $candidate=['match'=>'isbn','editionId'=>$record,'title'=>$query['title'],'authors'=>[$query['author']],'isbn'=>[$isbn],'languages'=>[],'provider'=>$provider,'url'=>$locSource ? 'https://lccn.loc.gov/2025000001' : 'https://books.google.com/books?id=ABCdefGHI123'];
    $cache->set(hash('sha256',$prefix.'search'."\0".($locSource ? 'bath.isbn="'.$isbn.'"' : 'isbn:'.$isbn)),[$candidate]);
    $cache->set(hash('sha256',$prefix.($locSource ? 'edition' : 'volume')."\0".$record),$candidate+['fields'=>$locSource ? ['publisher'=>'Fixture Press'] : ['description'=>'Fixture description']]);
}
// Use a second shelf to exercise disagreement, retry and no-match paths.
$otherFolder=$home->newFolder('Exceptions');
$otherRoot=$roots->saveRoot($uid,'/Exceptions','Exceptions');
$otherFolder->newFile('exception.epub',$bytes);
service(LibraryScanner::class)->scan($uid,$otherRoot['id']);
$otherId=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?',[$uid,$otherRoot['id']])->fetchOne();
$items->updateItem($uid,$otherId,['identifiers'=>[['scheme'=>'isbn','displayValue'=>$isbn]]]);
$parent=bin2hex(random_bytes(16));
$summary=$lookup->createShelf($uid,$source['id'],'compare',$parent);
check(count($summary['rows'])===$count,'One frozen selection covers the entire shelf');
check($lookup->createShelf($uid,$source['id'],'compare',$parent)===$summary,'Repeated submission reuses the same selection');
check(count($lookup->history($uid))===1,'The shelf lookup has one history entry');
try { $lookup->shelfSummary($uid.'-outside',$parent); throw new RuntimeException('foreign access'); } catch (OutOfBoundsException) {}
$paused=$lookup->controlShelf($uid,$parent,'pause'); check($paused['states']===['paused'],'All shelf work pauses together');
$lookup->controlShelf($uid,$parent,'resume');
for ($i=0;$i<6*$count && $lookup->advance();$i++) {}
$summary=$lookup->shelfSummary($uid,$parent);
check(($summary['counts']['selected'] ?? 0)===$count,'Both provider editions completed for '.$count.' books and selected missing fields: '.json_encode($summary['counts']));
$row=$summary['rows'][0]; $part=$lookup->get($uid,$row['part']);
$apply=$lookup->applySelected($uid,$row['part'],[['id'=>$row['id'],'reviewVersion'=>$row['reviewVersion']]],true);
check($apply['outcomes'][0]['status']==='applied','Mixed-source catalogue update approved');
$item=$items->findItem($uid,$row['id']);
check($item['publisher']==='Fixture Press' && $item['description']==='Fixture description' && $item['fieldSources']['description']==='provider:googlebooks','Distinct values and provider provenance preserved');
$summary=$lookup->shelfSummary($uid,$parent);
$syncRun = $summary['rows'][0]['syncRun'];
check(is_string($syncRun) && service(\OCA\Library\Service\FileSyncRuns::class)->detail($uid,$syncRun,1)['counts'] === ['pending'=>1],
    'Shelf file sync is available independently of a lookup Undo receipt');
check(!isset($lookup->get($uid,$row['part'])['rows'][0]['receipt']), 'New shelf lookups do not store an Undo receipt');
$row=$summary['rows'][1]; $items->updateItem($uid,$row['id'],['publisher'=>'Later edit']);
check($lookup->applySelected($uid,$row['part'],[['id'=>$row['id'],'reviewVersion'=>$row['reviewVersion']]])['outcomes'][0]['status']==='conflict','Intervening edit preserved');
$googleEditionKey=hash('sha256',$uid."\0".hash('sha256',$key)."\0volume\0ABCdefGHI123");
$googleEdition=$cache->get($googleEditionKey);
$googleEdition['fields']['publisher']='Conflicting Press';
$cache->set($googleEditionKey,$googleEdition);
$otherParent=bin2hex(random_bytes(16));
$lookup->createShelf($uid,$otherRoot['id'],'compare',$otherParent);
for ($i=0;$i<12 && $lookup->advance();$i++) {}
$other=$lookup->get($uid,$otherParent)['rows'][0];
check(!$other['selected'] && ($other['differences']['publisher'] ?? '')==='Conflicting Press','Provider disagreements require explicit review');
$chosen=$lookup->review($uid,$otherParent,$otherId,'field_source',['provider'=>'googlebooks','fields'=>['publisher'],'reviewVersion'=>$other['reviewVersion']])['rows'][0];
check($chosen['selected']===['publisher'] && $chosen['edition']['fields']['publisher']==='Conflicting Press','Owner resolved one competing value without accepting unrelated fields');
$lookup->applySelected($uid,$otherParent,[['id'=>$otherId,'reviewVersion'=>$chosen['reviewVersion']]]);
$history=service(\OCA\Library\Service\ProviderHistory::class)->recent($uid,$otherId);
$applied=array_values(array_filter($history,static fn(array $event): bool => $event['outcome']==='catalogue_saved' && $event['lookup_id']===$otherParent));
check(($applied[0]['provider'] ?? null)==='googlebooks' && ($applied[0]['record_id'] ?? null)==='ABCdefGHI123',
    'Single-source choice retains the actual provider and edition in lookup activity');
$items->updateItem($uid,$otherId,['publisher'=>'']);
$locSearch=hash('sha256',$uid."\0search\0".'bath.isbn="'.$isbn.'"');
$googleSearch=hash('sha256',$uid."\0".hash('sha256',$key)."\0search\0isbn:".$isbn);
$cache->set($locSearch,[]);
$cache->set($googleSearch,[]);
$noMatch=bin2hex(random_bytes(16)); $lookup->createShelf($uid,$otherRoot['id'],'gaps',$noMatch);
for ($i=0;$i<10 && $lookup->advance();$i++) {}
check($lookup->shelfSummary($uid,$noMatch)['counts']===['no_match'=>1],'Fallback checks both providers and reports no matches');
$cache->set($googleSearch,[$candidate]);
$retry=$lookup->get($uid,$noMatch)['rows'][0];
$lookup->review($uid,$noMatch,$otherId,'retry',['reviewVersion'=>$retry['reviewVersion']]);
for ($i=0;$i<10 && $lookup->advance();$i++) {}
check(isset($lookup->shelfSummary($uid,$noMatch)['counts']['selected']),'Retry recovered a Google-only match');
$manager=service(IManager::class);
$sharing=service(RootShareService::class);
$controller=service(RootShareController::class);
$friends=[]; $approved=[];
foreach (range(1,5) as $index) {
    $friend=$uid.'-friend'.$index;
    $users->createUser($friend,bin2hex(random_bytes(16)));
    $friends[]=$friend;
}
foreach ($destinations as $d) foreach ($friends as $friend) {
    $share=$manager->newShare()->setShareType(IShare::TYPE_USER)->setSharedBy($uid)->setShareOwner($uid)->setSharedWith($friend)
        ->setNode($home->get(ltrim($d['path'],'/')))->setPermissions(\OCP\Constants::PERMISSION_READ);
    $created=$manager->createShare($share);
    $manager->acceptShare($created,$friend);
}
$state=tempnam(sys_get_temp_dir(),'shelf-state-');
file_put_contents($state,json_encode([$destinations,$friends,$ids],JSON_THROW_ON_ERROR));
try {
    passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($uid).' '.escapeshellarg($state),$exit);
    if ($exit!==0) throw new RuntimeException('Follow-up request failed');
} finally { unlink($state); }
exit(0);
}
[$destinations,$friends,$ids]=json_decode(file_get_contents($argv[2]),true,32,JSON_THROW_ON_ERROR);
$controller=service(RootShareController::class);
$arguments=[array_column($destinations,'id'),implode("\n",$friends)];
$preview=$controller->many(...$arguments)->getParams()['matrix'];
check(count($preview)===15 && count(array_filter($preview,fn($r)=>$r['status']==='ready'))===15,'Preview verifies 15 individual Files permissions: '.json_encode(array_count_values(array_column($preview,'status'))));
$approved=array_map(fn($r)=>(string)$r['file'],$preview);
$shareManager=service(IManager::class);
$folder=$home->get(ltrim($destinations[0]['path'],'/'));
$grants=$shareManager->getSharedWith($friends[0],IShare::TYPE_USER,$folder);
$revoked=reset($grants);
$shareManager->deleteShare($revoked);
$changed=$controller->many(...[...$arguments,$approved])->getParams()['matrix'];
check($changed[0]['status']!=='shared','Lost Files access rejected at confirmation');
check(count(array_filter($changed,fn($r)=>$r['status']==='shared'))===14,'Independent eligible pairs still granted');
$restored=$shareManager->newShare()->setShareType(IShare::TYPE_USER)->setSharedBy($uid)->setShareOwner($uid)->setSharedWith($friends[0])->setNode($folder)->setPermissions(\OCP\Constants::PERMISSION_READ);
$shareManager->acceptShare($shareManager->createShare($restored),$friends[0]);
$done=$controller->many(...[...$arguments,$approved])->getParams()['matrix'];
check(count(array_filter($done,fn($r)=>in_array($r['status'],['shared','already_shared'],true)))===15,'A retry completes the remaining grant');
check(array_unique(array_column($controller->many(...[...$arguments,$approved])->getParams()['matrix'],'status'))===['already_shared'],'Repeated confirmation leaves all 15 grants intact');
$entries=[]; $inbox=service(CurationInboxService::class);
foreach (array_slice($ids,0,4) as $index=>$id) {
    $decision=$inbox->decide($uid,$id,CurationInboxService::revision($items->findItem($uid,$id)),'done');
    $entries[]=['id'=>$id,'target'=>$destinations[$index%3]['id'],'decision'=>$decision];
}
$filing=service(FilingJobs::class);
$job=$filing->reviewedShelfPreview($uid,$entries);
while ($job['status']==='preparing') $job=$filing->control($uid,$job['id'],'advance',0,1);
check(($job['counts']['ready'] ?? 0)===4 && count($job['rows'][0]['gains'])===5,'Move preview shows four books, three destinations and five new readers');
$changed=$entries[3]['id']; $items->updateItem($uid,$changed,['publisher'=>'Changed after preview']);
$filing->control($uid,$job['id'],'confirm',0,1); $filing->background();
$job=$filing->show($uid,$job['id']);
check(($job['counts']['moved'] ?? 0)===3 && ($job['counts']['attention'] ?? 0)===1,'Three moves completed and an intervening change stayed in Intake');
foreach (array_slice($entries,0,3) as $i=>$entry) check(str_starts_with($items->findItem($uid,$entry['id'])['cachedPath'],$destinations[$i]['path'].'/'),'Book identity retained in '.$destinations[$i]['path']);
echo "shelf_workflows_ok\n";
