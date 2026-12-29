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
$nested=$roots->saveRoot($uid,'/Books/nested')['id'];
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
