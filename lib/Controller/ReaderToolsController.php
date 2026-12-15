<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\{ReadingActivity,ReadingFileAccess,ReadingStateStore,ReaderAnnotations,RustReaderAnnotationImport,FixedPageSource};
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
        private IDBConnection $db, private RootShareService $sharing, private BookNotesService $notes, private IURLGenerator $urls, private \OCA\Library\Reader\PassageExchange $exchange, private \OCA\Library\Service\ArchiveCoverService $workers) {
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

    private function pdfLease(int $item,string $revision): \OCA\Library\Service\SharedFileLease {
        $lease=$this->access->lease($this->uid(),0,$item) ?? throw new NotFoundException();
        if (!FixedPageSource::isPdf($lease->file) || !\OCA\Library\Reader\ReaderSource::supports($lease->file)) throw new NotFoundException();
        if ($revision !== FixedPageSource::revision($lease->file)) throw new \DomainException();
        return $lease;
    }

    #[NoAdminRequired]
    #[\OCP\AppFramework\Http\Attribute\UserRateLimit(limit:30,period:60)]
    public function ocr(int $itemId,string $revision,string $language,string $image): JSONResponse {
        return $this->response(function () use ($itemId,$revision,$language,$image) {
            $lease=$this->pdfLease($itemId,$revision);
            if (!in_array($language,['eng','deu','eng+deu'],true) || strlen($image)>4194304) throw new \InvalidArgumentException();
            $bytes=base64_decode($image,true);
            if (!is_string($bytes) || !str_starts_with($bytes,"\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR") || strlen($bytes)<32) throw new \InvalidArgumentException();
            $dim=unpack('Nwidth/Nheight',substr($bytes,16,8));
            if (min($dim)<1 || max($dim)>4096 || array_product($dim)>4000000) throw new \LengthException();
            $file=tmpfile();
            if (!$file) throw new \LengthException();
            try {
                if (fwrite($file,$bytes)!==strlen($bytes) || !rewind($file)) throw new \LengthException();
                return $this->workers->research('ocr',[$language],$file);
            } finally { fclose($file);$lease->close(); }
        });
    }

    #[NoAdminRequired]
    #[\OCP\AppFramework\Http\Attribute\UserRateLimit(limit:10,period:60)]
    public function annotated(int $itemId,string $revision): \OCP\AppFramework\Http\Response {
        try {
            $lease=$this->pdfLease($itemId,$revision);
            if ($lease->file->getSize()>67108864) throw new \LengthException();
            $entries=ReaderAnnotations::read($this->states,$this->uid(),$itemId,$revision,true)['entries'];
            $marks=array_values(array_filter($entries,static fn ($e) => $e['revision']===$revision && $e['kind']!=='bookmark' && !isset($e['external'])));
            if (!$marks) throw new \LengthException();
            $input=$lease->file->fopen('rb'); $source=tmpfile(); $notes=tmpfile(); $output=tmpfile();
            if (!is_resource($input) || !$source || !$notes || !$output) throw new \LengthException();
            try {
                $size=(int)$lease->file->getSize();
                if (stream_copy_to_stream($input,$source,$size+1)!==$size || !rewind($source)) throw new \LengthException();
                $data=json_encode($marks,JSON_THROW_ON_ERROR);
                if (fwrite($notes,$data)!==strlen($data) || !fflush($notes)) throw new \LengthException();
                $this->workers->research('annotate',[stream_get_meta_data($notes)['uri'],stream_get_meta_data($output)['uri']],$source);
                return new \OCA\Library\Http\AnnotatedPdfResponse($output);
            } finally { fclose($input);fclose($source);fclose($notes);$lease->close(); }
        } catch (NotFoundException|NotPermittedException) { $code=404; }
        catch (\DomainException) { $code=409; }
        catch (\LengthException) { $code=422; }
        return new JSONResponse([], $code, self::HEADERS);
    }

    #[NoAdminRequired]
    public function notebook(string $query='', string $book='', string $kind='', int $after=0): JSONResponse {
        return $this->response(fn() => \OCP\Server::get(\OCA\Library\Reader\AnnotationNotebook::class)
            ->page($this->uid(), trim($query), trim($book), $kind, $after));
    }

    /** Hash only an explicitly requested, currently accessible edition. */
    #[NoAdminRequired]
    public function edition(int $itemId, string $revision): JSONResponse {
        return $this->response(fn()=>$this->exchange->edition($this->uid(),$itemId,$revision));
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function handoff(int $itemId): JSONResponse {
        return $this->response(fn()=>$this->exchange->handoff($this->uid(),$itemId));
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function places(int $itemId,string $revision): JSONResponse {
        return $this->response(fn()=>$this->exchange->places($this->uid(),$itemId,$revision));
    }

    #[NoAdminRequired]
    public function publish(int $itemId,string $revision,string $generation,array $passage): JSONResponse {
        return $this->response(fn()=>$this->exchange->publish($this->uid(),$itemId,$revision,$generation,$passage,'library'));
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
    public function previewRustReader(int $itemId, string $revision, array $records): JSONResponse {
        return $this->response(function () use ($itemId, $revision, $records) {
            $lease = $this->access->lease($this->uid(), 0, $itemId) ?? throw new NotFoundException();
            try {
                if ($revision !== FixedPageSource::revision($lease->file)) throw new \DomainException();
                return ['entries' => RustReaderAnnotationImport::entries($records, $revision)];
            } finally {
                $lease->close();
            }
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
