<?php
declare(strict_types=1);

use OCA\Library\BackgroundJob\ScanJob;
use OCA\Library\Service\{CurationInboxService,EditOutcomePreview,FilingJobs,GenreService,ItemService,RootService,ScanChangeJournal,ScanJobService,ScheduledScanService};
use OCP\{IConfig,IDBConnection,IUserManager,IUserSession,Server};
use OCP\Files\IRootFolder;

define('OC_CONSOLE',true);
require '/var/www/html/lib/base.php';
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') throw new RuntimeException('Disposable installation required');
set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR,$error->getMessage().' at '.$error->getFile().':'.$error->getLine()."\n");
    exit(1);
});
function verify(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$uid = 'shelf-automation-'.bin2hex(random_bytes(6));
$user = Server::get(IUserManager::class)->createUser($uid,bin2hex(random_bytes(24)));
try {
    Server::get(IUserSession::class)->setUser($user);
    $db = Server::get(IDBConnection::class);
    $schedule = Server::get(ScheduledScanService::class);
    $scans = Server::get(ScanJobService::class);
    $rootService = Server::get(RootService::class);
    $home = Server::get(IRootFolder::class)->getUserFolder($uid);
    foreach (['Intake','Archive','Daily'] as $name) {
        $folder = $home->newFolder($name);
        $roots[$name] = $rootService->saveRoot($uid,'/'.$name,$name)['id'];
        // Exercise an existing shelf created before embedded destinations became the default.
        \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$roots[$name]]);
        $folder->newFile($name.'.opf','<package><metadata><title>'.$name.'</title></metadata></package>');
    }
    [$intake,$archive,$daily] = array_values($roots);
    verify($rootService->findRoot($uid,$daily)['scanInterval'] === null,'New shelves must inherit');
    $schedule->configureShelf($uid,$intake,3600);
    $schedule->configureShelf($uid,$archive,0);
    $due = fn($root) => $db->executeStatement('UPDATE *PREFIX*library_roots SET scan_due_at=? WHERE user_id=? AND id=?',[time()-2,$uid,$root]);
    $jobId = fn($root) => (int)$db->executeQuery('SELECT scan_job_id FROM *PREFIX*library_roots WHERE user_id=? AND id=?',[$uid,$root])->fetchOne();
    $worker = function(int $root,bool $full,string $name) use($uid,$jobId,$scans) {
        $id = $jobId($root);
        verify($id>0 && $scans->getJob($uid,$id)['rootId']==$root,'Wrong scheduled shelf');
        Server::get(ScanJob::class)->run(['userId'=>$uid,'jobId'=>$id,'scheduled'=>true,'shelfFull'=>$full,'shelfPath'=>'/'.$name]);
        verify($scans->getJob($uid,$id)['status']==='completed','Shelf worker failed');
    };
    $nested=$home->get('Intake')->newFolder('Manual');
    $nestedRoot=$rootService->saveRoot($uid,'/Intake/Manual')['id'];
    // Exercise an existing shelf created before embedded destinations became the default.
    \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='legacy' WHERE user_id=? AND id=?",[$uid,$nestedRoot]);
    $schedule->configureShelf($uid,$nestedRoot,0);
    $nested->newFile('Manual.opf','<package><metadata><title>Manual</title></metadata></package>');
    $due($intake);
    verify($schedule->runDue()['queued']===1,'Explicit hourly shelf must run while personal scans are off');
    $worker($intake,true,'Intake');
    verify(!$db->executeQuery("SELECT id FROM *PREFIX*library_files WHERE user_id=? AND cached_path='/Intake/Manual/Manual.opf'",[$uid])->fetchOne(),'Scheduled parent traversed a manual child');
    $journal = Server::get(ScanChangeJournal::class);
    verify((bool)$journal->page($uid,'',1,$archive) && !$journal->page($uid,'',1,$intake),'Acknowledged another shelf');
    $schedule->configure($uid,86400);
    $db->executeStatement('UPDATE *PREFIX*library_scan_schedule SET next_run_at=? WHERE user_id=?',[time()-1,$uid]);
    $schedule->runDue();
    verify($jobId($daily)>0 && !$jobId($archive),'Daily and manual scopes were mixed');
    $schedule->configureShelf($uid,$intake,21600);
    verify($scans->getJob($uid,$jobId($daily))['status']==='queued','Changed shelf cancelled unrelated work');
    $worker($daily,true,'Daily');
    $journal->recordDirectory($uid,'/Intake');
    $due($intake); $schedule->runDue(); $worker($intake,true,'Intake');
    $due($intake); $schedule->runDue(); $worker($intake,false,'Intake');
    $due($intake); $schedule->runDue(); $queued=$jobId($intake);
    $schedule->configureShelf($uid,$intake,null);
    verify($scans->getJob($uid,$queued)['status']==='cancelled' && $rootService->findRoot($uid,$intake)['scanInterval']===null,'Returning to inherit must release the queued claim');
    $rootService->setRootEnabled($uid,$archive,false);
    $schedule->configureShelf($uid,$archive,3600); $due($archive);
    verify(!$schedule->runDue()['queued'],'Disabled shelf dispatched');
    $rootService->setRootEnabled($uid,$archive,true); $schedule->configureShelf($uid,$archive,0);

    // Check an accepted/rejected intake confirmation using a real file and review decision.
    $folder = $home->get('Intake');
    $folder->newFile('Review.pdf',"%PDF-1.4\n%%EOF\n");
    Server::get(\OCA\Library\Service\LibraryScanner::class)->scan($uid,$intake);
    $id = (int)$db->executeQuery("SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.cached_path='/Intake/Review.pdf'",[$uid])->fetchOne();
    verify($id>0,'Missing intake publication');
    $preview=Server::get(EditOutcomePreview::class)->forSelection($uid,[$id]);
    verify($preview['groups'][0]['shelf']==='Intake' && isset(((array)$preview['stamps'])[$id]),'Outcome preview missing shelf');
    $db->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='two-way' WHERE user_id=? AND id=?",[$uid,$intake]);
    $db->executeStatement("UPDATE *PREFIX*library_roots SET sync_mode='import' WHERE user_id=? AND id=?",[$uid,$daily]);
    $dailyBook=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=? AND f.root_id=?',[$uid,$daily])->fetchOne();
    $rules=Server::get(\OCA\Library\Service\FilingConventions::class);
    $rule=$rules->save(0,0,'Fixture title rule',['folder'=>'','filename'=>'%title%','missing'=>'hold']);
    $rules->assign($intake,$rootService->findRoot($uid,$intake)['filingGeneration'],$rule,1);
    $both=Server::get(EditOutcomePreview::class)->forSelection($uid,[$id,$dailyBook]);
    $modes=array_column($both['groups'],'mode'); sort($modes);
    verify($modes===['import','two-way'],'Mixed selection lost one shelf policy');
    verify(((array)$both['stamps'])[$id] !== ((array)$preview['stamps'])[$id],'Changed rule did not invalidate saved outcome');
    $expected=Server::get(\OCA\Library\Service\FilingTransfer::class)->expectedConventionPath($uid,$id,['title'=>'New title']);
    verify($expected===['state'=>'expected','target'=>'/Intake/New title.pdf'],'Catalogue-only title correction must still show convention path');
    $rules->assign($intake,$rootService->findRoot($uid,$intake)['filingGeneration'],0,0);
    $book=Server::get(ItemService::class)->findItem($uid,$id);
    $decision=Server::get(CurationInboxService::class)->decide($uid,$id,CurationInboxService::revision($book),'done');
    $genre=(int)Server::get(GenreService::class)->create($uid,'Fiction')['id'];
    $jobs=Server::get(FilingJobs::class);
    $config=Server::get(IConfig::class);
    $config->setUserValue($uid,'library','filing_genre_rules',json_encode([$genre=>$daily]));
    $saved=fn()=>json_decode($config->getUserValue($uid,'library','filing_genre_rules'),true)[$genre];
    $stage=fn()=> $jobs->reviewedShelfPreview($uid,[['id'=>$id,'decision'=>$decision,'target'=>$archive]],'',[$genre=>$archive]);
    $ready=function(array $j) use($jobs,$uid) {
        while ($j['status']==='preparing') $j=$jobs->control($uid,$j['id'],'advance',0,1);
        verify(!empty($j['counts']['ready']) && $j['hasGenreChanges'],'Move preview is not ready');
        return $j['id'];
    };
    try { $jobs->reviewedShelfPreview($uid,[],'',[$genre=>$archive]); throw new RuntimeException('Invalid preview accepted'); }
    catch (InvalidArgumentException) {}
    $staged=$stage(); $jobs->control($uid,$staged['id'],'cancel',0,1);
    try { $jobs->control($uid,$staged['id'],'confirm',0,1,true); throw new RuntimeException('Cancelled move accepted'); }
    catch (DomainException) {}
    verify($saved()===$daily,'Rejected or cancelled preview changed prefills');
    $once=$ready($stage()); $jobs->control($uid,$once,'confirm',0,1);
    verify($saved()===$daily,'One-time confirmation changed prefills');
    $jobs->control($uid,$once,'cancel',0,1);
    $remember=$ready($stage()); $jobs->control($uid,$remember,'confirm',0,1,true);
    verify($saved()===$archive,'Accepted opted-in move did not remember its mapping');
    $occupied = $home->get('Archive')->newFile('Review.pdf',"%PDF-1.4\nOther owner's content\n%%EOF\n");
    $content = $occupied->getContent();
    $jobs->background();
    $receipt = $jobs->show($uid,$remember);
    verify(($receipt['counts']['attention'] ?? 0) === 1 && !empty($receipt['rows'][0]['error']),'A late collision must remain visible for fresh review');
    verify($folder->nodeExists('Review.pdf') && $occupied->getContent()===$content,'Late collision changed either source or existing destination');
    echo "Late destination collision retained both files and produced an attention receipt.\n";
    // A cross-shelf search has one account rule ID in each shelf row.
    $namingId=bin2hex(random_bytes(16));
    $localId=bin2hex(random_bytes(16));
    foreach ([$namingId=>[], $localId=>['shelf'=>'Archive']] as $ruleId=>$filters) {
        $db->executeStatement("INSERT INTO *PREFIX*library_naming_runs (id,user_id,status,spec,enabled,created_at) VALUES (?,?,'applied',?,1,?)",
            [$ruleId,$uid,json_encode(['filters'=>$filters,'filename'=>'Issue']),time()]);
    }
    $counts=fn()=>array_map(fn($name)=>(int)$db->executeQuery("SELECT COUNT(*) FROM *PREFIX*library_$name")->fetchOne(),['scan_jobs','file_sync','filing_jobs','naming_runs']);
    $before=$counts();
    $settings=Server::get(\OCA\Library\Settings\Personal::class)->getForm()->getParams();
    $settingsRoots=array_column($settings['roots'],null,'id');
    verify(in_array($namingId,array_column($settingsRoots[$intake]['namingRules'],'id'),true)
        && !in_array($localId,array_column($settingsRoots[$intake]['namingRules'],'id'),true)
        && count($settingsRoots[$archive]['namingRules'])===2,'Incorrect remembered naming scope');
    verify($settingsRoots[$archive]['genrePrefills']===['Fiction'] && $settingsRoots[$intake]['genrePrefills']===[],'Remembered destination surfaced on wrong shelf');
    verify($counts()===$before,'Viewing settings authorized work');
    echo "Shelf scheduling, journal isolation, edit preview and intake consent verified.\n";
} finally { $user->delete(); }
