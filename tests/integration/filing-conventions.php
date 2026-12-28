<?php
declare(strict_types=1);
use OCP\{Server,IDBConnection,IUserManager,IUserSession};
use OCP\Files\IRootFolder;
use OCA\Library\Service\{ManagedShelfSync,ManagedShelfEvents,ItemService,RootService,LibraryScanner};
use OCA\Library\Metadata\PublicationMetadataService;
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('Disposable instance required');
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e."\n");exit(1);});
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
function epub(string $title,string $pub=''): string {
    $opf='<package version="2.0" xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>'.$title.'</dc:title><dc:language>en</dc:language>'.($pub===''?'':'<dc:publisher>'.$pub.'</dc:publisher>').'<dc:subject>One</dc:subject><meta name="fixture:opaque" content="preserve"/></metadata><manifest/><spine/></package>';
    $tmp=tempnam(sys_get_temp_dir(),'shelf'); $z=new ZipArchive(); $z->open($tmp,ZipArchive::OVERWRITE);
    $z->addFromString('mimetype','application/epub+zip');
    $z->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf"/></rootfiles></container>');
    $z->addFromString('package.opf',$opf);$z->close();$bytes=file_get_contents($tmp);unlink($tmp);return $bytes;
}

use OCA\Library\Service\{FilingConvention,FilingConventions,FilingJobs,FilingTransfer,ConventionRollout};
function rejects(callable $fn,string $label): void {
    try { $fn(); } catch (DomainException|InvalidArgumentException $expected) { check(true,$label); return; }
    throw new RuntimeException($label);
}
if (in_array($argv[1] ?? '',['upgrade-seed','upgrade-check'],true)) {
    $db=Server::get(IDBConnection::class);
    $uid='filing-upgrade-test';
    $users=Server::get(IUserManager::class);
    if ($argv[1]==='upgrade-seed') {
        $user=$users->createUser($uid,bin2hex(random_bytes(20)));
        Server::get(IUserSession::class)->setUser($user);
        $home=Server::get(IRootFolder::class)->getUserFolder($uid);
        $folder=$home->newFolder('Upgrade');
        $folder->newFile('first.epub',epub('First'));
        $id=Server::get(RootService::class)->saveRoot($uid,'/Upgrade')['id'];
        Server::get(LibraryScanner::class)->scan($uid,$id);
        Server::get(ManagedShelfSync::class)->configure($uid,$id,'import','current-shelf');
    }
    Server::get(IUserSession::class)->setUser($users->get($uid));
    $home=Server::get(IRootFolder::class)->getUserFolder($uid);
    $book=$home->get('Upgrade/first.epub');
    $state=$db->executeQuery('SELECT r.id AS shelf,i.id AS book,r.sync_mode,r.sync_layout,f.cached_path,f.file_id FROM *PREFIX*library_roots r JOIN *PREFIX*library_files f ON r.id=f.root_id JOIN *PREFIX*library_items i ON i.library_file_id=f.id WHERE r.user_id=?',[$uid])->fetchAssociative();
    $state['bytes']=hash('sha256',$book->getContent());
    $snapshot=sys_get_temp_dir().'/convention-upgrade.json';
    if ($argv[1]==='upgrade-seed') file_put_contents($snapshot,json_encode($state,JSON_THROW_ON_ERROR));
    else {
        check($state===json_decode(file_get_contents($snapshot),true),'upgrade preserves managed policy, shelf, item, path, file ID and bytes');
        check(Server::get(FilingConventions::class)->effective($uid,(int)$state['shelf'])===null,'existing managed policy starts unassigned');
        $connection=$db->getInner();
        $migration=new \OCA\Library\Migration\Version000603Date20261220120000();
        $schema=new \OC\DB\SchemaWrapper($connection);
        $before=$connection->migrateToSchema($schema->getWrappedSchema(),true);
        $result=$migration->changeSchema(new \OC\Migration\SimpleOutput(Server::get(\Psr\Log\LoggerInterface::class),'library'),fn()=>$schema,[]);
        check($before===$connection->migrateToSchema($result->getWrappedSchema(),true),'migration rerun adds no schema changes');

    }
    exit;
}
$rules=Server::get(FilingConventions::class);
$render=Server::get(FilingConvention::class);
$sync=Server::get(ManagedShelfSync::class);
$roots=Server::get(RootService::class);
$db=Server::get(IDBConnection::class);
$items=Server::get(ItemService::class);
$jobs=Server::get(FilingJobs::class);
$transfer=Server::get(FilingTransfer::class);
$scan=Server::get(LibraryScanner::class);
if (($argv[1] ?? '') === 'seed-existing') {
    // Use a disposable installation before its first starter-rule setup.
    $name = 'Author initial - Author and title';
    $custom = ['folder'=>'Custom', 'filename'=>'%title%'];
    $id = $rules->save(0, 0, $name, $custom);
    $step = Server::get(\OCA\Library\Migration\SeedFilingConventions::class);
    $output = new \OC\Migration\SimpleOutput(Server::get(\Psr\Log\LoggerInterface::class), 'library');
    $step->run($output);
    $inventory = array_column($rules->inventory()['rules'], null, 'name');
    check(count($inventory) === 3 && (int)$inventory[$name]['id'] === $id && $inventory[$name]['definition']['folder'] === 'Custom', 'existing same-name convention preserved');
    $series = $inventory['Author folders - Series and volume'];
    $rules->remove((int)$series['id'], (int)$series['revision']);
    $step->run($output);
    check(count($rules->assignmentOptions()) === 2, 'repeat setup respects a removed sample');
    exit;
}
if (($argv[1] ?? '') === 'samples') {
    $samples = array_column($rules->inventory()['rules'], 'definition', 'name');
    $rule = $samples['Author initial - Author and title'];
    $apply = static fn(array $definition, array $book, string $source) =>
        $render->render($definition, $render->values($book, $definition), $source);
    foreach (['epub', 'pdf'] as $ext) {
        check($apply($rule, ['authors'=>['Frank Herbert'], 'title'=>'Dune', 'publicationDate'=>'1965'], 'source.'.$ext)
            === ['folders'=>['H'], 'name'=>'Frank Herbert - Dune (1965).'.$ext], 'natural author name and source extension '.$ext);
    }
    check($apply($rule, ['authors'=>['Herbert, Frank'], 'title'=>'Dune'], 'scan.PDF')
        === ['folders'=>['H'], 'name'=>'Frank Herbert - Dune.PDF'], 'inverted name, absent year and original extension case');
    $book = ['canonicalAuthors'=>[['name'=>'U. Le Guin', 'givenName'=>'Ursula K.', 'familyName'=>'Le Guin']],
        'title'=>'A Wizard of Earthsea'];
    check($apply($rule, $book, 'book.epub') === ['folders'=>['L'], 'name'=>'Ursula K. Le Guin - A Wizard of Earthsea.epub'], 'structured compound surname');
    check($apply($samples['Author folders - Series and volume'], ['authors'=>['Plato'], 'title'=>'Republic'], 'book.pdf')
        === ['folders'=>['Plato'], 'name'=>'Republic.pdf'], 'series sample also handles standalone books');
    check($apply($samples['Language and Dewey - Title'], ['language'=>'en', 'classifications'=>['DDC: 912'], 'title'=>'Atlas'], 'book.pdf')
        === ['folders'=>['en', '912'], 'name'=>'Atlas.pdf'], 'language and Dewey sample');
    rejects(fn() => $apply($rule, ['title'=>'Dune'], 'source.pdf'), 'missing author holds the book');
    exit;
}
if (($argv[1] ?? '')==='scale') {
    $count=1024;
    $uid='filing-scale-'.bin2hex(random_bytes(5));
    $user=Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(18)));
    Server::get(IUserSession::class)->setUser($user);
    $shelf=Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Books');
    $root=$roots->saveRoot($uid,'/Books')['id'];
    $files=[];
    for ($i=0;$i<$count;$i++) {
        $title='Fixture '.$i;
        $name=$i<32 ? "original-$i.epub" : "$title.epub";
        $files[$title]=$shelf->newFile($name,epub($title))->getId();
    }
    $scan->scan($uid,$root);
    $ids=$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? ORDER BY id',[$uid])->fetchFirstColumn();
    check(count($ids)===$count,'populated physical shelf');
    $convention=$rules->save(0,0,$uid,['filename'=>'%title%']);
    $rules->assign($root,0,$convention,1);
    $generation=(int)$rules->effective($uid,$root)['filing_generation'];
    foreach ([32,0] as $expected) {
        $start=hrtime(true);
        $sync->applyConvention($uid,$root,bin2hex(random_bytes(16)),$generation);
        $ack=hrtime(true);
        $passes=0;
        do {
            Server::get(ConventionRollout::class)->discover();
            $passes++;
            $rows=$db->executeQuery("SELECT item_id FROM *PREFIX*library_shelf_sync WHERE root_id=? AND filing_state='pending' ORDER BY item_id",[$root])->fetchFirstColumn();
            check(count($rows)<=64,'bounded page '.$passes);
            foreach ($rows as $id) $sync->process($uid,(int)$id);
            $jobs->background();
            foreach ($rows as $id) {
                if ($db->executeQuery("SELECT filing_state FROM *PREFIX*library_shelf_sync WHERE item_id=?",[$id])->fetchOne()==='pending') $sync->process($uid,(int)$id);
            }
            $status=$sync->status($uid,$root);
        } while (!$status['filingBatch']['discovered']);
        $counts=$status['filingCounts'];
        check((int)($counts['moved'] ?? 0)===$expected && (int)($counts['already'] ?? 0)===$count-$expected,'rollout totals '.json_encode($counts));
        foreach ($files as $title=>$id) if ($shelf->get($title.'.epub')->getId()!==$id) throw new RuntimeException('Unexpected file identity');
        printf("scale_books=%d pages=%d ack_ms=%.2f worker_s=%.2f moved=%d already=%d\n",$count,$passes,($ack-$start)/1e6,(hrtime(true)-$ack)/1e9,$expected,$count-$expected);
    }
    exit;
}
if (($argv[1] ?? '')==='browser') {
    $uid=getenv('LIBRARY_FIXTURE_USER');
    $user=Server::get(IUserManager::class)->get($uid) ?? throw new RuntimeException('fixture account missing');
    Server::get(IUserSession::class)->setUser($user);
    $home=Server::get(IRootFolder::class)->getUserFolder($uid);
    if ($argv[2]==='create') {
        $path='Convention-'.bin2hex(random_bytes(5));
        $folder=$home->newFolder($path);
        $folder->newFile('source.epub',epub('Book One'));
        $source=$home->newFolder($path.'-incoming');
        $source->newFile('transfer.epub',epub($path.' Transfer'));
        foreach (['A','B','C'] as $label) $source->newFile('item-'.$label.'.epub',epub($path.' Group '.$label));
        $incomingRoot=$roots->saveRoot($uid,'/'.$path.'-incoming')['id'];
        $scan->scan($uid,$incomingRoot);
        $root=$roots->saveRoot($uid,'/'.$path,$path)['id'];
        $scan->scan($uid,$root);
        $id=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.root_id=? AND i.user_id=?',[$root,$uid])->fetchOne();
        $reader='reader-'.bin2hex(random_bytes(5));
        $password=bin2hex(random_bytes(20));
        Server::get(IUserManager::class)->createUser($reader,$password);
        Server::get(IRootFolder::class)->getUserFolder($reader)->newFolder('My shelf');
        $readerRoot=$roots->saveRoot($reader,'/My shelf')['id'];
        echo json_encode(compact('path','root','id','reader','password','readerRoot'));
    } else {
        $root=(int)$argv[3];$id=(int)$argv[4];$r=$roots->findRoot($uid,$root);
        if (!$r || !preg_match('~^/Convention-[a-f0-9]{10}$~D',$r['path'])) throw new RuntimeException('unexpected shelf');
        $item=$items->findItem($uid,$id);
        if (!str_starts_with($item['cachedPath'],$r['path'].'/')) throw new RuntimeException('unexpected book');
        $folder=$home->get(ltrim($r['path'],'/'));
        if ($argv[2]==='block') $folder->newFolder('Sorted')->newFile('Book One.epub','existing destination');
        if ($argv[2]==='unblock') {
            $folder->get('Sorted/Book One.epub')->move($folder->getPath().'/existing.epub');
            echo json_encode($item['cachedPath']);
            exit;
        }
        if ($argv[2]==='edit') $items->updateItem($uid,$id,['title'=>'New title'],$item['metadataRevision']);
        if ($argv[2]==='manual') {
            $home->get(ltrim($item['cachedPath'],'/'))->move($folder->getPath().'/custom.epub');
            $scan->scan($uid,$root);
        }
        Server::get(ConventionRollout::class)->discover();
        $sync->discover($uid,$root);
        $sync->process($uid,$id);
        $jobs->background();
        $sync->process($uid,$id);
        echo json_encode($items->findItem($uid,$id)['cachedPath']);
    }
    exit;
}
$rule=['folder'=>'%author_surname_initial%/%author_sort%/[%series%]', 'filename'=>'[%series_number% - ]%title%[ (%year%)].%extension%'];
$book=['title'=>'North/West','canonicalAuthors'=>[['name'=>'A. van den Berg','sortName'=>'van den Berg, A.','familyName'=>'van den Berg']],'series'=>'Maps','seriesNumber'=>'01','publicationDate'=>'1980'];
$path=fn($r,$b)=>$render->render($render->validate($r),$render->values($b,$render->validate($r)),'book.EPUB');
check($path($rule,$book)===['folders'=>['V','van den Berg, A.','Maps'],'name'=>'01 - North-West (1980).EPUB'],'compound surname, optional volume, year and source extension');
$example=['title'=>'A Wizard of Earthsea','publicationDate'=>'1968','canonicalAuthors'=>[['name'=>'Ursula K. Le Guin','familyName'=>'Le Guin','sortName'=>'Le Guin, Ursula K.']]];
$exampleRule=$render->validate(['folder'=>'%author_surname_initial%/%author_sort%','filename'=>'%title% - %year%.%extension%']);
check($render->render($exampleRule,$render->values($example,$exampleRule),'original.epub')===['folders'=>['L','Le Guin, Ursula K.'],'name'=>'A Wizard of Earthsea - 1968.epub'],'reference fiction convention exactly preserves the stored initials');
unset($book['series'],$book['seriesNumber'],$book['publicationDate']);
foreach ([['Émile','É'],['Plato','P'],['Archive Collective','A']] as [$name,$initial]) {
    check($path(['folder'=>'%author_surname_initial%'],['authors'=>[$name]])['folders']===[$initial],'Unicode and single display credit '.$initial);
}
rejects(fn()=>$path(['filename'=>'[%series%]'],[]),'empty filename held');
check($path(['filename'=>'%title%'],['title'=>'Reference.epub.EPUB'])['name']==='Reference.EPUB','append original extension exactly once');
check($path($rule,$book)['name']==='North-West.EPUB','optional punctuation');
$r=['folder'=>'%subject%/%language%/%dewey%/%lcc%','filename'=>'%publisher%', 'preferences'=>['subject'=>['Maps'],'language'=>['fr']]];
$b=['subjects'=>['History','Maps'],'language'=>'de; fr','classifications'=>['DDC: 912','LCC: G1021'],'publisher'=>'Éditions'];
check($path($r,$b)===['folders'=>['Maps','fr','912','G1021'],'name'=>'Éditions.EPUB'],'preferred subjects, languages and classifications');
rejects(fn()=>$path(['folder'=>'%genre%'],[]),'missing required tag holds book');
check($path(['folder'=>'Shelf/%genre%','missing'=>'skip'],[])['folders']===['Shelf'],'skip missing component');
check($path(['folder'=>'%genre%','missing'=>'fallback','fallback'=>'Other'],[])['folders']===['Other'],'configured fallback');
foreach (['../%title%','/abs','A//B','%unknown%','C:/bad','%extension%','[nested[%title%]]'] as $bad) rejects(fn()=>$render->validate(['folder'=>$bad]),'reject '.$bad);
foreach (['..','CON',str_repeat('界',120)] as $bad) rejects(fn()=>$path(['filename'=>'%title%'],['title'=>$bad]),'invalid rendered filename');
$uid='convention-'.bin2hex(random_bytes(5));
$user=Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(20)));
Server::get(IUserSession::class)->setUser($user);
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$folder=$home->newFolder('Fiction');
$incoming=$home->newFolder('Incoming');
$root=$roots->saveRoot($uid,'/Fiction')['id'];
$in=$roots->saveRoot($uid,'/Incoming')['id'];
$bytes=epub('Book One');$file=$folder->newFile('original.epub',$bytes);$identity=$file->getId();
$scan->scan($uid,$root);
$id=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne();
$cfg=['folder'=>'Sorted/%language%','filename'=>'%title%'];
$cid=$rules->save(0,0,'Fixture '.$uid,$cfg);
$rules->assign($root,0,$cid,1);
rejects(fn()=>$rules->assign($root,0,0,0),'stale assignment');
rejects(fn()=>$rules->remove($cid,1),'assigned convention cannot be deleted');
rejects(fn()=>$rules->save($cid,0,'Stale',$cfg),'stale convention edit');
check($rules->effective('unrelated',$root)===null,'assignment is owner scoped');
$sync->discover($uid,$root);
$sync->process($uid,$id);
check($file->getId()===$identity && $file->getContent()===$bytes && !$folder->nodeExists('Sorted'),'assignment preserves path, bytes and ID');
$token=bin2hex(random_bytes(16));
$generation=(int)$rules->effective($uid,$root)['filing_generation'];
$apply=fn()=>$sync->applyConvention($uid,$root,$token,$generation);
$apply();$apply();
Server::get(ConventionRollout::class)->discover();
$work=function(int $book) use($uid,$jobs,$sync): void {
    $sync->process($uid,$book);
    $jobs->background();
    $sync->process($uid,$book);
};
$sync->process($uid,$id);
$jobs->background();
$stats=fn()=>$sync->status($uid,$root,'all');
check(($stats()['filingCounts']['moved'] ?? 0)===1,'receipt shows move before shelf acknowledgement');
$db->beginTransaction();
try {
    $job=$db->executeQuery('SELECT filing_job FROM *PREFIX*library_shelf_sync WHERE item_id=?',[$id])->fetchOne();
    $db->executeStatement("UPDATE *PREFIX*library_filing_rows SET status='blocked' WHERE job_id=? AND item_id=?",[$job,$id]);
    check(($stats()['filingCounts']['attention'] ?? 0)===1,'blocked receipt is visible immediately');
    $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET filing_job=NULL WHERE item_id=?',[$id]);
    check(($stats()['filingCounts']['pending'] ?? 0)===1,'unlinked historical receipt is ignored');
    $migration=new \OCA\Library\Migration\Version000606Date20261228210000($db);
    $migration->postSchemaChange(new \OC\Migration\SimpleOutput(Server::get(\Psr\Log\LoggerInterface::class),'library'),static fn()=>null,[]);
    check(($stats()['filingCounts']['attention'] ?? 0)===1,'upgrade reconnects outstanding receipt');
} finally { $db->rollBack(); }
$sync->process($uid,$id);
check(($stats()['filingCounts']['moved'] ?? 0)==1,'one move in rollout: '.json_encode($stats()['books']));
$moved=$folder->get('Sorted/en/Book One.epub');
check($moved->getId()===$identity && $moved->getContent()===$bytes,'verified move preserves bytes and file ID');
$sync->applyConvention($uid,$root,bin2hex(random_bytes(16)),$generation);
Server::get(ConventionRollout::class)->discover();$work($id);
check(($stats()['filingCounts']['already'] ?? 0)==1,'repeat skips already-correct file');
$folder2=$incoming->newFile('later.epub',epub('Another Book'));
$scan->scan($uid,$in);
$later=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND id<>?',[$uid,$id])->fetchOne();
$stamp=$transfer->browse($uid,$root,'/Fiction')['convention']['stamp'];
$j=$jobs->preview($uid,fn()=>[$later],$root,'/Fiction','','','',$stamp);
$jobs->background();
check($folder->nodeExists('Sorted/en/Another Book.epub'),'one-action selection move: '.json_encode($jobs->show($uid,$j['id'])['rows']));
$book=$items->findItem($uid,$id);
$items->updateItem($uid,$id,['title'=>'New title'],$book['metadataRevision']);
$work($id);
check($folder->nodeExists('Sorted/en/New title.epub'),'catalogue edit automatically refiles');
$relocated=$folder->get('Sorted/en/New title.epub');
$relocated->move($folder->getPath().'/manual.epub');
$scan->scan($uid,$root);$work($id);
check($folder->nodeExists('manual.epub') && $stats()['books'][0]['custom'],'manual location retained');
$sync->decide($uid,$root,$id,'','layout','');$work($id);
check($folder->nodeExists('Sorted/en/New title.epub'),'use shelf layout restores path');

$folder->newFile('arrival.epub',epub('Arrival'));
$scan->scan($uid,$root);
$new=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?',[$uid,'Arrival'])->fetchOne();
$sync->discover($uid,$root);$work($new);
check($folder->nodeExists('Sorted/en/Arrival.epub'),'new arrivals use the active rule');
$folder->get('Sorted/en/Arrival.epub')->putContent(epub('Externally corrected'));
$scan->scan($uid,$root);$work($new);
check($folder->nodeExists('Sorted/en/Externally corrected.epub'),'external metadata edit refiles');

$incoming->newFile('stale.epub',epub('Queued'));
$scan->scan($uid,$in);
$stale=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?',[$uid,'Queued'])->fetchOne();
$j=$jobs->preview($uid,fn()=>[$stale],$root,'/Fiction','','','',$stamp);
$jobs->control($uid,$j['id'],'advance',0,1);
$rules->save($cid,1,'Changed '.$uid,['folder'=>'New/%language%','filename'=>'%title%']);
$jobs->background();
check($incoming->nodeExists('stale.epub') && !$folder->nodeExists('New') && !$folder->nodeExists('Sorted/en/Queued.epub'),'superseded queued move leaves source intact');
rejects(fn()=>$sync->applyConvention($uid,$root,bin2hex(random_bytes(16)),$generation),'reject superseded rollout');
$folder->newFolder('New');
$nested=$roots->saveRoot($uid,'/Fiction/New')['id'];
$preview=$transfer->inlinePreview($uid,$new,[],true,'convention');
check($preview['state']==='blocked' && str_contains($preview['reason'],'nested'),'nested enabled shelf governs its files');
$rules->assign($root,$generation+1,0,0);
$rules->remove($cid,2);
check($rules->effective($uid,$root)===null,'unassign restores original policy');

$two=$home->newFolder('TwoWay');
$twoFile=$two->newFile('source.epub',epub('Source title','Old Press'));
$twoRoot=$roots->saveRoot($uid,'/TwoWay')['id'];
$scan->scan($uid,$twoRoot);
$twoId=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND title=?',[$uid,'Source title'])->fetchOne();
$twoRule=$rules->save(0,0,'Publisher fixture '.$uid,['folder'=>'%publisher%','filename'=>'%title%']);
$rules->assign($twoRoot,0,$twoRule,1);
$sync->configure($uid,$twoRoot,'two-way','keep');
$sync->discover($uid,$twoRoot);$work($twoId);
$items->updateItem($uid,$twoId,['publisher'=>'New Press'],$items->findItem($uid,$twoId)['metadataRevision']);
$sync->process($uid,$twoId);
check(Server::get(PublicationMetadataService::class)->extract($twoFile)['publisher']==='New Press','two-way metadata verified before filing worker');
$jobs->background();$sync->process($uid,$twoId);
check($two->get('New Press/Source title.epub')->getId()===$twoFile->getId(),'managed write and filing share the same book');

// Index source books first so that their existing file rows predate the destination assignment.
$sourceShelf=$home->newFolder('TransferSource');
$targetShelf=$home->newFolder('TransferTarget');
$sourceRoot=$roots->saveRoot($uid,'/TransferSource')['id'];
$targetRoot=$roots->saveRoot($uid,'/TransferTarget')['id'];
$transfers=[];
foreach (['Standard'=>'North Press','Companion'=>'South Press','Third'=>'North Press','From Files'=>'West Press','Reviewed'=>'East Press'] as $title=>$publisher) {
    $transfers[$title]=$sourceShelf->newFile('in-'.count($transfers).'.epub',epub($title,$publisher));
}
$scan->scan($uid,$sourceRoot);
$ids=[];
foreach ($transfers as $title=>$node) {
    $ids[$title]=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?',[$uid,$node->getId()])->fetchOne();
}
// Exercise both indexed queues with real shelf policies and catalogue identities.
$db->beginTransaction();
try {
    $sync->configure($uid,$sourceRoot,'import','keep');
    $sync->discover($uid,$sourceRoot);
    $queue=new \OCA\Library\Service\ShelfWorkQueue($db);
    $now=time();
    $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET due_at=?',[$now+3600]);
    $due=fn()=>array_map('intval',array_column($queue->due(4,$now),'item_id'));
    $testIds=array_values($ids);
    sort($testIds);
    foreach ($testIds as $bookId) $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET due_at=0 WHERE item_id=?',[$bookId]);
    check($due()===array_slice($testIds,0,4),'immediate queue borrows all empty follow-up slots');
    foreach ($testIds as $i=>$bookId) $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET due_at=? WHERE item_id=?',[$now-$i-1,$bookId]);
    check($due()===array_slice(array_reverse($testIds),0,4),'follow-ups borrow spare slots in oldest due order');
    foreach (array_slice($testIds,0,3) as $bookId) $db->executeStatement('UPDATE *PREFIX*library_shelf_sync SET due_at=0 WHERE item_id=?',[$bookId]);
    check($due()===[$testIds[4],$testIds[3],$testIds[0],$testIds[1]],'old follow-ups and new checks share a bounded batch');
} finally { $db->rollBack(); }
$sourceRule=$rules->save(0,0,'Source '.$uid,['folder'=>'SourceOnly','filename'=>'Original - %title%']);
$rules->assign($sourceRoot,0,$sourceRule,1);
$targetShelf->newFile('pre-existing.epub',epub('Resident','West Press'));
$scan->scan($uid,$targetRoot);
$ruleId=$rules->save(0,0,'Destination '.$uid,['folder'=>'%publisher%','filename'=>'%title%']);
$rules->assign($targetRoot,0,$ruleId,1);
$revision=$transfer->browse($uid,$targetRoot,'/TransferTarget')['convention']['stamp'];
$direct=$jobs->preview($uid,fn()=>[$ids['Standard'],$ids['Companion'],$ids['Third']],$targetRoot,'/TransferTarget','','','',$revision);
$jobs->background();
check(($jobs->show($uid,$direct['id'])['counts']['moved'] ?? 0)===3,'one selected batch files each book using its own metadata');
foreach (['Standard'=>'North Press','Companion'=>'South Press','Third'=>'North Press'] as $title=>$publisher) {
    check($targetShelf->get("$publisher/$title.epub")->getId()===$transfers[$title]->getId(),'destination rule preserves file identity for '.$title);
}
// A client that requests the older author-folder preview must still respect the assigned destination.
$review=$jobs->preview($uid,fn()=>[$ids['Reviewed']],$targetRoot,'/TransferTarget','','initial','author-title-year');
$review=$jobs->control($uid,$review['id'],'advance',0,1);
check(($review['counts']['ready'] ?? 0)===1,'reviewed move has a destination');
$jobs->control($uid,$review['id'],'confirm',0,1);
$jobs->background();
check($targetShelf->get('East Press/Reviewed.epub')->getId()===$transfers['Reviewed']->getId(),'reviewed move uses assigned rule instead of the legacy author layout');
$external=$transfers['From Files'];
$externalId=$external->getId();
$external->move($targetShelf->getPath().'/unfiled.epub');
$scan->scan($uid,$targetRoot);
$sync->discover($uid,$targetRoot);
$work($ids['From Files']);
check($targetShelf->nodeExists('West Press/From Files.epub'),'previously indexed book moved in Files uses the destination convention');
check($targetShelf->get('West Press/From Files.epub')->getId()===$externalId && $items->findItem($uid,$ids['From Files'])['cachedPath']==='/TransferTarget/West Press/From Files.epub','Files transfer preserves original book and file IDs');
check($targetShelf->nodeExists('pre-existing.epub'),'destination residents stay in place');

$rules->save($ruleId,1,'Filename only '.$uid,['filename'=>'%title% - %publisher%']);
$pending=$jobs->preview($uid,fn()=>[$ids['Standard'],$ids['Third']],$targetRoot,'/TransferTarget','Chosen');
$jobs->control($uid,$pending['id'],'advance',0,1);
$jobs->control($uid,$pending['id'],'confirm',0,1);
$jobs->background();
foreach (['Standard','Third'] as $title) {
    check($targetShelf->get("Chosen/$title - North Press.epub")->getId()===$transfers[$title]->getId(),'filename-only rule shares the chosen new directory for '.$title);
}
