<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Service\ManagedShelfSync;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{TemplateResponse,RedirectResponse};
use OCP\AppFramework\Http\Attribute\{NoAdminRequired,NoCSRFRequired};
use OCP\{IRequest,IURLGenerator,IUserSession};

final class ShelfSyncController extends Controller {
    public function __construct(string $appName,IRequest $request,private IUserSession $session,private IURLGenerator $urls,private ManagedShelfSync $sync, private \OCA\Library\Service\ShelfRelink $relink) { parent::__construct($appName,$request); }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(int $root,string $filter='attention',int $after=0): TemplateResponse {
        $uid=$this->session->getUser()?->getUID();
        try {
            if (!$uid) throw new \OutOfBoundsException();
            $data=$this->sync->status($uid,$root,$filter,max(0,$after));
            $data+=['requestToken'=>\OCP\Util::callRegister(),'filter'=>$filter,'after'=>$after,'action'=>$this->urls->linkToRoute('library.shelfsync.update', ['root'=>$root]),
                'url'=>$this->urls->linkToRoute('library.shelfsync.index',['root'=>$root]), 'catalogue'=>$this->urls->linkToRoute('library.page.index')];
            return new TemplateResponse('library','shelf-sync',$data);
        } catch (\InvalidArgumentException|\OutOfBoundsException) { return $this->error(404); }
    }

    private function error(int $status): TemplateResponse {
        $r=new TemplateResponse('library','shelf-sync',['error'=>$status]);
        $r->setStatus($status);
        return $r;
    }

    #[NoAdminRequired]
    public function update(int $root,string $action,string $mode='',string $layout='',int $item=0,string $field='',string $choice='',string $token='',string $filter='attention',int $after=0,string $path='',int $generation=0): TemplateResponse|RedirectResponse {
        $uid=$this->session->getUser()?->getUID();
        if (!$uid) return $this->error(404);
        try {
            if ($action==='configure') $this->sync->configure($uid,$root,$mode,$layout);
            elseif ($action==='inspect-source') {
                $preview=$this->relink->preview($uid,$root,$item,$path);
                return new TemplateResponse('library','shelf-relink',['preview'=>$preview,'requestToken'=>\OCP\Util::callRegister(),
                    'action'=>$this->urls->linkToRoute('library.shelfsync.update',['root'=>$root]),'filter'=>$filter,'after'=>$after]);
            }
            elseif ($action==='relink') $this->relink->apply($uid,$root,$item,$path,$token);
            elseif ($action==='apply-convention') $this->sync->applyConvention($uid,$root,$token,$generation);
            elseif ($action==='initial') $this->sync->initialBatch($uid,$root,$choice);
            elseif ($action==='resolve') $this->sync->decide($uid,$root,$item,$field,$choice,$token);
            else throw new \InvalidArgumentException();
            return new RedirectResponse($this->urls->linkToRoute('library.shelfsync.index',['root'=>$root,'filter'=>$filter,'after'=>max(0,$after)]));
        } catch (\OutOfBoundsException) { return $this->error(404); }
        catch (\DomainException|\LengthException|\InvalidArgumentException|\OCP\Files\NotFoundException|\OCP\Files\StorageNotAvailableException|\OCP\Files\NotPermittedException|\OCP\Lock\LockedException) { return $this->error(409); }
    }
}
