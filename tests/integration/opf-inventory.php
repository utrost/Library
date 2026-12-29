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
