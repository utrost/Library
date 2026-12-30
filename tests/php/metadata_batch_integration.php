<?php
declare(strict_types=1);
// Disposable Nextcloud only. Provider responses are synthetic; no external requests.
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $e): void { fwrite(STDERR,get_class($e).': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n".$e->getTraceAsString()."\n"); exit(1); });
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('disposable opt-in required');
use OCA\Library\Service\{MetadataBatchService,OpenLibraryLookupService,GoogleBooksLookupService,ItemService,InferenceBatchService,RootService,LibraryScanner,PersonalListService};
use OCA\Library\Exception\MetadataConflictException;
use OCP\{ICache,ICacheFactory,IMemcache,IDBConnection,IConfig,IUserManager,IUserSession};
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClientService;
use OCP\Lock\ILockingProvider;
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function rejects(string $type,callable $work): void { try { $work(); } catch(Throwable $e) { check($e instanceof $type,'Expected '.$type.', got '.get_class($e).': '.$e->getMessage()); return; } throw new RuntimeException('Expected '.$type); }
function review(MetadataBatchService $service,string $uid,string $jobId,int $itemId,string $action,array $data): array {
    $rows=$service->get($uid,$jobId)['rows'];
    $row=array_values(array_filter($rows,static fn($row)=>$row['id']===$itemId))[0];
    return $service->review($uid,$jobId,$itemId,$action,$data+['reviewVersion'=>$row['reviewVersion']]);
}
// Simulate a lookup created before new runs stopped retaining Undo receipts.
function legacyLookup(MetadataBatchService $service, string $method, string $uid, mixed ...$arguments): array {
    $result = $service->$method($uid, ...$arguments);
    $id = $result['lookup']['jobId'] ?? $result['id'];
    $db = \OCP\Server::get(IDBConnection::class);
    $stored = $db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE user_id=? AND id=?', [$uid, $id]);
    $payload = json_decode($stored->fetchOne(), true, 64, JSON_THROW_ON_ERROR);
    $stored->closeCursor();
    unset($payload['retainUndo']);
    $db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET payload=? WHERE user_id=? AND id=?',
        [json_encode($payload, JSON_THROW_ON_ERROR), $uid, $id]);
    if (isset($result['lookup'])) $result['lookup']['retainUndo'] = true;
    elseif (isset($result['retainUndo'])) $result['retainUndo'] = true;
    return $result;
}
$db=\OC::$server->get(IDBConnection::class); $config=\OC::$server->get(IConfig::class);
$migration=new \OCA\Library\Migration\Version000400Date20261107120000();
$schema=new \OC\DB\SchemaWrapper(\OC::$server->get(\OC\DB\Connection::class),new \Doctrine\DBAL\Schema\Schema());
$output=new \OC\Migration\ConsoleOutput(new \Symfony\Component\Console\Output\NullOutput());
$migration->changeSchema($output,static fn()=>$schema,[]);
$beforeSchema=serialize($schema->getWrappedSchema());
$migration->changeSchema($output,static fn()=>$schema,[]);
check(serialize($schema->getWrappedSchema())===$beforeSchema,'migration schema rerun is idempotent');
$uid=getenv('LIBRARY_LOOKUP_FIXTURE_USER') ?: 'library-smoke'; $user=\OC::$server->get(IUserManager::class)->get($uid);
\OC::$server->get(IUserSession::class)->setUser($user);
$home=\OC::$server->get(IRootFolder::class)->getUserFolder($uid);
$items=\OC::$server->get(ItemService::class);
if (!$home->nodeExists('LookupFixtures')) {
    $folder=$home->newFolder('LookupFixtures');
    for ($i=1;$i<=50;$i++) {
        $tmp=tempnam('/tmp','lookup'); $z=new ZipArchive(); $z->open($tmp,ZipArchive::OVERWRITE);
        $z->addFromString('META-INF/container.xml','<container><rootfiles><rootfile full-path="book.opf"/></rootfiles></container>');
        $z->addFromString('book.opf','<package xmlns="http://www.idpf.org/2007/opf" xmlns:dc="http://purl.org/dc/elements/1.1/"><metadata><dc:title>Lookup fixture '.sprintf('%02d',$i).'</dc:title><dc:creator>Example Writer</dc:creator></metadata></package>');
        $z->close(); $folder->newFile(sprintf('book-%02d.epub',$i),file_get_contents($tmp)); unlink($tmp);
    }
    $root=\OC::$server->get(RootService::class)->saveRoot($uid,'/LookupFixtures','Lookup fixtures',true);
    \OC::$server->get(LibraryScanner::class)->scan($uid,$root['id']);
}
$r=$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? ORDER BY id',[$uid]); $ids=array_map('intval',$r->fetchAll(\PDO::FETCH_COLUMN)); $r->closeCursor();
check(count($ids)===50,'50 fixture books');
\OC::$server->get(\OCA\Library\Service\AuthorStorageService::class)->advance($uid,100,30);
for($index=1;$index<=12;$index++) \OC::$server->get(\OCA\Library\Service\AuthorDirectoryService::class)->create($uid,sprintf('Example Search Author %02d',$index));
$owner=\OC::$server->get(IUserManager::class)->get($uid);
$searchQuery=static fn(string $term,mixed $cursor=null)=>new \OC\Search\SearchQuery(new \OC\Search\FilterCollection(term: new \OC\Search\Filter\StringFilter($term)),limit:5,cursor:$cursor);
$bookSearch=\OC::$server->get(\OCA\Library\Search\BookProvider::class);
$firstSearch=$bookSearch->search($owner,$searchQuery('Lookup fixture'))->jsonSerialize();
check(count($firstSearch['entries'])===5 && isset($firstSearch['cursor']),'Unified Search returns a bounded first page');
$secondSearch=$bookSearch->search($owner,$searchQuery('Lookup fixture',$firstSearch['cursor']))->jsonSerialize();
check(count($secondSearch['entries'])===5,'Unified Search returns a second page');
$firstUrls=array_map(static fn($entry)=>$entry->jsonSerialize()['resourceUrl'],$firstSearch['entries']);
$secondUrls=array_map(static fn($entry)=>$entry->jsonSerialize()['resourceUrl'],$secondSearch['entries']);
check(!array_intersect($firstUrls,$secondUrls),'search pages do not repeat books');
// The CLI URL generator uses "/" until an HTTP request loads app routes;
// the OCS browser journey checks the concrete /apps/library path.
check(count(array_filter([...$firstUrls,...$secondUrls],static fn($url)=>str_contains($url,'details=') && !str_contains($url,'/files/')))===10,'search links use the editor detail query without source paths');
check($bookSearch->search($owner,$searchQuery('Lo'))->jsonSerialize()['entries']===[],'short global search is bounded');
$authorSearch=\OC::$server->get(\OCA\Library\Search\AuthorProvider::class)->search($owner,$searchQuery('Example'))->jsonSerialize();
check(count($authorSearch['entries'])===5 && isset($authorSearch['cursor']),'canonical author search has bounded first page');
$authorSecond=\OC::$server->get(\OCA\Library\Search\AuthorProvider::class)->search($owner,$searchQuery('Example',$authorSearch['cursor']))->jsonSerialize();
check(count($authorSecond['entries'])===5 && isset($authorSecond['cursor']),'canonical author search pages by stable cursor');
check(!array_intersect(array_map(static fn($entry)=>$entry->jsonSerialize()['resourceUrl'],$authorSearch['entries']),array_map(static fn($entry)=>$entry->jsonSerialize()['resourceUrl'],$authorSecond['entries'])),'author search pages have no repeats');
$db->executeStatement('DELETE FROM *PREFIX*library_lookup_jobs WHERE user_id=?',[$uid]);
foreach ($ids as $i=>$id) $items->updateItem($uid,$id,['title'=>sprintf('Lookup fixture %02d',$i+1),'publisher'=>'','description'=>'','language'=>'','identifiers'=>[]]);

$cache=new class extends \OC\Memcache\ArrayCache {
    public ?string $failure=null;
    public $duringRequest=null;
    public function get($key) { if ($this->duringRequest) { $callback=$this->duringRequest; $this->duringRequest=null; $callback(); } if ($this->failure) throw new RuntimeException($this->failure); $value=parent::get($key); if ($value===null) throw new RuntimeException('unseeded_provider_request'); return $value; }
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
$config->setAppValue('library','openlibrary_lookup_enabled','yes');
$provider=new OpenLibraryLookupService(\OC::$server->get(IClientService::class),$caches,$db,$config);
$service=new MetadataBatchService($db,$items,\OC::$server->get(InferenceBatchService::class),$provider,\OC::$server->get(GoogleBooksLookupService::class),$config,\OC::$server->get(ILockingProvider::class));
foreach ($ids as $id) {
    $item=$items->findItem($uid,$id);
    $query=['title'=>$item['title'],'author'=>'Example Writer','fields'=>'key,title,author_name,first_publish_year,edition_key,editions,editions.key,editions.title,editions.publish_date,editions.publisher,editions.language,editions.isbn,editions.physical_format','limit'=>'6'];
    $cache->set(hash('sha256',$uid."\0".json_encode($query,JSON_THROW_ON_ERROR)),[['editionId'=>'OL1M','title'=>'Synthetic edition','authors'=>['Example Writer'],'publisher'=>'Example Press','year'=>'2025','isbn'=>['9780306406157'],'languages'=>['en'],'url'=>'https://openlibrary.org/books/OL1M','match'=>'title_author']]);
}
$cache->set(hash('sha256',$uid."\0edition\0OL1M"),['editionId'=>'OL1M','fields'=>['publisher'=>'Example Press','description'=>'Synthetic description'],'isbn'=>['9780306406157'],'url'=>'https://openlibrary.org/books/OL1M']);
rejects(InvalidArgumentException::class,fn()=>legacyLookup($service,'create',$uid,array_fill(0,51,$ids[0]),'openlibrary',['publisher'],'missing'));
rejects(InvalidArgumentException::class,fn()=>legacyLookup($service,'create',$uid,[$ids[0],$ids[0]],'openlibrary',['publisher'],'missing'));
rejects(InvalidArgumentException::class,fn()=>legacyLookup($service,'create',$uid,[],'openlibrary',['publisher'],'missing'));
rejects(InvalidArgumentException::class,fn()=>legacyLookup($service,'create',$uid,[$ids[0]],'openlibrary',['ggkey'],'missing'));
rejects(InvalidArgumentException::class,fn()=>legacyLookup($service,'create',$uid,[$ids[0]],'dnb',['cover'],'missing'));
check(!in_array('cover',$service->options($uid)['fieldsByProvider']['dnb'],true),'provider capabilities exclude unavailable covers');
$config->setAppValue('library','google_books_lookup_enabled','yes');
\OCP\Server::get(\OCA\Library\Service\PersonalProviderKeys::class)->change('google-books',$uid,'',true);
check(($service->options($uid)['unavailable']['googlebooks'] ?? '')==='key_missing','missing Google key has an explicit setup state');
rejects(OutOfBoundsException::class,fn()=>legacyLookup($service,'create',$uid,[2147483647],'openlibrary',['publisher'],'missing'));
rejects(OutOfBoundsException::class,fn()=>$service->create('library-outsider',[$ids[0]],'openlibrary',['publisher'],'missing'));
$requestId=bin2hex(random_bytes(16));
$start=microtime(true); $job=legacyLookup($service,'create',$uid,$ids,'openlibrary',['publisher','description','isbn'],'missing',$requestId);
$createMs=round((microtime(true)-$start)*1000,1);
check(count($job['rows'])===50,'bounded selected snapshot');
check(legacyLookup($service,'create',$uid,$ids,'openlibrary',['publisher','description','isbn'],'missing',$requestId)['id']===$job['id'],'lost create response does not duplicate run');
rejects(OutOfBoundsException::class,fn()=>$service->get('library-outsider',$job['id']));
$service->control($uid,$job['id'],'pause'); check(!$service->advance(),'pause prevents new requests');
$service->control($uid,$job['id'],'resume');
for($i=0;$i<50;$i++) check($service->advance(),'worker row '.$i);
$job=$service->get($uid,$job['id']);
check(count(array_filter($job['rows'],fn($row)=>$row['status']==='matches'))===50,'all results persisted');
check($items->findItem($uid,$ids[0])['publisher']==='','search writes no book metadata');
foreach (array_slice($ids,0,3) as $id) {
    review($service,$uid,$job['id'],$id,'choose',['editionId'=>'OL1M']);
    check($service->advance(),'edition worker');
    review($service,$uid,$job['id'],$id,'select',['fields'=>['publisher','isbn']]);
}
$source = $home->get('LookupFixtures/book-01.epub');
$sourceHash = hash('sha256', $source->getContent());
$items->updateItem($uid,$ids[1],['description'=>'A later manual edit']);
$result=$service->applySelected($uid,$job['id']);
check(array_column($result['outcomes'],'status')===['applied','conflict','applied'],'partial success preserves successful rows');
check($items->findItem($uid,$ids[0])['publisher']==='Example Press','applied publisher');
check(count($items->findItem($uid,$ids[0])['identifiers'])===1,'explicit ISBN added');
check($items->findItem($uid,$ids[0])['fieldSources']['publisher']==='provider:openlibrary','provider provenance');
$conflicted = $items->findItem($uid, $ids[1]);
check($conflicted['publisher'] === '' && $conflicted['description'] === 'A later manual edit',
    'stale batch row keeps its newer correction and receives no provider value');

// Simulate an extractor revision change so the normal scanner re-reads this EPUB.
$db->executeStatement('UPDATE *PREFIX*library_files SET metadata_extractor_revision=? WHERE user_id=? AND file_id=?',
    ['lookup-fixture-previous', $uid, $source->getId()]);
$lookupRoot = array_values(array_filter(\OC::$server->get(RootService::class)->listRoots($uid),
    static fn (array $candidate): bool => $candidate['path'] === '/LookupFixtures'))[0] ?? null;
check($lookupRoot !== null, 'lookup fixture root exists');
$rescan = \OC::$server->get(LibraryScanner::class)->scan($uid, (int)$lookupRoot['id']);
check($rescan['errors'] === [] && $rescan['metadataExtractions'] === 1,
    'rescan re-extracts the one EPUB whose extractor revision is stale');
$rescanned = $items->findItem($uid, $ids[0]);
check($rescanned['publisher'] === 'Example Press', 'rescan preserves the accepted publisher');
check(($rescanned['fieldSources']['publisher'] ?? '') === 'provider:openlibrary', 'rescan preserves publisher provenance');
check(array_column($rescanned['identifiers'], 'displayValue') === ['9780306406157']
    && $rescanned['identifiers'][0]['source'] === 'provider:openlibrary',
    'rescan preserves the accepted ISBN and its provenance');
check(hash('sha256', $source->getContent()) === $sourceHash, 'Apply and rescan leave the source EPUB unchanged');
$receiptsBeforeRetry = $service->receiptsForItem($uid, $ids[0]);
check(array_column($receiptsBeforeRetry, 'jobId') === [$job['id']], 'Applied book has one receipt for its approved job');
rejects(OutOfBoundsException::class, fn() => $service->receiptsForItem('another-owner', $ids[0]));
review($service,$uid,$job['id'],$ids[0],'apply',[]);
check($service->receiptsForItem($uid, $ids[0]) === $receiptsBeforeRetry, 'Retry retained the original receipt without duplication');
check(count($items->findItem($uid,$ids[0])['identifiers'])===1,'apply retry idempotent');
$items->updateItem($uid,$ids[2],['description'=>'Keep later correction']);
$undoSelection = array_map(static fn (array $row): array => ['id' => $row['id'], 'reviewVersion' => $row['reviewVersion']],
    array_slice($service->get($uid, $job['id'])['rows'], 0, 3));
rejects(OutOfBoundsException::class, fn () => $service->undoSelected($uid . '-outside', $job['id'], $undoSelection));
rejects(InvalidArgumentException::class, fn () => $service->undoSelected($uid, $job['id'], [$undoSelection[0], $undoSelection[0]]));
$undo = $service->undoSelected($uid, $job['id'], $undoSelection);
check(array_column($undo['outcomes'], 'status') === ['undone', 'skipped', 'conflict'], 'batch Undo restores eligible books independently of skipped rows and newer corrections');
check($service->undoSelected($uid, $job['id'], $undoSelection)['outcomes'] === $undo['outcomes'], 'batch Undo retry is idempotent');
check($items->findItem($uid,$ids[0])['publisher']==='' && !$items->findItem($uid,$ids[0])['identifiers'],'undo restores selected values');
review($service,$uid,$job['id'],$ids[0],'undo',[]);
try {
    review($service,$uid,$job['id'],$ids[2],'undo',[]);
    throw new RuntimeException('Undo accepted changed metadata');
} catch (MetadataConflictException $e) {
    $reason = $e->getPrevious();
    check($reason instanceof \OCA\Library\Exception\UndoConflict && $reason->bookId === $ids[2] && in_array('description',$reason->fields,true),'Undo identifies the later description edit');
}
$later = $items->findItem($uid, $ids[2]);
check($later['description'] === 'Keep later correction' && $later['publisher'] === 'Example Press',
    'rejected Undo leaves the later manual correction and the applied publisher intact');
check($items->resetFieldToScannerCandidate($uid, $ids[2], 'publisher'), 'publisher can explicitly be reset to the scanner candidate');
$reset = $items->findItem($uid, $ids[2]);
check($reset['publisher'] === '' && $reset['fieldSources']['publisher'] === 'epub-opf'
    && $reset['description'] === 'Keep later correction', 'scanner reset restores the scanner source and preserves unrelated edits');
review($service,$uid,$job['id'],$ids[3],'skip',[]);
check($service->get($uid,$job['id'])['rows'][3]['status']==='skipped','skip persists');
$service->control($uid,$job['id'],'cancel'); check(!$service->advance(),'cancel stops new work');

// Transaction rollback protects metadata when receipt persistence fails.
$job2=legacyLookup($service,'create',$uid,[$ids[4]],'openlibrary',['publisher'],'missing'); $service->advance();
review($service,$uid,$job2['id'],$ids[4],'choose',['editionId'=>'OL1M']); $service->advance();
review($service,$uid,$job2['id'],$ids[4],'select',['fields'=>['publisher']]);
// Force a receipt-write failure and require the nested metadata writer to roll back too.
if ($db->getDatabaseProvider()==='sqlite') {
    $prefix=$config->getSystemValue('dbtableprefix','oc_');
    $db->executeStatement("CREATE TRIGGER lookup_receipt_failure BEFORE UPDATE ON ".$prefix."library_lookup_jobs WHEN NEW.payload LIKE '%appliedAt%' BEGIN SELECT RAISE(ABORT, 'fixture receipt failure'); END");
    rejects(Throwable::class,fn()=>review($service,$uid,$job2['id'],$ids[4],'apply',[]));
    $db->executeStatement('DROP TRIGGER lookup_receipt_failure');
    check($items->findItem($uid,$ids[4])['publisher']==='', 'receipt failure rolls back book edit');
    check($service->get($uid,$job2['id'])['rows'][0]['status']==='ready','receipt failure preserves review');
}
// A new source revision invalidates the approval even if metadata is unchanged.
$file=$home->get('LookupFixtures/book-05.epub'); $file->touch(time()+5);
rejects(MetadataConflictException::class,fn()=>review($service,$uid,$job2['id'],$ids[4],'apply',[]));
$service->control($uid,$job2['id'],'delete');
rejects(OutOfBoundsException::class,fn()=>$service->get($uid,$job2['id']));
$service->control($uid,$job['id'],'delete');

// Every reviewed row stays bound to its live Files identity, even for identical editions.
$mutationFolder = $home->newFolder('LookupMutationFixtures');
$mutationContent = $source->getContent();
foreach (['replaced', 'deleted', 'unchanged', 'unselected'] as $name) {
    $mutationFolder->newFile($name . '.epub', $mutationContent);
}
$rootService = \OC::$server->get(RootService::class);
$scanner = \OC::$server->get(LibraryScanner::class);
$mutationRoot = $rootService->saveRoot($uid, '/LookupMutationFixtures', 'Lookup file identity fixture', true);
check($scanner->scan($uid, $mutationRoot['id'])['errors'] === [], 'file identity fixture scans');
$result = $db->executeQuery('SELECT i.id, f.cached_path FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?', [$uid, $mutationRoot['id']]);
$mutationIds = [];
foreach ($result->fetchAll() as $row) {
    $mutationIds[basename($row['cached_path'], '.epub')] = (int)$row['id'];
}
$result->closeCursor();
check(count($mutationIds) === 4, 'identical editions index as independent source files');
$mutationSelection = [$mutationIds['replaced'], $mutationIds['deleted'], $mutationIds['unchanged']];
$mutationJob = legacyLookup($service,'create',$uid, $mutationSelection, 'openlibrary', ['publisher'], 'missing');
foreach ($mutationSelection as $_) {
    check($service->advance(), 'file identity fixture searches selected edition');
}
foreach ($mutationSelection as $id) {
    review($service, $uid, $mutationJob['id'], $id, 'choose', ['editionId' => 'OL1M']);
    check($service->advance(), 'file identity fixture compares selected edition');
    review($service, $uid, $mutationJob['id'], $id, 'select', ['fields' => ['publisher']]);
}
$original = $mutationFolder->get('replaced.epub');
$originalId = $original->getId();
$original->delete();
$replacement = $mutationFolder->newFile('replaced.epub', $mutationContent);
check($replacement->getId() !== $originalId, 'replacement has the same path and bytes but a different Files identity');
$mutationFolder->get('deleted.epub')->delete();
$applied = $service->applySelected($uid, $mutationJob['id']);
check(array_column($applied['outcomes'], 'status', 'id') === [
    $mutationIds['replaced'] => 'conflict', $mutationIds['deleted'] => 'conflict', $mutationIds['unchanged'] => 'applied',
], 'replaced and deleted sources fail closed independently of the unchanged source');
check($items->findItem($uid, $mutationIds['unchanged'])['publisher'] === 'Example Press'
    && $items->findItem($uid, $mutationIds['unselected'])['publisher'] === '', 'only the unchanged selected book receives a publisher');
check($replacement->getContent() === $mutationContent && !$mutationFolder->nodeExists('deleted.epub')
    && $mutationFolder->get('unchanged.epub')->getContent() === $mutationContent, 'Apply preserves the test files and never recreates a deleted source');
check($scanner->scan($uid, $mutationRoot['id'])['errors'] === [], 'rescan indexes the replacement');
$result = $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?', [$uid, $replacement->getId()]);
$replacementId = (int)$result->fetchOne();
$result->closeCursor();
check($replacementId > 0 && $replacementId !== $mutationIds['replaced'], 'a new file at the same path gets a separate catalogue item');
$retryAfterRelink = $service->applySelected($uid, $mutationJob['id']);
check(array_column($retryAfterRelink['outcomes'], 'status', 'id')[$mutationIds['replaced']] === 'conflict'
    && $items->findItem($uid, $replacementId)['publisher'] === '', 'the rejected approval stays stale after the scanner indexes the new publication');
$service->control($uid, $mutationJob['id'], 'delete');
$service->control($uid, $mutationJob['id'], 'delete_receipts');
$rootService->deleteRoot($uid, $mutationRoot['id']);
$mutationFolder->delete();

// Retry limits, stale worker recovery and decisions made during provider I/O.
$retry=legacyLookup($service,'create',$uid,[$ids[9]],'openlibrary',['publisher'],'missing');
$cache->failure='rate_limited';
for ($attempt=1;$attempt<=4;$attempt++) {
    check($service->advance(),'retry attempt');
    $current=$service->get($uid,$retry['id']);
    check($current['rows'][0]['attempts']===$attempt,'attempt counter persists');
    if ($attempt<4) {
        check(!$service->advance(),'backoff prevents immediate retry');
        $r=$db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE id=?',[$retry['id']]); $payload=json_decode($r->fetchOne(),true); $r->closeCursor();
        $payload['rows'][0]['retryAt']=0;
        $db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET payload=?,wake_at=0 WHERE id=?',[json_encode($payload),$retry['id']]);
    }
}
check($current['rows'][0]['status']==='failed','finite retry exhaustion');
$cache->failure=null; $service->control($uid,$retry['id'],'delete');
$crashed=legacyLookup($service,'create',$uid,[$ids[10]],'openlibrary',['publisher'],'missing');
$r=$db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE id=?',[$crashed['id']]); $payload=json_decode($r->fetchOne(),true); $r->closeCursor();
$payload['rows'][0]['status']='working'; $payload['rows'][0]['attempts']=1;
$db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET payload=?,lease_until=?,lease_token=? WHERE id=?',[json_encode($payload),time()-1,str_repeat('a',32),$crashed['id']]);
check($service->advance(),'reclaimed crashed worker');
check($service->get($uid,$crashed['id'])['rows'][0]['status']==='matches','recovery stores one logical result');
$service->control($uid,$crashed['id'],'delete');
$cancel=legacyLookup($service,'create',$uid,[$ids[11],$ids[12]],'openlibrary',['publisher'],'missing');
$cache->duringRequest=fn()=>$service->control($uid,$cancel['id'],'cancel');
$service->advance(); $cancelled=$service->get($uid,$cancel['id']);
check($cancelled['status']==='cancelled' && $cancelled['rows'][0]['status']==='matches' && $cancelled['rows'][1]['status']==='cancelled','in-flight result retained, queued work cancelled');
check(!$service->advance(),'cancel prevents subsequent work');
$service->control($uid,$cancel['id'],'delete');
$skip=legacyLookup($service,'create',$uid,[$ids[13]],'openlibrary',['publisher'],'missing');
$cache->duringRequest=fn()=>review($service,$uid,$skip['id'],$ids[13],'skip',[]);
$service->advance(); check($service->get($uid,$skip['id'])['rows'][0]['status']==='skipped','in-flight result cannot overwrite skip');
$service->control($uid,$skip['id'],'delete');

// Per-row refinement, stale-tab approval, provider identity, and retained Undo evidence.
$googleKey='DisposableFixtureKey'; \OCP\Server::get(\OCA\Library\Service\PersonalProviderKeys::class)->change('google-books',$uid,$googleKey,false);
$google=new GoogleBooksLookupService(\OC::$server->get(IClientService::class),$caches,$db,$config,\OCP\Server::get(\OCA\Library\Service\PersonalProviderKeys::class));
$service=new MetadataBatchService($db,$items,\OC::$server->get(InferenceBatchService::class),$provider,$google,$config,\OC::$server->get(ILockingProvider::class));
$refined=legacyLookup($service,'create',$uid,[$ids[15],$ids[16]],'openlibrary',['publisher','description'],'missing');
$service->advance(); $service->advance();
review($service,$uid,$refined['id'],$ids[15],'choose',['editionId'=>'OL1M']); $service->advance();
review($service,$uid,$refined['id'],$ids[15],'select',['fields'=>['publisher']]);
$beforeRefine=$service->get($uid,$refined['id']);
$oldVersion=$beforeRefine['rows'][0]['reviewVersion'];
$otherRow=$beforeRefine['rows'][1];
$query='intitle:"Corrected title" inauthor:"Example Writer"';
$googleResult=['editionId'=>'fixtureVolume','title'=>'Corrected title','authors'=>['Example Writer'],'publisher'=>'Second Press','year'=>'2025','isbn'=>[],'languages'=>['de'],'url'=>'https://books.google.com/books?id=fixtureVolume','match'=>'title_author'];
$cache->set(hash('sha256',$uid."\0".hash('sha256',$googleKey)."\0search\0".$query),[$googleResult]);
$cache->set(hash('sha256',$uid."\0".hash('sha256',$googleKey)."\0volume\0fixtureVolume"),['editionId'=>'fixtureVolume','fields'=>['publisher'=>'Second Press'],'isbn'=>[],'url'=>'https://books.google.com/books?id=fixtureVolume']);
review($service,$uid,$refined['id'],$ids[15],'search',['provider'=>'googlebooks','title'=>'Corrected title','author'=>'Example Writer','isbn'=>'']);
$current=$service->get($uid,$refined['id']);
check($current['rows'][0]['selected']===[] && $current['rows'][0]['results']===[] && !isset($current['rows'][0]['edition']),'refinement invalidates candidates and approvals');
check($current['rows'][1]===$otherRow,'refining one row preserves other rows');
rejects(DomainException::class,fn()=>$service->review($uid,$refined['id'],$ids[15],'select',['reviewVersion'=>$oldVersion,'fields'=>['publisher']]));
$service->advance();
review($service,$uid,$refined['id'],$ids[15],'choose',['editionId'=>'fixtureVolume']); $service->advance();
review($service,$uid,$refined['id'],$ids[15],'select',['fields'=>['publisher']]);
check($service->applySelected($uid,$refined['id'],[['id'=>$ids[15],'reviewVersion'=>$oldVersion]])['outcomes'][0]['status']==='conflict','stale bulk approvals rejected');
review($service,$uid,$refined['id'],$ids[15],'apply',[]);
check($items->findItem($uid,$ids[15])['fieldSources']['publisher']==='provider:googlebooks','row provider controls attribution');
$deleted=$service->control($uid,$refined['id'],'delete');
$archived=$service->get($uid,$refined['id']);
check($deleted['receiptsRetained'] && $archived['status']==='archived' && count($archived['rows'])===1,'deleting suggestions retains only receipts');
check(!isset($archived['rows'][0]['edition'],$archived['rows'][0]['query']) && $archived['rows'][0]['results']===[],'archive removes unapproved provider data');
review($service,$uid,$refined['id'],$ids[15],'undo',[]);
check($items->findItem($uid,$ids[15])['publisher']==='','undo remains after deleting suggestions');
$service->control($uid,$refined['id'],'delete_receipts');
rejects(OutOfBoundsException::class,fn()=>$service->get($uid,$refined['id']));

// A result that finishes after a refined search must not restore old approvals.
$racing=legacyLookup($service,'create',$uid,[$ids[17]],'openlibrary',['publisher'],'missing');
$cache->duringRequest=fn()=>review($service,$uid,$racing['id'],$ids[17],'search',['provider'=>'googlebooks','title'=>'Corrected title','author'=>'Example Writer','isbn'=>'']);
$service->advance();
$raceRow=$service->get($uid,$racing['id'])['rows'][0];
check($raceRow['provider']==='googlebooks' && $raceRow['status']==='queued' && $raceRow['results']===[],'late old-provider result discarded');
$service->advance(); check($service->get($uid,$racing['id'])['rows'][0]['results'][0]['editionId']==='fixtureVolume','new provider result persists');
$service->control($uid,$racing['id'],'delete');

// Selection shortcut requires reviewed, unique ISBN evidence and never writes metadata.
$items->updateItem($uid,$ids[18],['identifiers'=>[['scheme'=>'isbn','displayValue'=>'9780306406157']]]);
$isbnQuery=['isbn'=>'9780306406157','fields'=>'key,title,author_name,first_publish_year,edition_key,editions,editions.key,editions.title,editions.publish_date,editions.publisher,editions.language,editions.isbn,editions.physical_format','limit'=>'6'];
$match=['editionId'=>'OL2M','title'=>'Lookup fixture 19','authors'=>['Example Writer'],'publisher'=>'Example Press','year'=>'2025','isbn'=>['9780306406157'],'languages'=>['en'],'url'=>'https://openlibrary.org/books/OL2M','match'=>'isbn'];
$cache->set(hash('sha256',$uid."\0".json_encode($isbnQuery,JSON_THROW_ON_ERROR)),[$match]);
$cache->set(hash('sha256',$uid."\0edition\0OL2M"),['editionId'=>'OL2M','fields'=>['title'=>'Lookup fixture 19','publisher'=>'Example Press'],'isbn'=>['9780306406157'],'url'=>'https://openlibrary.org/books/OL2M']);
$strong=legacyLookup($service,'create',$uid,[$ids[18]],'openlibrary',['publisher'],'missing'); $service->advance();
check($service->control($uid,$strong['id'],'select_missing')['rows'][0]['selected']===[],'unreviewed editions stay unselected');
review($service,$uid,$strong['id'],$ids[18],'choose',['editionId'=>'OL2M']); $service->advance();
check($service->control($uid,$strong['id'],'select_missing')['rows'][0]['selected']===['publisher'],'unique matching edition allows explicit missing-field selection');
check($items->findItem($uid,$ids[18])['publisher']==='','selection shortcut writes no book values');
review($service,$uid,$strong['id'],$ids[18],'apply',[]);
$db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET expires_at=? WHERE id=?',[time()-1,$strong['id']]);
$expired=$service->get($uid,$strong['id']);
check($expired['status']==='archived','suggestion expiry preserves receipts');
review($service,$uid,$strong['id'],$ids[18],'undo',[]);
$payload=$db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE id=?',[$strong['id']])->fetchOne();
$payload=json_decode($payload,true); $payload['rows'][0]['receipt']['expiresAt']=time()-1;
$db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET payload=?,expires_at=? WHERE id=?',[json_encode($payload),time()-1,$strong['id']]);
rejects(OutOfBoundsException::class,fn()=>$service->get($uid,$strong['id']));

// RFC Retry-After seconds/date parsing and instance-wide cooldown are bounded.
check(\OCA\Library\Exception\MetadataProviderRetryException::fromHeader('120',1000)->retryAfter===120,'retry seconds');
check(\OCA\Library\Exception\MetadataProviderRetryException::fromHeader(gmdate('D, d M Y H:i:s \G\M\T',1120),1000)->retryAfter===120,'retry HTTP date');
check(\OCA\Library\Exception\MetadataProviderRetryException::fromHeader('invalid',1000)->retryAfter===60,'malformed retry fallback');
check(\OCA\Library\Exception\MetadataProviderRetryException::fromHeader('999999999',1000)->retryAfter===604800,'retry bounded');
$keyBucket = 'g'.substr(hash('sha256',$googleKey),0,15);
$db->executeStatement('DELETE FROM *PREFIX*library_lookup_quota WHERE provider=?',[$keyBucket]);
$db->executeStatement('INSERT INTO *PREFIX*library_lookup_quota (provider,next_at_ms) VALUES (?,?)',[$keyBucket,(int)(microtime(true)*1000)+120000]);
$started=microtime(true);
rejects(\OCA\Library\Exception\MetadataProviderRetryException::class,fn()=>\OCA\Library\Service\ProviderQuota::reserve($db,$keyBucket));
check(microtime(true)-$started<0.5,'provider cooldown acknowledges without blocking wait');
$db->executeStatement('DELETE FROM *PREFIX*library_lookup_quota WHERE provider=?',[$keyBucket]);

// Shared language normalization is exposed in both adapters and uses the normal metadata writer.
$googleNormalize=new ReflectionMethod($google,'volumeResult');
foreach (['EN-us'=>'en-US','GER'=>'de','deu'=>'de'] as $raw=>$expected) {
    $volume=$googleNormalize->invoke($google,['volumeInfo'=>['title'=>'Language example','language'=>$raw]],'fixtureLanguage');
    check(($volume['fields']['language'] ?? '')===$expected,'Google language alias/region normalization');
}
$unknown=$googleNormalize->invoke($google,['volumeInfo'=>['title'=>'Language example','language'=>'3ng']], 'fixtureLanguage');
check(!isset($unknown['fields']['language']) && $unknown['languages']===['3ng'],'unknown language retained as evidence only');
$openNormalize=new ReflectionMethod($provider,'editionResult');
$languageEdition=$openNormalize->invoke($provider,['title'=>'Language example','languages'=>[['key'=>'/languages/ger'],['key'=>'/languages/deu'],['key'=>'/languages/eng']]],'OL3M');
check($languageEdition['fields']['language']==='de; en','Open Library aliases deduplicate with multiple languages');
$languageFixture=['status'=>'ready','provider'=>'openlibrary','editionId'=>'OL4M',
    'before'=>['title'=>'Lookup fixture 22','language'=>''],
    'query'=>['isbn'=>'9780306406157','author'=>'Example Writer'],
    'results'=>[['editionId'=>'OL4M','title'=>'Lookup fixture 22','authors'=>['Example Writer'],'isbn'=>['9780306406157'],'languages'=>['eng'],'match'=>'isbn']],
    'edition'=>['fields'=>['title'=>'Lookup fixture 22','language'=>'de'],'isbn'=>['9780306406157'],'languages'=>['ger']]];
$languageJobFixture=['payload'=>['provider'=>'openlibrary','fields'=>['language'],'policy'=>'missing']];
$reviewMethod=new ReflectionMethod(MetadataBatchService::class,'languageReview');
check($reviewMethod->invoke($service,$languageFixture)['candidateConflict'],'candidate and chosen edition language disagreement is reviewable');
$strongMethod=new ReflectionMethod(MetadataBatchService::class,'strongMissingFields');
check($strongMethod->invoke($service,$languageJobFixture,$languageFixture)===[],'conflicting edition language is not included in bulk missing-field selection');
$languageFixture['results'][0]['languages']=['ger'];
check($strongMethod->invoke($service,$languageJobFixture,$languageFixture)===['language'],'matching edition language remains eligible for explicit missing-field selection');
$cache->set(hash('sha256',$uid."\0edition\0OL1M"),['editionId'=>'OL1M','fields'=>['language'=>'de; en'],'isbn'=>[],'languages'=>['ger','eng'],'url'=>'https://openlibrary.org/books/OL1M']);
$items->updateItem($uid,$ids[19],['language'=>'']);
$languageJob=legacyLookup($service,'create',$uid,[$ids[19]],'openlibrary',['language'],'missing'); $service->advance();
review($service,$uid,$languageJob['id'],$ids[19],'choose',['editionId'=>'OL1M']); $service->advance();
review($service,$uid,$languageJob['id'],$ids[19],'select',['fields'=>['language']]);
review($service,$uid,$languageJob['id'],$ids[19],'apply',[]);
check($items->findItem($uid,$ids[19])['language']==='de; en','explicit multiple-language application');
foreach (['de','en'] as $code) check(in_array($ids[19],array_map('intval',array_column($items->queryCatalogue($uid,['language'=>$code],['page'=>1,'limit'=>50,'deferTotal'=>true],false)['items'],'id')),true),'approved language is found by its code filter');
review($service,$uid,$languageJob['id'],$ids[19],'undo',[]);
check($items->findItem($uid,$ids[19])['language']==='','language Undo restores prior value');
$service->control($uid,$languageJob['id'],'delete');
$languageJob=legacyLookup($service,'create',$uid,[$ids[21]],'openlibrary',['language'],'missing'); $service->advance();
review($service,$uid,$languageJob['id'],$ids[21],'choose',['editionId'=>'OL1M']); $service->advance();
review($service,$uid,$languageJob['id'],$ids[21],'select',['fields'=>['language']]);
review($service,$uid,$languageJob['id'],$ids[21],'apply',[]);
$editedLanguage=$items->findItem($uid,$ids[21]);
$items->updateItem($uid,$ids[21],['language'=>'fr'],$editedLanguage['metadataRevision']);
rejects(MetadataConflictException::class,fn()=>review($service,$uid,$languageJob['id'],$ids[21],'undo',[]));
check($items->findItem($uid,$ids[21])['language']==='fr','later manual language survives conditional Undo');
$service->control($uid,$languageJob['id'],'delete');
$items->updateItem($uid,$ids[20],['language'=>'fr; en']);
$languageJob=legacyLookup($service,'create',$uid,[$ids[20]],'openlibrary',['language'],'missing'); $service->advance();
review($service,$uid,$languageJob['id'],$ids[20],'choose',['editionId'=>'OL1M']); $service->advance();
check($service->get($uid,$languageJob['id'])['rows'][0]['proposals']===[],'fill-missing protects existing language set');
$service->control($uid,$languageJob['id'],'delete');
$cache->set(hash('sha256',$uid."\0edition\0OL1M"),['editionId'=>'OL1M','fields'=>['publisher'=>'Example Press','description'=>'Synthetic description'],'isbn'=>['9780306406157'],'url'=>'https://openlibrary.org/books/OL1M']);

// Explicit alternative-edition browsing invalidates prior selections and remains tied to the original work.
$editionBook=$ids[45];$editionItem=$items->findItem($uid,$editionBook);
$query=['title'=>$editionItem['title'],'author'=>'Example Writer','fields'=>'key,title,author_name,first_publish_year,edition_key,editions,editions.key,editions.title,editions.publish_date,editions.publisher,editions.language,editions.isbn,editions.physical_format','limit'=>'6'];
$candidate=['editionId'=>'OL1M','workId'=>'OL1W','title'=>'Original fixture edition','authors'=>['Example Writer'],'isbn'=>[],'languages'=>['en'],'url'=>'https://openlibrary.org/books/OL1M','match'=>'title_author'];
$cache->set(hash('sha256',$uid."\0".json_encode($query,JSON_THROW_ON_ERROR)),[$candidate]);
$alternate=['editionId'=>'OL4M','workId'=>'OL1W','title'=>'Alternate fixture edition','authors'=>[],'isbn'=>[],'languages'=>['de'],'url'=>'https://openlibrary.org/books/OL4M','match'=>'work_edition'];
$cache->set(hash('sha256',$uid."\0editions\0OL1W\0" . '0'),['workId'=>'OL1W','offset'=>0,'results'=>[$alternate],'previousOffset'=>null,'nextOffset'=>8,'limited'=>false]);
$cache->set(hash('sha256',$uid."\0edition\0OL4M"),['editionId'=>'OL4M','fields'=>['publisher'=>'Alternate Fixture Press'],'isbn'=>[],'url'=>'https://openlibrary.org/books/OL4M']);
$editionJob=legacyLookup($service,'create',$uid,[$editionBook],'openlibrary',['publisher'],'missing');$service->advance();
rejects(InvalidArgumentException::class,fn()=>review($service,$uid,$editionJob['id'],$editionBook,'editions',['workId'=>'OL999W','offset'=>0]));
rejects(InvalidArgumentException::class,fn()=>review($service,$uid,$editionJob['id'],$editionBook,'editions',['workId'=>'OL1W','offset'=>1]));
rejects(InvalidArgumentException::class,fn()=>review($service,$uid,$editionJob['id'],$editionBook,'choose',['editionId'=>'OL4M']));
review($service,$uid,$editionJob['id'],$editionBook,'choose',['editionId'=>'OL1M']);$service->advance();review($service,$uid,$editionJob['id'],$editionBook,'select',['fields'=>['publisher']]);
$oldReview=$service->get($uid,$editionJob['id'])['rows'][0]['reviewVersion'];
review($service,$uid,$editionJob['id'],$editionBook,'editions',['workId'=>'OL1W','offset'=>0]);$service->advance();
$row=$service->get($uid,$editionJob['id'])['rows'][0];check($row['selected']===[] && !isset($row['edition']),'edition browsing removes previous approvals');
check($row['editionPage']['results'][0]['editionId']==='OL4M','alternative edition page persisted');
rejects(DomainException::class,fn()=>$service->review($uid,$editionJob['id'],$editionBook,'select',['fields'=>['publisher'],'reviewVersion'=>$oldReview]));
review($service,$uid,$editionJob['id'],$editionBook,'choose',['editionId'=>'OL4M']);$service->advance();review($service,$uid,$editionJob['id'],$editionBook,'select',['fields'=>['publisher']]);review($service,$uid,$editionJob['id'],$editionBook,'apply',[]);
check($items->findItem($uid,$editionBook)['publisher']==='Alternate Fixture Press','reviewed alternative edition can be applied');review($service,$uid,$editionJob['id'],$editionBook,'undo',[]);check($items->findItem($uid,$editionBook)['publisher']==='','alternative edition Undo restores original');$service->control($uid,$editionJob['id'],'delete');

// Leave one deterministic persisted run for installed-browser checks.
$job=legacyLookup($service,'create',$uid,[$ids[5],$ids[6]],'openlibrary',['publisher','description'],'missing');
$service->advance(); $service->advance();
foreach ([$ids[5],$ids[6]] as $id) { review($service,$uid,$job['id'],$id,'choose',['editionId'=>'OL1M']); $service->advance(); }
$lists=\OC::$server->get(PersonalListService::class);
$existing=array_values(array_filter($lists->lists($uid),static fn($list)=>$list['name']==='Lookup selection fixture'));
$list=$existing[0] ?? $lists->create($uid,'Lookup selection fixture','Synthetic books for batch selection');
if (!$existing) $lists->add($uid,$list['id'],$list['revision'],[$ids[5],$ids[6]]);
\OC::$server->get(\OCA\Library\Service\SavedCollectionService::class)->saveCollection($uid, 'Lookup verification collection', ['shelf' => 'Lookup fixtures', 'format' => 'epub']);
$bulkIds=array_slice($ids,30,11);
$bulkJob=legacyLookup($service,'create',$uid,$bulkIds,'openlibrary',['publisher'],'missing');
foreach ($bulkIds as $_) $service->advance();
foreach ($bulkIds as $id) { review($service,$uid,$bulkJob['id'],$id,'choose',['editionId'=>'OL1M']); $service->advance(); review($service,$uid,$bulkJob['id'],$id,'select',['fields'=>['publisher']]); }
file_put_contents('/tmp/library-bulk-fixture.json',json_encode(['jobId'=>$job['id'],'bulkJobId'=>$bulkJob['id'],'listId'=>$list['id'],'ids'=>[$ids[5],$ids[6]]],JSON_THROW_ON_ERROR));

// Third provider follows the same review, evidence and conditional Undo contract.
$db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET status=? WHERE user_id=? AND status=?',['paused',$uid,'running']);
$config->setAppValue('library','dnb_lookup_enabled','yes');
$dnb=new \OCA\Library\Service\DnbLookupService(\OC::$server->get(IClientService::class),$caches,$db,$config);
$service=new MetadataBatchService($db,$items,\OC::$server->get(InferenceBatchService::class),$provider,$google,$config,\OC::$server->get(ILockingProvider::class),null,$dnb);
$book=$ids[25];$items->updateItem($uid,$book,['title'=>'DNB fixture book','publisher'=>'','identifiers'=>[]]);
$dnbEdition=['provider'=>'DNB','editionId'=>'123456789X','fields'=>['publisher'=>'Fixture Verlag','language'=>'de'],'isbn'=>[],'languages'=>['ger'],'url'=>'https://d-nb.info/123456789X'];
$cache->set(hash('sha256',$uid."\0search\0".'tit="DNB fixture book" and per="Example Writer"'),[['provider'=>'DNB','editionId'=>'123456789X','title'=>'DNB fixture book','authors'=>['Example Writer'],'isbn'=>[],'url'=>$dnbEdition['url'],'match'=>'title_author']]);
$cache->set(hash('sha256',$uid."\0edition\0".'123456789X'),$dnbEdition);
$dnbJob=legacyLookup($service,'create',$uid,[$book],'dnb',['publisher'],'missing');check($service->advance(),'DNB worker search');
check($service->get($uid,$dnbJob['id'])['rows'][0]['status']==='matches','DNB batch candidates');
review($service,$uid,$dnbJob['id'],$book,'choose',['editionId'=>'123456789X']);check($service->advance(),'DNB worker edition');
review($service,$uid,$dnbJob['id'],$book,'select',['fields'=>['publisher']]);
check($items->findItem($uid,$book)['publisher']==='','DNB select does not save');
review($service,$uid,$dnbJob['id'],$book,'apply',[]);
check($items->findItem($uid,$book)['publisher']==='Fixture Verlag' && $items->findItem($uid,$book)['fieldSources']['publisher']==='provider:dnb','DNB Apply and provenance');
check($service->options($uid)['defaultProvider']==='dnb','DNB preference retained');
review($service,$uid,$dnbJob['id'],$book,'undo',[]);check($items->findItem($uid,$book)['publisher']==='','DNB Undo restores saved value');
$service->control($uid,$dnbJob['id'],'delete');
$dnbPrepared=legacyLookup($service,'prepareEditor',$uid,$book,'dnb','123456789X');
$item=$items->findItem($uid,$book);
$service->saveEditor($uid,$book,$dnbPrepared['lookup']+['fields'=>['publisher']],['publisher'=>'Fixture Verlag'],$item['metadataRevision'],null);
check($items->findItem($uid,$book)['fieldSources']['publisher']==='provider:dnb','DNB editor Save evidence');
review($service,$uid,$dnbPrepared['lookup']['jobId'],$book,'undo',[]);
$dnbPrepared=legacyLookup($service,'prepareEditor',$uid,$book,'dnb','123456789X');
$config->setAppValue('library','dnb_lookup_enabled','no');check(!in_array('dnb',$service->options($uid)['providers'],true),'disabled DNB omitted from options');
$config->setAppValue('library','dnb_lookup_enabled','yes');
$mobileBook=$ids[26];$items->updateItem($uid,$mobileBook,['title'=>'DNB fixture book','publisher'=>'','identifiers'=>[]]);
$mobilePrepared=legacyLookup($service,'prepareEditor',$uid,$mobileBook,'dnb','123456789X');
file_put_contents('/tmp/library-dnb-fixture.json',json_encode(['desktop'=>['itemId'=>$book,'edition'=>$dnbPrepared],'mobile'=>['itemId'=>$mobileBook,'edition'=>$mobilePrepared]],JSON_THROW_ON_ERROR));
// Ordered relationship changes participate in the editor transaction and its conditional Undo.
$creditBook = $ids[31];
$cache->set(hash('sha256',$uid."\0edition\0OL777M"), [
    'editionId'=>'OL777M', 'fields'=>[], 'authors'=>['Synthetic Coauthor'], 'isbn'=>[], 'url'=>'https://openlibrary.org/books/OL777M']);
$creditReview = legacyLookup($service,'prepareEditor',$uid,$creditBook,'openlibrary','OL777M');
$creditItem = $items->findItem($uid,$creditBook);
$oldIds = array_map('intval',array_column($creditItem['canonicalAuthors'],'id'));
$series = $creditItem['canonicalSeries'][0] ?? null;
$genres = array_map('intval',array_column($creditItem['canonicalGenres'],'id'));
$creditLinks = ['beforeAuthors'=>$oldIds, 'authors'=>[...$oldIds,['create'=>'Synthetic Coauthor']],
    'beforeSeries'=>$series['id'] ?? null, 'series'=>$series['id'] ?? null,
    'beforePart'=>(string)($series['part'] ?? ''), 'part'=>(string)($series['part'] ?? ''), 'beforeGenres'=>$genres, 'genres'=>$genres];
$creditApproval = $creditReview['lookup'] + ['fields'=>['authors']];
$invalidLinks = $creditLinks;
$invalidLinks['authors'][] = ['create'=>'Unreviewed Author'];
rejects(InvalidArgumentException::class,fn()=>$service->saveEditor($uid,$creditBook,$creditApproval,[],$creditItem['metadataRevision'],$invalidLinks));
for ($retry=0; $retry<2; $retry++) $service->saveEditor($uid,$creditBook,$creditApproval,[],$creditItem['metadataRevision'],$creditLinks);
$finalCredits = $items->findItem($uid,$creditBook)['canonicalAuthors'];
check(array_column($finalCredits,'name') === [...array_column($creditItem['canonicalAuthors'],'name'),'Synthetic Coauthor'], 'append without losing local credit');
check((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_authors WHERE user_id=? AND display_name=?',[$uid,'Synthetic Coauthor'])->fetchOne()===1,'retry duplicated author');
review($service,$uid,$creditReview['lookup']['jobId'],$creditBook,'undo',[]);
check($items->findItem($uid,$creditBook)['canonicalAuthors'] === $creditItem['canonicalAuthors'],'undo restores original identities');
// Google Books offers name-only credits. Exercise both explicit creation and linking an exact match.
$directory = \OCP\Server::get(\OCA\Library\Service\AuthorDirectoryService::class);
$profiles = [
    // display name, original sort provenance, revision, expected sort after approval
    ['Jane Roe', 'manual', 1, 'Roe, Jane'],
    ['Ada West', 'credit', 1, 'West, Ada'],
    ['Alex Reed', 'manual', 2, 'Alex Reed'],
    ['Sam Lane', 'file-as', 1, 'Sam Lane'],
    ['Marvel Comics', 'credit', 1, 'Marvel Comics'],
    ['Other Person', 'credit', 1, 'Other Person'], // chosen manually, absent from the edition
];
$existingIds = [];
foreach ($profiles as [$name, $source, $revision]) {
    $id = (int)$directory->create($uid, $name)['id'];
    $existingIds[$name] = $id;
    $sources = ['display_name'=>$source === 'file-as' ? 'credit' : $source, 'sort_name'=>$source];
    $db->executeStatement('UPDATE *PREFIX*library_authors SET sort_name=?,field_sources=?,revision=? WHERE user_id=? AND id=?',
        [$name, json_encode($sources, JSON_THROW_ON_ERROR), $revision, $uid, $id]);
}
$offered = ['John Doe', 'Jane Roe', 'ADA WEST', 'Alex Reed', 'Sam Lane', 'Marvel Comics'];
$cache->set(hash('sha256',$uid."\0".hash('sha256',$googleKey)."\0volume\0authorFixture"), [
    'editionId'=>'authorFixture', 'fields'=>[], 'authors'=>$offered, 'isbn'=>[], 'url'=>'https://books.google.com/books?id=authorFixture']);
$googleReview = $service->prepareEditor($uid, $creditBook, 'googlebooks', 'authorFixture');
$googleApproval = $googleReview['lookup'] + ['fields'=>['authors']];
$googleLinks = array_replace($creditLinks, ['authors'=>[...$oldIds, ['create'=>'John Doe'], ...array_values($existingIds)]]);
$itemRevision = $items->findItem($uid, $creditBook)['metadataRevision'];
for ($retry = 0; $retry < 2; $retry++) $service->saveEditor($uid, $creditBook, $googleApproval, [], $itemRevision, $googleLinks);
$linked = array_column($items->findItem($uid, $creditBook)['canonicalAuthors'], 'id', 'name');
check(isset($linked['John Doe']), 'Google Books creates and links the offered display name');
$newProfile = $directory->page($uid, (int)$linked['John Doe'])['author'];
check($newProfile['display_name'] === 'John Doe' && $newProfile['sort_name'] === 'Doe, John', 'Google Books persists the new author sort');
foreach ($profiles as [$name, $source, $revision, $expected]) {
    check((int)$linked[$name] === $existingIds[$name], 'Google Books reused the chosen identity for '.$name);
    $profile = $directory->page($uid, $existingIds[$name])['author'];
    check($profile['sort_name'] === $expected, 'Google Books persisted the reviewed sort for '.$name);
    $changed = $expected !== $name;
    check((int)$profile['revision'] === $revision + (int)$changed, 'Only the initial default was updated for '.$name);
    check(json_decode($profile['field_sources'], true)['sort_name'] === ($changed ? 'inferred' : $source), 'Sort provenance for '.$name);
}
// LoC follows the same review, evidence and conditional Undo contract.
$db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET status=? WHERE user_id=? AND status=?',['paused',$uid,'running']);
$config->setAppValue('library','loc_lookup_enabled','yes');
$loc=new \OCA\Library\Service\LocLookupService(\OC::$server->get(IClientService::class),$caches,$db,$config);
$service=new MetadataBatchService($db,$items,\OC::$server->get(InferenceBatchService::class),$provider,$google,$config,\OC::$server->get(ILockingProvider::class),null,null,$loc);
$book=$ids[27];$items->updateItem($uid,$book,['title'=>'LoC fixture book','publisher'=>'','identifiers'=>[]]);
$locEdition=['provider'=>'Library of Congress','editionId'=>'2025000001','fields'=>['title'=>'LoC reviewed title','publisher'=>'Fixture Press','language'=>'de'],'isbn'=>[],'languages'=>['ger'],'url'=>'https://lccn.loc.gov/2025000001'];
$cache->set(hash('sha256',$uid."\0search\0".'dc.title="LoC fixture book" and dc.creator="Example" and dc.creator="Writer"'),[['provider'=>'Library of Congress','editionId'=>'2025000001','title'=>'LoC fixture book','authors'=>['Example Writer'],'isbn'=>[],'url'=>$locEdition['url'],'match'=>'title_author']]);
$cache->set(hash('sha256',$uid."\0edition\0".'2025000001'),$locEdition);
$locJob=legacyLookup($service,'create',$uid,[$book],'loc',['publisher'],'missing');check($service->advance(),'LoC worker search');
check($service->get($uid,$locJob['id'])['rows'][0]['status']==='matches','LoC batch candidates');
review($service,$uid,$locJob['id'],$book,'choose',['editionId'=>'2025000001']);check($service->advance(),'LoC worker edition');
review($service,$uid,$locJob['id'],$book,'select',['fields'=>['publisher']]);
check($items->findItem($uid,$book)['publisher']==='','LoC select does not save');
review($service,$uid,$locJob['id'],$book,'apply',[]);
check($items->findItem($uid,$book)['publisher']==='Fixture Press' && $items->findItem($uid,$book)['fieldSources']['publisher']==='provider:loc','LoC Apply and provenance');
check($service->options($uid)['defaultProvider']==='loc','LoC preference retained');
review($service,$uid,$locJob['id'],$book,'undo',[]);check($items->findItem($uid,$book)['publisher']==='','LoC Undo restores saved value');
$service->control($uid,$locJob['id'],'delete');
$locPrepared=legacyLookup($service,'prepareEditor',$uid,$book,'loc','2025000001');
$item=$items->findItem($uid,$book);
$service->saveEditor($uid,$book,$locPrepared['lookup']+['fields'=>['publisher']],['publisher'=>'Fixture Press'],$item['metadataRevision'],null);
check($items->findItem($uid,$book)['fieldSources']['publisher']==='provider:loc','LoC editor Save evidence');
review($service,$uid,$locPrepared['lookup']['jobId'],$book,'undo',[]);
$locPrepared=legacyLookup($service,'prepareEditor',$uid,$book,'loc','2025000001');
$config->setAppValue('library','loc_lookup_enabled','no');check(!in_array('loc',$service->options($uid)['providers'],true),'disabled LoC omitted from options');
$config->setAppValue('library','loc_lookup_enabled','yes');
$mobileBook=$ids[28];$items->updateItem($uid,$mobileBook,['title'=>'LoC fixture book','publisher'=>'','identifiers'=>[]]);
$mobilePrepared=legacyLookup($service,'prepareEditor',$uid,$mobileBook,'loc','2025000001');
file_put_contents('/tmp/library-loc-fixture.json',json_encode(['desktop'=>['itemId'=>$book,'edition'=>$locPrepared],'mobile'=>['itemId'=>$mobileBook,'edition'=>$mobilePrepared]],JSON_THROW_ON_ERROR));
// A saved single-book lookup keeps its receipt and retry acknowledgement.
$receiptBook = $ids[29];
$items->updateItem($uid, $receiptBook, ['publisher' => '']);
$prepared = legacyLookup($service,'prepareEditor',$uid, $receiptBook, 'loc', '2025000001');
$receiptId = $prepared['lookup']['jobId'];
$approval = $prepared['lookup'] + ['fields' => ['publisher']];
$revision = $items->findItem($uid, $receiptBook)['metadataRevision'];
$draft = ['publisher' => 'Fixture Press'];
$editor = new \OCA\Library\Service\LookupEditorSave(
    uid:$uid, itemId:$receiptBook, approval:$approval, draft:$draft, revision:$revision,
    links:null, reviewRevision:null, writeEligible:true, catalogueOnly:false, destination:'file',
    outcomeStamp:((array)\OCP\Server::get(\OCA\Library\Service\EditOutcomePreview::class)->forSelection($uid,[$receiptBook])['stamps'])[$receiptBook],
);
$offers = 0;
$offer = function ($before, $after, $run) use (&$offers, $receiptBook) {
    $offers++;
    return ['item'=>$receiptBook, 'run'=>$run];
};
$result = $service->saveReviewedEditor($editor, $offer);
$saved = $result['reviewRevision'];
check($service->get($uid, $receiptId)['status'] === 'archived', 'a successful editor save archives its receipt');
check($saved !== null && $service->saveReviewedEditor($editor, $offer) === $result && $offers === 1,
    'an identical editor retry returns the saved revision, file outcome and original offer exactly once');
check($items->findItem($uid,$receiptBook)['publisher'] === $draft['publisher'], 'reviewed field saved to the catalogue');

check($result['fileSyncStatus'] === 'queued' && is_string($result['fileSyncRun']), 'portable provider field queues a file update');
check((int)$db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_file_sync_rows WHERE run_id=? AND item_id=?',
    [$result['fileSyncRun'],$receiptBook])->fetchOne() === 1, 'replaying the save retains one file job');

$receiptPayload = $db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE user_id=? AND id=?', [$uid,$receiptId])->fetchOne();
$seededRuns = [];
$now = time();
foreach (['archived'=>100, 'review'=>20, 'paused'=>2] as $status=>$count) {
    for ($index=0; $index<$count; $index++) {
        $id = bin2hex(random_bytes(16));
        $db->executeStatement(
            'INSERT INTO *PREFIX*library_lookup_jobs (id,user_id,status,created_at,expires_at,wake_at,lease_until,lease_token,payload) VALUES (?,?,?,?,?,?,?,?,?)',
            [$id,$uid,$status,$now,$now+3600,0,0,'',$receiptPayload]
        );
        $seededRuns[] = $id;
    }
}
$history = array_column($service->history($uid), 'status', 'id');
$compared = $service->prepareEditor($uid, $mobileBook, 'loc', '2025000001');
$comparisonId = $compared['lookup']['jobId'];
check($service->get($uid, $comparisonId)['rows'][0]['status'] === 'ready', 'stored runs and paused work do not block an edition comparison');

$requestId = bin2hex(random_bytes(16));
$batch = $service->create($uid, [$mobileBook], 'loc', ['publisher'], 'review', $requestId);
check($batch['status'] === 'running', 'existing runs do not block a selected-book lookup');
check($service->create($uid, [$mobileBook], 'loc', ['publisher'], 'review', $requestId)['id'] === $batch['id'], 'retry returns the same newly queued lookup');
$shelfId = bin2hex(random_bytes(16));
$shelf = $service->createShelf($uid, (int)$lookupRoot['id'], 'gaps', $shelfId);
check($shelf['id'] === $shelfId && $shelf['counts']['queued'] === 50, 'existing runs do not block a whole-shelf lookup');
check(array_intersect_key(array_column($service->history($uid), 'status', 'id'), $history) === $history,
    'creating new runs preserves existing work and receipt history');
check($db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE user_id=? AND id=?', [$uid,$receiptId])->fetchOne() === $receiptPayload,
    'new lookups preserve the exact existing receipt');

review($service, $uid, $receiptId, $receiptBook, 'undo', []);
check($items->findItem($uid, $receiptBook)['publisher'] === '', 'the archived lookup can still be undone');
foreach ($seededRuns as $id) $db->executeStatement('DELETE FROM *PREFIX*library_lookup_jobs WHERE user_id=? AND id=?', [$uid,$id]);
$service->control($uid, $comparisonId, 'delete');
$service->control($uid, $batch['id'], 'delete');
$service->controlShelf($uid, $shelfId, 'delete');
$fresh = $service->prepareEditor($uid, $receiptBook, 'loc', '2025000001');
$freshApproval = $fresh['lookup'] + ['fields' => ['publisher']];
$revision = $items->findItem($uid, $receiptBook)['metadataRevision'];
$saved = $service->saveEditor($uid, $receiptBook, $freshApproval, $draft, $revision, null);
$completed = $service->get($uid, $freshApproval['jobId']);
check($completed['status'] === 'completed' && !isset($completed['rows'][0]['receipt']),
    'new editor lookups complete without saving an Undo receipt');
check($saved !== null && $service->saveEditor($uid, $receiptBook, $freshApproval, $draft, $revision, null) === $saved,
    'new editor lookups still handle a lost Save response');
rejects(\DomainException::class, fn () => review($service, $uid, $freshApproval['jobId'], $receiptBook, 'undo', []));
check($items->findItem($uid, $receiptBook)['publisher'] === 'Fixture Press', 'no-Undo lookup keeps its saved metadata');
$stored = $db->executeQuery('SELECT payload FROM *PREFIX*library_lookup_jobs WHERE id=?', [$freshApproval['jobId']])->fetchOne();
$stored = json_decode($stored, true, 64, JSON_THROW_ON_ERROR);
check($stored['rows'][0]['before'] === [] && !isset($stored['rows'][0]['receipt']),
    'a completed no-Undo lookup discards its original review values');
$newerRuns = [];
for ($index=0; $index<20; $index++) {
    $id = bin2hex(random_bytes(16));
    $db->executeStatement(
        'INSERT INTO *PREFIX*library_lookup_jobs (id,user_id,status,created_at,expires_at,wake_at,lease_until,lease_token,payload) VALUES (?,?,?,?,?,?,?,?,?)',
        [$id,$uid,'completed',time()+1,time()+3600,0,0,'',json_encode($stored, JSON_THROW_ON_ERROR)]
    );
    $newerRuns[] = $id;
}
check(in_array($receiptId, array_column($service->receiptsForItem($uid, $receiptBook), 'jobId'), true),
    'more recent lookups without receipts do not hide an older receipt');
foreach ($newerRuns as $id) $service->control($uid, $id, 'delete');
$service->control($uid, $receiptId, 'delete_receipts');
check($service->control($uid, $freshApproval['jobId'], 'delete') === ['deleted'=>true],
    'deleting a completed no-Undo lookup does not archive a receipt');
// A managed shelf owns its file queue, including explicit catalogue-only overrides.
$oldMode = $db->executeQuery('SELECT sync_mode FROM *PREFIX*library_roots WHERE id=?', [$lookupRoot['id']])->fetchOne();
try {
    foreach ([['two-way','catalogue',null], ['two-way','inherit','queued'], ['import','file','unavailable']] as [$mode,$destination,$status]) {
        $db->executeStatement('UPDATE *PREFIX*library_roots SET sync_mode=? WHERE id=?',[$mode,$lookupRoot['id']]);
        $current = $items->updateItem($uid,$receiptBook,['publisher'=>'']);
        $prepared = $service->prepareEditor($uid,$receiptBook,'loc','2025000001');
        $editor = new \OCA\Library\Service\LookupEditorSave(
            uid:$uid, itemId:$receiptBook, approval:$prepared['lookup']+['fields'=>['publisher']],
            draft:$draft, revision:$current['metadataRevision'], links:null, reviewRevision:null,
            writeEligible:$destination !== 'catalogue', catalogueOnly:$destination === 'catalogue', destination:$destination,
        );
        $result = $service->saveReviewedEditor($editor);
        check($result['fileSyncStatus'] === $status && $result['fileSyncRun'] === null, 'managed shelf reports its actual write mode');
        if ($destination === 'catalogue') {
            $overrides = $db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND item_id=?',[$uid,$receiptBook])->fetchOne();
            check(isset(json_decode($overrides,true)['publisher']), 'catalogue-only field is protected on two-way shelf');
        }
    }
} finally {
    $db->executeStatement('UPDATE *PREFIX*library_roots SET sync_mode=? WHERE id=?',[$oldMode,$lookupRoot['id']]);
}
// Browser journeys exercise normal shelf-directed saves and the catalogue-only exception.
$db->executeStatement('UPDATE *PREFIX*library_roots SET sync_mode=? WHERE id=?',['export',$lookupRoot['id']]);
echo "lookup_creation_with_retained_history_verified=true\n";
echo json_encode(['passed'=>true,'books'=>50,'createMs'=>$createMs,'jobId'=>$job['id']],JSON_THROW_ON_ERROR)."\n";
