<?php
declare(strict_types=1);
// Run only in the labelled disposable development instance with its synthetic EPUB shelf.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE')!=='1') exit(2);
require '/var/www/html/lib/base.php';

use OCA\Library\Reader\{ReadingStateStore,ReaderAnnotations,ReaderSource};
use OCA\Library\Service\BookNotesService;
use OCP\{IUserSession,IUserManager,Server};
use OCP\Files\{IRootFolder,NotPermittedException};

function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$uid='library-smoke';
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$id=(int)($argv[1] ?? 0);
$source=Server::get(ReaderSource::class)->find($uid,$id);
check($source['file']->getName()==='Reader-2.epub','expected generated fixture');
$source['lease']->close();
$svc=Server::get(BookNotesService::class);
$notes=$svc->list($uid,$id) ?: $svc->create($uid,$id);
$fid=$notes[0]['id'];
$file=Server::get(IRootFolder::class)->getUserFolder($uid)->getById($fid)[0];
$before=$file->getContent();
$text='    “河” · Author · Section 2';
$preview=$svc->quotation($uid,$id,$fid,$text,'');
check($file->getContent()===$before,'preview reads without writing');
$file->putContent($before."\nIndependent editor");
try { $svc->quotation($uid,$id,$fid,$text,$preview['digest']); throw new RuntimeException('stale preview accepted'); }
catch (DomainException) { check($file->getContent()===$before."\nIndependent editor",'concurrent note edit preserved'); }
$preview=$svc->quotation($uid,$id,$fid,$text,'');
$svc->quotation($uid,$id,$fid,$text,$preview['digest']);
$after=$file->getContent();
check($after===$before."\nIndependent editor\n\n".$text."\n",'append preserves prose and Unicode');
$file->putContent($after."\nLater edit");
$retry=$svc->quotation($uid,$id,$fid,$text,$preview['digest']);
check($retry['appended'] && $file->getContent()===$after."\nLater edit",'retry acknowledges a single append and preserves later edits');
try { $svc->quotation($uid,$id,$source['file']->getId(),$text,''); throw new RuntimeException('unlinked write accepted'); }
catch (NotPermittedException) { check(true,'unlinked read-only source denied'); }
$exchange=Server::get(\OCA\Library\Reader\PassageExchange::class);
$edition=$exchange->edition($uid,$id,$source['revision']);
unset($edition['previousBinding']);
$point=['kind'=>'epub','section'=>1,'resource'=>hash('sha256','Book/Text/two.xhtml'),
    'quote'=>'Passage 17. The river turned beneath the old stone bridge.'];
$token=['protocol'=>'library-passage','version'=>1,'edition'=>$edition,'point'=>$point];
$review=fn(array $p,string $digest)=>$exchange->withPassage($uid,$id,$source['revision'],$p,
    fn(array $verified)=>$svc->linkedQuotation($uid,$id,$fid,$verified,"First line.\nSecond line.",$digest));
$before=$file->getContent();
$p=$review($token,'');
$fragment=parse_url($p['url'], PHP_URL_FRAGMENT);
check($file->getContent()===$before && str_starts_with($fragment,'library-place=')
    && json_decode(rawurldecode(substr($fragment,14)),true)===$token
    && str_contains($p['citation'],'Section 2'),'review contains a return link for this exact edition and passage');
$wrong=$token;
$wrong['edition']['binding']=str_repeat('0',64);
try { $review($wrong,$p['digest']); throw new RuntimeException('foreign edition accepted'); }
catch (DomainException) { check($file->getContent()===$before,'wrong edition cannot write'); }
$review($token,$p['digest']);
$added=substr($file->getContent(),strlen($before));
$review($token,$p['digest']);
check($file->getContent()===$before.$added && str_contains($added,"    First line.\n    Second line.")
    && str_contains($added,$p['url']),'confirmation retries preserve one multiline quotation and its link');
$store=Server::get(ReadingStateStore::class);
$entries=ReaderAnnotations::read($store,$uid,$id,$source['revision'],false);
$old=['id'=>bin2hex(random_bytes(16)),'kind'=>'bookmark','revision'=>hash('sha256','old edition'),
    'section'=>0,'start'=>0,'end'=>0,'quote'=>'Previous edition','note'=>''];
$store->record($uid,$id,ReaderAnnotations::ADAPTER,$entries['version'],$source['file']->getId(),$source['revision'],
    ['entries'=>ReaderAnnotations::validate([...$entries['entries'],$old])],'',bin2hex(random_bytes(16)),null,0);
check($store->read('different-fixture-user',$id,ReaderAnnotations::ADAPTER)['events']===[],'private account namespace');
