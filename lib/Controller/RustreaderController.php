<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Reader\{PassageExchange,ReaderConnections};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\{AnonRateLimit,BruteForceProtection,NoCSRFRequired,PublicPage};
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\{NotFoundException,NotPermittedException,StorageNotAvailableException};
use OCP\{IRequest,IUserSession};

final class RustreaderController extends Controller {
    private const HEADERS=['Cache-Control'=>'private, no-store','Vary'=>'Authorization','X-Content-Type-Options'=>'nosniff'];
    public function __construct(string $appName,IRequest $request,private IUserSession $session,
        private ReaderConnections $connections,private PassageExchange $exchange,
        private \OCA\Library\Service\BookNotesService $notes) {
        parent::__construct($appName,$request);
    }

    private function authenticated(int $fileId, callable $action,bool $notes=false): JSONResponse {
        $header=$this->request->getHeader('Authorization');
        $secret=$this->request->getHeader('PHP_AUTH_PW');
        if (stripos($header,'Basic ')===0 && strlen($header)<=512) {
            $raw=base64_decode(substr($header,6),true);
            [, $secret]=array_pad(explode(':',$raw===false?'':$raw,2),2,'');
        }
        $uid=$this->session->getUser()?->getUID() ?? '';
        $device=$notes ? $this->connections->quotations($uid,$secret) : $this->connections->rustreader($uid,$secret);
        if (!$device) {
            $response=new JSONResponse([],401,self::HEADERS+['WWW-Authenticate'=>'Basic realm="Library RustReader"']);
            if ($secret!=='') $response->throttle();
            return $response;
        }
        try {
            $item=$this->exchange->itemForFile($uid,$fileId);
            $result=$action($uid,$item,$device['login']);
            $this->connections->used($device);
            return new JSONResponse($result,200,self::HEADERS);
        } catch (NotFoundException|NotPermittedException|\OutOfBoundsException) { $code=404; }
        catch (\DomainException|\OCP\Lock\LockedException) { $code=409; }
        catch (\LengthException|\InvalidArgumentException) { $code=422; }
        catch (StorageNotAvailableException) { $code=503; }
        return new JSONResponse([], $code, self::HEADERS);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-rustreader')]
    #[AnonRateLimit(limit:120,period:60)]
    public function pull(int $fileId,string $revision): JSONResponse {
        return $this->authenticated($fileId,fn($uid,$item)=>$this->exchange->places($uid,$item,$revision));
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-rustreader')]
    #[AnonRateLimit(limit:60,period:60)]
    public function push(int $fileId,string $revision,string $generation,array $passage): JSONResponse {
        return $this->authenticated($fileId,function($uid,$item,$login) use ($revision,$generation,$passage) {
            if ((int)$this->request->getHeader('Content-Length')>8192) throw new \LengthException();
            return $this->exchange->publish($uid,$item,$revision,$generation,$passage,$login);
        });
    }
    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-rustreader')]
    #[AnonRateLimit(limit:60,period:60)]
    public function notes(int $fileId,string $revision): JSONResponse {
        return $this->authenticated($fileId,function($uid,$item) use ($revision) {
            $this->exchange->edition($uid,$item,$revision);
            return ['notes'=>array_values(array_filter($this->notes->list($uid,$item),static fn($note)=>$note['writable']))];
        },true);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-rustreader')]
    #[AnonRateLimit(limit:60,period:60)]
    public function quote(int $fileId,string $revision,int $noteId,array $passage,string $text,string $digest=''): JSONResponse {
        return $this->authenticated($fileId,function($uid,$item) use ($revision,$noteId,$passage,$text,$digest) {
            if ((int)$this->request->getHeader('Content-Length')>65536) throw new \LengthException();
            return $this->exchange->withPassage($uid,$item,$revision,$passage,
                fn($token)=>$this->notes->linkedQuotation($uid,$item,$noteId,$token,$text,$digest));
        },true);
    }

}
