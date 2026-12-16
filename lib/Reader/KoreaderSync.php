<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\Files\File;
use OCP\IDBConnection;

/** Bind KOReader's partial file digest to a publication selected by the account owner. */
final class KoreaderSync {
    public function __construct(private IDBConnection $db, private ReadingFileAccess $library, private ReadingStateStore $state) {}

    private function revision(File $file): string {
        return hash('sha256',$file->getId() . ':' . $file->getEtag());
    }

    public static function binaryDigest(File $file): string {
        $size = $file->getSize();
        if ($size <= 0) throw new \UnexpectedValueException();
        $stream = $file->fopen('rb');
        if (!is_resource($stream)) throw new \UnexpectedValueException();
        try {
            if (!stream_get_meta_data($stream)['seekable']) throw new \UnexpectedValueException();
            $hash = hash_init('md5');
            // Stock binary matching reads 1 KiB at offset 0, then 1 KiB, 4 KiB, ... 1 GiB.
            for ($offset=0; $offset<$size && $offset<=1073741824; $offset=$offset===0 ? 1024 : $offset*4) {
                if (fseek($stream,$offset)!==0) throw new \UnexpectedValueException();
                $wanted=min(1024,$size-$offset);
                $part=stream_get_contents($stream,$wanted);
                if ($part===false || strlen($part)!==$wanted) throw new \UnexpectedValueException();
                hash_update($hash,$part);
            }
            return hash_final($hash);
        } finally { fclose($stream); }
    }

    /** Resolve the current edition without reading its contents or exposing another reader's binding. */
    public function pairingStatus(string $uid, int $item, int $grant): ?array {
        $lease = $this->library->lease($uid, $grant, $item);
        if ($lease === null) return null;
        try {
            $file = $lease->file;
            $result = $this->db->executeQuery('SELECT d.binding_id, o.login FROM *PREFIX*library_read_documents d '
                . 'LEFT JOIN *PREFIX*library_read_observed o ON o.binding_id=d.binding_id '
                . 'WHERE d.user_id=? AND d.item_id=? AND d.grant_id=? AND d.file_id=? AND d.revision=?',
                [$uid, $item, $grant, $file->getId(), $this->revision($file)]);
            try {
                $row = $result->fetch();
                return ['filename' => $file->getName(), 'paired' => (bool)$row, 'observed' => isset($row['login'])];
            } finally { $result->closeCursor(); }
        } finally { $lease->close(); }
    }

    public function bind(string $uid, int $item, int $grant): string {
        $lease = $this->library->lease($uid,$grant,$item);
        if ($lease === null) throw new \OutOfBoundsException();
        try {
            $digest=self::binaryDigest($lease->file);
            $row=['user_id'=>$uid,'digest'=>$digest,'binding_id'=>bin2hex(random_bytes(16)),'item_id'=>$item,
                'grant_id'=>$grant,'file_id'=>$lease->file->getId(),'revision'=>$this->revision($lease->file)];
            if (!$this->db->insertIgnoreConflict('library_read_documents',$row)) {
                $bound=$this->document($uid,$digest);
                if ((int)$bound['item_id']!==$item || (int)$bound['grant_id']!==$grant
                    || $bound['revision']!==$row['revision']) throw new \DomainException();
            }
            return $digest;
        } finally { $lease->close(); }
    }

    public function remove(string $uid, string $digest): void {
        $this->db->beginTransaction();
        try {
            $row=$this->document($uid,$digest,true);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_read_documents WHERE user_id=? AND digest=?',[$uid,$digest]);
            $this->db->executeStatement('DELETE FROM *PREFIX*library_read_observed WHERE binding_id=?',[$row['binding_id']]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function bindings(string $uid, string $after=''): array {
        $q=$this->db->getQueryBuilder();
        $r=$q->select('digest','item_id','grant_id')->from('library_read_documents')
            ->where($q->expr()->eq('user_id',$q->createNamedParameter($uid)))
            ->andWhere($q->expr()->gt('digest',$q->createNamedParameter($after)))
            ->orderBy('digest','ASC')->setMaxResults(51)->executeQuery();
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    }

    private function document(string $uid, string $digest, bool $lock=false): array {
        if (!preg_match('/^[a-f0-9]{32}$/D',$digest)) throw new \OutOfBoundsException();
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('library_read_documents')
            ->where($q->expr()->eq('user_id',$q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('digest',$q->createNamedParameter($digest)));
        if ($lock && $this->db->getDatabaseProvider() !== 'sqlite') $q->forUpdate();
        $r=$q->executeQuery();
        try { return $r->fetch() ?: throw new \OutOfBoundsException(); } finally { $r->closeCursor(); }
    }

    /** An archive has no sync binding. Publishing a restored position requires a separate owner confirmation. */
    public function restoredPlace(string $uid,string $digest,?string $expected): array {
        $bound=$this->document($uid,$digest);
        $item=(int)$bound['item_id'];
        $lease=$this->library->lease($uid,(int)$bound['grant_id'],$item);
        if (!$lease) throw new \OutOfBoundsException();
        try {
            $this->db->beginTransaction();
            try {
                $current=$this->document($uid,$digest,true);
                $state=$this->state->read($uid,$item,ReaderConnections::KOREADER);
                $entry=$state['events'][0] ?? null;
                if (!$entry || isset($entry['locator']['binding']) || $current['binding_id']!==$bound['binding_id']
                    || $this->revision($lease->file)!==$entry['revision'] || $current['revision']!==$entry['revision']) {
                    throw new \DomainException();
                }
                $result=['version'=>$state['version'],'percentage'=>$entry['locator']['percentage']];
                if ($expected!==null) {
                    $point=$entry['locator']+['binding'=>$current['binding_id']];
                    $version=$this->state->record($uid,$item,ReaderConnections::KOREADER,$expected,$lease->file->getId(),
                        $entry['revision'],$point,'',bin2hex(random_bytes(16)),null);
                    if ($version===null) throw new \DomainException();
                    $result['version']=$version;
                }
                $this->db->commit();
                return $result;
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        } finally { $lease->close(); }
    }

    /** Serialize pull/advance acknowledgments. A stale sender must pull before it can replace another device's place. */
    public function exchange(array $device, string $digest, ?array $point): array {
        return $this->withDocument($device, $digest, fn (array $bound) => $this->advance($device, $bound, $point));
    }

    /** Serialize both protocols against unpairing, disconnection and a replaced edition. */
    public function withDocument(array $device, string $digest, callable $action): array {
        $uid=$device['user_id'];
        $bound=$this->document($uid,$digest);
        $item=(int)$bound['item_id'];
        $lease=$this->library->lease($uid,(int)$bound['grant_id'],$item);
        if ($lease===null) throw new \OutOfBoundsException();
        try {
            if ($lease->file->getId()!=(int)$bound['file_id'] || $this->revision($lease->file)!==$bound['revision']) throw new \DomainException();
            $this->db->beginTransaction();
            try {
                // A write acquires SQLite's write lock. Other engines hold the device row
                // until commit, including against a concurrent disconnect.
                $contactTime=time();
                $this->db->executeStatement('UPDATE *PREFIX*library_read_devices SET last_used=?,last_sync=? WHERE login=? AND user_id=?',
                    [$contactTime,$contactTime,$device['login'],$uid]);
                $valid=$this->db->executeQuery('SELECT login FROM *PREFIX*library_read_devices WHERE login=? AND user_id=?',[$device['login'],$uid]);
                try { if (!$valid->fetchOne()) throw new \OutOfBoundsException(); } finally { $valid->closeCursor(); }
                $now=$this->document($uid,$digest,true);
                if ($now['binding_id']!==$bound['binding_id']) throw new \DomainException();
                $result=$action($now, $lease->file);
                $this->db->commit();
                return $result;
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        } finally { $lease->close(); }
    }

    private function advance(array $device, array $bound, ?array $point): array {
        $uid=$device['user_id']; $item=(int)$bound['item_id'];
        $state=$this->state->read($uid,$item,ReaderConnections::KOREADER);
        $generation=$state['version'];
        $last=$state['events'][0] ?? null;
        $same=$last && $last['revision']===$bound['revision'] && ($last['locator']['binding'] ?? '')===$bound['binding_id'];
        $keys=[$device['login'],$bound['binding_id']];
        $r=$this->db->executeQuery('SELECT generation FROM *PREFIX*library_read_observed WHERE login=? AND binding_id=?',$keys);
        try { $seen=$r->fetchOne(); } finally { $r->closeCursor(); }
        if ($point!==null) {
            $saved=$point + ['binding'=>$bound['binding_id']];
            $deviceId=substr(hash('sha256',$device['login']),0,32);
            $identical=$same && $last['device']===$deviceId && $last['locator']===$saved;
            if (!$identical) {
                if ($seen!==$generation && ($same || $seen!==false)) throw new \DomainException();
                $event=bin2hex(random_bytes(16));
                $generation=$this->state->record($uid,$item,ReaderConnections::KOREADER,$generation,(int)$bound['file_id'],
                    $bound['revision'],$saved,$deviceId,$event,null);
                if ($generation===null) throw new \DomainException();
            }
        }
        if ($seen===false) {
            $this->db->insertIgnoreConflict('library_read_observed',['login'=>$keys[0],'binding_id'=>$keys[1],'generation'=>$generation]);
        } elseif ($seen!==$generation) {
            $this->db->executeStatement('UPDATE *PREFIX*library_read_observed SET generation=? WHERE login=? AND binding_id=?',
                [$generation,...$keys]);
        }
        if ($point!==null) return ['document'=>$bound['digest'],'timestamp'=>time()];
        if (!$same) return ['document'=>$bound['digest']];
        $locator=$last['locator'];
        unset($locator['binding']);
        return $locator + ['document'=>$bound['digest'],'timestamp'=>$last['receivedAt']];
    }
}
