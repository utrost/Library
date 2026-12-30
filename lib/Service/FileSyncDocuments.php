<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Metadata\PublicationMetadataService;
use OCA\Library\WriteBack\{ComicInfoWriter,EpubMetadataWriter,FileWriteOperation,PdfMetadataWriter,RarComicInfoWriter};
use OCP\{IConfig,IDBConnection,ITempManager};
use OCP\Files\File;

/** Resolve both destinations through Files. Private staging precedes every source write. */
final class FileSyncDocuments {
    public const PDF_LIMIT=2147483648;
    private const PDF_GROWTH=8388608;
    public function __construct(private BookAccessService $access,private WriteBackService $writer,
        private EpubMetadataWriter $epub,private PublicationMetadataService $metadata,private IDBConnection $db,
        private ITempManager $temps,private IConfig $config, private ?FilingTransfer $filing=null) {}

    private function limit(string $format): int {
        return match($format) {'pdf'=>self::PDF_LIMIT+self::PDF_GROWTH,'cbr','cbz','epub'=>EpubMetadataWriter::MAX_BYTES,'opf'=>2097152,default=>throw new \DomainException('unsupported_format')};
    }

    private function layout(string $uid,int $id,bool $subjectOnly=false,bool $primaryOnly=false,bool $managed=false,bool $embeddedOnly=false,bool $restore=false): array {
        $item=$this->access->require($uid,$id);
        if (!$restore) {
            $policy=ManagedShelfEvents::embeddedPolicy($this->db,$uid,$id);
            if ($policy!==null) {
                $embeddedOnly=true;
                $item['_embeddedShelfEpoch']=$policy['id'].':'.$policy['sync_epoch'];
                $item['_exportPdfFields']=$policy['sync_mode']==='export';
            }
        }
        if ($managed) {
            $item=ShelfFieldMerge::catalogue($item);
            $item['_managedShelf']=true;
        }
        $book=$this->writer->writableFile($uid,(int)$item['fileId']);
        $format=strtolower(pathinfo($book->getName(),PATHINFO_EXTENSION));
        if ($embeddedOnly && $format==='opf') throw new \DomainException('unsupported_format');
        if ($managed && $format==='opf') {
            if ($book->getSize()>$this->limit('opf')) throw new \LengthException('file_limit');
            $name=mb_strtolower($book->getName());
            $stem=pathinfo($name,PATHINFO_FILENAME);
            foreach (['epub','pdf','cbz','cbr','cb7','rar'] as $ext) {
                $condition=$name==='metadata.opf' ? 'LOWER(name) LIKE ?' : 'LOWER(name)=?';
                if ($this->db->executeQuery('SELECT fileid FROM *PREFIX*filecache WHERE parent=? AND '.$condition.' LIMIT 1',[$book->getParent()->getId(),$name==='metadata.opf' ? '%.'.$ext : $stem.'.'.$ext])->fetchOne()!==false) throw new \DomainException('shared_sidecar');
            }
            return [$item,['opf'=>$book],$book->getName()];
        }
        if ($format === 'rar' && ($item['publicationType'] ?? '') === 'comic') $format = 'cbr';
        if (!in_array($format,['pdf','epub','cbz','cbr'],true)) throw new \DomainException('unsupported_format');
        if ($primaryOnly) {
            if (!in_array($format, ['epub','pdf'], true) || $book->getSize() > EpubMetadataWriter::MAX_BYTES) throw new \DomainException('unsupported_format');
            return [$item, [$format=>$book], $book->getName()];
        }
        if ($embeddedOnly) {
            if ($book->getSize()>$this->limit($format)) throw new \LengthException('file_limit');
            return [$item,[$format=>$book],$book->getName()];
        }
        $comicSidecarOnly = $subjectOnly && in_array($format, ['cbz', 'cbr'], true);
        if (!$comicSidecarOnly && $book->getSize()>$this->limit($format)) throw new \LengthException('file_limit');
        $files=[$format=>$book];
        if ($format === 'cbr' && !$comicSidecarOnly) return [$item,$files,$book->getName()];
        $side=$this->metadata->findOpfSidecar($book);
        $opfNames=$this->db->executeQuery("SELECT fileid FROM *PREFIX*filecache WHERE parent=? AND LOWER(name) IN (?,?) LIMIT 2",[
            $book->getParent()->getId(),mb_strtolower(pathinfo($book->getName(),PATHINFO_FILENAME)).'.opf','metadata.opf'
        ])->fetchFirstColumn();
        if (count($opfNames)>1 || ($opfNames && (!$side || (int)$opfNames[0]!==$side->getId()))) throw new \DomainException('ambiguous_sidecar');
        if ($side) {
            $folder=$book->getParent();
            $name=mb_strtolower($side->getName());
            $stem=mb_strtolower(pathinfo($book->getName(),PATHINFO_FILENAME));
            // Multiple formats of the same book can share even a same-basename OPF.
            $sql="SELECT fileid,name FROM *PREFIX*filecache WHERE parent=? AND fileid<>? AND (";
            $params=[$folder->getId(),$book->getId()];
            $conditions=[];
            foreach (['pdf','epub','cbz','cbr','cb7','rar'] as $ext) {
                $conditions[]=$name==='metadata.opf'?'LOWER(name) LIKE ?':'LOWER(name)=?';
                $params[]=$name==='metadata.opf'?'%.'.$ext:$stem.'.'.$ext;
            }
            if ($this->db->executeQuery($sql.implode(' OR ',$conditions).') LIMIT 1',$params)->fetchOne()!==false) throw new \DomainException('shared_sidecar');
            $writable=$this->writer->writableFile($uid,(int)$side->getId());
            if ($writable->getPath()!==$side->getPath() || $side->getSize()>$this->limit('opf')) throw new \DomainException('unsupported_sidecar');
            $files['opf']=$writable;
        }
        if ($comicSidecarOnly) {
            if (!isset($files['opf'])) throw new \DomainException('no_writable_edits');
            $files = ['opf' => $files['opf']];
        }
        return [$item,$files,$book->getName()];
    }

    public function estimate(string $uid,int $id): array {
        [$item,$files]=$this->layout($uid,$id);
        $sizes=array_map(static fn(File $f)=>(int)$f->getSize(),$files);
        return ['name'=>$item['title'],'formats'=>array_keys($files),'backupBytes'=>array_sum($sizes),
            'stagingBytes'=>3*max($sizes)+self::PDF_GROWTH,'budgetBytes'=>$this->budget()];
    }

    private function budget(): int {
        return max(0,(int)$this->config->getAppValue('library','file_sync_backup_bytes','17179869184'));
    }

    public function capacityAvailable(string $uid,array $wait,array &$observations): bool {
        if ($wait['reason']==='backup_budget') {
            $observations['owners'][$uid]??=$this->writer->remainingSyncBudget($uid,$this->budget());
            return $observations['owners'][$uid]>=$wait['bytes'];
        }
        $staging=\OCP\Server::get(SyncStaging::class);
        if (!isset($observations['volumes'])) {
            $probe=$this->temps->getTemporaryFile('.space');
            try { $observations['volumes']=$staging->volumes($probe); }
            finally { if (is_file($probe)) unlink($probe); }
        }
        return $staging->fits($observations['volumes'],$wait['bytes'],$wait['retain']);
    }

    public function captureEdit(string $uid, int $id, array $before, array $after, ?string $onlyField=null): ?array {
        $previous = $this->epub->proposed($before);
        $saved = $this->epub->proposed($after);
        unset($saved['classifications'], $saved['LCC'], $saved['DDC']); // Scheme-specific writeback is selected by the bulk edited-file action.
        $values = array_filter($saved, static fn (array $value, string $field): bool => $value !== $previous[$field], ARRAY_FILTER_USE_BOTH);
        if ($onlyField !== null) $values=array_intersect_key($values,[$onlyField=>true]);
        if ($values === []) return null;

        [$item, $files] = $this->layout($uid, $id, array_keys($values) === ['subjects']);
        if ($item['metadataRevision'] !== $after['metadataRevision']) throw new \DomainException('metadata_changed');
        return [
            'operation' => FileWriteOperation::UpdateRar->value,
            'name' => $files[array_key_first($files)]->getName(),
            'fields' => array_keys($values),
            'values' => $values,
            'editBaseline' => array_intersect_key($previous, $values),
            'revision' => $after['metadataRevision'],
            'catalogueEventId' => $after['catalogueEventId'] ?? null,
            'source' => $this->sourceVersion($files),
            'shelfEpoch' => $item['_embeddedShelfEpoch'] ?? null,
        ];
    }

    public function captureManualEpub(string $uid, int $id, array $fields, string $revision): array {
        if (!$fields || !array_is_list($fields) || array_filter($fields, static fn($f) => !is_string($f)) || array_diff($fields, EpubMetadataWriter::FIELDS)) throw new \InvalidArgumentException('select_fields');
        [$item,$files,$name] = $this->layout($uid,$id,false,true);
        if (!isset($files['epub'])) throw new \DomainException('unsupported_format');
        if ($revision !== $item['metadataRevision']) throw new \OCA\Library\Exception\MetadataConflictException('metadata_changed');
        return ['primaryOnly'=>true,'shelfEpoch'=>$item['_embeddedShelfEpoch'] ?? null,'name'=>$name,'revision'=>$revision,'source'=>$this->sourceVersion($files),
            'fields'=>array_values(array_unique($fields)), 'values'=>array_intersect_key($this->epub->proposed($item),array_flip($fields))];
    }

    private function sourceVersion(array $files): array {
        return array_map(static fn (File $file): array => [
            'id' => (int)$file->getId(),
            'path' => $file->getPath(),
            'etag' => $file->getEtag(),
            'mtime' => $file->getMTime(),
            'size' => $file->getSize(),
        ], $files);
    }

    public function inspect(string $uid,int $id,array $fields,?array $edit=null,?array $roles=null,FileWriteOperation $operation=FileWriteOperation::ConvertToCbz,bool $managed=false,array $removedSubjects=[],bool $refreshParents=false,bool $embeddedOnly=false,?string $expectedRevision=null,bool $catalogueWins=false): array {
        [$item,$files,$name]=$this->layout($uid,$id,$fields === ['subjects'],!empty($edit['primaryOnly']),$managed,$embeddedOnly);
        if ($edit!==null && ($edit['shelfEpoch'] ?? null)!==($item['_embeddedShelfEpoch'] ?? null)) throw new \DomainException('review_changed');
        if (isset($item['_embeddedShelfEpoch'])) {
            $embeddedOnly=true;
        }
        if ($expectedRevision !== null && $item['metadataRevision'] !== $expectedRevision) throw new \DomainException('metadata_changed');
        $unsupported=[];
        if ($embeddedOnly) {
            $item['_historicalFields']=$expectedRevision !== null && !$managed;
            $item['_catalogueWins']=$item['_historicalFields'] && $catalogueWins;
            [$fields,$unsupported]=\OCA\Library\WriteBack\EmbeddedMetadataFields::select(array_key_first($files),$fields,$this->epub->proposed($item),[...EpubMetadataWriter::editedSyncFields(),...($item['_historicalFields'] ? ['genres','subtitle'] : []),...($managed ? ['classifications','subtitle','genres'] : [])]);
            if (!$fields) return ['status'=>'unsupported','reason'=>'no_writable_edits','name'=>$name,'revision'=>$item['metadataRevision'],
                'embeddedOnly'=>true,'unsupportedFields'=>$unsupported,'destinations'=>[],'bytes'=>0,'stagingBytes'=>0,'values'=>[]];
        } else {
            if (isset($files['cbz']) || isset($files['cbr'])) {
                $fields = array_values(array_diff($fields, array_keys(EpubMetadataWriter::CLASSIFICATION_KEYS)));
                if (!$fields) throw new \DomainException('no_writable_edits');
            }
            if ($edit === null && (isset($files['cbz']) || isset($files['cbr'])) && in_array('printedIssue', $fields, true) && !in_array('seriesNumber', $fields, true)) {
                $fields[] = 'seriesNumber';
            }
            if ((isset($files['cbz']) || isset($files['cbr'])) && !isset($files['opf'])) {
                $fields = array_values(array_intersect($fields, array_merge(array_keys(ComicInfoWriter::FIELDS), ['authors'])));
                if (!$fields) throw new \DomainException('no_writable_edits');
            }
        }
        // A saved comic edit carries the exact author list and revision, including while its directory links are indexing.
        $capturedComicEdit = $edit !== null && (isset($files['cbz']) || isset($files['cbr']));
        if (!$capturedComicEdit && in_array('authors',$fields,true) && !in_array($item['authorSyncStatus'],[0,2],true)) throw new \DomainException('authors_not_ready');
        $values=array_intersect_key($this->epub->proposed($item),array_flip($fields));
        if ($edit !== null) {
            $approvedValues = array_intersect_key($edit['values'], array_flip($fields));
            $currentValues = $values;
            ksort($approvedValues);
            ksort($currentValues);
            if ($item['metadataRevision'] !== $edit['revision'] || $currentValues !== $approvedValues) {
                throw new \DomainException('metadata_changed');
            }
            if ($this->sourceVersion($files) !== $edit['source']) throw new \DomainException('source_changed');
        }
        $result=['name'=>$name,'revision'=>$item['metadataRevision'],
            'primaryId'=>(int)$item['fileId'],'values'=>$values,'destinations'=>[],'bytes'=>0,'stagingBytes'=>0];
        if (array_keys($files) === ['opf']) $result['comicSidecarOnly'] = true;
        if (isset($values['subjects'])) {
            $removed = $edit['subjectDelta']['remove'] ?? $edit['editBaseline']['subjects'] ?? $removedSubjects;
            $result['subjectPolicy'] = $item['subjectPolicy'] = $this->writer->subjectPolicy($uid,$values['subjects'],$removed) + ['refresh'=>$refreshParents];
        }
        if (isset($item['_embeddedShelfEpoch'])) $result['shelfEpoch']=$item['_embeddedShelfEpoch'];
        if ($managed) $result['managed']=true;
        if ($embeddedOnly) {
            $result['embeddedOnly'] = true;
            $result['unsupportedFields'] = $unsupported;
        }
        $status='unchanged';
        foreach ($files as $format=>$file) {
            $destinationOperation = $format === 'cbr' ? $operation : FileWriteOperation::Metadata;
            $scanInput=isset($item['_embeddedShelfEpoch']) ? $this->scanInput($file,$item['_embeddedShelfEpoch']) : null;
            $part=$this->stage($uid,$id,$item,$file,$format,$values,null,null,null,$edit['editBaseline']['authors'] ?? null,$roles,$destinationOperation,null,$edit['subjectDelta'] ?? null);
            if ($scanInput!==null) $part['scanInput']=$scanInput;
            if ($edit !== null) {
                $expected = $edit['source'][$format];
                if ($part['fileId'] !== $expected['id'] || $part['path'] !== $expected['path']
                    || $part['etag'] !== $expected['etag'] || $part['size'] !== $expected['size']) {
                    throw new \DomainException('source_changed');
                }
            }
            $destinationStatus = 'unchanged';
            foreach ($part['review']['after'] as $field=>$after) {
                $before=$part['review']['before'][$field];
                if ($before===$after) continue;
                if ($destinationStatus==='unchanged') $destinationStatus='ready';
                // EPUB metadata can contain an explicit empty element instead of omitting the field.
                $hasSourceValue = array_filter($before, static fn(string $value): bool => trim($value) !== '') !== [];
                if ($catalogueWins && $embeddedOnly && $expectedRevision !== null) continue;
                if ($format==='pdf' && !empty($item['_exportPdfFields']) && in_array($field,['authors','title','publisher'],true)) continue;
                if ($field === 'inheritedSubjects' || ($refreshParents && $field === 'subjects')) continue;
                if ($field === 'subjects' && isset($edit['editBaseline']['subjects'])) {
                    $directBefore = array_values(array_diff($before,$part['review']['before']['inheritedSubjects'] ?? []));
                    if ($directBefore === $edit['editBaseline']['subjects'] && $after) continue;
                }
                if (in_array($field, \OCA\Library\WriteBack\ComicCredits::ROLES, true)) continue;
                if ($after === [] || ($hasSourceValue && $before !== ($edit['editBaseline'][$field] ?? null))) $destinationStatus='conflict';
            }
            if ($destinationOperation === FileWriteOperation::ConvertToCbz || !empty($part['review']['needsRoles'])) $destinationStatus = 'conflict';
            $part['comparison'] = $destinationStatus;
            if ($status === 'unchanged' || $destinationStatus === 'conflict') $status = $destinationStatus;
            $result['destinations'][$format]=$part;
            if ($destinationOperation === FileWriteOperation::ConvertToCbz || $part['review']['before']!==$part['review']['after']) {
                $result['bytes']+=$part['size'];
                $result['stagingBytes']=max($result['stagingBytes'],3*$part['size']+self::PDF_GROWTH);
            }
        }
        return ['status'=>$status]+$result;
    }

    /** Use exactly the inputs that the embedded scanner would observe. */
    private function scanInput(File $file,string $epoch): ?array {
        $root=(int)explode(':',$epoch,2)[0];
        $direct=in_array($root,(new DirectDiskScan($this->config))->rootIds(),true);
        $local=$direct ? (new LocalPublicationIdentity())->observe($file) : null;
        if ($direct && $local===null) return null;
        $fingerprint=$this->metadata->metadataInputFingerprint($file,$root,localRevision:$local['localRevision'] ?? null,embeddedOnly:true);
        return $fingerprint===null ? null : ['root'=>$root,'storage'=>$file->getStorage()->getId(),
            'fingerprint'=>$fingerprint,'local'=>$local,'mtime'=>$file->getMTime()];
    }

    public function inspectProvider(string $uid, int $id, array $row): array {
        [$item,$files,$name] = $this->layout($uid,$id,false,true);
        $format = array_key_first($files);
        $file = $files[$format];
        $source = $row['providerSource'];
        if (($row['shelfEpoch'] ?? null)!==($item['_embeddedShelfEpoch'] ?? null)) throw new \DomainException('review_changed');
        if ($item['metadataRevision'] !== $row['revision']) throw new \DomainException('metadata_changed');
        $home = \OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($uid);
        $expectedPath = $home->getPath().'/'.ltrim($source['path'],'/');
        if ($file->getId() !== $source['id'] || $file->getEtag() !== $source['etag'] || $file->getMTime() !== $source['mtime']
            || $file->getSize() !== $source['size'] || $file->getPath() !== $expectedPath) throw new \DomainException('source_changed');
        $values = array_intersect_key($this->epub->proposed($item), $row['providerPatch']['values']);
        if (isset($row['providerPatch']['values']['subjects'])) $item['subjectPolicy'] = $this->writer->subjectPolicy($uid,$row['providerPatch']['values']['subjects']);
        $part = $this->stage($uid,$id,$item,$file,$format,$values,null,null,null,null,null,FileWriteOperation::Metadata,$row['providerPatch']);
        if ($part['path'] !== $expectedPath || $part['etag'] !== $source['etag'] || $part['size'] !== $source['size']
            || $file->getEtag() !== $source['etag']) throw new \DomainException('source_changed');
        $changed = $part['review']['before'] !== $part['review']['after'];
        $part['comparison'] = $changed ? 'ready' : 'unchanged';
        return (isset($item['subjectPolicy']) ? ['subjectPolicy'=>$item['subjectPolicy']] : []) + ['name'=>$name, 'primaryId'=>$source['id'], 'values'=>$values, 'destinations'=>[$format=>$part],
            'bytes'=>$changed ? $part['size'] : 0, 'stagingBytes'=>$changed ? 3*$part['size']+self::PDF_GROWTH : 0];
    }

    /** Pass an authorized regular-file descriptor to the reader; wrapped/non-local storage keeps the staged path. */
    private function inspectLocalPdf(File $file,array $values,?array $delta,?array $policy,bool $catalogueWins,bool $exportPdfFields): ?array {
        if (!is_dir('/proc/self/fd') || !$file->getStorage()->isLocal() || $file->isEncrypted()) return null;
        $etag=$file->getEtag();
        $source=$file->fopen('rb');
        if (!is_resource($source)) throw new \DomainException('source_unavailable');
        $native=null;
        try {
            $native=stream_get_meta_data($source)['wrapper_type']==='plainfile' ? $source
                : (new ArchiveCoverService())->openLocalEquivalent($file,$source,true);
            if (!$native) return null;
            $stat=fstat($native);
            if (!$stat || ($stat['mode'] & 0170000)!==0100000 || (int)$stat['size']!==$file->getSize()) return null;
            $review=PdfMetadataWriter::prepare('', ['catalogue'=>true,'inspect'=>true,'values'=>$values,
                'catalogueWins'=>$catalogueWins,'syncInfo'=>$exportPdfFields,'subjectDelta'=>$delta,'subjectPolicy'=>$policy,'classifications'=>[]],$native);
            $after=fstat($native);
            foreach (['dev','ino','size','mtime','ctime'] as $key) if ($stat[$key]!==$after[$key]) throw new \DomainException('source_changed');
            if ($file->getEtag()!==$etag || $review['sourceBytes']!==$stat['size']) throw new \DomainException('source_changed');
            return ['fileId'=>(int)$file->getId(),'path'=>$file->getPath(),'name'=>$file->getName(),'etag'=>$etag,
                'size'=>$stat['size'],'hash'=>$review['sourceHash'],'review'=>$review,'operation'=>FileWriteOperation::Metadata->value,
                'comparisonSourceBytes'=>$stat['size'],'comparisonStagedBytes'=>0];
        } finally {
            if (is_resource($native) && $native!==$source) fclose($native);
            fclose($source);
        }
    }

    private function stage(string $uid,int $id,array $item,File $file,string $format,array $values,?string $receipt,?array $expected,?string $run,?array $baseline,?array $roles,FileWriteOperation $operation,?array $providerPatch=null,?array $subjectDelta=null): array {
        if ($receipt===null && $format==='pdf' && $providerPatch===null) {
            $local=$this->inspectLocalPdf($file,$values,$subjectDelta,$item['subjectPolicy'] ?? null,!empty($item['_catalogueWins']),!empty($item['_exportPdfFields']));
            if ($local!==null) return $local;
        }
        $source=$this->temps->getTemporaryFile('.'.$format);
        $target=$receipt===null && $format!=='cbr' ? $source : $this->temps->getTemporaryFile('.'.$format);
        try {
            $size=$file->getSize();$limit=$this->limit($format);
            if ($size<0 || $size>$limit) throw new \LengthException('file_limit');
            // Explicit CBR conversion may expand a compressed archive up to its output limit.
            $footprint=$operation===FileWriteOperation::ConvertToCbz ? $limit : $size;
            $release=\OCP\Server::get(SyncStaging::class)->reserve($source,$footprint,$receipt!==null);
            $etag=$file->getEtag(); $stream=$file->fopen('rb'); $out=fopen($source,'wb');
            if (!is_resource($stream) || !is_resource($out)) throw new \DomainException('source_unavailable');
            try { if (stream_copy_to_stream($stream,$out,$limit+1)!==$size) throw new \DomainException('source_changed'); }
            finally { fclose($stream);fclose($out); }
            $hash=hash_file('sha256',$source);
            if ($expected && ($hash!==$expected['hash'] || $etag!==$expected['etag'] || $file->getPath()!==$expected['path'])) throw new \DomainException('source_changed');
            if ($operation === FileWriteOperation::UpdateRar) {
                $xml = $this->temps->getTemporaryFile('.xml');
                $rarReview = RarComicInfoWriter::prepare($source,$target,$xml,$limit,$values,$receipt === null,$baseline,$roles);
            } elseif ($operation === FileWriteOperation::ConvertToCbz) {
                $targetPath = substr($file->getPath(), 0, -3).'cbz';
                $this->checkRename($file, $targetPath);
                $converter = new \Symfony\Component\Process\Process(['python3', '-B', dirname(__DIR__).'/Metadata/reader/cbr_to_cbz.py',$source,$target,(string)$limit]);
                $converter->setTimeout(130);
                $converter->disableOutput();
                if ($converter->run() !== 0) throw new \DomainException('cbr_conversion_unavailable');
            } elseif ($target!==$source && !copy($source,$target)) throw new \RuntimeException('staging_failed');
            $fields=array_keys($values);
            $inspectSchemes=$receipt===null && $providerPatch===null && $fields && !array_diff($fields,array_keys(EpubMetadataWriter::CLASSIFICATION_KEYS));
            if ($subjectDelta !== null) $item['subjectDelta']=$subjectDelta;
            if ($providerPatch !== null && isset($item['subjectPolicy'])) $providerPatch['subjectPolicy'] = $item['subjectPolicy'];
            $review=$rarReview ?? match($format) {
                'cbz','cbr'=>ComicInfoWriter::prepare($target, $values, $receipt === null, $baseline, $roles),
                'pdf'=>PdfMetadataWriter::prepare($target,$providerPatch !== null ? $providerPatch + ['inspect'=>$receipt===null] : ['catalogue'=>true,'catalogueWins'=>!empty($item['_catalogueWins']),'syncInfo'=>!empty($item['_exportPdfFields']),'inspect'=>$receipt===null,'values'=>$values,'subjectDelta'=>$subjectDelta,'subjectPolicy'=>$item['subjectPolicy'] ?? null,'classifications'=>[]]),
                'epub'=>$this->epub->prepare($target,$item,$providerPatch === null ? $fields : array_keys($providerPatch['values']),$providerPatch,$inspectSchemes),
                'opf'=>$this->epub->prepareSidecar($target,$item,$fields,$inspectSchemes)
            };
            $part=['fileId'=>(int)$file->getId(),'path'=>$file->getPath(),'name'=>$file->getName(),'etag'=>$etag,'size'=>$size,'hash'=>$hash,'review'=>$review];
            $part['operation'] = $operation->value;
            if ($receipt===null) {
                $part['comparisonSourceBytes']=$size;
                $part['comparisonStagedBytes']=$size;
            }
            if ($receipt!==null) {
                if ($review['before']!==$expected['review']['before'] || $review['after']!==$expected['review']['after']) throw new \DomainException('review_changed');
                $this->writer->retainSync($uid,$id,$receipt,['sync'=>true,'subjectPlan'=>isset($item['subjectPolicy']) ? ['direct'=>$providerPatch['values']['subjects'] ?? $values['subjects'],'parents'=>$item['subjectPolicy']['parents']] : null,'historicalFields'=>!empty($item['_historicalFields']),'managed'=>!empty($item['_managedShelf']),'syncRun'=>$run,'catalogueEventId'=>$expected['catalogueEventId'] ?? null,'limit'=>$limit,'primaryId'=>(int)$item['fileId'],
                    'fileId'=>$part['fileId'],'path'=>$part['path'],'conversionPath'=>$targetPath ?? null,'operation'=>$operation->value,'etag'=>$etag,'name'=>$part['name'],'sourceBytes'=>$size,
                    'values'=>$values,'sourceHash'=>$hash,'targetHash'=>hash_file('sha256',$target),'review'=>$review,'revision'=>$item['metadataRevision'],
                    'confirmUntil'=>time()+604800],$source,$target,$this->budget());
            }
            return $part;
        } finally { if (isset($xml) && is_file($xml)) unlink($xml); if ($target!==$source && is_file($target)) unlink($target); if (is_file($source)) unlink($source); if (isset($release)) $release(); }
    }

    private function receipt(string $run,int $id,string $format): string {
        return substr(hash('sha256',$run.':'.$id.':'.$format),0,32);
    }

    public function execute(string $uid,string $run,int $id,array $row,bool $restore,?array &$destination=null, ?array &$verified=null): void {
        if (!$restore) {
            $epoch=ManagedShelfEvents::embeddedEpoch($this->db,$uid,$id);
            if (($row['shelfEpoch'] ?? null)!==$epoch) throw new \DomainException('review_changed');
        }
        if (isset($row['destinations']['cbr']) && FileWriteOperation::fromDestination('cbr',$row['destinations']['cbr']) === FileWriteOperation::ConvertToCbz) {
            $this->convert($uid,$run,$id,$row,$restore);
            return;
        }
        $comicSidecarOnly = $row['comicSidecarOnly'] ?? false;
        [$item,$files]=$this->layout($uid,$id,$comicSidecarOnly,isset($row['providerPatch']) || !empty($row['primaryOnly']),!empty($row['managed']),!empty($row['embeddedOnly']),$restore);
        $item['_catalogueWins']=!empty($row['catalogueWins']) && !empty($row['embeddedOnly']) && !empty($row['snapshotRevision']);
        $item['_historicalFields']=!empty($row['embeddedOnly']) && !empty($row['snapshotRevision']) && empty($row['managed']);
        if (array_keys($files)!==array_keys($row['destinations']) || (int)$item['fileId']!==$row['primaryId']) throw new \DomainException('source_changed');
        if (!$restore && ($row['revision']!==$item['metadataRevision'] || array_intersect_key($this->epub->proposed($item),$row['values'])!==$row['values'])) throw new \DomainException('metadata_changed');
        if (!$restore && isset($row['subjectPolicy'])) {
            $direct = $row['providerPatch']['values']['subjects'] ?? $row['values']['subjects'];
            $item['subjectPolicy'] = $this->writer->subjectPolicy($uid,$direct,$row['subjectPolicy']['remove']) + array_intersect_key($row['subjectPolicy'],['refresh'=>true]);
            if ($item['subjectPolicy'] !== $row['subjectPolicy']) throw new \DomainException('review_changed');
        }
        // RC2 approvals cover the complete group. RC3 keeps an explicit subset for conflicting rows.
        $approved = isset($row['approvedFormats']) ? array_intersect_key($files, array_flip($row['approvedFormats'])) : $files;
        $receipts=[];
        foreach ($approved as $format=>$file) {
            $expected=$row['destinations'][$format];
            $destination=['format'=>$format, 'name'=>$expected['name']];
            if ($file->getId()!==$expected['fileId'] || $file->getPath()!==$expected['path']) throw new \DomainException('source_changed');
            if ($expected['review']['before']===$expected['review']['after']) {
                if (!$restore && $expected['etag']!==$file->getEtag()) throw new \DomainException('source_changed');
                if (!$restore) $this->verifyHash($uid,$expected,$format,$expected['hash']);
                continue;
            }
            $key=$this->receipt($run,$id,$format);
            $job=$this->writer->syncReceipt($uid,$key);
            $expected['catalogueEventId'] = $row['catalogueEventId'] ?? null;
            if (!$job && !$restore) $this->stage($uid,$id,$item,$file,$format,$row['values'],$key,$expected,$run,$row['editBaseline']['authors'] ?? null,$row['creditRoles'] ?? null,FileWriteOperation::fromDestination($format,$expected),$row['providerPatch'] ?? null,$row['subjectDelta'] ?? null);
            if ($restore && !$job) throw new \DomainException('backup_unavailable');
            if ($job && $job['status']==='applied') $this->verifyHash($uid,$expected,$format,$job['data']['targetHash']);
            $receipts[$format]=$key;
        }
        foreach ($restore ? array_reverse($receipts, true) : $receipts as $format=>$key) {
            $destination=['format'=>$format,'name'=>$row['destinations'][$format]['name']];
            $job=$this->writer->syncReceipt($uid,$key);
            if ($restore && in_array($job['status'],['preview','rolled_back'],true)) continue;
            [, $current]=$this->layout($uid,$id,$comicSidecarOnly,isset($row['providerPatch']) || !empty($row['primaryOnly']),!empty($row['managed']),!empty($row['embeddedOnly']),$restore);
            if (array_map(static fn(File $f)=>[$f->getId(),$f->getPath()],$current)!==array_map(static fn(File $f)=>[$f->getId(),$f->getPath()],$files)) throw new \DomainException('source_changed');
            $out=$this->writer->apply($uid,$key,$restore,true);
            if ($out['status']!==($restore?'restored':'applied')) throw new \DomainException('recovery_required');
        }
        // Verify the group before acknowledging success, including retries of completed substeps.
        foreach ($approved as $format=>$file) {
            $part=$row['destinations'][$format];$target=$part['hash'];
            $destination=['format'=>$format,'name'=>$part['name']];
            $key=$this->receipt($run,$id,$format);
            $installed=!$restore && in_array($key,$receipts,true) ? $this->writer->syncReceipt($uid,$key)['data'] : null;
            if ($installed!==null) $target=$installed['targetHash'];
            $observe=$installed!==null && empty($installed['reconciliationPending']) && isset($part['scanInput'],$row['shelfEpoch']);
            $written=$this->verifyHash($uid,$part,$format,$target,$observe ? $row['shelfEpoch'] : null,$scanInput);
            $verified[$part['fileId']]=['originalEtag'=>$part['etag'],'originalSize'=>$part['size'],'etag'=>$written->getEtag(),'size'=>$written->getSize()];
            if ($observe && $scanInput!==null) $verified[$part['fileId']]['scanInput']=$scanInput;
        }
        foreach ($receipts as $format=>$key) {
            if (FileWriteOperation::fromDestination($format,$row['destinations'][$format]) !== FileWriteOperation::UpdateRar) $this->writer->releaseSyncCandidate($uid,$key);
        }
    }

    public function acknowledgeRecovery(string $uid,string $run,int $item,array $plan,bool $restored=false): array {
        $ids=[];
        foreach ($plan['destinations'] as $format=>$part) {
            if (isset($plan['approvedFormats']) && !in_array($format,$plan['approvedFormats'],true)) continue;
            if (FileWriteOperation::fromDestination($format,$part) === FileWriteOperation::ConvertToCbz) {
                if (!OperationRetention::workingOnly()) return [];
                $ids[]=$this->receipt($run,$item,$format);
                continue;
            }
            if ($part['review']['before']!==$part['review']['after']) $ids[]=$this->receipt($run,$item,$format);
        }
        if (!$restored) $this->advanceScannerFingerprint($uid,$plan);
        return $this->writer->acknowledgeRecovery($uid,$ids,$restored);
    }

    /** Advance an already-indexed publication inside the same transaction as the verified checkpoint.
     * A stale baseline, changed scanner, move or intervening scan falls back to normal extraction.
     */
    private function advanceScannerFingerprint(string $uid,array $plan): void {
        foreach ($plan['destinations'] as $format=>$part) {
            $old=$part['scanInput'] ?? null;
            $verified=$plan['verifiedFiles'][$part['fileId']] ?? [];
            $new=$verified['scanInput'] ?? null;
            if (!$old || !$new || $old['storage']!==$new['storage'] || $old['root']!==$new['root']) continue;
            $revision=PublicationMetadataService::PIPELINE_REVISION.(in_array($format,['cbz','cbr'],true) ? '-comic-1' : '');
            $local=$new['local'];
            $localSql=$local===null ? '' : ',local_revision=?,local_sample=?,local_identity=?';
            $localValues=$local===null ? [] : [$local['localRevision'],$local['localSample'],$local['localIdentity']];
            $this->db->executeStatement("UPDATE *PREFIX*library_files SET metadata_input_fingerprint=?,etag=?,size=?,mtime=?".$localSql."
                WHERE user_id=? AND file_id=? AND root_id=? AND etag=? AND metadata_input_fingerprint=?
                AND metadata_extractor_revision=? AND scan_status='indexed'",
                [$new['fingerprint'],$verified['etag'],$verified['size'],$new['mtime'],...$localValues,$uid,$part['fileId'],
                 $old['root'],$part['etag'],$old['fingerprint'],$revision]);
        }
    }

    public function releaseAcknowledged(string $uid,array $ids): void {
        $this->writer->releaseAcknowledged($uid,$ids);
    }

    private function checkRename(File $file,string $path): void {
        $parent = $file->getParent();
        if ($this->db->executeQuery('SELECT 1 FROM *PREFIX*share WHERE file_source=? AND item_type=?',[$file->getId(),'file'])->fetchOne()) throw new \DomainException('conversion_shared_file');
        if ($file->getMountPoint()->getMountType() === 'shared') throw new \DomainException('conversion_read_only');
        if (!$parent->isCreatable() || !$file->isDeletable()) throw new \DomainException('conversion_read_only');
        if ($parent->nodeExists(basename($path))) throw new \DomainException('conversion_name_taken');
    }

    private function convert(string $uid,string $run,int $id,array $row,bool $restore): void {
        $part = $row['destinations']['cbr'];
        $key = $this->receipt($run,$id,'cbr');
        $item = $this->access->require($uid,$id);
        if ((int)$item['fileId'] !== $part['fileId']) throw new \DomainException('source_changed');
        $file = $this->writer->writableFile($uid,$part['fileId']);
        $original = $part['path'];
        $converted = substr($original, 0, -3).'cbz';
        if (!in_array($file->getPath(),[$original,$converted],true)) throw new \DomainException('source_changed');
        $job = $this->writer->syncReceipt($uid,$key);
        if (!$restore && ($item['metadataRevision'] !== $row['revision'] || array_intersect_key($this->epub->proposed($item),$row['values']) !== $row['values'])) {
            if (($job['status'] ?? '') === 'preview' && $file->getPath() === $converted) {
                $this->moveConversion($uid,$file,$original,$part['hash']);
            }
            throw new \DomainException('metadata_changed');
        }
        if (!$restore && $file->getPath() === $original && (!$job || $job['status'] === 'preview') && $file->getEtag() !== $part['etag']) throw new \DomainException('source_changed');
        if (!$job) {
            if ($restore || $file->getPath() !== $original) throw new \DomainException('backup_unavailable');
            $part['catalogueEventId'] = $row['catalogueEventId'] ?? null;
            $this->stage($uid,$id,$item,$file,'cbr',$row['values'],$key,$part,$run,$row['editBaseline']['authors'] ?? null,$row['creditRoles'] ?? null,FileWriteOperation::ConvertToCbz);
            $job = $this->writer->syncReceipt($uid,$key);
        }
        $target = $restore ? $original : $converted;
        $desired = $restore ? $part['hash'] : $job['data']['targetHash'];
        $previousPath = $restore ? $converted : $original;
        $previousHash = $restore ? $job['data']['targetHash'] : $part['hash'];
        if ($restore && $file->getPath() === $converted && in_array($job['status'],['writing','recovery_required','restored'],true)) {
            $this->checkRename($file,$original);
            $out = $this->writer->apply($uid,$key,true,true);
            if ($out['status'] !== 'restored') throw new \DomainException('recovery_required');
            $previousHash = $part['hash'];
        }
        if ($file->getPath() !== $target) {
            $this->moveConversion($uid,$file,$target,$previousHash);
        }
        try {
            $result = $this->writer->apply($uid,$key,$restore,true);
            if ($result['status'] !== ($restore ? 'restored' : 'applied')) throw new \DomainException('recovery_required');
        } catch (\Throwable $error) {
            // A rejected write leaves the original bytes intact. Return their original filename too.
            $current = $this->writer->writableFile($uid,$part['fileId']);
            if ($current->getPath() === $target) $this->moveConversion($uid,$current,$previousPath,$previousHash);
            throw $error;
        }
        $part['path'] = $target;
        $this->verifyHash($uid,$part,'cbr',$desired);
        $fresh = $this->writer->writableFile($uid,$part['fileId']);
        $extension = $restore ? strtolower(pathinfo($original, PATHINFO_EXTENSION)) : 'cbz';
        $path = rtrim(dirname($item['cachedPath']),'/').'/'.basename($target);
        $this->db->executeStatement('UPDATE *PREFIX*library_files SET cached_path=?,extension=?,mime_type=?,size=?,mtime=?,etag=?,updated_at=? WHERE user_id=? AND file_id=?',
            [$path,$extension,$fresh->getMimeType(),$fresh->getSize(),$fresh->getMTime(),$fresh->getEtag(),time(),$uid,$part['fileId']]);
        // Both retained streams are needed to recognize interrupted conversions until the receipt expires.
    }

    private function moveConversion(string $uid,File $file,string $target,string $hash): void {
        $this->checkRename($file,$target);
        $expected = ['fileId'=>$file->getId(), 'path'=>$file->getPath()];
        $transfer = $this->filing ?? \OCP\Server::get(FilingTransfer::class);
        $transfer->renameComic($file,$target,function () use ($uid,$expected,$hash) {
            // View has locked the node for rename. Reading its storage stream avoids reacquiring that lock.
            $node = $this->writer->writableFile($uid,$expected['fileId']);
            if ($node->getPath() !== $expected['path']) throw new \DomainException('source_changed');
            $stream = $node->getStorage()->fopen($node->getInternalPath(),'rb');
            if (!is_resource($stream)) throw new \DomainException('source_unavailable');
            try {
                $digest = hash_init('sha256');
                hash_update_stream($digest,$stream,$this->limit('cbr')+1);
                if (hash_final($digest) !== $hash) throw new \DomainException('source_changed');
            } finally { fclose($stream); }
        });
    }

    private function verifyHash(string $uid,array $part,string $format,string $target,?string $epoch=null,?array &$scanInput=null): File {
        $fresh=$this->writer->writableFile($uid,$part['fileId']);
        $etag=$fresh->getEtag();
        $before=$epoch===null ? null : $this->scanInput($fresh,$epoch);
        $stream=$fresh->fopen('rb');
        if (!is_resource($stream)) throw new \DomainException('source_unavailable');
        try { $h=hash_init('sha256');hash_update_stream($h,$stream,$this->limit($format)+1);$actual=hash_final($h); }
        finally { fclose($stream); }
        if ($fresh->getPath()!==$part['path'] || $actual!==$target || $fresh->getEtag()!==$etag) throw new \DomainException('source_changed');
        $scanInput=null;
        if ($before!==null && $this->scanInput($fresh,$epoch)===$before) $scanInput=$before;
        return $fresh;
    }

    public function destinationState(string $uid,string $run,int $id,string $format,int $fileId): ?array {
        try { $this->writer->writableFile($uid,$fileId); } catch (\DomainException|\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) { return null; }
        $key=$this->receipt($run,$id,$format);
        $job=$this->writer->syncReceipt($uid,$key);
        return $job ? ['receipt'=>empty($job['data']['releaseVerified']) ? $key : null,'state'=>$job['status'],'expires'=>(int)$job['expires_at']] : [];
    }

    /** Reopen every destination of an interrupted managed write without staging or installing data. */
    public function verifyInstalled(string $uid,string $run,int $id,array $plan): void {
        [$item,$files]=$this->layout($uid,$id,managed:true,embeddedOnly:!empty($plan['embeddedOnly']));
        if ((int)$item['fileId']!==$plan['primaryId'] || array_keys($files)!==array_keys($plan['destinations'])) throw new \DomainException('recovery_required');
        foreach ($plan['destinations'] as $format=>$part) {
            if ($files[$format]->getId()!==$part['fileId']) throw new \DomainException('recovery_required');
            $target=$part['hash'];
            if ($part['review']['before']!==$part['review']['after']) {
                $receipt=$this->writer->syncReceipt($uid,$this->receipt($run,$id,$format));
                if (($receipt['status'] ?? null)!=='applied') throw new \DomainException('recovery_required');
                $target=$receipt['data']['targetHash'];
            }
            try { $this->verifyHash($uid,$part,$format,$target); }
            catch (\DomainException $error) {
                if ($error->getMessage()==='source_changed') throw new \DomainException('recovery_required',0,$error);
                throw $error;
            }
        }
    }

    public function hasWritten(string $uid,string $run,int $item,array $data): bool {
        foreach (array_keys($data['destinations']??[]) as $format) {
            $job=$this->writer->syncReceipt($uid,$this->receipt($run,$item,$format));
            if ($job && in_array($job['status'],['applied','writing','recovery_required','restored'],true)) return true;
        }
        return false;
    }
}
