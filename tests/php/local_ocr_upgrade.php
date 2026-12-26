<?php
declare(strict_types=1);

use OCA\Library\Service\{ItemService, LibraryScanner, RootService, WriteBackService};
use OCP\{IDBConnection, IUserManager, IUserSession, Server};
use OCP\Files\IRootFolder;

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable Nextcloud required');
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string)$error . PHP_EOL);
    exit(1);
});

$uid = 'library-smoke';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$db = Server::get(IDBConnection::class);
$files = Server::get(IRootFolder::class)->getUserFolder($uid);
$writes = Server::get(WriteBackService::class);
$receipt = '95900000000000000000000000000001';
$original = file_get_contents('/tmp/original.pdf');
$returned = file_get_contents('/tmp/searchable.pdf');
if ($argv[1] === 'seed') {
    $shelf = $files->newFolder('Upgrade');
    $file = $shelf->newFile('Issue.pdf',$original);
    $copy = $files->newFile('Returned.pdf',$returned);
    $root = Server::get(RootService::class)->saveRoot($uid,'/Upgrade','Upgrade',true);
    Server::get(LibraryScanner::class)->scan($uid,(int)$root['id']);
    $items = Server::get(ItemService::class);
    $id = $items->filingSelection($uid,[])[0];
    $item = $items->findItem($uid,$id);
    $writes->preview($uid,$id,[],['id'=>$receipt,'revision'=>$item['metadataRevision'],'fileId'=>$file->getId(),
        'etag'=>$file->getEtag(),'sourceHash'=>hash('sha256',$original),'targetHash'=>hash('sha256',$returned),'ocrResult'=>$copy]);
    $writes->apply($uid,$receipt);
    Server::get(\OCA\Library\Service\OcrWorkflow::class)->start($uid,[$id],'assess','','');
    echo "Old worker queued and original retained.\n";
} else {
    $schema = $db->createSchema();
    $prefix = Server::get(\OCP\IConfig::class)->getSystemValue('dbtableprefix', 'oc_');
    if ($schema->hasTable($prefix.'library_ocr_tasks') || $schema->hasTable($prefix.'library_ocr_state')
        || $schema->getTable($prefix.'library_files')->hasColumn('ocr_metadata_sha256')) {
        throw new RuntimeException('Obsolete OCR schema still present');
    }
    $queued = $db->executeQuery("SELECT COUNT(*) FROM *PREFIX*jobs WHERE class LIKE '%Library%' AND (class LIKE '%OcrJob%' OR argument LIKE '%OcrJob%')")->fetchOne();
    if ($queued || class_exists('OCA\\Library\\Service\\OcrWorkflow')) throw new RuntimeException('Worker retirement failed');
    if ($writes->backup($uid,$receipt)->getContent() !== $original || $files->get('Upgrade/Issue.pdf')->getContent() !== $returned
        || $files->get('Returned.pdf')->getContent() !== $returned) throw new RuntimeException('Retained bytes changed');
    $writes->apply($uid,$receipt,true);
    if ($files->get('Upgrade/Issue.pdf')->getContent() !== $original) throw new RuntimeException('Restore failed');
    echo "Queue retired, user PDFs preserved, original downloaded and restored.\n";
}
