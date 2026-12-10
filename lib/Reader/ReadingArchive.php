<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\Files\File;
use OCP\IDBConnection;

/** Portability of positions is conditional on both current access and matching source bytes. */
final class ReadingArchive {
    public const ADAPTERS = ['reader_epub'=>ReadingStateStore::EPUB,'reader_koreader'=>ReaderConnections::KOREADER,'reader_annotations'=>ReaderAnnotations::ADAPTER];
    private const HASH_LIMIT = 1073741824;

    public function __construct(private IDBConnection $db, private ReadingStateStore $store,
        private ReaderPositions $legacy, private ReadingFileAccess $files) {}

    public function clear(string $uid): void {
        // App data and SQL are separate stores. Clearing the legacy fallback first keeps retries safe.
        $this->legacy->deleteUser($uid);
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('DELETE FROM *PREFIX*library_read_observed WHERE login IN '
                . '(SELECT login FROM *PREFIX*library_read_devices WHERE user_id=?)',[$uid]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_read_documents WHERE user_id=?',[$uid]);
            $this->store->clearPositions($uid);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    private function rows(string $sql, array $params): array {
        $r = $this->db->executeQuery($sql,$params);
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    }

    /** At most one sparse state record and one book stream per worker step. */
    public function next(string $uid, string $kind, int $after): ?array {
        $adapter = self::ADAPTERS[$kind];
        $found = $this->rows('SELECT item_id,payload FROM *PREFIX*library_read_state '
            . 'WHERE user_id=? AND adapter=? AND item_id>? ORDER BY item_id LIMIT 1',[$uid,$adapter,$after]);
        if (!$found) return null;
        $item = (int)$found[0]['item_id'];
        $events = json_decode($found[0]['payload'],true,16,JSON_THROW_ON_ERROR);
        return [$item,$this->export($uid,$item,$adapter,$events)];
    }

    public function legacy(string $uid, int $item): ?array {
        if (!$this->legacy->hasLegacyPosition($uid,$item)) return null;
        $state = $this->store->read($uid,$item,ReadingStateStore::EPUB);
        if ($state['stored'] || !$state['events']) return null;
        return $this->export($uid,$item,ReadingStateStore::EPUB,$state['events']);
    }

    private function hash(File $file): string {
        $size = $file->getSize();
        if ($size <= 0 || $size > self::HASH_LIMIT) throw new \DomainException('reading_evidence_limit');
        $stream = $file->fopen('rb');
        if (!is_resource($stream)) throw new \DomainException('file_not_found');
        try {
            $ctx = hash_init('sha256');
            if (hash_update_stream($ctx,$stream,$size+1) !== $size) throw new \DomainException('reading_edition_changed');
            return hash_final($ctx);
        } finally { fclose($stream); }
    }

    private function revision(File $file): string {
        return hash('sha256',$file->getId() . ':' . $file->getEtag());
    }

    private function export(string $uid, int $item, string $adapter, array $events): array {
        $header = ['schema'=>1,'adapter'=>$adapter];
        // A missing source prevents anchor matching. The account may still export its own written notes.
        $unavailable=$adapter===ReaderAnnotations::ADAPTER ? ['detachedEntries'=>$events[0]['locator']['entries'] ?? []] : [];
        $owned = $this->rows('SELECT f.cached_path FROM *PREFIX*library_items i JOIN *PREFIX*library_files f '
            . 'ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND i.id=?',[$uid,$item]);
        $grant = 0;
        if ($owned) {
            $match = ['scope'=>'owned','path'=>$owned[0]['cached_path']];
        } elseif ($adapter!==ReaderConnections::KOREADER && ($events[0]['locator']['grant'] ?? 0)>0) {
            $grant=(int)$events[0]['locator']['grant'];
            $match=['scope'=>'shared'];
        } else {
            // A shared book can be matched on another instance only after its recipient pairs it there.
            $binding = $events[0]['locator']['binding'] ?? '';
            $bound = $this->rows('SELECT grant_id,digest FROM *PREFIX*library_read_documents '
                . 'WHERE user_id=? AND item_id=? AND binding_id=?',[$uid,$item,$binding]);
            if (!$bound) return $header+$unavailable+['unavailable'=>'shared_source_unavailable'];
            $grant = (int)$bound[0]['grant_id'];
            $match = ['scope'=>'shared','digest'=>$bound[0]['digest']];
        }
        try {
            $lease = $this->files->lease($uid,$grant,$item);
            if (!$lease) return $header+$unavailable+['unavailable'=>'file_not_found'];
            try {
                $file = $lease->file;
                if ($match['scope']==='shared' && !isset($match['digest'])) {
                    $match['digest']=KoreaderSync::binaryDigest($file);
                }
                $match += ['bytes'=>$file->getSize(),'sha256'=>$this->hash($file)];
                $revision = $this->revision($file);
                $history = [];
                foreach ($events as $entry) {
                    $point = $entry['locator'];
                    unset($point['binding'], $point['grant']);
                    if ($adapter===ReaderAnnotations::ADAPTER) {
                        foreach ($point['entries'] as &$mark) if ($mark['revision']===$revision) $mark['revision']='current';
                        unset($mark);
                    }
                    $history[] = ['format'=>$entry['format'],'event'=>$entry['event'],'device'=>$entry['device'],
                        'edition'=>$entry['revision']===$revision ? 'current' : $entry['revision'],
                        'locator'=>$point,'clientTime'=>$entry['clientTime'],'receivedAt'=>$entry['receivedAt']];
                }
                return $header+['match'=>$match,'history'=>$history];
            } finally { $lease->close(); }
        } catch (\UnexpectedValueException) {
            return $header+$unavailable+['unavailable'=>'reading_source_unavailable'];
        } catch (\DomainException $e) {
            return $header+$unavailable+['unavailable'=>$e->getMessage()];
        } catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException) {
            return $header+$unavailable+['unavailable'=>'file_not_found'];
        }
    }

    private function string(mixed $value, int $max): string {
        if (!is_string($value) || $value==='' || strlen($value)>$max || !mb_check_encoding($value,'UTF-8')
            || preg_match('/[\p{Cc}]/u',$value)) throw new \InvalidArgumentException();
        return $value;
    }

    private function integer(array $data,string $key,int $min,int $max): int {
        $v = $data[$key] ?? null;
        if (!is_int($v) || $v<$min || $v>$max) throw new \InvalidArgumentException();
        return $v;
    }

    private function hex(mixed $v,int $size,bool $empty=false): string {
        if ($empty && $v==='') return '';
        if (!is_string($v) || strlen($v)!==$size || !preg_match('/^[a-f0-9]+$/D',$v)) throw new \InvalidArgumentException();
        return $v;
    }

    private function locator(string $adapter,array $point): array {
        if ($adapter===ReaderConnections::KOREADER) {
            $pct=$point['percentage'] ?? null;
            if ((!is_int($pct) && !is_float($pct)) || !is_finite((float)$pct) || $pct<0 || $pct>1) throw new \InvalidArgumentException();
            return ['progress'=>$this->string($point['progress'] ?? null,2048),'percentage'=>$pct,
                'device'=>$this->string($point['device'] ?? null,80),'device_id'=>$this->string($point['device_id'] ?? null,128)];
        }
        $out=['chapter'=>$this->integer($point,'chapter',0,9999),'block'=>$this->integer($point,'block',0,50000),
            'fraction'=>$this->integer($point,'fraction',0,1000)];
        if (isset($point['total']) || isset($point['resource'])) {
            $out['total']=$this->integer($point,'total',$out['chapter']+1,10000);
            $out['resource']=$this->hex($point['resource'] ?? null,64);
        }
        if (isset($point['textBlock']) || isset($point['character']) || isset($point['inset'])) {
            $out['textBlock']=$this->integer($point,'textBlock',0,50000);
            $out['character']=$this->integer($point,'character',0,2097152);
            $out['inset']=$this->integer($point,'inset',-1000,1000);
        }
        return $out;
    }

    private function events(string $adapter,array $history,File $file,int $grant): array {
        if (!$history || !array_is_list($history) || count($history)>1+ReadingStateStore::HISTORY_LIMIT) throw new \InvalidArgumentException();
        if ($adapter===ReaderAnnotations::ADAPTER && count($history)!==1) throw new \InvalidArgumentException();
        $revision=$this->revision($file);
        $events=[];
        foreach ($history as $e) {
            if (!is_array($e) || ($e['format'] ?? null)!==1 || !is_array($e['locator'] ?? null)) throw new \DomainException('unsupported_reader_version');
            $edition=$e['edition'] ?? null;
            $locator=$e['locator'];
            if ($adapter===ReaderAnnotations::ADAPTER) {
                $marks=$locator['entries'] ?? null;
                if (!is_array($marks)) throw new \InvalidArgumentException();
                foreach ($marks as &$mark) if (($mark['revision'] ?? null)==='current') $mark['revision']=$revision;
                unset($mark);
                $locator=['entries'=>ReaderAnnotations::validate($marks)];
            } else {
                $locator=$this->locator($adapter,$locator);
            }
            $events[]=['format'=>1,'event'=>$this->hex($e['event'] ?? null,32,true),
                'device'=>$this->hex($e['device'] ?? null,32,true),'fileId'=>$file->getId(),
                'revision'=>$edition==='current' ? $revision : $this->hex($edition,64),
                'locator'=>$locator + ($adapter!==ReaderConnections::KOREADER && $grant>0 ? ['grant'=>$grant] : []),
                'clientTime'=>isset($e['clientTime']) ? $this->integer($e,'clientTime',0,253402300799) : null,
                'receivedAt'=>isset($e['receivedAt']) ? $this->integer($e,'receivedAt',0,253402300799) : null];
            if ($edition!=='current' && $edition===$revision) throw new \DomainException('reading_edition_changed');
        }
        return $events;
    }

    /** Obtain a fresh lease, including on apply, before replacing any IDs with destination IDs. */
    private function resolve(string $uid, array $match): array {
        $size=$this->integer($match,'bytes',1,self::HASH_LIMIT);
        $sha=$this->hex($match['sha256'] ?? null,64);
        if (($match['scope'] ?? null)==='owned') {
            $path=$this->string($match['path'] ?? null,4096);
            $found=$this->rows('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f '
                . 'ON f.id=i.library_file_id AND f.user_id=i.user_id WHERE i.user_id=? AND f.cached_path=? AND f.size=? LIMIT 2',
                [$uid,$path,$size]);
            if (count($found)!==1) throw new \DomainException($found ? 'ambiguous_file' : 'file_not_found');
            $id=(int)$found[0]['id']; $grant=0;
        } elseif (($match['scope'] ?? null)==='shared') {
            $digest=$this->hex($match['digest'] ?? null,32);
            $bound=$this->rows('SELECT item_id,grant_id FROM *PREFIX*library_read_documents WHERE user_id=? AND digest=? AND grant_id>0',[$uid,$digest]);
            if (!$bound) throw new \DomainException('shared_source_unavailable');
            $id=(int)$bound[0]['item_id']; $grant=(int)$bound[0]['grant_id'];
        } else throw new \InvalidArgumentException();
        $lease=$this->files->lease($uid,$grant,$id);
        if (!$lease) throw new \DomainException('file_not_found');
        try {
            if ($lease->file->getSize()!==$size || !hash_equals($sha,$this->hash($lease->file))) throw new \DomainException('reading_edition_changed');
            return [$id,$lease,$grant];
        } catch (\Throwable $e) { $lease->close(); throw $e; }
    }

    public function review(string $uid,string $kind,array $data,?array $approved=null): array {
        $adapter=self::ADAPTERS[$kind];
        if (($data['schema'] ?? null)!==1 || ($data['adapter'] ?? null)!==$adapter) throw new \DomainException('unsupported_reader_version');
        if (isset($data['unavailable'])) throw new \DomainException('reading_source_unavailable');
        if (!is_array($data['match'] ?? null) || !is_array($data['history'] ?? null)) throw new \InvalidArgumentException();
        [$id,$lease,$grant]=$this->resolve($uid,$data['match']);
        try {
            $events=$this->events($adapter,$data['history'],$lease->file,$grant);
            $state=$this->store->read($uid,$id,$adapter);
            if ($state['events'] && $state['events']!==$events) throw new \DomainException('reading_activity_changed');
            $review=['label'=>$lease->file->getName(),'target'=>$id,'fileId'=>$lease->file->getId(),
                'revision'=>$this->revision($lease->file),'generation'=>$state['version'],
                'after'=>['reader'=>$adapter,'checkpoints'=>count($events)]];
            if ($approved!==null) {
                foreach (['target','fileId','revision'] as $key) if ($review[$key]!==$approved[$key]) throw new \DomainException('reading_edition_changed');
                $this->store->restore($uid,$id,$adapter,$approved['generation'],$events);
            }
            return $review;
        } finally { $lease->close(); }
    }
}
