<?php
declare(strict_types=1);
// Real HTTP authorization fixture. Every account and file is generated for this run.
define('OC_CONSOLE',true);require '/var/www/html/lib/base.php';
if(getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1')throw new RuntimeException('Disposable fixture opt-in required');
set_exception_handler(static function(Throwable $e):void{fwrite(STDERR,get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1);});
function service(string $name):object{return \OC::$server->get('OCA\\Library\\Service\\'.$name);}
$users=\OC::$server->get(\OCP\IUserManager::class);$state='/tmp/library-curation-http.json';
if (($argv[1] ?? '') === 'backups') {
    $fixture = json_decode(file_get_contents($state), true, 32, JSON_THROW_ON_ERROR);
    $uid = $fixture['owner'];
    if (!str_starts_with($uid, 'library-http-owner-')) throw new RuntimeException('Invalid fixture owner');
    \OC::$server->get(\OCP\IUserSession::class)->setUser($users->get($uid));
    $folder = \OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->get('HTTP fixture');
    $content = $folder->get('private.epub')->getContent();
    $providerFiles = [];
    foreach (['chromium', 'firefox'] as $browser) {
        $providerFiles[$browser] = $folder->newFile("provider & $browser.epub", $content);
    }
    $emptyFile = $folder->newFile('no original.epub', $content);
    $db = \OC::$server->get(\OCP\IDBConnection::class);
    $rootId = (int)$db->executeQuery('SELECT root_id FROM *PREFIX*library_files WHERE user_id=? AND file_id=?', [$uid, $folder->get('private.epub')->getId()])->fetchOne();
    service('LibraryScanner')->scan($uid, $rootId);
    $itemId = static fn ($file): int => (int)$db->executeQuery(
        'SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND f.file_id=?',
        [$uid, $file->getId()])->fetchOne();
    $emptyBook = $itemId($emptyFile);
    if (!$emptyBook) throw new RuntimeException('Empty backup fixture not scanned');
    $items = service('ItemService');
    $writer = service('WriteBackService');
    foreach ($providerFiles as $browser => $file) {
        $bookId = $itemId($file);
        if (!$bookId) throw new RuntimeException('Provider backup fixture not scanned');
        $book = $items->findItem($uid, $bookId);
        $items->updateItem($uid, $bookId, ['publisher'=>'Fixture provider publisher'], $book['metadataRevision']);
        $receipt = $writer->preview($uid, $bookId, ['publisher']);
        $writer->apply($uid, $receipt['id']);
        $db->executeStatement(
            'INSERT INTO *PREFIX*library_provider_files (id,user_id,item_id,provider,status,reason,wake_at,created_at,payload) VALUES (?,?,?,?,?,?,?,?,?)',
            [$receipt['id'], $uid, $bookId, 'googlebooks', 'written', '', 0, time(), '{}']
        );
        $fixture['providerBackups'][$browser] = ['name'=>$file->getName(), 'bookId'=>$bookId, 'receiptId'=>$receipt['id']];
    }
    $fixture['emptyBookId'] = $emptyBook;
    file_put_contents($state, json_encode($fixture, JSON_THROW_ON_ERROR));
    echo "backups_fixture_ready=true\n";
    exit;
}
if(($argv[1] ?? '')==='complex'){
 $fixture=json_decode(file_get_contents($state),true,32,JSON_THROW_ON_ERROR);$uid=$fixture['owner'];if(!str_starts_with($uid,'library-http-owner-'))throw new RuntimeException('Invalid fixture owner');\OC::$server->get(\OCP\IUserSession::class)->setUser($users->get($uid));\OC::$server->get(\OCP\IConfig::class)->setUserValue($uid,'core','lang','en');
 $folder=\OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->get('HTTP fixture');$tmp=tempnam('/tmp','library-complex-');
 try{file_put_contents($tmp,$folder->get('private.epub')->getContent());$zip=new ZipArchive();if($zip->open($tmp)!==true)throw new RuntimeException('Fixture ZIP unavailable');$xml=$zip->getFromName('content.opf');$zip->addFromString('content.opf',str_replace('</metadata>','<dc:title>Second synthetic title</dc:title></metadata>',$xml));$zip->close();$file=$folder->newFile('complex-'.str_repeat('longfilename',12).'-'.bin2hex(random_bytes(4)).'.epub',file_get_contents($tmp));}finally{unlink($tmp);}
 $db=\OC::$server->get(\OCP\IDBConnection::class);$rootId=(int)$db->executeQuery('SELECT f.root_id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND i.id=?',[$uid,$fixture['bookId']])->fetchOne();service('LibraryScanner')->scan($uid,$rootId);$bookId=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND f.file_id=?',[$uid,$file->getId()])->fetchOne();if(!$bookId)throw new RuntimeException('Complex fixture not scanned');foreach(['AuthorStorageService','SeriesStorageService'] as $storage)service($storage)->advance($uid,500,30);
 $items=service('ItemService');$book=$items->findItem($uid,$bookId);$items->updateItem($uid,$bookId,['publisher'=>'Reviewed fixture publisher'],$book['metadataRevision']);$fixture['complexBookId']=$bookId;$fixture['complexHash']=hash('sha256',$file->getContent());file_put_contents($state,json_encode($fixture,JSON_THROW_ON_ERROR));echo "complex_fixture_ready=true\n";exit;
}
if(($argv[1] ?? '')==='text'){
 $fixture=json_decode(file_get_contents($state),true,32,JSON_THROW_ON_ERROR);$uid=$fixture['owner'];if(!str_starts_with($uid,'library-http-owner-'))throw new RuntimeException('Invalid fixture owner');\OC::$server->get(\OCP\IUserSession::class)->setUser($users->get($uid));\OC::$server->get(\OCP\IConfig::class)->setUserValue($uid,'core','lang','en');
 $items=service('ItemService');$book=$items->findItem($uid,$fixture['bookId']);$title='![Cover](https://example.invalid/image.png) <img src="https://example.invalid/track"> [Title] **bold**';
 try{$items->updateItem($uid,$fixture['bookId'],['title'=>$title],$book['metadataRevision']);$notes=service('BookNotesService')->create($uid,$fixture['bookId']);$note=$notes[count($notes)-1];$file=\OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->getById($note['id'])[0];$fixture['textNoteId']=$note['id'];$fixture['textNoteName']=$note['name'];$fixture['textNoteTitle']=$title;$fixture['textNoteHash']=hash('sha256',$file->getContent());}
 finally{$current=$items->findItem($uid,$fixture['bookId']);$items->updateItem($uid,$fixture['bookId'],['title'=>$book['title']],$current['metadataRevision']);}
 file_put_contents($state,json_encode($fixture,JSON_THROW_ON_ERROR));echo "text_fixture_ready=true\n";exit;
}
if(($argv[1] ?? '')==='german'){
 $fixture=json_decode(file_get_contents($state),true,32,JSON_THROW_ON_ERROR);$uid=$fixture['owner'];if(!str_starts_with($uid,'library-http-owner-'))throw new RuntimeException('Invalid fixture owner');\OC::$server->get(\OCP\IUserSession::class)->setUser($users->get($uid));\OC::$server->get(\OCP\IConfig::class)->setUserValue($uid,'core','lang','de');
 $items=service('ItemService');service('AuthorStorageService')->advance($uid,200,5);service('SeriesStorageService')->advance($uid,200,5);$authors=[];foreach(['Erste','Zweite'] as $prefix)$authors[]=(int)service('AuthorDirectoryService')->create($uid,$prefix.' ausführliche Verfasserbezeichnung für einen Umbruchtest mit Umlauten ÄÖÜ')['id'];
 $seriesName='Eine sehr ausführliche Reihenbezeichnung mit mehreren langen Wörtern';$db=\OC::$server->get(\OCP\IDBConnection::class);$series=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_series WHERE user_id=? AND display_name=? AND merged_into IS NULL ORDER BY id LIMIT 1',[$uid,$seriesName])->fetchOne();if(!$series)$series=service('SeriesStorageService')->create($uid,$seriesName);$genres=[];foreach(['Literarische Abenteuer','Historische Erzählungen'] as $name)$genres[]=(int)service('GenreService')->create($uid,$name)['id'];
 $book=$items->findItem($uid,$fixture['bookId']);$links=service('ChangeHistoryService')->links($book);foreach($links as $key=>$value)$links['before'.ucfirst($key)]=$value;$links['authors']=$authors;$links['series']=$series;$links['part']='12.5';$links['genres']=$genres;
 $items->updateItem($uid,$fixture['bookId'],['title'=>'Eine ausführliche synthetische Buchüberschrift für die Prüfung schmaler Bildschirme und gut lesbarer Bedienelemente','publisher'=>'Ein ausführlicher Verlagsname für den mobilen Umbruchtest','description'=>str_repeat('Dies ist eine synthetische Beschreibung für die Layoutprüfung. ',10)],$book['metadataRevision'],$links);
 $jobs=service('CurationJobService');$job=$jobs->create($uid,[$fixture['bookId']],['field'=>'publisher','value'=>'Ein anderer ausführlicher synthetischer Verlagsname'],bin2hex(random_bytes(16)));for($n=0;$n<100 && $jobs->show($uid,$job['id'])['status']==='preparing';$n++)$jobs->advance();if($jobs->show($uid,$job['id'])['status']!=='review')throw new RuntimeException('German review did not prepare');$fixture['germanJobId']=$job['id'];file_put_contents($state,json_encode($fixture,JSON_THROW_ON_ERROR));echo "german_fixture_ready=true\n";exit;
}
if(($argv[1] ?? '')==='cleanup'){
 $fixture=json_decode(file_get_contents($state),true,32,JSON_THROW_ON_ERROR);
 foreach(['owner','outsider'] as $key){$uid=$fixture[$key];if(!str_starts_with($uid,'library-http-'))throw new RuntimeException('Invalid fixture account');$users->get($uid)?->delete();}unlink($state);exit;
}
$suffix=bin2hex(random_bytes(4));$uid='library-http-owner-'.$suffix;$outsider='library-http-outsider-'.$suffix;$password='Disposable-http-2026';
$owner=$users->createUser($uid,$password);$users->createUser($outsider,$password);\OC::$server->get(\OCP\IUserSession::class)->setUser($owner);
$folder=\OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->newFolder('HTTP fixture');$tmp=tempnam('/tmp','library-http-');$zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);
$zip->addFromString('mimetype','application/epub+zip');$zip->setCompressionName('mimetype',ZipArchive::CM_STORE);$zip->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
$zip->addFromString('content.opf','<package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uid"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="uid">urn:fixture:http</dc:identifier><dc:title>Private HTTP fixture title</dc:title><dc:language>en</dc:language></metadata><manifest><item id="body" href="chapter.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="body"/></spine></package>');$zip->addFromString('chapter.xhtml','<html xmlns="http://www.w3.org/1999/xhtml"><body><p>Private synthetic text.</p></body></html>');$zip->close();$file=$folder->newFile('private.epub',file_get_contents($tmp));unlink($tmp);
$root=service('RootService')->saveRoot($uid,'/HTTP fixture','Private HTTP shelf',true);service('LibraryScanner')->scan($uid,$root['id']);$db=\OC::$server->get(\OCP\IDBConnection::class);$bookId=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne();
foreach(['AuthorStorageService','SeriesStorageService'] as $storage)service($storage)->advance($uid,500,30);
$items=service('ItemService');$book=$items->findItem($uid,$bookId);$items->updateItem($uid,$bookId,['publisher'=>'Private HTTP publisher'],$book['metadataRevision']);$event=service('ChangeHistoryService')->page($uid,$bookId)['rows'][0];$notes=service('BookNotesService')->create($uid,$bookId);$list=service('PersonalListService')->create($uid,'Private HTTP list','');
$inbox=service('CurationInboxService')->page($uid,0,'all')['rows'][0];$job=service('CurationJobService')->create($uid,[$bookId],['field'=>'publisher','value'=>'Should remain unapproved'],bin2hex(random_bytes(16)));$archives=service('CurationPortabilityService');$export=$archives->create($uid,'export');
for($n=0;$n<100 && $archives->show($uid,$export['id'])['status']!=='complete';$n++)$archives->advance();if($archives->show($uid,$export['id'])['status']!=='complete')throw new RuntimeException('Export did not complete');
$restore=$archives->create($uid,'restore');$backup=service('WriteBackService')->preview($uid,$bookId,['publisher']);
$fixture=['owner'=>$uid,'outsider'=>$outsider,'password'=>$password,'bookId'=>$bookId,'eventId'=>$event['id'],'noteId'=>$notes[0]['id'],'listId'=>$list['id'],'revision'=>$inbox['revision'],'jobId'=>$job['id'],'exportId'=>$export['id'],'restoreId'=>$restore['id'],'backupId'=>$backup['id'],'sourceHash'=>hash('sha256',$file->getContent())];file_put_contents($state,json_encode($fixture,JSON_THROW_ON_ERROR));echo "http_fixture_ready=true\n";
