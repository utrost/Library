<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Service\OcrWorkflow;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\{IL10N,IRequest,IUserSession};

final class OcrController extends Controller {
    public function __construct(string $appName,IRequest $request,private IUserSession $session,private OcrWorkflow $ocr,private IL10N $l10n) {
        parent::__construct($appName,$request);
    }
    #[NoAdminRequired]
    public function action(string $command,int $item=0,string $quality='',string $etag='',array $ids=[],string $action='',
        string $path='',string $language='',string $batch='',string $task='',string $reviewId='',int $page=1,array $reviews=[]): JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404);
        try {
            $data=match($command) {
                'preferences'=>$this->ocr->preferences($uid),
                'copy'=>['fileId'=>$this->ocr->copyId($uid,$item)],
                'keep-ready'=>$this->ocr->keepReady($uid,$batch,$reviews),
                'replace-ready'=>$this->ocr->replaceReady($uid,$batch,$reviews),
                'recent'=>$this->ocr->recent($uid),
                'show'=>$this->ocr->show($uid,$batch,$page),
                'next-review'=>$this->ocr->nextReview($uid,$batch,$item),
                'detail'=>$this->ocr->detail($uid,$item),
                'mark'=>$this->ocr->mark($uid,$item,$etag,$quality),
                'start'=>$this->ocr->start($uid,$ids,$action,$path,$language),
                'cancel'=>$this->ocr->cancel($uid,$batch),
                'review','retry','reject','keep','replace','restore'=>$this->ocr->decision($uid,$task,$command,$reviewId),
                default=>throw new \InvalidArgumentException()
            };
            return new JSONResponse($data,200,['Cache-Control'=>'private, no-store']);
        } catch (\DomainException|\OCA\Library\Exception\MetadataConflictException $e) {
            $message = match ($e->getMessage()) {
                'pdf_unreadable' => $this->l10n->t('This PDF could not be read. Wait for sync to finish or export it again.'),
                'encrypted_pdf' => $this->l10n->t('This PDF is password-protected and cannot be compared.'),
                'assessment_unavailable' => $this->l10n->t('PDF text assessment is unavailable for this file.'),
                default => $e->getMessage(),
            };
            return new JSONResponse(['error'=>$message],409);
        }
        catch (\OutOfBoundsException|\OCP\Files\NotFoundException) {return new JSONResponse(['error'=>'File unavailable'],404);}
        catch (\OCP\Files\NotPermittedException) {return new JSONResponse(['error'=>'Permission denied'],403);}
        catch (\OCP\Lock\LockedException) {return new JSONResponse(['error'=>'Operation in progress'],423);}
        catch (\InvalidArgumentException) {return new JSONResponse(['error'=>'Invalid selection'],400);}
    }
}
