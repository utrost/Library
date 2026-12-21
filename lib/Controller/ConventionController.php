<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Service\{FilingConvention,FilingConventions,RootService};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{JSONResponse,RedirectResponse,TemplateResponse};
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\{IRequest,IURLGenerator,IUserSession};

final class ConventionController extends Controller {
    public function __construct(string $appName,IRequest $request,private FilingConventions $rules,private FilingConvention $renderer,private IURLGenerator $urls,private \OCP\IL10N $l10n,private RootService $roots,private IUserSession $session) {
        parent::__construct($appName,$request);
    }

    #[NoCSRFRequired]
    public function index(int $edit=0,string $owner='',int $after=0,int $fromShelf=0,int $copy=0,bool $saved=false): TemplateResponse {
        return $this->page($edit,$owner,$after,fromShelf:$this->personalShelf($fromShelf),copy:$copy,saved:$saved);
    }

    private function personalShelf(int $rootId): int {
        $uid = $this->session->getUser()?->getUID();
        return $rootId > 0 && $uid !== null && $this->roots->findRoot($uid, $rootId) !== null ? $rootId : 0;
    }

    private function settingsUrl(int $rootId, string $notice = ''): string {
        if ($rootId > 0) {
            $params = ['section' => 'library'];
            if ($notice !== '') $params[$notice] = $rootId;
            return $this->urls->linkToRoute('settings.PersonalSettings.index', $params) . '#library-root-' . $rootId;
        }
        return $this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'library']) . '#library-filing-conventions';
    }

    private function page(int $edit,string $owner,int $after,string $error='',array $draft=[],int $fromShelf=0,int $copy=0,bool $saved=false): TemplateResponse {
        $data=$this->rules->inventory($owner,max(0,$after));
        $selected=null;
        foreach ($data['rules'] as $r) if ((int)$r['id']===$edit) $selected=$r;
        if ($copy > 0 && !$edit) {
            foreach ($data['rules'] as $original) {
                if ((int)$original['id'] === $copy) {
                    $draft = ['name'=>'', 'form'=>$original['definition'] + ['prefer'=>array_map(
                        static fn(array $values): string => implode('; ', $values), $original['definition']['preferences'] ?? []
                    )]];
                    break;
                }
            }
        }
        $r=new TemplateResponse('library','filing-conventions',$data+['fromShelf'=>$fromShelf,
            'settingsUrl'=>$this->settingsUrl($fromShelf),'copy'=>$copy,'saved'=>$saved && $selected !== null,
            'selected'=>$selected,'draft'=>$draft,'owner'=>$owner,'after'=>$after,'error'=>$error,'token'=>\OCP\Util::callRegister(),
            'tags'=>['title'=>$this->l10n->t('Title'),
                'subtitle'=>$this->l10n->t('Subtitle'),
                'year'=>$this->l10n->t('Publication year'),
                'author'=>$this->l10n->t('First credited author'),
                'author_given_family'=>$this->l10n->t('Author in given name–surname order'),
                'author_last_initial'=>$this->l10n->t('Surname initial (last word if unknown)'),
                'author_sort'=>$this->l10n->t('Author sort name'),
                'author_surname_initial'=>$this->l10n->t('Surname filing initial'),
                'publisher'=>$this->l10n->t('Publisher'),
                'language'=>$this->l10n->t('Language'),
                'subject'=>$this->l10n->t('Subject'),
                'genre'=>$this->l10n->t('Genre'),
                'series'=>$this->l10n->t('Series'),
                'series_number'=>$this->l10n->t('Part in series'),
                'dewey'=>$this->l10n->t('Dewey number'),
                'lcc'=>$this->l10n->t('Library of Congress classification'),
                'extension'=>$this->l10n->t('Original extension')],'index'=>$this->urls->linkToRoute('library.convention.index'),
            'preview'=>$this->urls->linkToRoute('library.convention.preview'),'action'=>$this->urls->linkToRoute('library.convention.update')]);
        if ($error!=='') $r->setStatus(409);
        return $r;
    }

    private function message(string $message): string {
        if (str_starts_with($message,'Unknown template tag: ')) return $this->l10n->t('Unknown template tag %s',[substr($message,22)]);
        if (str_starts_with($message,'Missing filing value: ')) return $this->l10n->t('Missing filing value for %s',[substr($message,22)]);
        return match($message) {
            'Convention changed. Reload and try again.'=>$this->l10n->t('Convention changed. Reload and try again.'),
            'Destination path is too long'=>$this->l10n->t('Destination path is too long'),
            'Enter a convention name'=>$this->l10n->t('Enter a convention name'),
            'Invalid missing-value policy'=>$this->l10n->t('Invalid missing-value policy'),
            'Invalid optional group'=>$this->l10n->t('Invalid optional group'),
            'Invalid or overlong path component'=>$this->l10n->t('Invalid or overlong path component'),
            'Invalid path component'=>$this->l10n->t('Invalid path component'),
            'Invalid path template'=>$this->l10n->t('Invalid path template'),
            'Invalid preferred value'=>$this->l10n->t('Invalid preferred value'),
            'Invalid template'=>$this->l10n->t('Invalid template'),
            'Invalid value preferences'=>$this->l10n->t('Invalid value preferences'),
            'Place the extension at the end of the filename'=>$this->l10n->t('Place the extension at the end of the filename'),
            'Shelf assignment changed. Reload and try again.'=>$this->l10n->t('Shelf assignment changed. Reload and try again.'),
            'Unassign this convention before deleting it.'=>$this->l10n->t('Unassign this convention before deleting it.'),
            'Unknown convention operation'=>$this->l10n->t('Unknown convention operation'),
            'The filename is empty'=>$this->l10n->t('The filename is empty'),
            default=>$message,
        };
    }

    private function definition(array $form): array {
        $pref=[];
        if (!is_array($form['prefer'] ?? [])) throw new \InvalidArgumentException('Invalid value preferences');
        foreach (($form['prefer'] ?? []) as $key=>$v) {
            if (!is_string($v)) throw new \InvalidArgumentException('Invalid preferred value');
            if (trim($v)!=='') $pref[$key]=array_map('trim',explode(';',$v));
        }
        return $this->renderer->validate(['folder'=>$form['folder'] ?? '', 'filename'=>$form['filename'] ?? '',
            'missing'=>$form['missing'] ?? 'hold','fallback'=>$form['fallback'] ?? '', 'preferences'=>$pref]);
    }

    public function update(string $action,int $id=0,int $revision=0,string $name='',array $form=[],int $root=0,int $generation=0,string $assignment='',string $owner='',int $after=0,int $fromShelf=0): RedirectResponse|TemplateResponse {
        $fromShelf = $this->personalShelf($fromShelf);
        try {
            if ($action==='save') {
                $id=$this->rules->save($id,$revision,$name,$this->definition($form));
                if ($fromShelf > 0) return new RedirectResponse($this->settingsUrl($fromShelf, 'savedConventionShelf'));
            }
            elseif ($action==='remove') { $this->rules->remove($id,$revision); $id=0; }
            elseif ($action==='assign' && preg_match('/^(\d+):(\d+)$/D',$assignment,$m)) {
                $id=(int)$m[1];
                $this->rules->assign($root,$generation,$id,(int)$m[2]);
                if ($fromShelf > 0 && $fromShelf === $root) {
                    return new RedirectResponse($this->settingsUrl($root, 'assignedShelf'));
                }
            }
            else throw new \InvalidArgumentException('Unknown convention operation');
            $params = ['edit'=>$id,'owner'=>$owner,'after'=>$after,'fromShelf'=>$fromShelf];
            if ($action === 'save') $params['saved'] = 1;
            return new RedirectResponse($this->urls->linkToRoute('library.convention.index', $params));
        } catch (\DomainException|\InvalidArgumentException $e) { return $this->page($id,$owner,$after,$this->message($e->getMessage()),$action==='save' ? ['name'=>$name,'form'=>$form,'revision'=>$revision]:[],$fromShelf); }
    }

    public function preview(array $form=[],string $sample='fiction'): JSONResponse {
        try {
            $rule=$this->definition($form);
            return new JSONResponse(['path'=>$this->renderer->examplePath($rule,$sample)]);
        } catch (\DomainException|\InvalidArgumentException $e) { return new JSONResponse(['error'=>$this->message($e->getMessage())],422); }
    }
}
