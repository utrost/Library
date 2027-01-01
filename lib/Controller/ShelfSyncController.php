<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Service\ManagedShelfSync;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{TemplateResponse,RedirectResponse,JSONResponse};
use OCP\AppFramework\Http\Attribute\{NoAdminRequired,NoCSRFRequired};
use OCP\{IRequest,IURLGenerator,IUserSession};

final class ShelfSyncController extends Controller {
    public function __construct(string $appName,IRequest $request,private IUserSession $session,private IURLGenerator $urls,private ManagedShelfSync $sync, private \OCA\Library\Service\ShelfRelink $relink,
        private \OCA\Library\Service\DirectDiskScan $disk, private \OCA\Library\Service\RootService $roots,
        private \OCP\Files\IRootFolder $files, private \OCP\IGroupManager $groups,
        private \OCP\Lock\ILockingProvider $locks, private \OCA\Library\Service\ScanJobService $scans,
        private \OCP\BackgroundJob\IJobList $jobs, private \OCP\IL10N $l10n) { parent::__construct($appName,$request); }

    private function diskPath(string $uid, int $root): ?string {
        $shelf = $this->roots->findRoot($uid, $root);
        if (!$shelf || !$shelf['enabled']) return null;
        try {
            $home = $this->files->getUserFolder($uid);
            $path = trim($shelf['path'], '/');
            $node = $path === '' ? $home : $home->get($path);
            return $node instanceof \OCP\Files\Folder && $this->disk->supports($node) ? $shelf['path'] : null;
        } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException) {
            return null;
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(int $root,string $filter='attention',int $after=0,int $queued=0,bool $progress=false): TemplateResponse|JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        try {
            if (!$uid) throw new \OutOfBoundsException();
            $data=$this->sync->status($uid,$root,$filter,max(0,$after),$progress);
            $data['progress']=$this->progressSummary($data);
            if ($progress) return new JSONResponse($data['progress']);
            $job=$queued>0 ? $this->scans->getJob($uid,$queued) : null;
            $data['diskJob']=$job && (int)$job['rootId']===$root && $job['scopeType']==='folder' ? $job : null;
            $data['diskAvailable'] = $this->diskPath($uid,$root) !== null;
            $data['diskAdmin'] = $this->groups->isAdmin($uid);
            $data['diskEnabled'] = in_array($root,$this->disk->rootIds(),true);
            $data['diskRefresh'] = $this->disk->lastRefresh($root);
            $data['catalogue'] = $this->urls->linkToRoute('library.page.index');
            $data+=['requestToken'=>\OCP\Util::callRegister(),'filter'=>$filter,'after'=>$after,'action'=>$this->urls->linkToRoute('library.shelfsync.update', ['root'=>$root]),
                'url'=>$this->urls->linkToRoute('library.shelfsync.index',['root'=>$root]), 'settingsUrl'=>$this->settingsUrl($root), 'hasShelf'=>true];
            return new TemplateResponse('library','shelf-sync',$data);
        } catch (\InvalidArgumentException|\OutOfBoundsException) { return $this->error(404, $root); }
    }

    private function progressSummary(array $data): array {
        $counts=$data['counts'];
        $books=array_map('intval',array_column($counts,'books','status')) + $data['attentionCounts'];
        foreach (['indexing','imports','writes','moves'] as $key) $books[$key]=(int)array_sum(array_column($counts,$key));
        $oldest=array_filter(array_column($counts,'oldest'));
        $latest=array_filter(array_column($counts,'latest_progress'));
        $batch=$data['filingBatch'];
        $busy=$batch && (!$batch['discovered'] || !empty($data['filingCounts']['pending']));
        return [
            'books'=>(object)$books,'filing'=>(object)$data['filingCounts'],
            'context'=>implode('/',[$data['policy']['sync_epoch'],$data['policy']['filing_generation'],$batch['id'] ?? '']),
            'filingState'=>!$data['writable'] ? 'readonly' : ($busy ? 'running' : 'ready'),
            'oldest'=>$oldest ? $this->l10n->l('datetime',(int)min($oldest)) : '',
            'latest'=>$latest ? $this->l10n->l('datetime',(int)max($latest)) : '',
        ];
    }

    private function settingsUrl(int $root): string {
        return $this->urls->linkToRoute('settings.PersonalSettings.index', ['section'=>'library'])
            . ($root > 0 ? '#library-root-'.$root : '#library-settings-roots-heading');
    }

    private function error(int $status, int $root = 0): TemplateResponse {
        $uid = $this->session->getUser()?->getUID();
        $hasShelf = $root > 0 && $uid !== null && $this->roots->findRoot($uid, $root) !== null;
        $r=new TemplateResponse('library','shelf-sync', [
            'error'=>$status, 'settingsUrl'=>$this->settingsUrl($hasShelf ? $root : 0), 'hasShelf'=>$hasShelf,
        ]);
        $r->setStatus($status);
        return $r;
    }

    #[NoAdminRequired]
    public function update(int $root,string $action,string $mode='',string $layout='',int $item=0,string $field='',string $choice='',string $token='',string $filter='attention',int $after=0,string $path='',int $generation=0,array $rows=[]): TemplateResponse|RedirectResponse {
        $uid=$this->session->getUser()?->getUID();
        if (!$uid) return $this->error(404);
        try {
            if ($action==='configure') $this->sync->configure($uid,$root,$mode,$layout);
            elseif ($action==='probe-mount') {
                if (!$this->roots->findRoot($uid,$root)) throw new \OutOfBoundsException();
                \OCP\Server::get(\OCA\Library\Service\ShelfMountAccess::class)->probe($uid,$root);
            }
            elseif ($action==='conflict-policy') $this->sync->setConflictPolicy($uid,$root,$choice);
            elseif ($action==='disk-configure' || $action==='disk-scan') {
                if ($action==='disk-configure' && !$this->groups->isAdmin($uid)) return $this->error(403, $root);
                $diskPath = $this->diskPath($uid,$root);
                if ($diskPath === null) return $this->error(404, $root);
                if ($action==='disk-configure') $this->disk->configure($root,$choice==='enabled',$this->locks);
                else {
                    $job=$this->scans->queueFolder($uid,$root,$diskPath);
                    $this->jobs->add(\OCA\Library\BackgroundJob\ScanJob::class,['userId'=>$uid,'jobId'=>$job['id']]);
                    return new RedirectResponse($this->urls->linkToRoute('library.shelfsync.index',['root'=>$root,'queued'=>$job['id'],'filter'=>$filter,'after'=>$after]));
                }
            }
            elseif ($action==='inspect-source') {
                $preview=$this->relink->preview($uid,$root,$item,$path);
                return new TemplateResponse('library','shelf-relink',['preview'=>$preview,'requestToken'=>\OCP\Util::callRegister(),
                    'action'=>$this->urls->linkToRoute('library.shelfsync.update',['root'=>$root]),'filter'=>$filter,'after'=>$after]);
            }
            elseif (in_array($action,['find-moves','relink-moves'],true)) {
                if (!$this->roots->findRoot($uid,$root)) return $this->error(404);
                $result=$this->relink->batch($uid,$root,$rows,$action==='relink-moves');
                return new TemplateResponse('library','shelf-moved-books',$result+['done'=>$action==='relink-moves',
                    'requestToken'=>\OCP\Util::callRegister(),'url'=>$this->urls->linkToRoute('library.shelfsync.index',['root'=>$root,'filter'=>$filter,'after'=>$after]),
                    'action'=>$this->urls->linkToRoute('library.shelfsync.update',['root'=>$root]),'filter'=>$filter,'after'=>$after]);
            }
            elseif ($action==='relink') $this->relink->apply($uid,$root,$item,$path,$token);
            elseif ($action==='apply-convention') $this->sync->applyConvention($uid,$root,$token,$generation);
            elseif ($action==='initial') $this->sync->initialBatch($uid,$root,$choice);
            elseif ($action==='resolve') $this->sync->decide($uid,$root,$item,$field,$choice,$token);
            else throw new \InvalidArgumentException();
            return new RedirectResponse($this->urls->linkToRoute('library.shelfsync.index',['root'=>$root,'filter'=>$filter,'after'=>max(0,$after)]));
        } catch (\OutOfBoundsException) { return $this->error(404, $root); }
        catch (\DomainException|\LengthException|\InvalidArgumentException|\OCP\Files\NotFoundException|\OCP\Files\StorageNotAvailableException|\OCP\Files\NotPermittedException|\OCP\Lock\LockedException) { return $this->error(409, $root); }
    }
}
