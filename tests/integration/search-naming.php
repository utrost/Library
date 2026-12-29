<?php
declare(strict_types=1);
// Disposable Nextcloud only. Each invocation creates a distinct fixture shelf.
use OCA\Library\Service\{RootService,LibraryScanner,ItemService,NamingRunService,InferenceBatchService};
use OCP\{Server,IDBConnection};
use OCP\Files\IRootFolder;

define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $e): void { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); });
$uid = getenv('LIBRARY_FIXTURE_USER') ?: throw new RuntimeException('fixture user required');
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$service = Server::get(NamingRunService::class);
function finishRun(string $id): array {
    global $service,$uid;
    for ($i=0;$i<30;$i++) {
        $service->advance($uid,$id);
        $detail = $service->detail($uid,$id,1,'');
        if (in_array($detail['status'],['review','applied','undone'],true)) return $detail;
    }
    throw new RuntimeException('Run did not finish');
}
$home=Server::get(IRootFolder::class)->getUserFolder($uid);
$name='Naming '.bin2hex(random_bytes(5));
$folder=$home->newFolder($name);
$add = static function(string $stem) use ($folder): void {
    $folder->newFile($stem.'.pdf',"%PDF-1.4\n%%EOF");
    $folder->newFile($stem.'.opf','<package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Fixture</dc:title><dc:date>0101-01-01</dc:date></metadata></package>');
};
foreach (['Journal 11-2006','Journal July 2008','Journal Special','Other July 2010'] as $stem) $add($stem);
$root=Server::get(RootService::class)->saveRoot($uid,'/'.$name);
// Exercise an existing shelf created before embedded destinations became the default.
\OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$root['id']]);
$scanner=Server::get(LibraryScanner::class);
$scan = static fn()=>$scanner->scan($uid,$root['id']);
$scan();
$filters=['folder'=>'/'.$name,'format'=>'pdf'];
$rule=['filename'=>'journal','convention'=>'month','placeholder'=>'0101-01-01'];
$countsBefore = $service->recent($uid);
$discovery = $service->discover($uid,$filters,$rule);
check($discovery['total']===3 && $discovery['counts']===array_filter($discovery['counts']),'discovery intersection');
check($discovery['counts']['ready']===1 && $discovery['counts']['decision']===1 && $discovery['counts']['special']===1,'group accounting');
check($countsBefore===$service->recent($uid),'discovery created a run');
$group = array_values(array_filter($discovery['groups'],fn($g)=>$g['kind']==='number_year'))[0];
check($group['options']['month']['ready']===1 && $group['options']['issue']['ready']===1,'competing conventions');
check($group['samples'][0]['evidence']===['11-2006'],'literal filename evidence');
$only = $service->start($uid,$filters,$rule+['group'=>$group['key']]);
$onlyDetails=finishRun($only);
check(count($onlyDetails['rows'])===1 && $onlyDetails['rows'][0]['changes']['publicationDate']['after']==='2006-11','group subset preview');
check($service->discover('nonexistent-owner',$filters,$rule)['total']===0,'discovery owner isolation');
$id=$service->start($uid,$filters,$rule);
$d=finishRun($id);
check($d['counts']===['ready'=>2,'unmatched'=>1] || ($d['counts']['ready']===2 && $d['counts']['unmatched']===1 && count($d['rows'])===3),'exact search plus basename intersection');
try { $service->detail('another-owner',$id,1,''); throw new RuntimeException('owner isolation'); } catch (OutOfBoundsException) {}
$rows=[];
foreach($d['rows'] as $row) $rows[basename($row['path'],'.pdf')]=$row['id'];
$exclude=$rows['Journal July 2008'];
$service->command($uid,$id,'exclude',$exclude,false);
$add('Journal 12-2006'); $scan();
$service->command($uid,$id,'approve',0,true);
$d=finishRun($id);
check(($d['counts']['applied']??0)===1 && ($d['counts']['excluded']??0)===1 && count($d['rows'])===3,'frozen membership and exclusions');
$items=Server::get(ItemService::class);
check($items->findItem($uid,$rows['Journal 11-2006'])['publicationDate']==='2006-11','approved convention');
check($items->findItem($uid,$exclude)['publicationDate']==='0101-01-01','excluded row unchanged');
$add('Journal 08-2010'); $scan(); $service->background();
$d=$service->detail($uid,$id,1,'');
check(($d['counts']['applied']??0)===2,'new matching file handled after scan');
$second=$service->start($uid,$filters,array_merge($rule,['convention'=>'issue']));
finishRun($second); $service->command($uid,$second,'approve',0,true); finishRun($second);
$add('Journal 05-2011'); $scan(); $service->background();
check(($service->detail($uid,$id,1,'')['counts']['overlap']??0)>0,'overlapping conventions held for review');
$checked=$service->start($uid,$filters,['ids'=>[$exclude]]+$rule);
finishRun($checked);
try { $service->command($uid,$checked,'approve',0,true); throw new RuntimeException('remembered checked ids'); } catch (DomainException) {}
$service->command($uid,$id,'undo',0,false);
$d=finishRun($id);
check(($d['counts']['undone']??0)===2 && !$d['enabled'],'group undo includes future matches');
check($items->findItem($uid,$rows['Journal 11-2006'])['publicationDate']==='0101-01-01','restored prior value');
foreach (range(1,28) as $i) $add(sprintf('Batch No. %03d',$i));
$scan();
$many=$service->start($uid,$filters,['filename'=>'Batch No.','fields'=>'issue']);
$d=finishRun($many);
check($d['more'] && count($d['rows'])===25 && $d['counts']['ready']===28,'multi-page preview');
$tail=$service->detail($uid,$many,2,'ready')['rows'];
check(count($tail)===3,'more than one review page');
$service->command($uid,$many,'exclude',$tail[0]['id'],false);
$edit = static function(int $item,string $issue) use ($items,$uid): void {
    $record = $items->findItem($uid,$item);
    $items->updateItem($uid,$item,array_merge($record,['printedIssue'=>$issue]));
};
$edit($tail[1]['id'],'Manual 1');
$service->command($uid,$many,'approve',0,false);
$d=finishRun($many);
check($d['counts']['applied']===26 && $d['counts']['changed']===1,'concurrent edit held');
$edit($tail[2]['id'],'Manual 2');
$service->command($uid,$many,'undo',0,false);
$d=finishRun($many);
check($d['counts']['undone']===25 && $items->findItem($uid,$tail[2]['id'])['printedIssue']==='Manual 2','undo preserves later edit');
$privateRule = ['filename'=>'Private batch','fields'=>'issue'];
$add('Private batch No. 001');
$add('Private batch July 2009');
$scan();
$discovery=$service->discover($uid,$filters,$privateRule);
$pattern=array_values(array_filter($discovery['groups'],fn($g)=>($g['counts']['ready']??0)>0))[0];
$remembered=$service->start($uid,$filters,$privateRule+['group'=>$pattern['key']]);
finishRun($remembered);
$service->command($uid,$remembered,'approve',0,true);
finishRun($remembered);
$add('Private batch No. 002'); $add('Private batch December 2009');
$scan(); $service->background();
$rememberedDetail=$service->detail($uid,$remembered,1,'');
check(count($rememberedDetail['rows'])===2 && $rememberedDetail['counts']['applied']===2,'future imports retain exact group scope');
$service->command($uid,$remembered,'undo',0,false); finishRun($remembered);
echo "Read-only discovery, evidence, group approvals and future group scope passed\n";
echo "Search selection, checked IDs, exclusions, frozen approval, future matches, overlap and undo passed\n";
