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

    private function assertStandalone(Folder $parent,string $name): void {
        $visible=[];
        foreach ($parent->getDirectoryListing() as $sibling) $visible[$sibling->getName()]=$sibling;
        $handle=$parent->getStorage()->opendir($parent->getInternalPath());
        if (!is_resource($handle)) throw new \DomainException('discovery_required');
        $found=false;
        try {
            while (($sibling=readdir($handle))!==false) {
                if ($sibling==='.' || $sibling==='..') continue;
                if ($sibling===$name) { $found=true;continue; }
                if (in_array(strtolower(pathinfo($sibling,PATHINFO_EXTENSION)),['epub','pdf','cbz','cbr','cb7','rar'],true)
                    && (strcasecmp($name,'metadata.opf')===0 || strcasecmp(pathinfo($sibling,PATHINFO_FILENAME),pathinfo($name,PATHINFO_FILENAME))===0)) throw new \DomainException('opf_has_publication');
                if (!isset($visible[$sibling])) throw new \DomainException('discovery_required');
            }
        } finally { closedir($handle); }
        if (!$found) throw new \DomainException('source_changed');
        foreach ($visible as $sibling) {
            if (!$sibling instanceof File || $sibling->getName()===$name) continue;
            $consumer=in_array(strtolower(pathinfo($sibling->getName(),PATHINFO_EXTENSION)),['epub','pdf','cbz','cbr','cb7','rar'],true)
                || in_array($sibling->getMimetype(),['application/epub+zip','application/pdf','application/vnd.comicbook-rar','application/x-cbz','application/vnd.comicbook+zip','application/comicbook+zip'],true);
            if ($consumer && (strcasecmp($name,'metadata.opf')===0 || strcasecmp(pathinfo($sibling->getName(),PATHINFO_FILENAME),pathinfo($name,PATHINFO_FILENAME))===0)) throw new \DomainException('opf_has_publication');
        }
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

    public function apply(string $uid,int $root,string $path,string $token): array {
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new \InvalidArgumentException('invalid_receipt');
        $key='opf_retire_'.substr($token,0,40);
        $lock=hash('sha256','library-managed/shelf/'.$root);
        $this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $saved=json_decode($this->config->getUserValue($uid,'library',$key,'null'),true,32,JSON_THROW_ON_ERROR);
            if ($saved && ($saved['token']!==$token || $saved['path']!==$path || $saved['root']!==$root)) throw new \DomainException('receipt_changed');
            if (($saved['status'] ?? '')==='retired') return $saved;
            $parent=$this->scope($uid,$root,$path);
            $name=basename($path);
            if ($parent->nodeExists($name)) {
                $file=$parent->get($name);
                if (!$file instanceof File || !$file->isReadable() || $file->getMountPoint()!==$parent->getMountPoint()) throw new \DomainException('ineligible_source');
                $snapshot=self::freeze($uid,$root,$path,$file);
                if (!hash_equals($snapshot['token'],$token)) throw new \DomainException('source_changed');
                $validate=function (File $fresh,bool $locked=false) use ($uid,$root,$path,$token,$name): void {
                    $parent=$this->scope($uid,$root,$path);
                    if (self::freeze($uid,$root,$path,$fresh,$locked)['token']!==$token) throw new \DomainException('source_changed');
                    $this->assertStandalone($parent,$name);
                    $this->protectRecovery($uid,$fresh->getId());
                };
                $validate($file);
                $saved=$snapshot+['status'=>'pending'];
                $this->config->setUserValue($uid,'library',$key,json_encode($saved,JSON_THROW_ON_ERROR));
                $this->trash->trashExternalOpf($uid,$file,$validate);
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
                $row=$this->db->executeQuery("SELECT f.id,i.id AS item FROM *PREFIX*library_files f LEFT JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id
                    WHERE f.user_id=? AND f.root_id=? AND f.file_id=? AND f.cached_path=? AND f.extension='opf'",[$uid,$root,$saved['fileId'],$path])->fetchAssociative();
                if ($row) {
                    if ($row['item'] && !$this->items->deleteItem($uid,(int)$row['item'])) throw new \DomainException('catalogue_changed');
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
