<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\Files\{File,NotFoundException,NotPermittedException};
use OCP\{ICacheFactory,IConfig,IDBConnection,IURLGenerator};

/** One owner, one accessible file revision, one versioned exchange slot with bounded history. */
final class PassageExchange {
    private const ADAPTER='rustreader-passage-v1';

    public function __construct(private ReadingFileAccess $access,private ReadingStateStore $states,
        private IDBConnection $db,private ICacheFactory $caches,private IConfig $config,private IURLGenerator $urls) {}

    private function lease(string $uid,int $item,string $revision): \OCA\Library\Service\SharedFileLease {
        $lease=$this->access->lease($uid,0,$item) ?? throw new NotFoundException();
        if (!ReaderSource::supports($lease->file)) throw new NotPermittedException();
        if (!hash_equals(FixedPageSource::revision($lease->file),$revision)) throw new \DomainException();
        return $lease;
    }

    private function identity(string $uid,File $file,string $revision): array {
        $key=hash('sha256',$uid.':'.$revision);
        $digest=$this->editionHash($file,$uid,$revision);
        return ['binding'=>hash('sha256',$this->config->getSystemValueString('instanceid').':'.$key),
            'previousBinding'=>hash('sha256',$this->urls->getAbsoluteURL('/').':'.$key),
            'sha256'=>$digest,'revision'=>$revision,'file'=>(string)$file->getId(),'bytes'=>(int)$file->getSize()];
    }

    public function editionHash(File $file, string $uid, string $revision): string {
        $size=(int)$file->getSize();
        if ($size<1 || $size>2147483648) throw new \LengthException();
        $cache=$this->caches->createLocal('library-passage-v1');
        $key=hash('sha256',$uid.':'.$revision);
        $digest=$cache->get($key);
        if (!is_string($digest)) {
            $stream=$file->fopen('rb');
            if (!is_resource($stream)) throw new NotFoundException();
            try {
                $hash=hash_init('sha256');
                if (hash_update_stream($hash,$stream,$size)!==$size || fread($stream,1)!=='') throw new \DomainException();
                $digest=hash_final($hash);
            } finally { fclose($stream); }
            $cache->set($key,$digest,86400);
        }
        return $digest;
    }

    public function edition(string $uid,int $item,string $revision): array {
        $lease=$this->lease($uid,$item,$revision);
        try { return $this->identity($uid,$lease->file,$revision); }
        finally { $lease->close(); }
    }

    public function handoff(string $uid,int $item): array {
        $lease=$this->access->lease($uid,0,$item) ?? throw new NotFoundException();
        try {
            if (!ReaderSource::supports($lease->file)) throw new NotPermittedException();
            $revision=FixedPageSource::revision($lease->file);
            $state=$this->states->read($uid,$item,self::ADAPTER);
            $latest=$state['events'][0] ?? null;
            if (!$latest || $latest['revision']!==$revision || (int)$latest['fileId']!==$lease->file->getId()
                || $latest['device']==='library') return ['available'=>false];
            return ['available'=>true,'generation'=>$state['version'],'point'=>$latest['locator']['point']];
        } finally { $lease->close(); }
    }

    public function itemForFile(string $uid,int $file): int {
        $r=$this->db->executeQuery('SELECT i.id FROM *PREFIX*library_files f JOIN *PREFIX*library_items i '
            .'ON i.library_file_id=f.id AND i.user_id=f.user_id WHERE f.user_id=? AND f.file_id=? '
            ."AND f.scan_status NOT IN ('missing','sidecar') AND i.marked_for_deletion_at IS NULL LIMIT 2",[$uid,$file]);
        try { $ids=$r->fetchFirstColumn(); } finally { $r->closeCursor(); }
        if (count($ids)!==1) throw new NotFoundException();
        return (int)$ids[0];
    }

    private function point(array $p,bool $epub): array {
        if (!$epub && ($p['kind']??null)==='page' && is_int($p['page']??null) && $p['page']>=1 && $p['page']<=1000000) {
            return ['kind'=>'page','page'=>$p['page']];
        }
        if ($epub && ($p['kind']??null)==='epub' && is_int($p['section']??null) && $p['section']>=0 && $p['section']<=100000
            && is_string($p['resource']??null) && preg_match('/^[a-f0-9]{64}$/D',$p['resource'])
            && is_string($p['quote']??null) && trim($p['quote'])!=='' && mb_strlen($p['quote'])<=96
            && mb_check_encoding($p['quote'],'UTF-8') && !preg_match('/\p{Cc}/u',$p['quote'])) {
            return ['kind'=>'epub','section'=>$p['section'],'resource'=>$p['resource'],'quote'=>$p['quote']];
        }
        throw new \InvalidArgumentException();
    }

    /** GET reads published places without hashing or opening book bytes. */
    public function places(string $uid,int $item,string $revision): array {
        $lease=$this->lease($uid,$item,$revision);
        try {
            $state=$this->states->read($uid,$item,self::ADAPTER);
            $places=[];
            foreach ($state['events'] as $entry) {
                if ($entry['revision']===$revision && (int)$entry['fileId']===(int)$lease->file->getId()) {
                    $places[]=['passage'=>$entry['locator'],'time'=>$entry['receivedAt'],'reader'=>$entry['device']==='library'?'library':'rustreader'];
                }
            }
            $registered=(bool)$this->db->executeQuery('SELECT 1 FROM *PREFIX*library_read_devices WHERE user_id=? AND adapter=? LIMIT 1',[$uid,ReaderConnections::RUSTREADER])->fetchOne();
            return ['protocol'=>'library-passage','version'=>1,'generation'=>$state['version'],'places'=>$places,
                'registered'=>$registered,'setupUrl'=>$this->urls->linkToRoute('settings.PersonalSettings.index',['section'=>'library']).'#library-reading-apps-title'];
        } finally { $lease->close(); }
    }

    /** Keep the readable edition leased through the operation using its verified token. */
    public function withPassage(string $uid,int $item,string $revision,array $passage,callable $action): array {
        $lease=$this->lease($uid,$item,$revision);
        try {
            if (($passage['protocol']??null)!=='library-passage' || ($passage['version']??null)!==1
                || !is_array($passage['point']??null) || !is_array($passage['edition']??null)) throw new \InvalidArgumentException();
            $file=$lease->file;
            $point=$this->point($passage['point'],strtolower(pathinfo($file->getName(),PATHINFO_EXTENSION))==='epub');
            $edition=$this->identity($uid,$file,$revision);
            $given=$passage['edition'];
            if (!in_array($given['binding']??null,[$edition['binding'],$edition['previousBinding']],true)) throw new \DomainException();
            unset($edition['previousBinding']);
            foreach (['revision','file','bytes','sha256'] as $k) if (($given[$k]??null)!==$edition[$k]) throw new \DomainException();
            $token=['protocol'=>'library-passage','version'=>1,'edition'=>$edition,'point'=>$point];
            return $action($token,$file);
        } finally { $lease->close(); }
    }

    public function publish(string $uid,int $item,string $revision,string $expected,array $passage,string $device): array {
        if (!preg_match('/^[a-f0-9]{64}$/D',$expected)) throw new \InvalidArgumentException();
        return $this->withPassage($uid,$item,$revision,$passage,function($token,$file) use ($uid,$item,$revision,$expected,$device) {
            $event=substr(hash('sha256',$expected.json_encode($token,JSON_THROW_ON_ERROR)),0,32);
            $next=$this->states->record($uid,$item,self::ADAPTER,$expected,(int)$file->getId(),$revision,$token,$device,$event,null,5);
            if ($next===null) throw new \DomainException();
            return ['protocol'=>'library-passage','version'=>1,'generation'=>$next];
        });
    }
}
