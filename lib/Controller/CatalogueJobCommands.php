<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Http\CatalogueFilterRequest;
use OCA\Library\Service\FileTagService;
use OCA\Library\Service\FilingJobs;
use OCA\Library\Service\ItemService;
use OCA\Library\Service\SelectedItemIds;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class CatalogueJobCommands {
    public function __construct(
        private IRequest $request,
        private IUserSession $userSession,
        private ItemService $itemService,
        private FileTagService $fileTagService,
        private ?FilingJobs $filingJobs,
    ) {}

    /** @return array<string, mixed> */
    public function previewFilteredFiling(int $rootId,string $path,string $name='',string $authorLayout='', string $rename=''): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 404);
        $filters = CatalogueFilterRequest::fromRequest($this->request);
        if ($filters['tag'] !== '') $filters['taggedFileIds'] = $this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        try {
            $jobs = $this->filingJobs ?? \OCP\Server::get(\OCA\Library\Service\FilingJobs::class);
            $result = $jobs->preview($uid, fn() => $this->itemService->filingSelection($uid, $filters), $rootId, $path, $name, $authorLayout, $rename,(string)$this->request->getParam('convention',''));
            return new JSONResponse($result, 200, ['Cache-Control'=>'private, no-store']);
        } catch (\InvalidArgumentException) { return new JSONResponse(['error'=>'Invalid selection'], 400); }
        catch (\DomainException $error) { return new JSONResponse(['error'=>$error->getMessage()], 409); }
        catch (\OCP\Files\NotPermittedException) { return new JSONResponse(['error'=>'Permission denied'], 403); }
        catch (\OCP\Files\NotFoundException) { return new JSONResponse(['error'=>'File or shelf unavailable'], 404); }
    }

    public function ocrSelection(): JSONResponse {
        $uid=$this->userSession->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404);
        $filters=CatalogueFilterRequest::fromRequest($this->request);
        if ($filters['format']!=='' && strtolower($filters['format'])!=='pdf') return new JSONResponse(['ids'=>[]]);
        $filters['format']='pdf';
        $selected = $this->request->getParam('itemIds');
        $root = $this->request->getParam('ocrRootId');
        if ($selected !== null || $root !== null) {
            if ($selected !== null && $root !== null) return new JSONResponse(['error'=>'Invalid OCR selection'],400);
            if (is_array($selected) && count($selected) > 2000) return new JSONResponse(['error'=>'Select 2000 publications or fewer'],409);
            try {
                $ids = $selected === null ? null : SelectedItemIds::parse($selected);
                $rootId = $root === null ? null : SelectedItemIds::parse([$root])[0];
            } catch (\InvalidArgumentException) {
                return new JSONResponse(['error'=>'Invalid OCR selection'],400);
            }
            $eligible = $this->itemService->scopedOcrSelection($uid, $filters, $ids, $rootId);
            if (count($eligible) > 2000) return new JSONResponse(['error'=>'Narrow your search to 2000 PDFs or fewer'],409);
            return new JSONResponse(['ids'=>$eligible],200,['Cache-Control'=>'private, no-store']);
        }
        if ($filters['tag']!=='') $filters['taggedFileIds']=$this->fileTagService->fileIdsForExactVisibleTag($filters['tag']);
        if ($this->itemService->countCatalogue($uid,$filters)>2000) return new JSONResponse(['error'=>'Narrow your search to 2000 PDFs or fewer'],409);
        return new JSONResponse(['ids'=>$this->itemService->filingSelection($uid,$filters)],200,['Cache-Control'=>'private, no-store']);
    }

    public function namingRun(string $action, string $id='', array $rule=[], int $page=1, string $rowStatus='', int $item=0, bool $remember=false): JSONResponse {
        $uid = $this->userSession->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 404);
        $service = \OCP\Server::get(\OCA\Library\Service\NamingRunService::class);
        try {
            if ($action === 'list') $result = ['runs'=>$service->recent($uid)];
            elseif ($action === 'discover') $result = $service->discover($uid,CatalogueFilterRequest::fromRequest($this->request),$rule,$page);
            else {
                if ($action === 'preview') $id = $service->start($uid,CatalogueFilterRequest::fromRequest($this->request),$rule);
                elseif ($action === 'advance') $service->advance($uid,$id);
                elseif ($action !== 'show') $service->command($uid,$id,$action,$item,$remember);
                $result = $service->detail($uid,$id,$page,$rowStatus);
            }
            return new JSONResponse($result,200,['Cache-Control'=>'private, no-store']);
        } catch (\OutOfBoundsException) { return new JSONResponse([],404); }
        catch (\DomainException|\InvalidArgumentException $e) { return new JSONResponse(['error'=>$e->getMessage()],409); }
    }

    public function fileSync(string $action,string $id='',array $selection=[],int $page=1,string $status='',array $destinations=[],bool $conflicts=false,int $focusItem=0): JSONResponse {
        $uid=$this->userSession->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],404);
        $service=\OCP\Server::get(\OCA\Library\Service\FileSyncRuns::class);
        try {
            if ($action==='list') $result=['runs'=>$service->recent($uid),'fields'=>\OCA\Library\WriteBack\EpubMetadataWriter::syncFields()];
            else {
                if ($action==='syncEdits') $id=$service->syncManualEdits($uid,CatalogueFilterRequest::fromRequest($this->request),$selection['ids'] ?? null);
                elseif ($action === 'previewDirectoryChange') {
                    $field = (string)($selection['field'] ?? '');
                    $books = \OCP\Server::get(\OCA\Library\Service\DirectoryChangeBooks::class)->revisions($uid, $field, $id);
                    $id = $service->create($uid, [], ['fields'=>[$field], 'ids'=>array_keys($books)]);
                }
                elseif ($action === 'previewSubjectEdits') {
                    $ids = \OCP\Server::get(\OCA\Library\Service\CurationJobService::class)->appliedSubjectItems($uid, $id);
                    $id = $service->previewSubjectEdits($uid, $ids);
                }
                elseif ($action==='chooseCredits') $service->chooseCredits($uid,$id,$selection);
                elseif ($action==='chooseFields') $service->chooseFields($uid,$id,$selection);
                elseif ($action==='preview') $id=$service->create($uid,CatalogueFilterRequest::fromRequest($this->request),$selection);
                elseif ($action==='recheck') $id=$service->reviewChanged($uid,$id);
                elseif ($action==='approve' && $conflicts) throw new \DomainException('select_individual_destinations');
                elseif ($action!=='show') $service->command($uid,$id,$action,$destinations);
                $result=$service->detail($uid,$id,$page,$status,$focusItem);
            }
            return new JSONResponse($result,200,['Cache-Control'=>'private, no-store']);
        } catch (\OutOfBoundsException) { return new JSONResponse([],404); }
        catch (\DomainException|\InvalidArgumentException $e) { return new JSONResponse(['error'=>$e->getMessage()],409); }
        catch (\OCP\Lock\LockedException) { return new JSONResponse(['error'=>'worker_busy'],409); }
    }

}
