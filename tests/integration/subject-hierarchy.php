<?php
declare(strict_types=1);

use OCA\Library\Service\{CurationPortabilityService, SubjectHierarchy, SubjectProposals, SubjectTopics};
use OCP\{IDBConnection, IUserManager, Server};

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n"); exit(1); });

function checkHierarchy(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function mustFail(callable $work, string $message): void {
    try { $work(); }
    catch (DomainException|InvalidArgumentException $error) {
        checkHierarchy($error->getMessage() === $message, 'Unexpected failure '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected '.$message);
}
$db = Server::get(IDBConnection::class);
$topics = Server::get(SubjectTopics::class);
$hierarchy = Server::get(SubjectHierarchy::class);
$proposals = Server::get(SubjectProposals::class);
if (($argv[1] ?? '') === 'race') {
    // Separate Nextcloud processes and DB connections start at the same instant.
    [$account,$child,$parent,$start] = array_slice($argv,2);
    if (!preg_match('/^hierarchy-test-[a-f0-9]{10}$/D',$account)) exit(2);
    usleep(max(0,(int)(1000000*((float)$start-microtime(true)))));
    try { $topics->edit($account,$child,$parent,false); echo "accepted"; }
    catch (DomainException $e) { echo $e->getMessage(); }
    exit;
}
$uid = 'hierarchy-test-'.bin2hex(random_bytes(5));
$other = $uid.'-reader';
foreach ([$uid,$other] as $account) Server::get(IUserManager::class)->createUser($account,bin2hex(random_bytes(20)));
$legacy = [
    ['child'=>'Science fiction','parent'=>'Fiction'],
    ['child'=>'Romance','parent'=>'Fiction'],
    ['child'=>'Science fiction romance','parent'=>'Science fiction'],
    ['child'=>'Science fiction romance','parent'=>'Romance'],
];
for ($n = count($legacy); $n < 256; $n++) $legacy[] = ['child'=>'Topic '.$n,'parent'=>'Art'];
$raw = json_encode($legacy,JSON_THROW_ON_ERROR);
$db->executeStatement('INSERT INTO *PREFIX*library_subject_topics (user_id,links_json,indexed) VALUES (?,?,0)',[$uid,$raw]);
$before = $topics->sources($uid,'Fiction');
mustFail(fn() => $topics->transaction($uid,static function () { throw new DomainException('interrupt'); }), 'interrupt');
checkHierarchy(!$hierarchy->indexed($uid) && $hierarchy->links($uid) === [],'Interrupted verification changed read state');
$topics->transaction($uid,static fn() => null);
$sorted = $topics->sources($uid,'Fiction');
sort($before);
sort($sorted);
checkHierarchy($sorted === $before && count($sorted) === 4 && count($hierarchy->links($uid)) === 256,'Migration lost descendants');
$topics->transaction($uid,static fn() => null);
checkHierarchy($db->executeQuery('SELECT links_json FROM *PREFIX*library_subject_topics WHERE user_id=?',[$uid])->fetchOne() === $raw,'Legacy graph lost');
$art = $hierarchy->id($uid,'Art');
checkHierarchy(count($hierarchy->page($uid,$art,false,0)) === 41,'Branch page was unbounded');
$id = $topics->saveTopic($uid,'Standalone','Display only');
checkHierarchy($topics->saveTopic($uid,'Standalone','New display') === $id && $hierarchy->caption($uid,$id) === 'New display','Unstable identity');
checkHierarchy($hierarchy->label($other,$id) === null,'Cross-owner identity');
mustFail(fn() => $topics->edit($uid,'Fiction','Science fiction romance',false),'subject_cycle');
mustFail(fn() => $topics->edit($uid,'Fiction','Fiction',false),'subject_cycle');
mustFail(fn() => $topics->edit($uid,'Romance','Fiction',false),'duplicate_topic_link');
checkHierarchy(count($topics->mergeImpact($uid,['Science fiction'],'Romance')) >= 2,'Collapsed paths missing from preview');
checkHierarchy(count($topics->mergeImpact($uid,['Fiction'],'Science fiction romance')) >= 2,'Cycle impact missing');
$draft = ['kind'=>'broader','source'=>'Photographic composition','target'=>'Photography'];
$preview = $proposals->preview($uid,$draft);
checkHierarchy(!$preview['decision'] && !$preview['direct'],'Preview wrote a decision');
mustFail(fn() => $proposals->decide($uid,$draft,'approve','expired'),'stale_proposal');
$approved = $proposals->decide($uid,$draft,'approve',$preview['token']);
checkHierarchy($approved['direct'] && $approved === $proposals->decide($uid,$draft,'approve',$preview['token']),'Duplicate approval');
checkHierarchy(!$proposals->preview($other,$draft)['decision'],'Decision leaked');
$undone = $proposals->decide($uid,$draft,'undo',$approved['token']);
checkHierarchy(!$undone['direct'],'Undo left an approved link');
$rejected = $proposals->decide($uid,$draft,'reject',$undone['token']);
checkHierarchy($proposals->preview($uid,$draft)['decision'] === 'reject' && !$rejected['direct'],'Reimport changed rejection');
mustFail(fn() => $proposals->preview($uid,['kind'=>'unknown']),'invalid_proposal');

$start = (string)(microtime(true)+1);
$workers = [];
foreach ([['Race A','Race B'],['Race B','Race A']] as [$child,$parent]) {
    $worker = proc_open([PHP_BINARY,__FILE__,'race',$uid,$child,$parent,$start],[1=>['pipe','w']],$pipes);
    if (!is_resource($worker)) throw new RuntimeException('Could not start concurrent edit');
    $workers[] = [$worker,$pipes[1]];
}
$outcomes = [];
foreach ($workers as [$worker,$pipe]) {
    $outcomes[] = stream_get_contents($pipe);
    fclose($pipe);
    checkHierarchy(proc_close($worker) === 0,'Concurrent edit failed');
}
sort($outcomes);
checkHierarchy($outcomes === ['accepted','subject_cycle'],'Concurrent cycle check: '.json_encode($outcomes));

// Full archive round trip with a standalone display name, an empty grouping and a multi-parent topic.
$source = $other;
$recipient = $uid.'-restore';
Server::get(IUserManager::class)->createUser($recipient,bin2hex(random_bytes(20)));
$topics->saveTopic($source,'Isolated','Readable title');
$topics->edit($source,'Crossover','Romance',false);
$topics->edit($source,'Crossover','SF',false);
$archives = Server::get(CurationPortabilityService::class);
$until = static function(string $account,string $job,string $state) use ($archives) {
    for ($i=0;$i<500;$i++) {
        $current=$archives->show($account,$job);
        if ($current['status'] === $state) return $current;
        if ($current['error']) throw new RuntimeException(json_encode($current));
        $archives->advance();
    }
    throw new RuntimeException('Archive did not reach '.$state);
};
$job = $archives->create($source,'export')['id'];
$until($source,$job,'complete');
$records = array_map(static fn($line) => json_decode($line,true,64,JSON_THROW_ON_ERROR),iterator_to_array($archives->download($source,$job),false));
array_shift($records);
// Restoring the same topic records twice must preserve membership and captions.
for ($attempt=0; $attempt<2; $attempt++) {
    $job = $archives->create($recipient,'restore')['id'];
    foreach (array_chunk($records,50) as $page) $archives->upload($recipient,$job,$page);
    $archives->control($recipient,$job,'finish',count($records));
    $until($recipient,$job,'review');
    $archives->control($recipient,$job,'approve');
    $until($recipient,$job,'complete');
    checkHierarchy(count($topics->graph($recipient)) === 2,'Archive omitted edges');
    checkHierarchy($hierarchy->caption($recipient,$hierarchy->id($recipient,'Isolated') ?? 0) === 'Readable title','Archive lost standalone caption');
}
echo "subject hierarchy migration, identity, draft decisions and archive verified\n";
