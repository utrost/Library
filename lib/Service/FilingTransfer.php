<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Metadata\PublicationMetadataService;
use OCP\Files\{File, Folder, IRootFolder, Node};
use OCP\Lock\ILockingProvider;
use OCP\{IConfig, IDBConnection};

final class FilingTransfer {
    public function __construct(private IRootFolder $files, private RootService $roots, private ItemService $items,
        private PublicationMetadataService $metadata, private IDBConnection $db, private IConfig $config,
        private \OCP\Files\IFilenameValidator $names, private FilingFilename $filenames,
        private ILockingProvider $locks,private FilingConventions $conventions,private FilingConvention $renderer) {}

    private function conventionStamp(?array $rule): string {
        return $rule ? $rule['id'].':'.$rule['revision'].':'.$rule['filing_generation'] : '0';
    }

    /** Supply the first credit's recorded name parts before rendering the shelf convention. */
    public function conventionValues(string $uid,array $item,array $definition): array {
        if (isset($item['canonicalAuthors'][0]['id'])) {
            $profile=$this->db->executeQuery('SELECT sort_name,family_name,given_name FROM *PREFIX*library_authors WHERE user_id=? AND id=?',
                [$uid,$item['canonicalAuthors'][0]['id']])->fetchAssociative();
            if ($profile) {
                $item['canonicalAuthors'][0]['sortName']=$profile['sort_name'];
                $item['canonicalAuthors'][0]['familyName']=$profile['family_name'];
                $item['canonicalAuthors'][0]['givenName']=$profile['given_name'];
            }
        }
        return $this->renderer->values($item,$definition);
    }

    public function expectedConventionPath(string $uid,int $id,array $draft): array {
        $item = $this->filingItem($uid,$id);
        $policy = ManagedShelfEvents::policy($this->db,$uid,$id,true);
        $rule = $policy ? $this->conventions->effective($uid,(int)$policy['id']) : null;
        if (!$rule) return ['state'=>'unchanged'];
        $def = $rule['definition'];
        $next = $item;
        foreach (['title','subtitle','publicationDate','publisher','language'] as $key) {
            if (isset($draft[$key]) && is_string($draft[$key])) $next[$key] = $draft[$key];
        }
        foreach (['canonicalAuthors','canonicalSeries','canonicalGenres','subjects','classifications'] as $key) {
            if (!array_key_exists($key,$draft)) continue;
            $values = $draft[$key];
            if (!is_array($values) || !array_is_list($values) || count($values)>500) throw new \InvalidArgumentException();
            foreach ($values as $entry) {
                if (in_array($key,['subjects','classifications'],true)) {
                    if (!is_string($entry) || strlen($entry)>4096) throw new \InvalidArgumentException();
                } elseif (!is_array($entry) || !is_string($entry['name'] ?? null)
                    || strlen($entry['name'])>4096 || array_filter($entry,static fn($v)=>!is_scalar($v) && $v!==null)) {
                    throw new \InvalidArgumentException();
                }
            }
            $next[$key] = $values;
        }
        if (array_key_exists('canonicalSeries',$draft)) {
            $next['series'] = $next['canonicalSeries'][0]['name'] ?? '';
            $next['seriesNumber'] = $next['canonicalSeries'][0]['part'] ?? '';
        }
        if (array_key_exists('canonicalAuthors',$draft)) $next['authors'] = array_column($next['canonicalAuthors'],'name');
        if (array_key_exists('canonicalGenres',$draft)) $next['genre'] = implode('; ',array_column($next['canonicalGenres'],'name'));
        $used = array_flip(FilingConvention::tags($def));
        $before = array_intersect_key($this->conventionValues($uid,$item,$def),$used);
        $after = array_intersect_key($this->conventionValues($uid,$next,$def),$used);
        if ($before === $after) return ['state'=>'unchanged'];
        try {
            $layout = $this->renderer->render($def,$after,basename($item['cachedPath']));
            $folder = $layout['folders'] === null ? dirname($item['cachedPath']) : rtrim($rule['path'],'/').'/'.implode('/',$layout['folders']);
            $target = rtrim($folder,'/').'/'.$layout['name'];
            return ['state'=>$target === $item['cachedPath'] ? 'unchanged' : 'expected','target'=>$target];
        } catch (\DomainException) { return ['state'=>'attention']; }
    }

    /** Pin the deepest existing ancestor. Missing directory components are created only after queueing. */
    private function conventionPlan(string $uid,array $item,array $base,array &$display,array $rule): array {
        $stamp=$this->conventionStamp($rule);
        if (($base['ruleStamp'] ?? '0')!==$stamp) throw new \DomainException('Shelf convention changed');
        $rendered=$this->renderer->render($rule['definition'],$this->conventionValues($uid,$item,$rule['definition']),basename($item['cachedPath']));
        if ($rendered['folders']===null) {
            $d=$base;
        } else {
            $path=rtrim($rule['path'],'/') ?: '/';
            $parent=$this->folder($uid,$base['root'],$path);
            $remaining=[];
            foreach ($rendered['folders'] as $name) {
                if ($remaining || !$parent->nodeExists($name)) { $remaining[]=$name; continue; }
                $child=$parent->get($name);
                if (!$child instanceof Folder || $child->getMountPoint()->getMountPoint()!==$parent->getMountPoint()->getMountPoint()) throw new \DomainException('Destination folder conflict');
                $parent=$child;
            }
            $anchor=$this->path($uid,$parent);
            $d=$this->destination($uid,$base['root'],$anchor,'');
            if ($remaining) {
                $d['path']=rtrim($anchor,'/').'/'.implode('/',$remaining);
                $d['id']=null;
                $d['components']=$remaining;
            }
        }
        $this->checkNestedShelf($uid,$d,$rule);
        $d['ruleStamp']=$stamp;
        $display['destination']=$d;
        $display['conventionBase']=$base;
        $display['ruleStamp']=$stamp;
        $plan=$this->planFile($uid,$item,$d,$display,'',['book'=>$rendered['name']]);
        $this->checkConventionAccess($uid,$plan,$d);
        return $plan;
    }

    private function checkNestedShelf(string $uid,array $d,array $rule): void {
        foreach ($this->roots->listEnabledRoots($uid) as $other) {
            $nested=rtrim($other['path'],'/');
            if ((int)$other['id']!==(int)$d['root'] && strlen($nested)>strlen(rtrim($rule['path'],'/')) &&
                ($d['path']===$nested || str_starts_with($d['path'],$nested.'/'))) throw new \DomainException('Choose the nested shelf');
        }
    }

    private function checkConventionAccess(string $uid,array $plan,array $destination): void {
        $from=$this->folder($uid,$plan['srcRoot'],$plan['srcParent']);
        $to=$this->openDestination($uid,$destination,false);
        if ($from->getId()===$to->getId() && !$plan['crossMount']) return;
        $shares=\OCP\Server::get(\OCP\Share\IManager::class);
        $access=static function(Node $node) use($shares,$uid): array {
            $list=$shares->getAccessList($node,true,true);
            unset($list['users'][$uid]); // The owner's entry describes the node itself.
            return $list;
        };
        $sourceAccess=$access($from);
        $targetAccess=$access($to);
        if ($sourceAccess!=$targetAccess || !empty($sourceAccess['public']) || !empty($targetAccess['public'])) throw new \DomainException('Move would change file access');
        if ($plan['crossMount']) foreach ($plan['parts'] as $part) {
            if ($access($this->file($uid,$part['source']))!=$targetAccess) throw new \DomainException('Move would change file access');
        }
    }

    public function checkConvention(string $uid,int $item,array $plan,array $destination): void {
        $rule=$this->conventions->effective($uid,(int)$destination['root']);
        if (($plan['ruleStamp'] ?? '0')!==$this->conventionStamp($rule)) throw new \DomainException('Shelf convention changed');
        if (!$rule) return;
        $this->checkNestedShelf($uid,$destination,$rule);
        $current=$this->filingItem($uid,$item);
        $rendered=$this->renderer->render($rule['definition'],$this->conventionValues($uid,$current,$rule['definition']),basename($current['cachedPath']));
        $parent=$rendered['folders']===null ? $plan['conventionBase']['path'] : rtrim($rule['path'],'/').'/'.implode('/',$rendered['folders']);
        if (rtrim($parent,'/').'/'.$rendered['name']!==($plan['conventionTarget'] ?? $plan['target'])) throw new \DomainException('Destination changed');
        $this->checkConventionAccess($uid,$plan,$destination);
    }

    private function home(string $uid): Folder { return $this->files->getUserFolder($uid); }
    private function path(string $uid, Node $node): string {
        $path = $this->home($uid)->getRelativePath($node->getPath());
        if (!is_string($path)) throw new \DomainException('Outside your Files');
        return '/'.trim($path,'/');
    }
    private function node(string $uid, string $path): Node { return $this->home($uid)->get(trim($path,'/')); }
    public static function name(string $name): string {
        if ($name === '' || $name !== trim($name) || $name === '.' || $name === '..' || strlen($name)>255
            || preg_match('~[/\\\\\\x00-\\x1f]~u',$name)) throw new \DomainException('Invalid folder name');
        return $name;
    }
    private function folder(string $uid, int $rootId, string $path): Folder {
        $root = $this->roots->findRoot($uid,$rootId);
        if (!$root || !$root['enabled']) throw new \DomainException('Shelf unavailable');
        $base = rtrim($root['path'],'/');
        if ($path !== ($base ?: '/') && !str_starts_with($path,$base.'/')) throw new \DomainException('Outside this shelf');
        foreach (explode('/',trim($path,'/')) as $name) if ($name !== '') self::name($name);
        $folder = $path==='/' ? $this->home($uid) : $this->node($uid,$path);
        if (!$folder instanceof Folder || !$folder->isReadable() || $this->path($uid,$folder)!==$path) throw new \DomainException('Folder unavailable');
        return $folder;
    }
    public function browse(string $uid,int $rootId,string $path): array {
        if ($rootId===0) return ['roots'=>$this->roots->listEnabledRoots($uid)];
        $folder=$this->folder($uid,$rootId,$path);
        $names=[];
        foreach ($folder->getDirectoryListing() as $child) if ($child instanceof Folder && $child->isReadable()) $names[]=$child->getName();
        natcasesort($names);
        $rule=$this->conventions->effective($uid,$rootId);
        return ['folders'=>array_values($names),'writable'=>$folder->isCreatable(),'convention'=>$rule ? ['name'=>$rule['name'],'stamp'=>$this->conventionStamp($rule),'keepFolder'=>$rule['definition']['folder']===''] : null];
    }
    public function destination(string $uid,int $rootId,string $path,string $name): array {
        if (!$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('File locking is required');
        $parent=$this->folder($uid,$rootId,$path);
        $base=rtrim($this->roots->findRoot($uid,$rootId)['path'],'/');
        foreach ($this->roots->listEnabledRoots($uid) as $other) {
            $nested=rtrim($other['path'],'/');
            if ($other['id']!==$rootId && strlen($nested)>strlen($base)
                && ($path===$nested || str_starts_with($path,$nested.'/'))) throw new \DomainException('Choose the nested shelf');
        }
        if (!$parent->isCreatable()) throw new \DomainException('Read-only destination');
        if ($name!=='') {
            self::name($name);
            if (!$this->names->isFilenameValid($name)) throw new \DomainException('Invalid folder name');
            if ($parent->nodeExists($name)) throw new \DomainException('Destination already exists');
        }
        return ['ruleStamp'=>$this->conventionStamp($this->conventions->effective($uid,$rootId)),'root'=>$rootId,'parent'=>$path,'parentId'=>$parent->getId(),'name'=>$name,
            'path'=>$name===''?$path:rtrim($path,'/').'/'.$name,'id'=>$name===''?$parent->getId():null];
    }
    public function openDestination(string $uid,array $d,bool $create): Folder {
        if (!$this->config->getSystemValueBool('filelocking.enabled',true)) throw new \DomainException('File locking is required');
        $parent=$this->folder($uid,$d['root'],$d['parent']);
        if ($parent->getId()!==$d['parentId'] || !$parent->isCreatable()) throw new \DomainException('Destination changed');
        if ($d['id']!==null) {
            $folder=$this->folder($uid,$d['root'],$d['path']);
            if ($folder->getId()!==$d['id'] || !$folder->isCreatable()) throw new \DomainException('Destination changed');
            return $folder;
        }
        if (isset($d['components'])) {
            if (!$create) return $parent;
            $mount=$parent->getMountPoint()->getMountPoint();
            foreach ($d['components'] as $name) {
                self::name($name);
                $child=$parent->nodeExists($name) ? $parent->get($name) : $this->guardedTarget($parent,$name,static fn()=>null,fn()=>$parent->newFolder($name));
                if (!$child instanceof Folder || $child->getMountPoint()->getMountPoint()!==$mount || !$child->isCreatable()) throw new \DomainException('Destination folder changed');
                $parent=$child;
            }
            if ($this->path($uid,$parent)!==$d['path']) throw new \DomainException('Destination changed');
            return $parent;
        }
        if ($parent->nodeExists($d['name'])) throw new \DomainException('Destination already exists');
        if (!$create) return $parent;
        return $this->guardedTarget($parent,$d['name'],static fn()=>null,fn()=>$parent->newFolder($d['name']));
    }
    /** Same-folder rename under the Files source and destination locks. Keeps the file ID and shares. */
    public function renameComic(File $source, string $target, callable $verify): File {
        $parent = $source->getParent();
        return $this->guardedTarget($parent, basename($target), $verify, fn() => $source->move($target));
    }

    private function guardedTarget(Folder $folder,string $name,callable $check,callable $operation,?Folder $sourceParent=null): mixed {
        // Resolve exactly the mount and path that Nextcloud View will lock and write.
        $path=\OC\Files\Filesystem::normalizePath(rtrim($folder->getPath(),'/').'/'.$name);
        $mount=\OCP\Server::get(\OCP\Files\Mount\IMountManager::class)->find($path);
        if ($mount->getMountPoint()!==$folder->getMountPoint()->getMountPoint()) throw new \DomainException('Destination changed');
        $original=$mount->getStorage();
        $target=$mount->getInternalPath($path);
        $entered=false;
        $underLock=function(callable $write) use(&$entered,$check,$sourceParent,$folder) {
            if (!$sourceParent) {
                $check();
                $entered=true;
                return $write();
            }
            // View locks ancestors of both rename paths. Discount our second shared
            // hold on a common parent so the upgrade still rejects other requests.
            $commonParent = str_starts_with(rtrim($folder->getPath(), '/') . '/', rtrim($sourceParent->getPath(), '/') . '/');
            $sourceStorage = $sourceParent->getStorage();
            $parentPath = $sourceParent->getInternalPath();
            if ($commonParent) $sourceStorage->releaseLock($parentPath, ILockingProvider::LOCK_SHARED, $this->locks);
            try {
                $sourceParent->changeLock(ILockingProvider::LOCK_EXCLUSIVE);
                try {
                    $check();
                    $entered=true;
                    return $write();
                } finally {
                    $sourceParent->changeLock(ILockingProvider::LOCK_SHARED);
                }
            } finally {
                if ($commonParent) $sourceStorage->acquireLock($parentPath, ILockingProvider::LOCK_SHARED, $this->locks);
            }
        };
        $mount->wrapStorage(fn($path,$storage)=>new FilingStorageGuard($storage,$target,$underLock));
        try {
            $result=$operation();
            if (!$entered) throw new \DomainException('Destination could not be claimed');
            return $result;
        } finally { $mount->wrapStorage(fn()=>$original); }
    }
    private function snapshot(string $uid,File $node): array {
        return ['path'=>$this->path($uid,$node),'id'=>$node->getId(),'etag'=>$node->getEtag(),'size'=>$node->getSize()];
    }
    private function file(string $uid,array $expected): File {
        $f=$this->node($uid,$expected['path']);
        if (!$f instanceof File || !$f->isReadable() || $this->snapshot($uid,$f)!==$expected) throw new \DomainException('File changed');
        return $f;
    }
    private function otherConsumer(File $opf, ?int $except=null): bool {
        foreach ($opf->getParent()->getDirectoryListing() as $other) {
            if (!$other instanceof File || $other->getId()===$except || $other->getId()===$opf->getId()) continue;
            $ext=strtolower(pathinfo($other->getName(),PATHINFO_EXTENSION));
            if (!in_array($ext,['pdf','epub','cbz','cbr', 'cb7'],true) && !in_array($other->getMimetype(),['application/pdf','application/epub+zip','application/x-cbz','application/vnd.comicbook+zip','application/comicbook+zip'],true)) continue;
            if (!$other->isReadable() || $this->metadata->findOpfSidecar($other)?->getId()===$opf->getId()) return true;
        }
        return false;
    }
    private function companion(File $book): ?File {
        $opf=$this->metadata->findOpfSidecar($book);
        if ($opf && $this->otherConsumer($opf,$book->getId())) throw new \DomainException('Shared OPF needs review');
        return $opf;
    }
    private function checkOpfDestination(Folder $folder,string $name,?int $bookId=null): void {
        $stem=mb_strtolower(pathinfo($name,PATHINFO_FILENAME));
        foreach ($folder->getDirectoryListing() as $other) {
            if (!$other instanceof File || $other->getId()===$bookId) continue;
            $extension=strtolower(pathinfo($other->getName(),PATHINFO_EXTENSION));
            if (!in_array($extension,['epub','cbz','cbr', 'cb7','pdf'],true)) continue;
            if ($stem==='metadata' || $stem===mb_strtolower(pathinfo($other->getName(),PATHINFO_FILENAME))) {
                throw new \DomainException('Destination OPF conflict');
            }
        }
    }
    private function shelfRecipients(string $uid,int $root): array {
        $rows=$this->db->executeQuery("SELECT DISTINCT recipient_user_id FROM *PREFIX*library_root_shares WHERE owner_user_id=? AND root_id=? AND revoked_at IS NULL AND (access_mode='files' OR access_mode IS NULL) ORDER BY recipient_user_id",[$uid,$root]);
        try { return array_column($rows->fetchAll(),'recipient_user_id'); } finally { $rows->closeCursor(); }
    }
    /** Recognise an existing author folder only when its name agrees with an affected credit. */
    public function currentAuthorDestination(string $uid, int $id, array $previous, array &$display, bool $filenameOnly, ?array $item = null): array {
        $item ??= $this->filingItem($uid, $id);
        $display['title'] = $item['title'];
        $display['source'] = $item['cachedPath'];
        $rootId = (int)$this->db->executeQuery('SELECT root_id FROM *PREFIX*library_files WHERE user_id=? AND id=?', [$uid, $item['libraryFileId']])->fetchOne();
        $root = $this->roots->findRoot($uid, $rootId);
        if (!$root || !$root['enabled']) throw new \DomainException('Shelf unavailable');
        $parent = dirname($item['cachedPath']);
        $base = rtrim($root['path'], '/') ?: '/';
        if ($this->conventions->effective($uid,$rootId)) return $this->destination($uid,$rootId,$parent,'');
        $fields = $this->filenameFields($uid, $item);
        if (!$filenameOnly && !$fields['author']) throw new \DomainException('Author required for filing');
        $names = array_merge($previous, [$fields['author'], $fields['authorSort']]);
        foreach ($previous as $name) {
            if (!str_contains($name, ',') && preg_match('/^(.+)\\s+(\\S+)$/uD', $name, $parts)) $names[] = $parts[2] . ', ' . $parts[1];
        }
        $directory = basename($parent);
        if (!$filenameOnly && $parent !== $base && in_array($directory, $names, true)) {
            $parent = dirname($parent);
            $initial = mb_strtoupper(mb_substr(\Normalizer::normalize($directory, \Normalizer::FORM_D) ?: $directory, 0, 1));
            if ($parent !== $base && basename($parent) === (preg_match('/^[A-Z0-9]$/D', $initial) ? $initial : '#')) {
                $display['refileLayout'] = 'initial';
                $parent = dirname($parent);
            } else {
                $display['refileLayout'] = 'name';
            }
        }
        $dest = $this->destination($uid, $rootId, $parent, '');
        $dest['rename'] = 'current-shelf';
        if (isset($display['refileLayout'])) $dest['authorLayout'] = $display['refileLayout'];
        else $display['destination'] = $dest;
        return $dest;
    }

    public function inlineOrigin(string $uid, array $item): array {
        $names = [];
        foreach (['name','initial'] as $layout) {
            try { $names[] = $this->authorRoute($uid, $item, $layout, false)['name']; }
            catch (\DomainException) { /* A book can gain its first author here. */ }
        }
        return $names;
    }

    /** Preview from a draft without persisting an author, folder or filing job. */
    public function inlinePreview(string $uid, int $id, array $draft, bool $filenameOnly, string $mode, ?array $previous = null, bool $numberCollisions = true): array {
        $item = $this->filingItem($uid, $id);
        $previous ??= $this->inlineOrigin($uid, $item);
        if (!in_array($mode, ['current-shelf', 'author-title-year','convention'], true)) throw new \InvalidArgumentException();
        foreach (['title','publicationDate','subtitle','series','seriesNumber','language','genre','publisher','isbn'] as $field) {
            if (!array_key_exists($field, $draft)) continue;
            if (!is_string($draft[$field]) || strlen($draft[$field]) > 4096) throw new \InvalidArgumentException();
            $item[$field] = trim($draft[$field]);
        }
        if (array_key_exists('author', $draft)) {
            $author = $draft['author'];
            if (!is_array($author) || !is_string($author['name'] ?? null) || strlen($author['name']) > 1024) throw new \InvalidArgumentException();
            if (!empty($author['id'])) {
                $author = $this->db->executeQuery('SELECT id,display_name AS name FROM *PREFIX*library_authors WHERE id=? AND user_id=? AND merged_into IS NULL',
                    [(int)$author['id'], $uid])->fetchAssociative();
                if (!$author) throw new \DomainException('Author changed after preview');
            }
            $item['canonicalAuthors'] = [$author];
            $item['authors'] = [];
        }
        $display = ['inlineRename'=>$mode, 'numberCollisions'=>$numberCollisions];
        try {
            $base = $this->currentAuthorDestination($uid, $id, $previous, $display, $filenameOnly, $item);
            $base['rename'] = $mode;
            $rule=$this->conventions->effective($uid,$base['root']);
            $plan=$rule ? $this->conventionPlan($uid,$item,$base,$display,$rule) : (isset($base['authorLayout'])
                ? $this->planByAuthor($uid,$id,$base,$display,$item)
                : $this->planFile($uid,$item,$base,$display,$mode));
            return ['state'=>'ready','source'=>$plan['source'],'target'=>$plan['target'],'numbered'=>isset($plan['conventionTarget']),'accessChanges'=>!empty($plan['gains']) || !empty($plan['losses']), 'approval'=>self::inlineApproval($plan + $display)];
        } catch (\DomainException|\InvalidArgumentException $error) {
            return ['state'=>$error->getMessage() === 'Already here' ? 'already' : 'blocked',
                'source'=>$display['source'] ?? $item['cachedPath'],'target'=>$display['target'] ?? null,
                'reason'=>$display['renameSkipped'] ?? $error->getMessage()];
        }
    }

    public static function inlineApproval(array $plan): string {
        return hash('sha256', json_encode([$plan['source'], $plan['target'], $plan['parts'], $plan['srcParentId'],
            $plan['destination']['parentId'], $plan['destination']['id'], $plan['gains'], $plan['losses'], $plan['crossMount'],...(!empty($plan['conventionBase']) ? [$plan['ruleStamp']] : [])], JSON_THROW_ON_ERROR));
    }

    public function checkCurrentAuthorDestination(string $uid, int $id, array $plan): void {
        $item = $this->filingItem($uid, $id);
        $proposal = $this->filenames->plan($uid, $plan['destination'], $plan['inlineRename'] ?? 'current-shelf', $this->filenameFields($uid, $item), basename($item['cachedPath']));
        if ($proposal['reason'] !== null || $proposal['name'] !== basename($plan['conventionTarget'] ?? $plan['target'])) throw new \DomainException('Destination changed');
    }

    public function planByAuthor(string $uid, int $id, array $base, array &$display, ?array $item = null): array {
        $item ??= $this->filingItem($uid, $id);
        $display['title'] = $item['title'];
        $display['source'] = $item['cachedPath'];
        if ($rule=$this->conventions->effective($uid,$base['root'])) return $this->conventionPlan($uid,$item,$base,$display,$rule);
        $display['authorRoute'] = $route = $this->authorRoute($uid, $item, $base['authorLayout']);
        $parent = $this->openDestination($uid, $base, false);
        if (isset($route['initial'])) {
            $display['target'] = rtrim($base['path'], '/') . '/' . $route['initial'] . '/' . $route['name'] . '/' . basename($item['cachedPath']);
            if (!$parent->nodeExists($route['initial'])) throw new \DomainException('Author initial folder unavailable');
            $parent = $parent->get($route['initial']);
            if (!$parent instanceof Folder) throw new \DomainException('Author initial folder unavailable');
        }
        $path = $this->path($uid, $parent);
        $name = $route['name'];
        if ($parent->nodeExists($name)) {
            if (!$parent->get($name) instanceof Folder) throw new \DomainException('Destination already exists');
            $path = rtrim($path, '/') . '/' . $name;
            $name = '';
        }
        $display['destination'] = $this->destination($uid, $base['root'], $path, $name);
        return $this->planFile($uid, $item, $display['destination'], $display, $base['rename'] ?? '');
    }

    public function checkAuthorRoute(string $uid, int $id, string $layout, array $reviewed): void {
        $current = $this->authorRoute($uid, $this->filingItem($uid, $id), $layout);
        // Background author linking can assign a canonical ID without changing the reviewed folder.
        if ($current['name'] !== $reviewed['name'] || ($current['initial'] ?? null) !== ($reviewed['initial'] ?? null)) {
            throw new \DomainException('Author changed after preview');
        }
    }

    private function authorRoute(string $uid, array $item, string $layout, bool $forFolder = true): array {
        $author = $item['canonicalAuthors'][0] ?? [];
        $name = trim((string)($author['name'] ?? $item['authors'][0] ?? ''));
        if ($name === '' || in_array(mb_strtolower($name), ['unknown', 'unbekannt'], true)) throw new \DomainException('Author required for filing');
        $route = ['name' => $name];
        if ($layout === 'initial') {
            $profile = isset($author['id']) ? $this->db->executeQuery('SELECT sort_name,family_name,given_name FROM *PREFIX*library_authors WHERE user_id=? AND id=?',
                [$uid, $author['id']])->fetchAssociative() : [];
            $sort = trim((string)($profile['sort_name'] ?? $name));
            if (str_contains($sort, ',')) {
                $name = $sort;
            } elseif (!empty($profile['family_name']) && !empty($profile['given_name'])) {
                $name = $profile['family_name'] . ', ' . $profile['given_name'];
            } elseif (preg_match('/^(.+)\s+(\S+)$/uD', $name, $parts)) {
                $name = $parts[2] . ', ' . trim($parts[1]);
            }
            $initial = mb_strtoupper(mb_substr(\Normalizer::normalize($name, \Normalizer::FORM_D) ?: $name, 0, 1));
            $route['initial'] = preg_match('/^[A-Z0-9]$/D', $initial) ? $initial : '#';
            $route['name'] = $name;
        }
        if ($forFolder) {
            self::name($route['name']);
            if (!$this->names->isFilenameValid($route['name'])) throw new \DomainException('Invalid folder name');
        }
        return $route;
    }

    private function filingItem(string $uid, int $id): array {
        $item = $this->items->findItem($uid, $id);
        if (!$item || !empty($item['markedForDeletionAt'])) throw new \DomainException('Book unavailable');
        return $item;
    }

    public function plan(string $uid,int $id,array $d,array &$display=[]): array {
        $undoNames = [];
        foreach ($display['undoParts'] ?? [] as $kind => $part) $undoNames[$kind] = basename($part['source']['path']);
        $book=$this->filingItem($uid,$id);
        $rule=$this->conventions->effective($uid,$d['root']);
        if (!$undoNames && ($d['ruleStamp'] ?? '0')!==$this->conventionStamp($rule)) throw new \DomainException('Shelf convention changed');
        if (!$undoNames && $rule) return $this->conventionPlan($uid,$book,$d,$display,$rule);
        return $this->planFile($uid,$book,$d,$display,$d['rename'] ?? '',$undoNames);
    }

    private function filenameFields(string $uid, array $item): array {
        $author = trim((string)($item['canonicalAuthors'][0]['name'] ?? $item['authors'][0] ?? ''));
        $authorSort = '';
        try { $authorSort = $this->authorRoute($uid, $item, 'initial', false)['name']; }
        catch (\DomainException) { $author = ''; }
        $year = substr((string)($item['publicationDate'] ?? ''), 0, 4);
        $fields = ['author'=>$author, 'authorSort'=>$authorSort, 'year'=>preg_match('/^[0-9]{4}$/D', $year) && $year !== '0000' ? $year : ''];
        foreach (['title','subtitle','series','seriesNumber','language','genre','publisher','isbn'] as $key) $fields[$key] = trim((string)($item[$key] ?? ''));
        return $fields;
    }

    private function planFile(string $uid,array $item,array $d,array &$display,string $rename='',array $approvedNames=[]): array {
        $display['title']=$item['title'];
        $display['source']=$item['cachedPath'];
        $display['target']=rtrim($d['path'],'/').'/'.basename($item['cachedPath']);
        $book=$this->node($uid,$item['cachedPath']);
        if (!$book instanceof File || $book->getId()!==(int)$item['fileId']) throw new \DomainException('Source changed');
        $srcRoot=(int)$this->db->executeQuery('SELECT root_id FROM *PREFIX*library_files WHERE user_id=? AND id=?',[$uid,$item['libraryFileId']])->fetchOne();
        $parent=$this->folder($uid,$srcRoot,$this->path($uid,$book->getParent()));
        $sourceEmbedded=ShelfDirection::embedded($this->roots->findRoot($uid,$srcRoot)['syncMode'] ?? 'legacy');
        $destEmbedded=ShelfDirection::embedded($this->roots->findRoot($uid,(int)$d['root'])['syncMode'] ?? 'legacy');
        $sourceName = $book->getName();
        $name = $approvedNames['book'] ?? $sourceName;
        unset($display['renameSkipped']);
        if ($rename !== '' && !$approvedNames) {
            if (strtolower(pathinfo($sourceName, PATHINFO_EXTENSION)) === 'opf') {
                $display['renameSkipped'] = 'sidecar';
            } else {
                $proposal = $this->filenames->plan($uid, $d, $rename, $this->filenameFields($uid, $item), $sourceName);
                $name = $proposal['name'];
                if ($proposal['reason'] !== null) $display['renameSkipped'] = $proposal['reason'];
            }
        }
        if (($rename === 'current-shelf' || isset($display['inlineRename'])) && isset($display['renameSkipped'])) throw new \DomainException('Filename convention needs review');
        $display['target'] = rtrim($d['path'], '/') . '/' . $name;
        $sameFolder = $this->path($uid, $parent) === $d['path'];
        if ($sameFolder && $sourceName === $name) throw new \DomainException('Already here');
        $folder = $this->openDestination($uid, $d, false);
        $numbered = [];
        if (!empty($display['numberCollisions']) && $d['id'] !== null && $folder->nodeExists($name)
            && $folder->get($name) instanceof File && strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'opf') {
            $numbered['conventionTarget'] = $display['target'];
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $stem = pathinfo($name, PATHINFO_FILENAME);
            for ($n = 2; $n <= 100; $n++) {
                $suffix = ' (' . $n . ')' . ($extension === '' ? '' : '.' . $extension);
                $name = mb_strcut($stem, 0, 255 - strlen($suffix), 'UTF-8') . $suffix;
                if ($sameFolder && $sourceName === $name) throw new \DomainException('Already here');
                if (!$folder->nodeExists($name) && ($destEmbedded || !$folder->nodeExists(pathinfo($name, PATHINFO_FILENAME) . '.opf'))) break;
                if ($n === 100) throw new \DomainException('Destination filename or OPF conflict');
            }
            $display['target'] = rtrim($d['path'], '/') . '/' . $name;
        }
        $opfName = $approvedNames['opf'] ?? (pathinfo($name, PATHINFO_FILENAME) . '.opf');
        $standalone = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'opf';
        if ($standalone && ($sourceEmbedded || $destEmbedded)) throw new \DomainException('unsupported_format');
        if ($standalone && $this->otherConsumer($book)) throw new \DomainException('Shared OPF needs review');
        $owner = $book->getOwner(); $destOwner = $folder->getOwner();
        if ($owner instanceof \OCP\IUser && $destOwner instanceof \OCP\IUser && $owner->getUID() !== $destOwner->getUID()) {
            throw new \DomainException('Move would change file ownership');
        }
        $parts = [];
        $companion = $sourceEmbedded || $destEmbedded ? null : $this->companion($book);
        if ($d['id'] !== null) {
            $bookId = $sameFolder ? $book->getId() : null;
            if ($standalone || $companion) $this->checkOpfDestination($folder, $standalone ? $name : $opfName, $bookId);
            $owned = $sameFolder ? [$bookId, $companion?->getId()] : [];
            $targets = $destEmbedded ? [$name] : array_unique([$name, $opfName, 'metadata.opf', pathinfo($name, PATHINFO_FILENAME) . '.opf']);
            foreach ($targets as $target) {
                if ($folder->nodeExists($target) && !in_array($folder->get($target)->getId(), $owned, true)) {
                    throw new \DomainException('Destination filename or OPF conflict');
                }
            }
        }
        $sourceAccess=$this->shelfRecipients($uid,$srcRoot);
        $destinationAccess=$this->shelfRecipients($uid,$d['root']);
        foreach (array_filter(['book'=>$book,'opf'=>$companion]) as $kind=>$file) {
            if (!$file->isReadable() || !$file->isDeletable()) throw new \DomainException('Read-only source');
            $parts[$kind]=['source'=>$this->snapshot($uid,$file),'name'=>$kind==='book'?$name:$opfName];
        }
        return $numbered + ['title'=>$item['title'],'fileRow'=>(int)$item['libraryFileId'],'srcRoot'=>$srcRoot,'srcParent'=>$this->path($uid,$parent),
            'srcParentId'=>$parent->getId(),'crossMount'=>$book->getMountPoint()->getMountPoint()!==$folder->getMountPoint()->getMountPoint(),
            'gains'=>array_values(array_diff($destinationAccess,$sourceAccess)), 'losses'=>array_values(array_diff($sourceAccess,$destinationAccess)),
            'source'=>$item['cachedPath'],'target'=>rtrim($d['path'],'/').'/'.$name,'parts'=>$parts];
    }

    private function digest(File $file): string {
        return $this->streamDigest($file->fopen('rb'),$file->getSize());
    }
    private function streamDigest(mixed $stream,int $size): string {
        if (!is_resource($stream)) throw new \DomainException('Cannot read book');
        try {
            $ctx=hash_init('sha256'); $bytes=hash_update_stream($ctx,$stream);
            if ($bytes!==$size) throw new \DomainException('Incomplete transfer');
            return hash_final($ctx);
        } finally { fclose($stream); }
    }
    /** A cross-mount copy stays outside the catalogue until its bytes are verified.
     * If a worker dies before recording the new ID, never claim that file by name.
     */
    private function stage(string $uid,Folder $folder,File $source,array &$part,callable $save): File {
        if (isset($part['stage'])) return $this->file($uid,$part['stage']);
        if (isset($part['tempName']) && $folder->nodeExists($part['tempName'])) {
            $part['unverified'][]=$part['tempName'];
        }
        $part['tempName']='.library-filing-'.bin2hex(random_bytes(16)).'.tmp';
        $save();
        $name=$part['tempName'];
        $stage=$this->guardedTarget($folder,$name,fn()=>$this->file($uid,$part['source']),
            fn()=>$source->copy(rtrim($folder->getPath(),'/').'/'.$name));
        $part['stage']=$this->snapshot($uid,$stage);
        $save();
        return $stage;
    }
    private function verifiedStage(string $uid,Folder $folder,File $source,array &$part,callable $save): File {
        $stage=$this->stage($uid,$folder,$source,$part,$save);
        $sourceHash=$this->digest($source);
        try {
            if ($sourceHash===$this->digest($stage)) return $stage;
        } catch (\DomainException|\InvalidArgumentException $error) {
            if ($error->getMessage()!=='Incomplete transfer') throw $error;
        }

        // Retire only the exact temporary file allocated for this operation.
        $this->deleteChecked($stage,fn()=>$this->file($uid,$part['stage']));
        unset($part['stage'],$part['tempName']);
        $save();
        throw new \DomainException('Transfer verification failed');
    }

    private function deleteChecked(File $file,callable $check,?Folder $parent=null): void {
        $mount=$file->getMountPoint();
        $original=$mount->getStorage();
        $path=$file->getInternalPath();
        $mount->wrapStorage(fn($unused,$storage)=>new DeletionStorageGuard($storage,static function($actual,$isFolder,$operation) use($check,$path,$parent,$original) {
            if ($actual!==$path) return $operation();
            if ($parent) $parent->changeLock(ILockingProvider::LOCK_EXCLUSIVE);
            try {
                $check($original);
                return $operation();
            } finally {
                if ($parent) $parent->changeLock(ILockingProvider::LOCK_SHARED);
            }
        }));
        try { $file->delete(); } finally { $mount->wrapStorage(fn()=>$original); }
    }

    private function verifiedMovedFile(Folder $folder,string $name,?array $expected): File {
        $moved=$folder->get($name);
        if (!$moved instanceof File || $moved->getId()!==($expected['id'] ?? null)) throw new \DomainException('Destination already exists');
        if ($moved->getSize()!==$expected['size'] || $moved->getEtag()!==$expected['etag']) throw new \DomainException('Moved file changed');
        return $moved;
    }

    /** Persist every completed filesystem step before advancing to the next one. */
    public function execute(string $uid,int $id,array $d,array &$p,callable $checkpoint): void {
        $folder=$this->openDestination($uid,$d,false);
        if ($d['id']===null) throw new \LogicException('Unconfirmed folder');
        $parent=$this->folder($uid,$p['srcRoot'],$p['srcParent']);
        if ($parent->getId()!==$p['srcParentId']) throw new \DomainException('Source folder changed');
        $stem=pathinfo($p['parts']['book']['name'],PATHINFO_FILENAME);
        $own=array_filter([$p['parts']['book']['dest']['id']??null,$p['parts']['opf']['dest']['id']??null,
            $p['parts']['book']['stage']['id']??null,$p['parts']['opf']['stage']['id']??null]);
        if (!$p['crossMount']) {
            foreach ($p['parts'] as $part) $own[]=$part['source']['id'];
        }
        $destEmbedded=ShelfDirection::embedded($this->roots->findRoot($uid,(int)$d['root'])['syncMode'] ?? 'legacy');
        $sourceEmbedded=ShelfDirection::embedded($this->roots->findRoot($uid,(int)$p['srcRoot'])['syncMode'] ?? 'legacy');
        if (($sourceEmbedded || $destEmbedded) && isset($p['parts']['opf'])) throw new \DomainException('Sidecars changed');
        foreach ($destEmbedded ? [] : array_unique(['metadata.opf',$stem.'.opf',$p['parts']['opf']['name'] ?? $stem.'.opf']) as $opf) {
            if ($folder->nodeExists($opf) && !in_array($folder->get($opf)->getId(),$own,true)) throw new \DomainException('Destination OPF conflict');
        }
        if (empty($p['started'])) {
            $display = [];
            $fresh = $this->planFile($uid, $this->filingItem($uid, $id), $d, $display, '', array_map(static fn ($part) => $part['name'], $p['parts']));
            if ($fresh['gains']!==$p['gains'] || $fresh['losses']!==$p['losses']) throw new \DomainException('Shelf access changed');
            if ($fresh['parts']!==$p['parts'] || $fresh['fileRow']!==$p['fileRow'] || $fresh['srcRoot']!==$p['srcRoot'] || $fresh['crossMount']!==$p['crossMount']) throw new \DomainException('Book or sidecar changed');
            $p['started']=true; $checkpoint($p);
        } else {
            $sourceAccess=$this->shelfRecipients($uid,$p['srcRoot']);
            $destinationAccess=$this->shelfRecipients($uid,$d['root']);
            if (array_values(array_diff($destinationAccess,$sourceAccess))!==$p['gains']
                || array_values(array_diff($sourceAccess,$destinationAccess))!==$p['losses']) {
                throw new \DomainException('Shelf access changed');
            }
        }
        foreach ($p['parts'] as $kind=>&$part) {
            $name=$part['name'];
            if (isset($part['dest'])) { $this->file($uid,$part['dest']); continue; }
            if ($folder->nodeExists($name)) {
                $moved=$this->verifiedMovedFile($folder,$name,$p['crossMount'] ? ($part['stage'] ?? null) : $part['source']);
            } else {
                $src=$this->file($uid,$part['source']);
                if (!$src->isDeletable()) throw new \DomainException('Read-only source');
                $path=rtrim($folder->getPath(),'/').'/'.$name;
                $transferSource=$src;
                if ($p['crossMount']) {
                    $transferSource=$this->verifiedStage($uid,$folder,$src,$part,function() use(&$p,$checkpoint) { $checkpoint($p); });
                }
                $check=function() use($uid,$part,$kind,$folder,$p) {
                    $this->file($uid,$part['source']);
                    if (isset($part['stage'])) $this->file($uid,$part['stage']);
                    if ($kind==='opf' || strtolower(pathinfo($part['name'],PATHINFO_EXTENSION))==='opf') {
                        $this->checkOpfDestination($folder,$part['name'],$p['parts']['book']['dest']['id'] ?? null);
                        if ($this->otherConsumer($this->file($uid,$part['source']),$p['parts']['book']['source']['id'])) throw new \DomainException('Shared OPF needs review');
                    }
                };
                $isOpf=strtolower(pathinfo($name,PATHINFO_EXTENSION))==='opf';
                // The native rename removes the source. Keep a new sibling from acquiring its OPF in between.
                $sourceParent=$isOpf && !$p['crossMount'] ? $parent : null;
                try {
                    $moved=$this->guardedTarget($folder,$name,$check,fn()=>$transferSource->move($path),$sourceParent);
                } catch (\DomainException $error) {
                    if ($error->getMessage()!=='Destination could not be claimed' || $p['crossMount'] || $isOpf
                        || $parent->nodeExists(basename($part['source']['path'])) || !$folder->nodeExists($name)) throw $error;
                    $moved=$this->verifiedMovedFile($folder,$name,$part['source']);
                }
            }
            $part['dest']=$this->snapshot($uid,$moved);
            $checkpoint($p);
        }
        unset($part);
        $locks=[]; $verified=[];
        try {
            foreach ($p['parts'] as $kind=>$part) {
                $target=$this->file($uid,$part['dest']); $target->lock(ILockingProvider::LOCK_SHARED); $locks[]=$target;
                $this->file($uid,$part['dest']);
                if ($p['crossMount'] && empty($part['removed']) && $this->home($uid)->nodeExists(ltrim($part['source']['path'],'/'))) {
                    $src=$this->file($uid,$part['source']);
                    $verified[$kind]=$this->digest($target);
                    if ($this->digest($src)!==$verified[$kind]) throw new \DomainException('Transfer verification failed');
                } elseif ($p['crossMount'] && empty($p['linked'])) throw new \DomainException('Source unavailable before verification');
            }
            if (empty($p['linked'])) {
                $this->relink($uid,$id,$d,$p);
                $p['linked']=true; $checkpoint($p);
            }
            if ($p['crossMount']) {
                // Remove the exclusive sidecar last. Recheck whether another book now uses it.
                foreach ($p['parts'] as $kind=>&$part) {
                    if (!empty($part['removed'])) continue;
                    if ($this->home($uid)->nodeExists(ltrim($part['source']['path'],'/'))) {
                        $src=$this->file($uid,$part['source']);
                        if (!$src->isDeletable()) throw new \DomainException('Source cleanup pending');
                        $opf=strtolower(pathinfo($src->getName(),PATHINFO_EXTENSION))==='opf';
                        $this->deleteChecked($src,function($storage) use($uid,$part,$kind,$src,$opf,$verified) {
                            $this->file($uid,$part['source']);
                            // Read through the user's storage under View's exclusive source lock.
                            $hash=$this->streamDigest($storage->fopen($src->getInternalPath(),'rb'),$part['source']['size']);
                            if ($hash!==($verified[$kind] ?? null)) throw new \DomainException('Source changed');
                            if ($opf && $this->otherConsumer($src)) throw new \DomainException('Shared OPF needs review');
                        },$opf ? $parent : null);
                    }
                    $part['removed']=true; $checkpoint($p);
                }
                unset($part);
            }
        } finally { foreach (array_reverse($locks) as $target) $target->unlock(ILockingProvider::LOCK_SHARED); }
    }
    private function relink(string $uid,int $id,array $d,array $p): void {
        $dest=$p['parts']['book']['dest']; $old=$p['parts']['book']['source'];
        $this->db->beginTransaction();
        try {
            RootLifetimeGuard::lock($this->db,$uid,$d['root']);
            $this->db->executeStatement('UPDATE *PREFIX*library_files SET root_id=?,file_id=?,cached_path=?,etag=?,scan_status=?,updated_at=? WHERE user_id=? AND id=? AND file_id=? AND cached_path=?',
                [$d['root'],$dest['id'],$dest['path'],$dest['etag'],'indexed',time(),$uid,$p['fileRow'],$old['id'],$old['path']]);
            $current=$this->db->executeQuery('SELECT id FROM *PREFIX*library_files WHERE user_id=? AND id=? AND file_id=? AND root_id=? AND cached_path=?',[$uid,$p['fileRow'],$dest['id'],$d['root'],$dest['path']])->fetchOne();
            if (!$current) throw new \DomainException('Catalogue identity changed');
            $this->db->executeStatement('UPDATE *PREFIX*library_list_entries SET file_id=? WHERE item_id=? AND file_id=?',[$dest['id'],$id,$old['id']]);
            $this->config->deleteUserValue($uid,'library','import_health_summary_json');
            $this->config->deleteUserValue($uid,'library','import_health_summary_generated_at');
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }
}
