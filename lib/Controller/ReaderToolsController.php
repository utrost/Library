<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\{ReadingActivity,ReadingFileAccess,ReadingStateStore,ReaderAnnotations,FixedPageSource};
use OCA\Library\Service\{BookNotesService,RootShareService};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\{NoAdminRequired,NoCSRFRequired};
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\{NotFoundException,NotPermittedException};
use OCP\{IDBConnection,IRequest,IURLGenerator,IUserSession};

final class ReaderToolsController extends Controller {
    private const HEADERS = ['Cache-Control'=>'private, no-store'];
    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private ReadingFileAccess $access, private ReadingStateStore $states, private ReadingActivity $activity,
        private IDBConnection $db, private RootShareService $sharing, private BookNotesService $notes, private IURLGenerator $urls) {
        parent::__construct($appName,$request);
    }

    private function uid(): string {
        return $this->session->getUser()?->getUID() ?? throw new NotFoundException();
    }

    private function response(callable $fn): JSONResponse {
        try { return new JSONResponse($fn(),200,self::HEADERS); }
        catch (NotFoundException|NotPermittedException|\OutOfBoundsException) { $code=404; }
        catch (\DomainException|\OCP\Lock\LockedException) { $code=409; }
        catch (\InvalidArgumentException|\LengthException) { $code=422; }
        return new JSONResponse([], $code, self::HEADERS);
    }

    private function metadata(string $uid, int $item, int $grant): array {
        if ($grant) {
            $row = $this->sharing->book($uid,$grant,$item);
        } else {
            $r=$this->db->executeQuery('SELECT title,creators FROM *PREFIX*library_items WHERE user_id=? AND id=?',[$uid,$item]);
            try { $row=$r->fetch(); } finally { $r->closeCursor(); }
        }
        if (!$row) throw new NotFoundException();
        return ['title'=>$row['title'],'author'=>$row['creators']];
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function marks(int $itemId, string $revision, int $grant=0): JSONResponse {
        return $this->response(function () use ($itemId,$revision,$grant) {
            $uid=$this->uid();
            $lease=$this->access->lease($uid,$grant,$itemId) ?? throw new NotFoundException();
            if ($revision !== FixedPageSource::revision($lease->file)) throw new \DomainException();
            return $this->metadata($uid,$itemId,$grant)+ReaderAnnotations::read($this->states,$uid,$itemId,$revision,FixedPageSource::isPdf($lease->file));
        });
    }

    #[NoAdminRequired]
    public function save(int $itemId, string $revision, string $version, array $entries, int $grant=0): JSONResponse {
        return $this->response(function () use ($itemId,$revision,$version,$entries,$grant) {
            $uid=$this->uid();
            $lease=$this->access->lease($uid,$grant,$itemId) ?? throw new NotFoundException();
            if ($revision !== FixedPageSource::revision($lease->file)) throw new \DomainException();
            $point=['entries'=>ReaderAnnotations::validate($entries)];
            if ($grant) $point['grant']=$grant;
            $event=substr(hash('sha256',$version.json_encode($point,JSON_THROW_ON_ERROR)),0,32);
            $next=$this->states->record($uid,$itemId,ReaderAnnotations::ADAPTER,$version,$lease->file->getId(),
                $revision,$point,'',$event,null,0);
            if ($next===null) throw new \DomainException();
            return ['version'=>$next];
        });
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function workspace(string $open=''): JSONResponse {
        return $this->response(function () use ($open) {
            $uid=$this->uid();
            $books=[];
            foreach (array_slice(explode(',',substr($open,0,180)),0,6) as $pair) {
                if (!preg_match('/^([1-9][0-9]{0,9})-([0-9]{1,10})$/D',$pair,$m)) continue;
                $id=(int)$m[1]; $grant=(int)$m[2];
                $lease=$this->access->lease($uid,$grant,$id);
                if (!$lease) continue;
                $epub=strtolower(pathinfo($lease->file->getName(),PATHINFO_EXTENSION))==='epub';
                $url=$this->urls->linkToRoute($epub?'library.reader.show':'library.fixed_reader.show',['itemId'=>$id,'grant'=>$grant]);
                $books[$id]=$this->metadata($uid,$id,$grant)+['url'=>$url,'open'=>true,'id'=>$id,'grant'=>$grant];
                $lease->close();
            }
            foreach ($this->activity->recent($uid,8,true) as $id=>$state) {
                if (isset($books[$id]) || !$state['resumeUrl']) continue;
                $books[$id]=$this->metadata($uid,$id,$state['grant'])+['url'=>$state['resumeUrl'],'open'=>false,'id'=>$id,'grant'=>$state['grant']];
            }
            return array_values($books);
        });
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function notes(int $itemId): JSONResponse {
        return $this->response(fn()=>$this->notes->list($this->uid(),$itemId));
    }

    #[NoAdminRequired]
    public function append(int $itemId, int $fileId, string $text, string $digest=''): JSONResponse {
        return $this->response(fn()=>$this->notes->quotation($this->uid(),$itemId,$fileId,$text,$digest));
    }
}
