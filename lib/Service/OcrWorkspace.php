<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\Files\{File,Folder,IRootFolder};

/** Only server-issued member names inside an owner-selected working directory. */
final class OcrWorkspace {
    public function __construct(private IRootFolder $root, private RootService $shelves) {}

    public function directory(string $uid, string $path): Folder {
        $path = trim($path,'/');
        if ($path === '' || in_array('..',explode('/',$path),true) || in_array('.',explode('/',$path),true)) throw new \DomainException('Choose an existing folder outside Library shelves');
        $home=$this->root->getUserFolder($uid);
        $folder=$home->get($path);
        if (!$folder instanceof Folder || !$folder->isCreatable() || !$folder->isReadable()) throw new \DomainException('Working folder is unavailable');
        $actual=trim($home->getRelativePath($folder->getPath()),'/');
        foreach ($this->shelves->listRoots($uid) as $shelf) {
            $s=trim($shelf['path'],'/');
            if ($s==='' || str_starts_with($actual.'/',$s.'/') || str_starts_with($s.'/',$actual.'/')) throw new \DomainException('Choose a working folder separate from scanned shelves');
        }
        return $folder;
    }

    public function create(string $uid,string $path,string $id): array {
        $base=$this->directory($uid,$path);
        $batch=$base->newFolder('OCR-'.$id);
        $input=$batch->newFolder('To process');
        $results=$batch->newFolder('Results');
        return ['path'=>trim($path,'/'),'base'=>$base->getId(),'batchId'=>$batch->getId(),
                'input'=>$input->getId(),'results'=>$results->getId()];
    }

    public function folder(string $uid,array $p,string $batch,string $kind): Folder {
        $base=$this->directory($uid,$p['path']);
        $dir=$base->get('OCR-'.$batch);
        if ($base->getId()!==$p['base'] || !$dir instanceof Folder || $dir->getId()!==$p['batchId']) throw new \DomainException('Working folder changed');
        $folder=$dir->get($kind==='input'?'To process':'Results');
        if (!$folder instanceof Folder || $folder->getId()!==$p[$kind]) throw new \DomainException('Working folder changed');
        return $folder;
    }

    public function source(string $uid,array $item): File {
        foreach ($this->root->getUserFolder($uid)->getById((int)$item['fileId']) as $file) {
            if ($file instanceof File && $file->isReadable() && strtolower(pathinfo($file->getName(),PATHINFO_EXTENSION))==='pdf') return $file;
        }
        throw new \OutOfBoundsException('PDF unavailable');
    }

    public function readableCopy(string $uid,int $id): bool {
        foreach ($this->root->getUserFolder($uid)->getById($id) as $node) {
            if ($node instanceof File && $node->isReadable()) return true;
        }
        return false;
    }

    public static function digest(File $file): string {
        if ($file->getSize()>268435456) throw new \DomainException('PDF exceeds 256 MiB');
        $stream=$file->fopen('rb');
        if (!is_resource($stream)) throw new \DomainException('PDF unavailable');
        try {
            $hash=hash_init('sha256');$bytes=hash_update_stream($hash,$stream,268435457);
            if ($bytes>268435456 || $bytes!==$file->getSize()) throw new \DomainException('PDF changed during transfer');
            return hash_final($hash);
        } finally { fclose($stream); }
    }

    public function dispatch(string $uid,array $task,array $p,File $source): array {
        $input=$this->folder($uid,$p,$task['batch'],'input');
        $hash=self::digest($source);
        $name=$task['id'].'.pdf';
        $receipt=['bookId'=>(int)$task['item_id'],'filename'=>$source->getName(),'fileId'=>$source->getId(),
            'revision'=>$source->getEtag(),'sha256'=>$hash,'returnAs'=>$name,'language'=>$p['language']];
        $manifest=json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        // Persist the identity before copying so retries can validate incomplete batches.
        $side=$task['id'].'.json';
        if (!$input->nodeExists($side)) $input->newFile($side,$manifest);
        if ($input->get($side)->getContent()!==$manifest) throw new \DomainException('Manifest changed');
        if (!$input->nodeExists($name)) {
            $stream=$source->fopen('rb');
            try { $input->newFile($name,$stream); } finally { if (is_resource($stream)) fclose($stream); }
        }
        $copy=$input->get($name);
        if (!$copy instanceof File || self::digest($copy)!==$hash || $source->getEtag()!==$receipt['revision']) throw new \DomainException('Export copy differs from original');
        return $p+$receipt;
    }

    private string $indexedBatch='';
    private int $indexExpires=0;
    private array $resultPaths=[];

    /** Index the exchange directory once when checking a group of outstanding books. */
    public function detectReturned(string $uid,array $task,array $p): File {
        $dir=$this->folder($uid,$p,$task['batch'],'results');
        $key=$uid.':'.$dir->getId();
        if ($key!==$this->indexedBatch || time()>=$this->indexExpires) {
            $paths=[];
            foreach ($dir->getDirectoryListing() as $node) {
                if ($node instanceof Folder) {
                    foreach ($node->getDirectoryListing() as $child) {
                        if (preg_match('/^[a-f0-9]{32}\.pdf$/D',$child->getName())) {
                            $paths[$child->getName()][]=$node->getName().'/'.$child->getName();
                        }
                    }
                } elseif (preg_match('/^[a-f0-9]{32}\.pdf$/D',$node->getName())) {
                    $paths[$node->getName()][]=$node->getName();
                }
            }
            $this->resultPaths=$paths;
            $this->indexedBatch=$key;
            $this->indexExpires=time()+20;
        }
        $matches=$this->resultPaths[$p['returnAs']] ?? [];
        if (!$matches) throw new OcrReturnMissing('Waiting for the matching result filename');
        if (count($matches)!==1) throw new \DomainException('Multiple matching returns. Keep one result for this filename.');
        $file=$dir->get($matches[0]);
        if (!$file instanceof File || !$file->isReadable()) throw new \DomainException('Returned PDF is unavailable');
        return $file;
    }

    public function returned(string $uid,array $task,array $p): File {
        $dir=$this->folder($uid,$p,$task['batch'],'results');
        // FineReader for Mac can place a separate output per source in a named subfolder.
        $candidates = [];
        foreach ($dir->getDirectoryListing() as $node) {
            if ($node instanceof Folder && $node->nodeExists($p['returnAs'])) {
                $candidates[] = $node->get($p['returnAs']);
            } elseif ($node->getName() === $p['returnAs']) {
                $candidates[] = $node;
            }
        }
        if (!$candidates) throw new OcrReturnMissing('Waiting for the matching result filename');
        if (count($candidates) !== 1) throw new \DomainException('Multiple matching returns. Keep one result for this filename.');
        $file = $candidates[0];
        if (!$file instanceof File || !$file->isReadable()) throw new \DomainException('Returned PDF is unavailable');
        return $file;
    }

    /** Retain the accepted bytes separately from the editable FineReader output. */
    public function keep(string $uid, array $task, array $payload, File $result): File {
        $batch = $this->folder($uid, $payload, $task['batch'], 'results')->getParent();
        $accepted = $batch->nodeExists('Accepted') ? $batch->get('Accepted') : $batch->newFolder('Accepted');
        if (!$accepted instanceof Folder) throw new \DomainException('Accepted folder unavailable');
        $name = $payload['returnAs'];
        if (!$accepted->nodeExists($name)) {
            $input = $result->fopen('rb');
            if (!is_resource($input)) throw new \DomainException('Returned PDF is unavailable');
            try { $accepted->newFile($name, $input); } finally { if (is_resource($input)) fclose($input); }
        }
        $copy = $accepted->get($name);
        if (!$copy instanceof File || self::digest($copy) !== $payload['target']) throw new \DomainException('Accepted file differs from reviewed result');
        return $copy;
    }
}
