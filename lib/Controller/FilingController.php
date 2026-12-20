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
    private function saveRules(string $uid): array {
        $rules = $this->request->getParam('rules', []);
        if (!is_array($rules) || count($rules)>500) throw new \InvalidArgumentException();
        foreach ($rules as $genre=>$root) {
            if (!is_int($genre) || $genre<1 || !is_int($root) || $root<1) throw new \InvalidArgumentException();
        }
        \OCP\Server::get(\OCP\IConfig::class)->setUserValue($uid,'library','filing_genre_rules',json_encode($rules,JSON_THROW_ON_ERROR));
        return $rules;
    }
    #[NoAdminRequired]
    public function action(string $command,int $rootId=0,string $path='/',string $name='',array $ids=[],string $job='',int $item=0,int $page=1,string $authorLayout='', string $rename='', array $draft=[]): JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404);
        try {
            $previous = $this->request->getParam('previous', []);
            if ($command === 'authorChangePreview' && $this->request->getParam('previousAuthor', 0)) {
                $author = \OCP\Server::get(\OCA\Library\Service\AuthorDirectoryService::class)->profile($uid, (int)$this->request->getParam('previousAuthor'));
                $previous[] = $author['sort_name'];
            }
            $result=match ($command) {
                'inlinePreview'=>$this->files->inlinePreview($uid, $item, $draft, $this->request->getParam('filenameOnly') === true, $rename),
                'browse'=>$this->files->browse($uid,$rootId,$path),
                'recent'=>$this->jobs->recent($uid),
                'itemStatus'=>$this->jobs->itemStatus($uid,$ids),
                'preview'=>$this->jobs->preview($uid,static fn()=>$ids,$rootId,$path,$name,$authorLayout,$rename,(string)$this->request->getParam('convention','')),
                'authorChangePreview'=>$this->jobs->authorChangePreview($uid, $ids, $previous, $job, $this->request->getParam('filenameOnly') === true),
                'reviewedPreview'=>$this->jobs->reviewedShelfPreview($uid,$this->request->getParam('rows',[]),$rename),
                'rules'=>json_decode(\OCP\Server::get(\OCP\IConfig::class)->getUserValue($uid,'library','filing_genre_rules','{}'),true) ?: [],
                'saveRules'=>$this->saveRules($uid),
                'show'=>$this->jobs->show($uid,$job,$page),
                'advance','previewStandardName','confirm','exclude','cancel','retry','undo'=>$this->jobs->control($uid,$job,$command,$item,$page),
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
