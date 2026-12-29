<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\Files\{File,Folder,IRootFolder,NotFoundException};
use OCP\{IConfig,IDBConnection};
use OCP\Lock\ILockingProvider;

/** An external OPF can be retired only from a reviewed, currently embedded-only shelf. */
final class StandaloneOpfRetirement {
    public function __construct(private IRootFolder $files,private RootService $roots,private IConfig $config,
        private IDBConnection $db,private ILockingProvider $locks,private BookFileDeletionService $trash,
        private ItemDeletionService $items) {}

    public static function freeze(string $uid,int $root,string $path,File $file,bool $underDeleteLock=false): array {
        $stream=$underDeleteLock ? $file->getStorage()->fopen($file->getInternalPath(),'rb') : $file->fopen('rb');
        if (!is_resource($stream)) throw new \DomainException('opf_unreadable');
        try {
            $head=fread($stream,65536);
            if ($head===false || !self::hasPackageRoot($head)) throw new \DomainException('unrecognized_opf');
            $ctx=hash_init('sha256');
            hash_update($ctx,$head);
            $size=strlen($head)+hash_update_stream($ctx,$stream);
        }
        finally { fclose($stream); }
        if ($size!==$file->getSize()) throw new \DomainException('source_changed');
        $snapshot=['root'=>$root,'path'=>$path,'fileId'=>$file->getId(),'etag'=>$file->getEtag(),'mtime'=>$file->getMTime(),
            'size'=>$size,'sha256'=>hash_final($ctx),'parent'=>$file->getParent()->getId(),'storage'=>hash('sha256',$file->getStorage()->getId())];
        return $snapshot+['token'=>hash('sha256',json_encode([$uid,$snapshot],JSON_THROW_ON_ERROR))];
    }

    private static function hasPackageRoot(string $prefix): bool {
        $root=null;
        $parser=xml_parser_create_ns('UTF-8','|');
        xml_parser_set_option($parser,XML_OPTION_CASE_FOLDING,0);
        xml_set_element_handler($parser,static function($parser,string $name) use (&$root): void { $root??=$name; },null);
        xml_parse($parser,$prefix,false);
        return in_array($root,['package','http://www.idpf.org/2007/opf|package','http://openebook.org/namespaces/oeb-package/1.0/|package'],true);
    }

    private function scope(string $uid,int $root,string $path): Folder {
        if (!str_starts_with($path,'/') || mb_strlen($path)>1024 || preg_match('~(?:^|/)\.{1,2}(?:/|$)|//|[\x00-\x1f\\\\]~',$path)
            || strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='opf') throw new \InvalidArgumentException('invalid_external_opf_path');
        $shelf=null;
        foreach ($this->roots->listRoots($uid) as $candidate) {
            if (str_starts_with($path,rtrim($candidate['path'],'/').'/') && ($shelf===null || strlen($candidate['path'])>strlen($shelf['path']))) $shelf=$candidate;
        }
        if (!$shelf || !$shelf['enabled'] || $shelf['id']!==$root || !ShelfDirection::embedded($shelf['syncMode'])) throw new \DomainException('embedded_shelf_required');
        $home=$this->files->getUserFolder($uid);
        $parent=dirname($path)==='/' ? $home : $home->get(ltrim(dirname($path),'/'));
        if (!$parent instanceof Folder || !$parent->isReadable() || $parent->getMountPoint()->getMountType()==='shared'
            || !$parent->getStorage()->is_dir($parent->getInternalPath()) || !$parent->getStorage()->isReadable($parent->getInternalPath())) throw new \DomainException('parent_unavailable');
        return $parent;
    }

    private function neighbours(Folder $parent,string $name,bool $standalone): array {
        $books=[];
        $visible=[];
        foreach ($parent->getDirectoryListing() as $sibling) $visible[$sibling->getName()]=$sibling;
        $handle=$parent->getStorage()->opendir($parent->getInternalPath());
        if (!is_resource($handle)) throw new \DomainException('discovery_required');
        $found=false;
        try {
            while (($sibling=readdir($handle))!==false) {
                if ($sibling==='.' || $sibling==='..') continue;
                if ($sibling===$name) { $found=true;continue; }
                if ($standalone && in_array(strtolower(pathinfo($sibling,PATHINFO_EXTENSION)),['epub','pdf','cbz','cbr','cb7','rar'],true)
                    && (strcasecmp($name,'metadata.opf')===0 || strcasecmp(pathinfo($sibling,PATHINFO_FILENAME),pathinfo($name,PATHINFO_FILENAME))===0)) throw new \DomainException('opf_has_publication');
                if (!isset($visible[$sibling])) throw new \DomainException('discovery_required');
            }
        } finally { closedir($handle); }
        if (!$found) throw new \DomainException('source_changed');
        foreach ($visible as $sibling) {
            if (!$sibling instanceof File || $sibling->getName()===$name) continue;
            $consumer=in_array(strtolower(pathinfo($sibling->getName(),PATHINFO_EXTENSION)),['epub','pdf','cbz','cbr','cb7','rar'],true)
                || in_array($sibling->getMimetype(),['application/epub+zip','application/pdf','application/vnd.comicbook-rar','application/x-cbz','application/vnd.comicbook+zip','application/comicbook+zip'],true);
            if ($consumer && (strcasecmp($name,'metadata.opf')===0 || strcasecmp(pathinfo($sibling->getName(),PATHINFO_FILENAME),pathinfo($name,PATHINFO_FILENAME))===0)) {
                if ($standalone) throw new \DomainException('opf_has_publication');
                if ($sibling->getMountPoint()!==$parent->getMountPoint() || !$sibling->isReadable()
                    || !$sibling->getStorage()->file_exists($sibling->getInternalPath())) throw new \DomainException('discovery_required');
                $books[$sibling->getName()]=$sibling;
            }
        }
        ksort($books,SORT_STRING);
        return $books;
    }

    private function protectOpfRecord(string $uid,int $fileId,bool $lock=false): void {
        $row=$this->db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
            WHERE i.user_id=? AND f.file_id=?',[$uid,$fileId])->fetchOne();
        if (!$row) return;
        $id=(int)$row;
        if ($lock) ItemWriteLock::lock($this->db,$uid,$id);
        $item=\OCP\Server::get(ItemService::class)->findItem($uid,$id);
        if (!$item || $item['userEdited'] || !empty($item['starred']) || !empty($item['personalRating']) || !empty($item['lastOpenedAt'])
            || !empty($item['workflowStatus']) || !empty($item['hasCoverOverride'])) throw new \DomainException('opf_record_in_use');
        foreach (['library_book_notes','library_list_entries','library_shared_preferences','library_share_books','library_read_state','library_read_documents',
            'library_curation_rows','library_filing_rows','library_naming_rows','library_file_sync_rows','library_provider_runs','library_provider_files'] as $table) {
            if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*'.$table.' WHERE item_id=? LIMIT 1',[$id])->fetchOne()) throw new \DomainException('opf_record_in_use');
        }
    }

    /** Offer comparisons only for independently sourced catalogue edits on a publishing shelf. */
    public function repairOptions(string $uid,int $root,string $path): array {
        $parent=$this->scope($uid,$root,$path);
        $policy=$this->db->executeQuery('SELECT sync_mode,sync_epoch FROM *PREFIX*library_roots WHERE user_id=? AND id=?',[$uid,$root])->fetchAssociative();
        if (!$policy || !ShelfDirection::publishes($policy['sync_mode'])) return [];
        $opf=$parent->get(basename($path));
        if (!$opf instanceof File) throw new \DomainException('unrecognized_opf');
        $books=$this->neighbours($parent,$opf->getName(),false);
        if (!$books) return [];
        $review=\OCP\Server::get(CompanionOpfEvidence::class)->review($uid,$root,$opf,array_keys($books));
        $side=self::freeze($uid,$root,$path,$opf);
        $epoch=$root.':'.$policy['sync_epoch'];
        $group=array_map(static fn(array $book)=>[$book['itemId'],$book['fileId'],$book['name'],$book['etag'],$book['catalogueRevision']],$review['books']);
        $options=[];
        foreach ($review['books'] as $entry) {
            $book=$books[$entry['name']];
            $format=strtolower(pathinfo($entry['name'],PATHINFO_EXTENSION));
            if (!$book->isUpdateable() || !ShelfDirection::supports($policy['sync_mode'],$format)) continue;
            $supported=\OCA\Library\WriteBack\EmbeddedMetadataFields::supported($format,ShelfFieldMerge::FIELDS);
            $local=$this->db->executeQuery('SELECT local_only FROM *PREFIX*library_shelf_sync WHERE user_id=? AND root_id=? AND epoch=? AND item_id=?',
                [$uid,$root,$policy['sync_epoch'],$entry['itemId']])->fetchOne();
            $exceptions=json_decode($local ?: '{}',true,16,JSON_THROW_ON_ERROR);
            $fields=[];
            foreach ($entry['fields'] as $field=>$comparison) {
                $source=$comparison['source'] ?? '';
                if ($comparison['state']!=='compare' || !in_array($field,$supported,true)
                    || ($source!=='user' && !str_starts_with($source,'provider:'))
                    || (isset($exceptions[$field]) && ShelfFieldMerge::sameValues($field,$exceptions[$field],$comparison['catalogue']))) continue;
                $fields[]=$field;
            }
            if (!$fields) continue;
            $token=hash('sha256',json_encode(['book-repair',$side['token'],$epoch,$group,$entry,ShelfRelink::digest($book),$fields],JSON_THROW_ON_ERROR));
            $options[]=['itemId'=>$entry['itemId'],'name'=>$entry['name'],'fields'=>$fields,'revision'=>$entry['catalogueRevision'],'epoch'=>$epoch,'token'=>$token];
        }
        return $options;
    }

    public function prepareBook(string $uid,int $root,string $path,int $item,string $token): string {
        if (!preg_match('/^[a-f0-9]{64}$/D',$token) || $item<1) throw new \InvalidArgumentException('invalid_repair');
        $id=substr(hash('sha256',json_encode(['opf-repair',$uid,$root,$path,$item,$token],JSON_THROW_ON_ERROR)),0,32);
        $key='library-opf-repair:'.$id;
        $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            if ($this->db->executeQuery('SELECT id FROM *PREFIX*library_file_sync WHERE user_id=? AND id=?',[$uid,$id])->fetchOne()) return $id;
            foreach ($this->repairOptions($uid,$root,$path) as $option) {
                if ($option['itemId']===$item && hash_equals($option['token'],$token)) {
                    return \OCP\Server::get(FileSyncRuns::class)->prepareOpfRepair($uid,$id,$item,$option['fields'],$option['revision'],$option['epoch']);
                }
            }
            throw new \DomainException('review_changed');
        } finally { $this->locks->releaseLock($key,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    public function freezeCompanions(string $uid,int $root,string $path,File $file): array {
        $this->protectOpfRecord($uid,$file->getId());
        $parent=$this->scope($uid,$root,$path);
        $books=$this->neighbours($parent,$file->getName(),false);
        if (!$books) throw new \DomainException('discovery_required');
        $comparison=\OCP\Server::get(CompanionOpfEvidence::class)->review($uid,$root,$file,array_keys($books));
        if ($comparison['status']!=='verified') throw new \DomainException('unresolved_opf');
        $observations=[];
        foreach ($comparison['books'] as $entry) {
            $book=$books[$entry['name']];
            $observations[]=['name'=>$entry['name'],'fileId'=>$entry['fileId'],'itemId'=>$entry['itemId'],
                'revision'=>$entry['catalogueRevision'],'etag'=>$entry['etag'],'sha256'=>ShelfRelink::digest($book)];
        }
        $snapshot=self::freeze($uid,$root,$path,$file);
        $epoch=$this->db->executeQuery('SELECT sync_epoch FROM *PREFIX*library_roots WHERE user_id=? AND id=?',[$uid,$root])->fetchOne();
        $token=hash('sha256',json_encode(['companions',$snapshot['token'],(int)$epoch,$observations],JSON_THROW_ON_ERROR));
        return ['token'=>$token,'opfToken'=>$snapshot['token'],'books'=>$observations]+$snapshot;
    }

    /** Hold item and Files locks until trash has installed the checked removal. */
    private function trashCompared(string $uid,int $root,string $path,File $file,array $snapshot): void {
        $locked=[];
        $this->db->beginTransaction();
        try {
            RootLifetimeGuard::lockFirst($this->db,$uid);
            RootLifetimeGuard::lock($this->db,$uid,$root);
            $parent=$this->scope($uid,$root,$path);
            $this->protectOpfRecord($uid,$file->getId(),true);
            $ids=array_column($snapshot['books'],'itemId');
            sort($ids,SORT_NUMERIC);
            foreach ($ids as $id) ItemWriteLock::lock($this->db,$uid,$id);
            foreach ($snapshot['books'] as $expected) {
                $book=$parent->get($expected['name']);
                if (!$book instanceof File || $book->getId()!==$expected['fileId']) throw new \DomainException('source_changed');
                $storage=$book->getStorage();
                $storage->acquireLock($book->getInternalPath(),ILockingProvider::LOCK_SHARED,$this->locks);
                $locked[]=[$storage,$book->getInternalPath()];
            }
            $fresh=$this->freezeCompanions($uid,$root,$path,$file);
            if (!hash_equals($fresh['token'],$snapshot['token'])) throw new \DomainException('source_changed');
            $this->trash->trashExternalOpf($uid,$file,function(File $current,bool $underDeleteLock) use ($uid,$root,$path,$snapshot): void {
                $parent=$this->scope($uid,$root,$path);
                if (self::freeze($uid,$root,$path,$current,$underDeleteLock)['token']!==$snapshot['opfToken']) throw new \DomainException('source_changed');
                $books=$this->neighbours($parent,$current->getName(),false);
                if (array_keys($books)!==array_column($snapshot['books'],'name')) throw new \DomainException('discovery_required');
                foreach ($snapshot['books'] as $expected) {
                    $book=$books[$expected['name']];
                    if ($book->getId()!==$expected['fileId'] || $book->getEtag()!==$expected['etag']) throw new \DomainException('source_changed');
                    $stream=$book->getStorage()->fopen($book->getInternalPath(),'rb');
                    if (!is_resource($stream)) throw new \DomainException('source_unavailable');
                    try {
                        $hash=hash_init('sha256');
                        if (hash_update_stream($hash,$stream,FileSyncDocuments::PDF_LIMIT+1)!==$book->getSize()
                            || hash_final($hash)!==$expected['sha256']) throw new \DomainException('source_changed');
                    } finally { fclose($stream); }
                }
                $this->protectRecovery($uid,$current->getId());
            });
            $this->db->commit();
        } catch (\Throwable $err) { $this->db->rollBack(); throw $err; }
        finally { foreach (array_reverse($locked) as [$storage,$internal]) $storage->releaseLock($internal,ILockingProvider::LOCK_SHARED,$this->locks); }
    }

    private function protectRecovery(string $uid,int $fileId): void {
        $receipt=$this->db->executeQuery('SELECT 1 FROM *PREFIX*library_writeback_jobs WHERE user_id=? AND (payload LIKE ? OR payload LIKE ? OR item_id IN
            (SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE f.user_id=? AND f.file_id=?)) LIMIT 1',
            [$uid,'%"fileId":'.$fileId.',%','%"fileId":'.$fileId.'}%',$uid,$fileId])->fetchOne();
        if ($receipt) throw new \DomainException('retained_recovery');
        $queued=$this->db->executeQuery("SELECT 1 FROM *PREFIX*library_file_sync_rows sr JOIN *PREFIX*library_file_sync r ON r.id=sr.run_id
            WHERE r.user_id=? AND sr.status IN ('queued','ready','conflict','pending','restore_pending','recovery_required','restore_failed')
            AND (sr.payload LIKE ? OR sr.payload LIKE ? OR sr.payload LIKE ?) LIMIT 1",
            [$uid,'%"opf":{"id":'.$fileId.',%','%"fileId":'.$fileId.',%','%"fileId":'.$fileId.'}%'])->fetchOne();
        if ($queued) throw new \DomainException('outstanding_file_plan');
    }

    public function apply(string $uid,int $root,string $path,string $token,bool $companions=false): array {
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new \InvalidArgumentException('invalid_receipt');
        $key='opf_retire_'.substr($token,0,40);
        $lock=hash('sha256','library-managed/shelf/'.$root);
        $this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $saved=json_decode($this->config->getUserValue($uid,'library',$key,'null'),true,32,JSON_THROW_ON_ERROR);
            if ($saved && ((bool)($saved['companions'] ?? false)!==$companions || $saved['token']!==$token || $saved['path']!==$path || $saved['root']!==$root)) throw new \DomainException('receipt_changed');
            if (($saved['status'] ?? '')==='retired') return $saved;
            $parent=$this->scope($uid,$root,$path);
            $name=basename($path);
            if ($parent->nodeExists($name)) {
                $file=$parent->get($name);
                if (!$file instanceof File || !$file->isReadable() || $file->getMountPoint()!==$parent->getMountPoint()) throw new \DomainException('ineligible_source');
                $snapshot=$companions ? $this->freezeCompanions($uid,$root,$path,$file) : self::freeze($uid,$root,$path,$file);
                if (!hash_equals($snapshot['token'],$token)) throw new \DomainException('source_changed');
                $validate=function (File $fresh,bool $locked=false) use ($uid,$root,$path,$token,$name): void {
                    $parent=$this->scope($uid,$root,$path);
                    if (self::freeze($uid,$root,$path,$fresh,$locked)['token']!==$token) throw new \DomainException('source_changed');
                    $this->neighbours($parent,$name,true);
                    $this->protectRecovery($uid,$fresh->getId());
                };
                if (!$companions) $validate($file);
                else $this->protectRecovery($uid,$file->getId());
                $saved=$snapshot+['status'=>'pending','companions'=>$companions];
                if ($companions) { $saved['verifiedBooks']=count($snapshot['books']); unset($saved['books']); }
                $this->config->setUserValue($uid,'library',$key,json_encode($saved,JSON_THROW_ON_ERROR));
                if ($companions) $this->trashCompared($uid,$root,$path,$file,$snapshot);
                else $this->trash->trashExternalOpf($uid,$file,$validate);
            } elseif (!$saved) throw new NotFoundException();
            $internal=rtrim($parent->getInternalPath(),'/').'/'.$name;
            if ($parent->getId()!==$saved['parent'] || hash('sha256',$parent->getStorage()->getId())!==$saved['storage']
                || $parent->getStorage()->file_exists(ltrim($internal,'/')) || $parent->nodeExists($name)) throw new \DomainException('removal_unverified');
            foreach ($this->files->getUserFolder($uid)->getById($saved['fileId']) as $live) {
                if ($live->getStorage()->file_exists($live->getInternalPath())) throw new \DomainException('source_moved');
            }
            $this->db->beginTransaction();
            try {
                RootLifetimeGuard::lockFirst($this->db,$uid);
                RootLifetimeGuard::lock($this->db,$uid,$root);
                $this->protectRecovery($uid,$saved['fileId']);
                if ($companions) $this->protectOpfRecord($uid,$saved['fileId'],true);
                $row=$this->db->executeQuery("SELECT f.id,i.id AS item FROM *PREFIX*library_files f LEFT JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id
                    WHERE f.user_id=? AND f.root_id=? AND f.file_id=? AND f.cached_path=? AND f.extension='opf'",[$uid,$root,$saved['fileId'],$path])->fetchAssociative();
                if ($row) {
                    if ($row['item'] && !$this->items->deleteItem($uid,(int)$row['item'],requireUnedited:$companions)) throw new \DomainException('catalogue_changed');
                    $this->db->executeStatement('DELETE FROM *PREFIX*library_files WHERE user_id=? AND id=? AND file_id=?',[$uid,$row['id'],$saved['fileId']]);
                }
                $saved['status']='retired';
                $this->config->setUserValue($uid,'library',$key,json_encode($saved,JSON_THROW_ON_ERROR));
                $this->db->commit();
            } catch (\Throwable $error) { $this->db->rollBack();throw $error; }
            return $saved;
        } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
    }
}
