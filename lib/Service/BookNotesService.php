<?php
declare(strict_types=1);
namespace OCA\Library\Service;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;

/** Relationships only: notes remain normal user-owned Files documents. */
final class BookNotesService {
    public function __construct(
        private IDBConnection $db,
        private IRootFolder $root,
        private BookAccessService $books,
        private IURLGenerator $urls,
        private IConfig $config,
        private IAppManager $apps,
        private IUserManager $users,
        private ?RootShareService $sharing = null,
    ) {}
    public function capabilities(\OCP\IUser $user,\OCP\App\IAppManager $apps): array { return ['text'=>$apps->isEnabledForUser('text',$user),'notes'=>$apps->isEnabledForUser('notes',$user)]; }
    private function file(string $uid,int $id): ?File {
        try {
            foreach ($this->root->getUserFolder($uid)->getById($id) as $file) {
                if ($file instanceof File && $file->isReadable() && in_array(strtolower(pathinfo($file->getName(),PATHINFO_EXTENSION)),['md','txt'],true)) return $file;
            }
        } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) {}
        return null;
    }
    private function readableBook(string $uid, int $itemId, int $grant): array {
        if ($grant === 0) return $this->books->require($uid, $itemId);
        return $this->sharing?->book($uid, $grant, $itemId) ?? throw new \OutOfBoundsException('not_found');
    }

    public function list(string $uid,int $itemId,int $grant = 0): array {
        $this->readableBook($uid, $itemId, $grant);
        $r=$this->db->executeQuery('SELECT file_id FROM *PREFIX*library_book_notes WHERE user_id=? AND item_id=? ORDER BY id LIMIT 100',[$uid,$itemId]);$rows=$r->fetchAll();$r->closeCursor();
        $out=[];
        $notesPath = $this->preferredNotesPath($uid);
        foreach ($rows as $row) {
            $file=$this->file($uid,(int)$row['file_id']);
            $url = null;
            if ($file !== null) {
                $relative = $this->root->getUserFolder($uid)->getRelativePath($file->getPath());
                $inNotes = $notesPath !== null && is_string($relative) && str_starts_with(ltrim($relative, '/'), $notesPath.'/');
                $url = $this->urls->getAbsoluteURL(($inNotes ? '/index.php/apps/notes/note/' : '/f/').$file->getId());
            }
            $out[]=['id'=>(int)$row['file_id'],'name'=>$file?->getName(),'url'=>$url,'available'=>$file!==null,'writable'=>$file?->isUpdateable() ?? false];
        }
        return $out;
    }
    public function browse(string $uid,string $path): array {
        if (strlen($path)>1024 || str_contains($path,"\0") || in_array('..',explode('/',str_replace('\\','/',$path)),true)) throw new \InvalidArgumentException('invalid_path');
        $home=$this->root->getUserFolder($uid);
        $folder=trim($path,'/')==='' ? $home : $home->get(trim($path,'/'));
        if (!$folder instanceof Folder || !$folder->isReadable()) throw new \OutOfBoundsException('not_found');
        $out=[];
        foreach ($folder->getDirectoryListing() as $node) {
            if (!$node->isReadable()) continue;
            if ($node instanceof Folder || ($node instanceof File && in_array(strtolower(pathinfo($node->getName(),PATHINFO_EXTENSION)),['md','txt'],true))) {
                $out[]=['id'=>$node->getId(),'name'=>$node->getName(),'folder'=>$node instanceof Folder,'path'=>trim($this->root->getUserFolder($uid)->getRelativePath($node->getPath()),'/')];
            }
            if (count($out)>=200) break;
        }
        usort($out,static fn($a,$b)=>($b['folder']<=>$a['folder']) ?: strnatcasecmp($a['name'],$b['name']));
        return ['entries'=>$out,'limited'=>count($out)===200];
    }
    public function attach(string $uid,int $itemId,int $fileId,int $grant = 0): array {
        $this->readableBook($uid, $itemId, $grant);
        if (!$this->file($uid,$fileId)) throw new \OutOfBoundsException('not_found');
        $this->db->beginTransaction();
        try {
            if ($grant === 0) {
                $this->db->executeStatement('UPDATE *PREFIX*library_items SET id=id WHERE user_id=? AND id=?', [$uid, $itemId]);
            } else {
                $this->db->insertIgnoreConflict('library_shared_preferences', ['user_id' => $uid, 'item_id' => $itemId]);
                $this->db->executeStatement('UPDATE *PREFIX*library_shared_preferences SET item_id=item_id WHERE user_id=? AND item_id=?', [$uid, $itemId]);
            }
            $r=$this->db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_book_notes WHERE user_id=? AND item_id=? AND file_id<>?',[$uid,$itemId,$fileId]);$count=(int)$r->fetchOne();$r->closeCursor();
            if ($count>=100) throw new \DomainException('note_limit');
            $this->db->insertIfNotExist('*PREFIX*library_book_notes',['user_id'=>$uid,'item_id'=>$itemId,'file_id'=>$fileId,'created_at'=>time()],['user_id','item_id','file_id']);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
        return $this->list($uid, $itemId, $grant);
    }
    public function create(string $uid,int $itemId,int $grant = 0): array {
        $item = $this->readableBook($uid, $itemId, $grant);
        if (count($this->list($uid, $itemId, $grant))>=100) throw new \DomainException('note_limit');
        $home=$this->root->getUserFolder($uid);
        $path = $this->preferredNotesPath($uid) ?? 'Library notes';
        try {
            $folder = $home->nodeExists($path) ? $home->get($path) : $home->newFolder($path);
        } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException $e) {
            if ($path === 'Library notes') throw $e;
            $folder = $home->nodeExists('Library notes') ? $home->get('Library notes') : $home->newFolder('Library notes');
        }
        if (!$folder instanceof Folder || !$folder->isCreatable()) throw new \OCP\Files\NotPermittedException();
        $title=trim(preg_replace('/[\r\n]+/u',' ',(string)$item['title']) ?? 'Book');
        $name=mb_substr(preg_replace('/[\\\\\/:*?"<>|\p{Cc}]/u','_',$title) ?? 'Book',0,100).' - '.bin2hex(random_bytes(6)).'.md';
        $url=$this->urls->linkToRouteAbsolute('library.page.index', ['details' => $itemId] + ($grant ? ['grant' => $grant] : []));
        // Imported titles are text, not Markdown/HTML supplied by the user for this note.
        // Escape syntax so an image/link-shaped title cannot add remote content to the document.
        $heading=strtr($title,array_combine(str_split('\\`*_{}[]()#+-.!<>|'),array_map(static fn($character)=>'\\'.$character,str_split('\\`*_{}[]()#+-.!<>|'))));
        $file=$folder->newFile($name,"# ".$heading."\n\n[Library](".$url.")\n\n");
        // If relationship storage fails, the document is retained in Files; never delete user content as cleanup.
        return $this->attach($uid, $itemId, $file->getId(), $grant);
    }

    private function preferredNotesPath(string $uid): ?string {
        $user = $this->users->get($uid);
        if ($user === null) return null;
        $capabilities = $this->capabilities($user, $this->apps);
        if ($capabilities['text'] || !$capabilities['notes']) return null;
        $settings = json_decode($this->config->getUserValue($uid, 'notes', 'settings', '{}'), true);
        $path = $settings['notesPath'] ?? $this->config->getAppValue('notes', 'defaultFolder', 'Notes');
        if (!is_string($path) || strlen($path) > 1024 || preg_match('/[\\\\\x00-\x1f]/', $path)) return null;
        $path = trim($path, '/');
        if ($path === '' || array_intersect(['.', '..', ''], explode('/', $path))) return null;
        return $path;
    }
    public function linkedQuotation(string $uid,int $itemId,int $noteId,array $passage,string $text,string $digest): array {
        if (trim($text)==='' || strlen($text)>24000 || !mb_check_encoding($text,'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$text)) throw new \InvalidArgumentException();
        $book=$this->books->require($uid,$itemId);
        $point=$passage['point'];
        $epub=$point['kind']==='epub';
        $ref=$epub ? 'Section '.($point['section']+1) : 'Page '.$point['page'];
        $citation=implode(' · ',array_filter([$book['title'],$book['creators'],$ref]));
        $url=$this->urls->linkToRouteAbsolute($epub?'library.reader.show':'library.fixed_reader.show',['itemId'=>$itemId])
            .'#library-place='.rawurlencode(json_encode($passage,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        // Indent source material as literal Markdown. Only the server-generated return link is active.
        $literal=str_replace(["\r\n","\r"],"\n",$text."\n\n".$citation);
        $addition='    '.str_replace("\n","\n    ",$literal)."\n\n<".$url.'>';
        return $this->quotation($uid,$itemId,$noteId,$addition,$digest)+['citation'=>$citation,'url'=>$url];
    }

    /** Bind confirmation to the destination bytes and the exact reviewed addition. */
    public function quotation(string $uid,int $itemId,int $fileId,string $text,string $digest): array {
        if ($text==='' || strlen($text)>48000) throw new \LengthException();
        $this->books->require($uid,$itemId);
        $r=$this->db->executeQuery('SELECT file_id FROM *PREFIX*library_book_notes WHERE user_id=? AND item_id=? AND file_id=?',[$uid,$itemId,$fileId]);
        try { $linked=$r->fetchOne(); } finally { $r->closeCursor(); }
        $file=$linked ? $this->file($uid,$fileId) : null;
        if (!$file || !$file->isUpdateable()) throw new \OCP\Files\NotPermittedException();
        if ($file->getSize()>2097152) throw new \LengthException();
        // Files holds its write lock until the writable stream is closed. Check the
        // bytes on that handle before extending it, including on a retried POST.
        $stream=$file->fopen($digest==='' ? 'rb' : 'rb+');
        if (!is_resource($stream)) throw new \OCP\Files\NotPermittedException();
        try {
            $before=stream_get_contents($stream,2097153);
            if ($before===false || strlen($before)>2097152 || !feof($stream)) throw new \LengthException();
            $token=hash('sha256',json_encode([$uid,$itemId,$fileId,$text,hash('sha256',$before)],JSON_THROW_ON_ERROR));
            $addition="\n\n".$text."\n";
            if ($digest==='') {
                if (strlen($before)+strlen($addition)>2097152) throw new \LengthException();
                return ['digest'=>strlen($before).':'.$token,'name'=>$file->getName()];
            }
            if (preg_match('/^(0|[1-9]\d{0,6}):([0-9a-f]{64})$/D',$digest,$parts)) {
                $size=(int)$parts[1];
                $digest=$parts[2];
                if ($size<strlen($before)) {
                    $original=substr($before,0,$size);
                    $prior=hash('sha256',json_encode([$uid,$itemId,$fileId,$text,hash('sha256',$original)],JSON_THROW_ON_ERROR));
                    if (hash_equals($prior,$digest) && substr($before,$size,strlen($addition))===$addition)
                        return ['appended'=>true];
                }
                if ($size!==strlen($before)) throw new \DomainException();
            }
            if (!hash_equals($token,$digest)) throw new \DomainException();
            if (strlen($before)+strlen($addition)>2097152) throw new \LengthException();
            if (fseek($stream,0,SEEK_END)!==0) throw new \OCP\Files\NotPermittedException();
            if (fwrite($stream,$addition)!==strlen($addition) || !fflush($stream)) {
                ftruncate($stream,strlen($before));
                throw new \RuntimeException('note_write_failed');
            }
            return ['appended'=>true];
        } finally { fclose($stream); }
    }

    public function detach(string $uid,int $itemId,int $fileId,int $grant = 0): array {
        $this->readableBook($uid, $itemId, $grant);
        $this->db->executeStatement('DELETE FROM *PREFIX*library_book_notes WHERE user_id=? AND item_id=? AND file_id=?',[$uid,$itemId,$fileId]);
        return $this->list($uid, $itemId, $grant);
    }
}
