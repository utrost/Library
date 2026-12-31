<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Service\{AuthorNameQuality,ImportedCreditReview,MetadataQuality};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\{NoAdminRequired,NoCSRFRequired};
use OCP\AppFramework\Http\JSONResponse;
use OCP\{IRequest,IUserSession};

final class MetadataQualityController extends Controller {
    public function __construct(string $appName,IRequest $request,private IUserSession $session,private MetadataQuality $quality,private AuthorNameQuality $authors,private ImportedCreditReview $credits) {
        parent::__construct($appName,$request);
    }
    private function respond(callable $work): JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        $headers=['Cache-Control'=>'private, no-store'];
        if ($uid===null) return new JSONResponse([],403,$headers);
        try { return new JSONResponse($work($uid),200,$headers); }
        catch (\OutOfBoundsException) { return new JSONResponse([],404,$headers); }
        catch (\InvalidArgumentException) { return new JSONResponse([],422,$headers); }
        catch (\DomainException) { return new JSONResponse([],409,$headers); }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function overview(int $root=0,string $folder='',string $type='',string $formats='',string $formatMode='any',string $queue='',int $page=1): JSONResponse {
        $scope=compact('root','folder','type','formats','formatMode');
        return $this->respond(fn($uid)=>$this->quality->read($uid,$scope,$queue,$page));
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function authors(string $search='',int $after=0,int $before=0): JSONResponse {
        return $this->respond(fn($uid)=>$this->authors->page($uid,$search,$after,$before));
    }
    #[NoAdminRequired]
    public function keepAuthor(int $id,string $token): JSONResponse {
        return $this->respond(function($uid) use($id,$token) {
            $this->authors->keep($uid,$id,$token);
            return ['saved'=>true];
        });
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function importedCredits(string $kind, int $after=0, string $credit=''): JSONResponse {
        return $this->respond(fn($uid)=>$this->credits->page($uid,$kind,$after,$credit));
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function creditBooks(string $kind, int $id, string $credit, int $after=0): JSONResponse {
        return $this->respond(fn($uid)=>$this->credits->books($uid,$kind,$id,$credit,$after));
    }
    #[NoAdminRequired]
    public function keepCredit(string $kind, int $id, string $credit, string $token): JSONResponse {
        return $this->respond(function($uid) use ($kind,$id,$credit,$token) {
            $this->credits->keep($uid,$kind,$id,$credit,$token);
            return ['saved'=>true];
        });
    }
    #[NoAdminRequired]
    public function preferences(int $root,array $pins,string $languages,int $cutoff): JSONResponse {
        return $this->respond(fn($uid)=>$this->quality->saveProfile($uid,$root,$pins,$languages,$cutoff));
    }
    #[NoAdminRequired]
    public function checkFiling(array $scope,int $after=0): JSONResponse {
        return $this->respond(fn($uid)=>$this->quality->checkFiling($uid,$scope,$after));
    }
    #[NoAdminRequired]
    public function keep(array $scope,string $queue,int $id,string $token): JSONResponse {
        return $this->respond(function($uid) use($scope,$queue,$id,$token) {
            $this->quality->keep($uid,$scope,$queue,$id,$token);
            return ['saved'=>true];
        });
    }
}
