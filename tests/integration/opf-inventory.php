<?php
declare(strict_types=1);

use OCA\Library\Command\InventoryOpfs;
use OCA\Library\Service\RootService;
use OCP\{IUserManager,Server};
use OCP\Files\IRootFolder;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); });
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') throw new RuntimeException('Disposable instance required');
$uid='opf-inventory-'.bin2hex(random_bytes(6));
Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(16)));
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$folder=$home->newFolder('Books');
$sub=$folder->newFolder('nested');
$sub->newFile('metadata.opf','nested original');
$sub->newFile('one.cbz','comic');
$sub->newFile('two.cbr','comic');
$standalone=$folder->newFile('unrelated.opf','standalone original');
$folder->newFile('paired.opf','paired original');
$folder->newFile('paired.epub','publication');
$roots=Server::get(RootService::class);
$id=$roots->saveRoot($uid,'/Books')['id'];
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$id]);
$nested=$roots->saveRoot($uid,'/Books/nested')['id'];
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$nested]);
$command=Server::get(InventoryOpfs::class);
function inventory(array $args): array {
    global $command,$uid;
    $output=new BufferedOutput();
    $exit=$command->run(new ArrayInput(['owner'=>$uid]+$args),$output);
    $lines=array_map(static fn(string $line):array=>json_decode($line,true,32,JSON_THROW_ON_ERROR),explode("\n",trim($output->fetch())));
    return [$exit,array_column($lines,null,'path'),count($lines)];
}
[$exit,$rows,$count]=inventory([]);
if ($exit!==0 || $count!==3 || $rows['/Books/unrelated.opf']['kind']!=='standalone'
    || $rows['/Books/paired.opf']['candidates']!==['paired.epub'] || $rows['/Books/paired.opf']['kind']!=='paired'
    || $rows['/Books/nested/metadata.opf']['kind']!=='shared' || $rows['/Books/nested/metadata.opf']['root']!==$nested
    || $rows['/Books/unrelated.opf']['fileId']!==$standalone->getId()) throw new RuntimeException('Wrong inventory or nested shelf scope');
[$exit,$rows,$count]=inventory(['--root'=>(string)$id]);
if ($exit!==0 || $count!==2 || isset($rows['/Books/nested/metadata.opf'])) throw new RuntimeException('Nested shelf leaked into parent');
$storage=$folder->getStorage();
$path=rtrim($folder->getInternalPath(),'/').'/unrelated.pdf';
$storage->file_put_contents($path,'unindexed publication');
[$exit,$rows]=inventory(['--root'=>(string)$id]);
if (!isset($rows['/Books/unrelated.opf']) || $rows['/Books/unrelated.opf']['kind']==='standalone'
    || ($exit===0 && $rows['/Books/unrelated.opf']['kind']!=='paired')) throw new RuntimeException('Unindexed sibling was treated as absent');
if ($standalone->getContent()!=='standalone original' || $sub->get('metadata.opf')->getContent()!=='nested original') throw new RuntimeException('Inventory changed a source');
echo "PASS standalone, paired, shared, nested scope, unindexed book and original bytes\n";

if (($argv[1] ?? '')==='retire') {
    Server::get(\OCP\IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
    $clean=$home->newFolder('Retire');
    $rid=$roots->saveRoot($uid,'/Retire')['id'];
    // Exercise an existing shelf created before embedded destinations became the default.
    \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$rid]);
    $xml='<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Standalone</dc:title></metadata></package>';
    $old=$clean->newFile('former.opf',$xml);
    $cover=$clean->newFile('cover.jpg','keep');
    $scan=Server::get(\OCA\Library\Service\LibraryScanner::class);
    $scan->scan($uid,$rid);
    $db=Server::get(\OCP\IDBConnection::class);
    $catalogue=fn()=>$db->executeQuery('SELECT f.id FROM *PREFIX*library_files f WHERE f.user_id=? AND f.file_id=?',[$uid,$old->getId()])->fetchOne();
    if (!$catalogue()) throw new RuntimeException('fixture had no legacy OPF record');
    $path='/Retire/former.opf';
    $snapshot=fn()=>inventory(['--root'=>(string)$rid,'--freeze-standalone'=>true])[1][$path];
    $receipt=$snapshot();$original=$receipt['token'];
    $retire=Server::get(\OCA\Library\Service\StandaloneOpfRetirement::class);
    $apply=fn(string $token)=>$retire->apply($uid,$rid,$path,$token);
    $denied=static function(callable $run,string $expected) {
        try {$run();} catch (DomainException $error) {if ($error->getMessage()===$expected) return;throw $error;}
        throw new RuntimeException("Expected $expected");
    };
    $denied(fn()=>$apply($original),'embedded_shelf_required');
    Server::get(\OCA\Library\Service\ManagedShelfSync::class)->configure($uid,$rid,'catalogue','keep');
    $old->putContent($xml.' ');
    $denied(fn()=>$apply($original),'source_changed');
    $token=$snapshot()['token'];
    $unindexed=rtrim($clean->getInternalPath(),'/').'/former.cbz';
    $clean->getStorage()->file_put_contents($unindexed,'pending discovery');
    $denied(fn()=>$apply($token),'opf_has_publication');
    $clean->getStorage()->unlink($unindexed);
    if ($clean->nodeExists('former.cbz')) throw new RuntimeException('fixture retained a sibling in Files');
    $zip=$clean->newFile('mislabeled.opf',"PK\x03\x04book bytes");
    [$exit,$check]=inventory(['--root'=>(string)$rid,'--freeze-standalone'=>true]);
    if ($exit!==1 || ($check['/Retire/mislabeled.opf']['reason'] ?? '')!=='unrecognized_opf' || isset($check['/Retire/mislabeled.opf']['token'])) throw new RuntimeException('An archive disguised as OPF received a token');
    $result=$apply($token);
    if ($result['status']!=='retired' || $clean->nodeExists('former.opf') || $catalogue() || $cover->getContent()!=='keep') throw new RuntimeException('retirement or catalogue cleanup failed');
    $replacement=$clean->newFile('former.opf','different file');
    if ($apply($token)!==$result || $replacement->getContent()!=='different file') throw new RuntimeException('receipt replay affected a replacement');
    $second=$clean->newFile('interrupted.opf',$xml);
    $secondPath='/Retire/interrupted.opf';
    $pending=\OCA\Library\Service\StandaloneOpfRetirement::freeze($uid,$rid,$secondPath,$second)+['status'=>'pending'];
    $cfg=Server::get(\OCP\IConfig::class);
    $cfg->setUserValue($uid,'library','opf_retire_'.substr($pending['token'],0,40),json_encode($pending,JSON_THROW_ON_ERROR));
    $second->delete();
    if ($retire->apply($uid,$rid,$secondPath,$pending['token'])['status']!=='retired') throw new RuntimeException('Interrupted cleanup could not resume');
    echo "PASS standalone retirement, stale revision, new unpublished sibling, catalogue cleanup, retained folder and idempotent replay\n";
}

if (($argv[1] ?? '')==='compare') {
    $shelf=$home->newFolder('Assess');
    $rid=$roots->saveRoot($uid,'/Assess')['id'];
    Server::get(\OCA\Library\Service\ManagedShelfSync::class)->configure($uid,$rid,'catalogue','keep');
    $package=static fn(string $title,string $publisher,string $extra='')=>'<package version="2.0" xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>'.$title.'</dc:title><dc:publisher>'.$publisher.'</dc:publisher>'.$extra.'</metadata><manifest/><spine/></package>';
    $epub=static function(string $title,string $publisher) use ($package): string {
        $path=tempnam(sys_get_temp_dir(),'opf-fixture');
        try {
            $z=new ZipArchive();$z->open($path,ZipArchive::OVERWRITE);
            $z->addFromString('mimetype','application/epub+zip');
            $z->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf"/></rootfiles></container>');
            $z->addFromString('package.opf',$package($title,$publisher));$z->close();return file_get_contents($path);
        } finally {unlink($path);}
    };
    $a=$shelf->newFile('a.epub',$epub('First','A Press'));
    $b=$shelf->newFile('b.epub',$epub('Second','B Press'));
    $opf=$shelf->newFile('metadata.opf',$package('First','A Press'));
    $scan=Server::get(\OCA\Library\Service\LibraryScanner::class);
    $scan->scan($uid,$rid);
    $review=static function() use ($rid): array {
        [$exit,$rows]=inventory(['--compare-books'=>true,'--root'=>(string)$rid]);
        if ($exit!==0) throw new RuntimeException(json_encode($rows));
        return $rows['/Assess/metadata.opf']['comparison'];
    };
    $initial=$review();
    if ($initial['status']!=='verified' || count($initial['books'])!==2 || count($initial['matchingBookIds'])!==1
        || $initial['books'][1]['fields']['publisher']['catalogue']!==['B Press']) throw new RuntimeException('Shared metadata was used for an unrelated book: '.json_encode($initial));
    $opf->putContent($package('First','B Press'));
    if ($review()['status']!=='review' || $review()['matchingBookIds']) throw new RuntimeException('Different books satisfied one source record');
    $opf->putContent($package('First','Only in OPF','<meta name="custom:collection" content="User notes"/>'));
    $withExtra=$review();
    if ($withExtra['unresolved']!==['publisher'] || $withExtra['unmapped']!==['meta']) throw new RuntimeException('Lost sole-source metadata');
    $bytes=$b->getContent();
    Server::get(\OCA\Library\Service\ItemService::class)->updateItem($uid,$initial['books'][1]['itemId'],['publisher'=>'Local correction']);
    $opf->putContent($package('First','A Press'));
    $updated=$review();
    if ($updated['status']!=='review' || $updated['books'][1]['fields']['publisher']['catalogue']!==['Local correction']
        || $updated['books'][1]['fields']['publisher']['embedded']!==['B Press'] || $b->getContent()!==$bytes) throw new RuntimeException('Catalogue intent was lost');
    Server::get(\OCP\IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
    $freeze=static fn()=>inventory(['--freeze-verified'=>true,'--root'=>(string)$rid])[1]['/Assess/metadata.opf'];
    $retire=Server::get(\OCA\Library\Service\StandaloneOpfRetirement::class);
    $apply=fn(string $token)=>$retire->apply($uid,$rid,'/Assess/metadata.opf',$token,true);
    if (isset($freeze()['token'])) throw new RuntimeException('Unexpected token for disputed metadata');
    Server::get(\OCA\Library\Service\ItemService::class)->updateItem($uid,$initial['books'][1]['itemId'],['publisher'=>'B Press']);
    $token=$freeze()['token'] ?? throw new RuntimeException('No verified token');
    $b->putContent($epub('Second','Unobserved change'));
    try { $apply($token); throw new RuntimeException('Removed OPF after changing a book'); }
    catch (DomainException $error) { if (!in_array($error->getMessage(),['unresolved_opf','source_changed'],true)) throw $error; }
    $b->putContent($bytes);
    $token=$freeze()['token'] ?? throw new RuntimeException('No fresh verified token');
    $new=$shelf->getStorage();$unindexed=$shelf->getInternalPath().'/unseen.cbz';
    $new->file_put_contents($unindexed,'not yet indexed');
    try { $apply($token); throw new RuntimeException('An unpublished sibling was missed'); }
    catch (DomainException $error) { if ($error->getMessage()!=='discovery_required') throw $error; }
    $new->unlink($unindexed);
    if ($apply($token)['verifiedBooks']!==2 || $shelf->nodeExists('metadata.opf') || $b->getContent()!==$bytes || !$shelf->nodeExists('a.epub')) throw new RuntimeException('Failed verified companion retirement');
    $shelf->newFile('metadata.opf','replacement');
    if ($apply($token)['status']!=='retired' || $shelf->get('metadata.opf')->getContent()!=='replacement') throw new RuntimeException('Replayed retirement affected a replacement');
    echo "PASS per-book OPF coverage, independent catalogue values, unknown XML, sole-source values and disputed metadata\n";

    $newSide=$shelf->get('metadata.opf'); $newSide->putContent($package('First','A Press'));
    $sync=Server::get(\OCA\Library\Service\ManagedShelfSync::class);
    $items=Server::get(\OCA\Library\Service\ItemService::class); $book=(int)$initial['books'][1]['itemId'];
    $options=static fn()=>inventory(['--freeze-repairs'=>true,'--root'=>(string)$rid])[1]['/Assess/metadata.opf']['repairs'];
    $items->updateItem($uid,$book,['publisher'=>'Independently reviewed correction']);
    if ($options()!==[]) throw new RuntimeException('Catalogue-only shelf offered publication writes');
    $sync->configure($uid,$rid,'export','keep');
    $offered=$options();
    if (count($offered)!==1 || $offered[0]['itemId']!==$book || $offered[0]['fields']!==['publisher']) throw new RuntimeException('Unexpected repair attribution');
    $prepare=fn(string $token)=>$retire->prepareBook($uid,$rid,'/Assess/metadata.opf',$book,$token);
    $newSide->putContent($package('First','Revised external value'));
    try { $prepare($offered[0]['token']); throw new RuntimeException('Accepted a replaced observation'); }
    catch (DomainException $error) { if ($error->getMessage()!=='review_changed') throw $error; }
    $newSide->putContent($package('First','A Press'));
    $token=$options()[0]['token'];
    $run=$prepare($token); if ($prepare($token)!==$run || $b->getContent()!==$bytes) throw new RuntimeException('Repair preparation replayed or wrote the file');
    $runs=Server::get(\OCA\Library\Service\FileSyncRuns::class);
    $settle=function(string $run,string $phase) use($uid,$runs): array {
        for ($i=0;$i<9;$i++) {
            $result=$runs->detail($uid,$run,1);
            if ($result['phase']===$phase) return $result;
            $runs->advance($uid,$run);
        }
        throw new RuntimeException('Repair did not reach '.$phase.': '.json_encode($result['counts']));
    };
    $sync->configure($uid,$rid,'embedded-import','keep');
    if ($settle($run,'complete')['counts']!==['changed'=>1]) throw new RuntimeException('A prepared repair survived a direction change');
    $sync->configure($uid,$rid,'export','keep');
    $run=$prepare($options()[0]['token']); $reviewRun=$settle($run,'review');
    if ($b->getContent()!==$bytes) throw new RuntimeException('Comparison installed the repair before approval');
    $runs->command($uid,$run,'approve',!empty($reviewRun['counts']['conflict']) ? [$book.':epub'] : []);
    if ($settle($run,'complete')['counts']!==['applied'=>1] || $review()['status']!=='verified' || $options()!==[]
        || $newSide->getContent()!==$package('First','A Press')) throw new RuntimeException('Failed verified per-book repair');
    $retireToken=$freeze()['token']; $apply($retireToken);
    echo "PASS per-book migration repair, stale observations and shelf policies, review before writing and verified retirement\n";
}
