<?php
declare(strict_types=1);
// Run on a disposable Nextcloud with a dedicated fixture user.
use OCA\Library\Metadata\MagazineIssue;
use OCA\Library\Service\{RootService,LibraryScanner,ItemService,InferenceBatchService,InferenceChangeSet};
use OCP\{Server,IDBConnection};
use OCP\Files\IRootFolder;
define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
$uid=getenv('LIBRARY_FIXTURE_USER') ?: throw new RuntimeException('fixture user required');
function check(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$name='Magazine fixtures '.bin2hex(random_bytes(4));
$folder=$home->newFolder($name);
$run='Fixture journal '.bin2hex(random_bytes(4));
$files=['Monthly 2008-06','Monthly July 2008','Monthly 2008-08','Weekly Nr. 064 März–April 2017','No convention 17','Weekly 11-2006'];
foreach ($files as $stem) {
    $opf='<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Fixture</dc:title><dc:date>0101-01-01</dc:date><meta name="calibre:series" content="'.$run.'"/><meta name="calibre:series_index" content="67"/></metadata></package>';
    $folder->newFile($stem.'.opf',$opf);
    $folder->newFile($stem.'.pdf',"%PDF-1.4\n%%EOF");
}
$rid=Server::get(RootService::class)->saveRoot($uid,'/'.$name)['id'];
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$rid]);
$scanner=Server::get(LibraryScanner::class);$scanner->scan($uid,$rid);
$db=Server::get(IDBConnection::class);$items=Server::get(ItemService::class);$batches=Server::get(InferenceBatchService::class);
$rows=$db->executeQuery("SELECT i.id,f.cached_path FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=? AND f.extension='pdf'",[$uid,$rid])->fetchAllAssociative();
check(count($rows)===6,'fixture scan');
$proposals=[];$ids=[];
foreach ($rows as $row) {
    $id=(int)$row['id'];$stem=pathinfo($row['cached_path'],PATHINFO_FILENAME);$ids[$stem]=$id;
    $values=MagazineIssue::read($row['cached_path'],'issue')['values'];
    if (!$values) continue;
    $proposals[]=['id'=>$id,'revision'=>InferenceChangeSet::fingerprint($batches->snapshot($uid,$id)),'changes'=>$values];
}
$receipt=$batches->prepare($uid,$proposals,'fixture run');
$batches->mutate($uid,$receipt['id'],false);
$scanner->scan($uid,$rid);
$weekly=$items->findItem($uid,$ids[$files[3]]);
check($weekly['printedIssue']==='Nr. 064' && $weekly['coverDateEnd']==='2017-04' && $weekly['seriesNumber']==='67','combined issue or series position');
$monthly=$items->findItem($uid,$ids[$files[1]]);
check($monthly['coverDateLabel']==='July 2008' && $monthly['publicationDate']==='2008-07' && !$monthly['printedIssue'],'date-only issue');
foreach (['July 2008','2008-07','64'] as $query) check($items->countCatalogue($uid,['publication'=>$run,'q'=>$query])>=1,'search '.$query);
$ctx=$items->publicationIssueContext($uid,$run);
$ordered = [];
foreach ($ctx['issueGroups'] as $group) foreach ($group['items'] as $issue) {
    if (str_starts_with($issue['publicationDate'],'2008')) {
        check($issue['issueNumber']===null,'date-only issue inferred a number');
        $ordered[]=$issue['publicationDate'];
    }
}
check($ordered===['2008-06','2008-07','2008-08'],'chronological date-only run');
$edit=$items->updateItem($uid,$ids[$files[4]],['printedIssue'=>'7/8'],$items->findItem($uid,$ids[$files[4]])['metadataRevision']);
check($edit['printedIssue']==='7/8','detail editor');
$scanner->scan($uid,$rid);
check($items->findItem($uid,$ids[$files[4]])['printedIssue']==='7/8','manual edit survived rescan');
$batches->mutate($uid,$receipt['id'],true);
$undone=$items->findItem($uid,$ids[$files[1]]);
check($undone['publicationDate']==='0101-01-01' && !$undone['coverDateLabel'],'undo');
echo "Verified month, issue, range, run convention, search, manual edits, rescan and batch undo\n";
