<?php
declare(strict_types=1);
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{AuthorDirectoryService,AuthorNameQuality,AuthorStorageService,ItemService};
use OCP\{IDBConnection,Server};

set_exception_handler(static function(Throwable $e): void { fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL); exit(1); });
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable fixture required');
$db = Server::get(IDBConnection::class);
$directory = Server::get(AuthorDirectoryService::class);
$queue = Server::get(AuthorNameQuality::class);
$uid = 'library-smoke';
function checkQuality(bool $value,string $message): void { if (!$value) throw new RuntimeException($message); }

$sources = ['display_name'=>'credit','sort_name'=>'file-as'];
foreach ([
    ['Maria Brown',"'Shirley, Granny",['different']],
    ["We meet 'Midnight'","'Midnight', We meet",['quoted']],
    ['The Best of John Brown (1976)','(1976), The Best of John Brown',['title','qualifier']],
    ['A Story (Example)','(Example), A Story',['qualifier']],
    ['Jules Roth (Hg.)','(Hg.), Jules Roth',['qualifier']],
    ['Zoë Adams','Adams, Zoe',[]],
    ['L. Adams','Adams, Louise',[]],
    ['小林 健','Kobayashi, Ken',[]],
    ['Pat O’Keefe','O’Keefe, Pat',[]],
] as [$display,$sort,$expected]) checkQuality(AuthorNameQuality::reasons($display,$sort,$sources)===$expected,$display);
checkQuality(!AuthorNameQuality::reasons('Maria Brown','Other, Person',['sort_name'=>'manual']), 'curated sort name');

$db->beginTransaction();
try {
    $bookId = (int)$db->executeQuery('SELECT MIN(id) FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne();
    checkQuality($bookId>0,'book fixture');
    Server::get(ItemService::class)->updateItem($uid,$bookId,['authors'=>['Quality Reader 00'],'creators'=>'Quality Reader 00']);
    Server::get(AuthorStorageService::class)->synchronize($uid,$bookId);
    for ($i=0;$i<28;$i++) {
        $display=sprintf('Quality Reader %02d',$i);
        $id=(int)$db->executeQuery('SELECT id FROM *PREFIX*library_authors WHERE user_id=? AND display_name=?',[$uid,$display])->fetchOne();
        if (!$id) $id=(int)$directory->create($uid,$display)['id'];
        $db->executeStatement('UPDATE *PREFIX*library_authors SET sort_name=?,field_sources=? WHERE user_id=? AND id=?',['Other, Person',json_encode($sources),$uid,$id]);
    }
    $first=$queue->page($uid,'Quality Reader',0,0);
    $second=$queue->page($uid,'Quality Reader',$first['next'],0);
    checkQuality(count($first['items'])===25 && count($second['items'])===3 && !$second['next'],'bounded pages');
    checkQuality($queue->page($uid,'Quality Reader',0,$second['previous'])['items']===$first['items'],'previous page');
    $item=$first['items'][0];
    checkQuality((int)$item['books'][0]['id']===$bookId && !$second['items'][0]['books'],'book previews and unused author');
    checkQuality(!$queue->page('other-user','',0,0)['items'],'account boundary');
    try { $queue->keep('other-user',$item['id'],$item['token']); throw new RuntimeException('foreign keep'); } catch (OutOfBoundsException) {}
    $queue->keep($uid,$item['id'],$item['token']);
    checkQuality(!$queue->page($uid,$item['display'],0,0)['items'],'exception respected');
    $db->executeStatement('UPDATE *PREFIX*library_authors SET sort_name=? WHERE id=?',['Other, Writer',$item['id']]);
    checkQuality(count($queue->page($uid,$item['display'],0,0)['items'])===1,'changed evidence reopens');
    try { $queue->keep($uid,$item['id'],$item['token']); throw new RuntimeException('stale keep'); } catch (DomainException) {}
    $db->executeStatement('UPDATE *PREFIX*library_authors SET merged_into=? WHERE id=?',[$first['items'][1]['id'],$item['id']]);
    checkQuality(!$queue->page($uid,$item['display'],0,0)['items'],'merged author excluded');
    $db->rollBack();
    echo 'Passed author findings, Unicode, pagination, book previews, isolation, decisions and stale evidence.',PHP_EOL;
} catch (Throwable $e) { $db->rollBack(); throw $e; }
