<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\{IRequest,IUserSession};
use OCA\Library\Service\{FilingJobs,FilingTransfer};

final class FilingController extends Controller {
    public function __construct(string $appName,IRequest $request,private IUserSession $session,private FilingJobs $jobs,private FilingTransfer $files) {
        parent::__construct($appName,$request);
    }
    #[NoAdminRequired]
    public function action(string $command,int $rootId=0,string $path='/',string $name='',array $ids=[],string $job='',int $item=0,int $page=1): JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404);
        try {
            $result=match ($command) {
                'browse'=>$this->files->browse($uid,$rootId,$path),
                'recent'=>$this->jobs->recent($uid),
                'preview'=>$this->jobs->preview($uid,static fn()=>$ids,$rootId,$path,$name),
                'show'=>$this->jobs->show($uid,$job,$page),
                'advance','confirm','exclude','cancel','retry','undo'=>$this->jobs->control($uid,$job,$command,$item,$page),
                default=>throw new \InvalidArgumentException()
            };
            return new JSONResponse($result,200,['Cache-Control'=>'private, no-store']);
        } catch (\DomainException $e) { return new JSONResponse(['error'=>$e->getMessage()],409); }
        catch (\InvalidArgumentException) { return new JSONResponse(['error'=>'Invalid selection'],400); }
        catch (\OCP\Files\NotPermittedException) { return new JSONResponse(['error'=>'Permission denied'],403); }
        catch (\OutOfBoundsException|\OCP\Files\NotFoundException) { return new JSONResponse(['error'=>'File or shelf unavailable'],404); }
        catch (\OCP\Lock\LockedException) { return new JSONResponse(['error'=>'Busy'],423); }
    }
}
