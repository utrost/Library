<?php
declare(strict_types=1);
namespace OCA\Library\Controller;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{JSONResponse,FileDisplayResponse};
use OCP\AppFramework\Http\Attribute\{NoAdminRequired,NoCSRFRequired};
use OCP\{IRequest,IUserSession};
use OCA\Library\Service\WriteBackService;
use OCA\Library\Exception\MetadataConflictException;
final class WriteBackController extends Controller {
    public function __construct(string $appName,IRequest $request,private IUserSession $session,private WriteBackService $writer) { parent::__construct($appName,$request); }
    private function respond(callable $work): JSONResponse {
        $uid=$this->session->getUser()?->getUID();$headers=['Cache-Control'=>'private, no-store'];
        if ($uid===null) return new JSONResponse(['error'=>'not_found'],404,$headers);
        try { return new JSONResponse($work($uid),200,$headers); }
        catch (MetadataConflictException) { return new JSONResponse(['error'=>'changed'],409,$headers); }
        catch (\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) { return new JSONResponse(['error'=>'not_available'],404,$headers); }
        catch (\OCA\Library\WriteBack\ComplexMetadataException $e) { return new JSONResponse(['error'=>'complex_metadata','field'=>$e->field],422,$headers); }
        catch (\DomainException $e) { return new JSONResponse(['error'=>$e->getMessage()],422,$headers); }
        catch (\InvalidArgumentException|\LengthException) { return new JSONResponse(['error'=>'invalid_or_large'],422,$headers); }
        catch (\OCP\Lock\LockedException) { return new JSONResponse(['error'=>'locked'],409,$headers); }
        catch (\Throwable) { return new JSONResponse(['error'=>'writeback_failed'],500,$headers); }
    }
    #[NoAdminRequired]
    public function preview(int $itemId): JSONResponse { return $this->respond(function($uid) use($itemId) { $fields=$this->request->getParam('fields',[]);if (!is_array($fields)) throw new \InvalidArgumentException();return $this->writer->preview($uid,$itemId,$fields); }); }
    #[NoAdminRequired]
    public function queue(int $itemId): JSONResponse {
        return $this->respond(function($uid) use ($itemId) {
            $fields=$this->request->getParam('fields',[]);
            if (!is_array($fields)) throw new \InvalidArgumentException();
            return ['id'=>\OCP\Server::get(\OCA\Library\Service\FileSyncRuns::class)->queueManualEpub($uid,$itemId,$fields,(string)$this->request->getParam('revision',''))];
        });
    }
    #[NoAdminRequired]
    public function jobs(): JSONResponse {
        return $this->respond(function (string $uid): array {
            $item = $this->request->getParam('itemId');
            $requestedPage = $this->request->getParam('page', 1);
            $scope = $this->request->getParam('scope');
            $page = is_int($requestedPage) || is_string($requestedPage)
                ? filter_var($requestedPage, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>1000]]) : false;
            $itemId = is_int($item) || is_string($item)
                ? filter_var($item, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
            if ($item === null && $scope === 'account') {
                $itemId = 0;
            } elseif ($scope !== null) {
                throw new \InvalidArgumentException('scope');
            }
            if ($itemId === false || $page === false) throw new \InvalidArgumentException('scope');
            return $this->writer->listPage($uid, $itemId, $page);
        });
    }
    #[NoAdminRequired]
    public function action(string $id): JSONResponse { return $this->respond(function($uid) use($id) {
        return match($this->request->getParam('action')) {
            'apply'=>$this->writer->apply($uid,$id),'restore'=>$this->writer->apply($uid,$id,true),
            'delete'=>(function() use($uid,$id) { $this->writer->delete($uid,$id);return ['deleted'=>true]; })(),
            default=>throw new \InvalidArgumentException(),
        };
    }); }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function backup(string $id): FileDisplayResponse|JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404,['Cache-Control'=>'private, no-store']);
        try { $format=$this->writer->backupFormat($uid,$id); $response=new FileDisplayResponse($this->writer->backup($uid,$id),200,['Cache-Control'=>'private, no-store','Content-Type'=>match($format) {'pdf'=>'application/pdf','opf'=>'application/oebps-package+xml','cbz'=>'application/vnd.comicbook+zip','cbr'=>'application/vnd.comicbook-rar',default=>'application/epub+zip'},'X-Content-Type-Options'=>'nosniff']);$response->addHeader('Content-Disposition','attachment; filename="original-book.'.$format.'"');return $response; }
        catch (\DomainException|\OutOfBoundsException|\OCP\Files\NotPermittedException|\OCP\Files\NotFoundException) { return new JSONResponse([],404,['Cache-Control'=>'private, no-store']); }
    }
}
