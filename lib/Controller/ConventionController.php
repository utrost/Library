<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Service\{FilingConvention,FilingConventions};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{JSONResponse,RedirectResponse,TemplateResponse};
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\{IRequest,IURLGenerator};

final class ConventionController extends Controller {
    public function __construct(string $appName,IRequest $request,private FilingConventions $rules,private FilingConvention $renderer,private IURLGenerator $urls,private \OCP\IL10N $l10n) {
        parent::__construct($appName,$request);
    }

    #[NoCSRFRequired]
    public function index(int $edit=0,string $owner='',int $after=0,int $fromShelf=0,int $copy=0): TemplateResponse {
        return $this->page($edit,$owner,$after,fromShelf:$fromShelf,copy:$copy);
    }

    private function page(int $edit,string $owner,int $after,string $error='',array $draft=[],int $fromShelf=0,int $copy=0): TemplateResponse {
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
            'settingsUrl'=>$this->urls->linkToRoute('settings.PersonalSettings.index',['section'=>'library']).'#library-root-'.$fromShelf,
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
        try {
            if ($action==='save') $id=$this->rules->save($id,$revision,$name,$this->definition($form));
            elseif ($action==='remove') { $this->rules->remove($id,$revision); $id=0; }
            elseif ($action==='assign' && preg_match('/^(\d+):(\d+)$/D',$assignment,$m)) {
                $id=(int)$m[1];
                $this->rules->assign($root,$generation,$id,(int)$m[2]);
                if ($fromShelf > 0 && $fromShelf === $root) {
                    return new RedirectResponse($this->urls->linkToRoute('settings.PersonalSettings.index', [
                        'section'=>'library', 'assignedShelf'=>$root,
                    ]).'#library-root-'.$root);
                }
            }
            else throw new \InvalidArgumentException('Unknown convention operation');
            return new RedirectResponse($this->urls->linkToRoute('library.convention.index',['edit'=>$id,'owner'=>$owner,'after'=>$after,'fromShelf'=>$fromShelf]));
        } catch (\DomainException|\InvalidArgumentException $e) { return $this->page($id,$owner,$after,$this->message($e->getMessage()),$action==='save' ? ['name'=>$name,'form'=>$form,'revision'=>$revision]:[],$fromShelf); }
    }

    public function preview(array $form=[],string $sample='fiction'): JSONResponse {
        try {
            $rule=$this->definition($form);
            $book=match($sample) {
                'nonfiction'=>['title'=>'Maps of the World','publisher'=>'Field Press','language'=>'de; en','subjects'=>['History','Geography'],'classifications'=>['DDC: 912','LCC: G1021']],
                'standalone'=>['title'=>'A Quiet Harbor','authors'=>['River Collective'],'subjects'=>['Literature']],
                default=>['title'=>'A Wizard of Earthsea','publicationDate'=>'1968','canonicalAuthors'=>[['name'=>'Ursula K. Le Guin','sortName'=>'Le Guin, Ursula K.','familyName'=>'Le Guin']],
                    'series'=>'Earthsea','seriesNumber'=>'01','publisher'=>'Parnassus Press','language'=>'en','subjects'=>['Fantasy','Adventure']],
            };
            $path=$this->renderer->render($rule,$this->renderer->values($book,$rule),'sample.epub');
            return new JSONResponse(['path'=>implode('/',[...($path['folders'] ?? ['Incoming']),$path['name']])]);
        } catch (\DomainException|\InvalidArgumentException $e) { return new JSONResponse(['error'=>$this->message($e->getMessage())],422); }
    }
}
