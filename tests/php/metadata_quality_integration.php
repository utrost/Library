<?php
declare(strict_types=1);
// Eight indexed Fixture N comics in an isolated Nextcloud. All catalogue edits roll back.
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
use OCA\Library\Service\{MetadataQuality,QualitySeriesCandidates,ItemService,ScannerQualityFinding};
use OCP\{IDBConnection,Server,IUserSession,IUserManager};

try {
    if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('Disposable fixture required');
    $uid='library-smoke';
    Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
    $db=Server::get(IDBConnection::class);
    $quality=Server::get(MetadataQuality::class);
    $books=Server::get(ItemService::class);
    $assertions=0;
    $check=function(bool $v,string $why) use (&$assertions) { if (!$v) throw new RuntimeException($why); $assertions++; };
    $rows=$db->executeQuery("SELECT i.id,f.id AS file_row,f.root_id,f.etag,f.file_id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.cached_path LIKE '%/Fixture %.cbz' ORDER BY i.id",[$uid])->fetchAllAssociative();
    $check(count($rows)===8,'eight fixture books');
    $scope=['root'=>(int)$rows[0]['root_id']];
    $db->beginTransaction();
    $id=(int)$rows[0]['id'];
    $initial=$quality->read($uid,$scope);
    $check($initial['total']===8 && $initial['counts']['subject']===8 && $initial['counts']['author']===8,'distinct publications and overlapping findings');
    $check($initial['counts']['refile']===0,'no invented file moves');
    $check($initial['byShelf'][$scope['root']]===8,'subject gaps by shelf');
    $check($quality->read('quality-outsider',[])['total']===0,'other account sees no findings');
    $check($quality->read($uid,$scope+['formats'=>'cbz','formatMode'=>'none'])['total']===0,'format exclusion');
    $check($quality->read($uid,$scope+['folder'=>'/LibraryLists','type'=>'comic'])['total']===8,'folder and type scope');
    $quality->saveProfile($uid,$scope['root'],MetadataQuality::OPTIONAL,'en; de',1700);
    $check($quality->read($uid,[])['profile']['pins']===[],'preferences per shelf');
    $db->executeStatement('UPDATE *PREFIX*library_items SET language=?,publication_date=? WHERE id=?',['French; English','1650',$id]);
    $db->executeStatement('UPDATE *PREFIX*library_items SET language=?,publication_date=? WHERE id=?',['fr','1700',$rows[1]['id']]);
    foreach ([$rows[2],$rows[3],$rows[4],$rows[5]] as $pdf) $db->executeStatement('UPDATE *PREFIX*library_files SET extension=? WHERE id=?',['pdf',$pdf['file_row']]);
    foreach ([[$rows[2],'needs_ocr',false],[$rows[3],'looks_usable',false],[$rows[4],'needs_ocr',true]] as [$file,$status,$stale]) {
        $db->executeStatement('INSERT INTO *PREFIX*library_ocr_state (user_id,item_id,file_id,etag,quality,manual,evidence) VALUES (?,?,?,?,?,?,?)',
            [$uid,$file['id'],$file['file_id'],$stale ? 'stale' : $file['etag'],$status,0,'{}']);
    }
    $overview=$quality->read($uid,$scope);
    $check($overview['counts']['language']===6 && $overview['counts']['outside']===1,'missing language versus any preferred language');
    $check($overview['counts']['early']===1 && $overview['counts']['date']===6,'strict year cutoff and empty dates');
    $check($overview['counts']['ocr']===1 && $overview['counts']['unassessed']===2 && $overview['assessed']===2 && $overview['pdfs']===4,'PDF-only current assessment denominator');
    foreach ($overview['counts'] as $key=>$count) {
        $check(count($quality->read($uid,$scope,$key)['items'])===$count,"count equals worklist for $key");
    }
    $series=$quality->read($uid,$scope,'series')['items'];
    $check(count($series)===8 && count(array_unique(array_column(array_column($series,'series'),'group')))===1,'numbered siblings grouped');
    $check(QualitySeriesCandidates::parse('1984')===null && QualitySeriesCandidates::parse('Catch-22')['explicit']===false,'bare titles cannot flag a standalone book');
    $check(QualitySeriesCandidates::parse('Example Vol. 02')['explicit'] && QualitySeriesCandidates::parse('Example #3')['number']==='3','explicit issue or volume');
    $early=$quality->read($uid,$scope,'early')['items'][0];
    $quality->keep($uid,$scope,'early',$id,$early['evidence']);
    $check($quality->read($uid,$scope)['counts']['early']===0,'keep removes matching evidence');
    $db->executeStatement('UPDATE *PREFIX*library_items SET publication_date=? WHERE id=?',['1620',$id]);
    $check($quality->read($uid,$scope)['counts']['early']===1,'changed evidence reopens finding');
    try { $quality->keep($uid,$scope,'early',$id,$early['evidence']); throw new RuntimeException('stale keep accepted'); }
    catch (DomainException) { $assertions++; }
    // Normal metadata save, direct drilling into the persisted filing offer and current-path verification.
    $db->executeStatement('UPDATE *PREFIX*library_items SET creators=?,authors_json=?,author_sync_status=1 WHERE id=?',['Fixture Author','["Fixture Author"]',$id]);
    Server::get(\OCA\Library\Service\AuthorStorageService::class)->synchronize($uid,$id);
    $books->updateItem($uid,$id,['title'=>'New fixture title','subjects'=>['Fiction']]);
    $changed=$quality->read($uid,$scope);
    $check($changed['counts']['subject']===7,'corrected subject leaves its queue');
    $check($changed['counts']['refile']===1,'title edit offers a distinct new path');
    $move=$quality->read($uid,$scope,'refile')['items'][0];
    $check($move['path']!==$move['target'] && $move['offer']['item']===$id,'current and proposed path and scoped approval');
    $books->updateItem($uid,$id,['authors'=>['Ada Example'],'creators'=>'Ada Example']);
    $renamed=$quality->read($uid,$scope,'refile')['items'][0];
    $check($renamed['target']!==$move['target'] && $renamed['path']===$move['path'],'replacing the author recalculates the destination without moving the file');
    $move=$renamed;
    $db->executeStatement('UPDATE *PREFIX*library_files SET cached_path=? WHERE id=?',[$move['target'],$rows[0]['file_row']]);
    $check($quality->read($uid,$scope)['counts']['refile']===0,'file at destination leaves queue');
    $check(ScannerQualityFinding::matches(['user_edited'=>true,'title'=>'A','field_values'=>'{"title":"B"}']),'scanner conflict recognized');
    $check(!ScannerQualityFinding::matches(['user_edited'=>true,'title'=>'B','field_values'=>'{"title":"B"}']),'matching source excluded');
    $db->rollBack();
    echo json_encode(['assertions'=>$assertions,'engine'=>$db->getDatabaseProvider()]),PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL.$e->getTraceAsString().PHP_EOL); exit(1); }
