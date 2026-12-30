<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\WriteBack\ProviderPatch;

use OCA\Library\Exception\UndoConflict;
use OCP\IDBConnection;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCA\Library\Exception\MetadataConflictException;

/** Provider I/O happens outside transactions. Every review/apply transition locks its run. */
final class MetadataBatchService {

    public const FIELDS = ['title','subtitle','publisher','publicationDate','description','subjects','classifications','language','isbn','ggkey','cover'];
    private const PROVIDER_FIELDS = [
        'openlibrary' => ['title','subtitle','publisher','publicationDate','description','subjects','language','isbn','cover'],
        'googlebooks' => ['title','subtitle','publisher','publicationDate','description','subjects','language','isbn','ggkey'],
        'dnb' => ['title','subtitle','publisher','publicationDate','description','subjects','language','isbn'],
        'loc' => ['title','subtitle','publisher','publicationDate','description','subjects','classifications','language','isbn'],
    ];
    public function __construct(
        private IDBConnection $db, private ItemService $items, private InferenceBatchService $snapshots,
        private OpenLibraryLookupService $openLibrary, private GoogleBooksLookupService $googleBooks,
        private IConfig $config, private ILockingProvider $locks, private ?LookupCoverService $coverStore=null, private ?DnbLookupService $dnb=null, private ?LocLookupService $loc=null, private ?WorkerQueue $workQueue = null) {}

    private function files(): ProviderFileQueue { return \OCP\Server::get(ProviderFileQueue::class); }
    private function writable(string $uid,array $item,string $provider): bool {
        return in_array($provider,['loc','googlebooks'],true) && \OCP\Server::get(WriteBackService::class)->eligible($uid,(int)$item['fileId']);
    }

    public function options(string $uid): array {
        $providers = [];
        $unavailable = [];
        if ($this->config->getAppValue('library','openlibrary_lookup_enabled','yes') === 'yes') $providers[] = 'openlibrary';
        else $unavailable['openlibrary'] = 'disabled';
        if ($this->config->getAppValue('library','google_books_lookup_enabled','no') === 'yes'
            && $this->googleBooks->hasKey($uid)) $providers[] = 'googlebooks';
        else $unavailable['googlebooks'] = $this->config->getAppValue('library','google_books_lookup_enabled','no') === 'yes' ? 'key_missing' : 'disabled';
        if ($this->config->getAppValue('library','dnb_lookup_enabled','yes') === 'yes') $providers[] = 'dnb';
        else $unavailable['dnb'] = 'disabled';
        if ($this->config->getAppValue('library','loc_lookup_enabled','yes') === 'yes') $providers[] = 'loc';
        else $unavailable['loc'] = 'disabled';
        $preferred = $this->config->getUserValue($uid,'library','metadata_lookup_provider','');
        return ['providers'=>$providers, 'unavailable'=>$unavailable, 'defaultProvider'=>in_array($preferred,$providers,true) ? $preferred : '', 'fields'=>self::FIELDS, 'fieldsByProvider'=>self::PROVIDER_FIELDS, 'limit'=>50];
    }

    public function create(string $uid, array $ids, string $provider, array $fields, string $policy, ?string $requestId=null,string $mode='batch',string $historyFilter='all'): array {
        if (!in_array($historyFilter,['all','never','changed','failed'],true) || !array_is_list($ids) || !$ids || count($ids)>50 || count(array_unique($ids))!==count($ids) || array_filter($ids, static fn($id)=>!is_int($id) || $id<1)
            || !array_is_list($fields) || !$fields || count(array_unique($fields))!==count($fields) || array_diff($fields,self::PROVIDER_FIELDS[$provider] ?? [])
            || !in_array($provider,$this->options($uid)['providers'],true) || !in_array($policy,['missing','review'],true)) throw new \InvalidArgumentException('invalid_setup');
        if ($requestId!==null && preg_match('/^[a-f0-9]{32}$/D',$requestId)!==1) throw new \InvalidArgumentException('invalid_request');
        $ids=array_values(array_unique($ids)); $fields=array_values(array_unique($fields));
        $lock = hash('sha256','library-lookup-create:'.$uid);
        $this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $this->expire();
            if ($requestId!==null) {
                try { $existing=$this->read($uid,$requestId); }
                catch (\OutOfBoundsException) { $existing=null; }
                if ($existing!==null) {
                    if (($existing['payload']['requestedIds'] ?? array_column($existing['payload']['rows'],'id'))!==$ids || ($existing['payload']['historyFilter'] ?? 'all')!==$historyFilter || $existing['payload']['provider']!==$provider
                        || $existing['payload']['fields']!==$fields || $existing['payload']['policy']!==$policy) throw new \DomainException('request_changed');
                    return $this->present($existing);
                }
            }
            $rows = [];
            foreach (array_values(array_unique($ids)) as $id) {
                $item = $this->items->findItem($uid,$id) ?? throw new \OutOfBoundsException('not_found');
                $snapshot = $this->snapshots->snapshot($uid,$id);
                $query=ProviderHistory::queryForItem($item);
                if (!(new ProviderHistory($this->db))->include($uid,$id,$provider,$query,$historyFilter)) continue;
                $rows[] = ['id'=>$id, 'title'=>$item['title'], 'revision'=>$item['metadataRevision'], 'file'=>$snapshot['file'],
                    'fileEligible'=>$this->writable($uid,$item,$provider),
                    'before'=>array_intersect_key($item,array_flip(array_merge(self::FIELDS,['identifiers','language']))),
                    'query'=>$query,
                    'provider'=>$provider,'reviewVersion'=>0,'status'=>$mode==='editor' ? 'matches' : 'queued','phase'=>'search','attempts'=>0,'retryAt'=>0,'results'=>[],'selected'=>[]];
            }
            if (!$rows) throw new \DomainException('no_eligible_books');
            $id=$requestId ?? bin2hex(random_bytes(16));
            $job=['id'=>$id,'user_id'=>$uid,'status'=>$mode==='editor' ? 'review' : 'running','created_at'=>time(),'expires_at'=>time()+2592000,'wake_at'=>0,'lease_until'=>0,'lease_token'=>'',
                'payload'=>['requestedIds'=>$ids,'historyFilter'=>$historyFilter,'mode'=>$mode,'retainUndo'=>false,'provider'=>$provider,'fields'=>array_values(array_unique($fields)),'policy'=>$policy,'suggestionsExpireAt'=>time()+2592000,'rows'=>$rows]];
            $qb=$this->db->getQueryBuilder();
            $values=[];
            foreach ($job as $key=>$value) $values[$key]=$qb->createNamedParameter($key==='payload' ? json_encode($value,JSON_THROW_ON_ERROR) : $value);
            $qb->insert('library_lookup_jobs')->values($values)->executeStatement();
            if ($job['status'] === 'running') $this->workQueue?->wake('MetadataLookupJob');
            $this->config->setUserValue($uid,'library','metadata_lookup_provider',$provider);
            return $this->present($job);
        } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    public function shelfOptions(string $uid,string $label): array {
        return $this->db->executeQuery("SELECT r.id,r.path,(SELECT COUNT(*) FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id WHERE f.root_id=r.id AND f.user_id=r.user_id AND i.marked_for_deletion_at IS NULL) AS books FROM *PREFIX*library_roots r WHERE r.user_id=? AND r.enabled=TRUE AND COALESCE(NULLIF(r.label,''),r.path)=? ORDER BY r.id",[$uid,$label])->fetchAll();
    }

    /** Freeze owner/file identities before any provider request. Each worker checkpoint stays bounded. */
    public function createShelf(string $uid, int $root, string $strategy, string $requestId, string $policy='missing'): array {
        if (!in_array($policy,['missing','review'],true) || !in_array($strategy,['gaps','compare'],true) || !preg_match('/^[a-f0-9]{32}$/D',$requestId)
            || array_diff(['loc','googlebooks'],$this->options($uid)['providers'])) throw new \InvalidArgumentException('invalid_setup');
        $lock = hash('sha256','library-lookup-create:'.$uid);
        $this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            try { $existing = $this->read($uid,$requestId); } catch (\OutOfBoundsException) { $existing=null; }
            if ($existing) {
                if (($existing['payload']['shelfRoot'] ?? null)!==$root || ($existing['payload']['strategy'] ?? '')!==$strategy || $existing['payload']['policy']!==$policy) throw new \DomainException('request_changed');
                return $this->shelfSummary($uid,$requestId);
            }
            $this->expire();
            $books=$this->db->executeQuery('SELECT i.id,i.title,f.id AS source FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.user_id=f.user_id WHERE i.user_id=? AND r.id=? AND r.enabled=TRUE AND i.marked_for_deletion_at IS NULL ORDER BY i.id LIMIT 1001',[$uid,$root])->fetchAll();
            if (!$books) throw new \DomainException('no_eligible_books');
            if (count($books)>1000) throw new \DomainException('shelf_limit');
            $this->transaction(function() use ($books,$requestId,$uid,$root,$strategy,$policy) {
                $now=time();
                foreach (array_chunk($books,20) as $index=>$chunk) {
                    $rows=[];
                    foreach ($chunk as $book) $rows[]=['id'=>(int)$book['id'],'source'=>(int)$book['source'],'shelfRoot'=>$root,'title'=>$book['title'],
                        'status'=>'queued','phase'=>'prepare','attempts'=>0,'retryAt'=>0,'reviewVersion'=>0,'provider'=>'loc','results'=>[],'selected'=>[],'before'=>[],'query'=>[]];
                    $payload=['mode'=>'shelf','retainUndo'=>false,'shelfRoot'=>$root,'strategy'=>$strategy,'provider'=>'loc','fields'=>self::SHELF_FIELDS,'policy'=>$policy,'rows'=>$rows];
                    $id=$index===0 ? $requestId : bin2hex(random_bytes(16));
                    $this->db->executeStatement('INSERT INTO *PREFIX*library_lookup_jobs (id,user_id,status,created_at,expires_at,wake_at,lease_until,lease_token,payload,shelf_parent) VALUES (?,?,?,?,?,?,?,?,?,?)',
                        [$id,$uid,'running',$now,$now+2592000,0,0,'',json_encode($payload,JSON_THROW_ON_ERROR),$requestId]);
                }
            });
            $this->workQueue?->wake('MetadataLookupJob');
            return $this->shelfSummary($uid,$requestId);
        } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    private const SHELF_FIELDS=['subtitle','publisher','publicationDate','description','subjects','classifications','language'];
    public function shelfSummary(string $uid, string $parent): array {
        $result=$this->db->executeQuery('SELECT id,status,payload FROM *PREFIX*library_lookup_jobs WHERE user_id=? AND shelf_parent=? AND expires_at>? ORDER BY created_at,id',[$uid,$parent,time()]);
        $rows=[]; $counts=[]; $states=[]; $retainUndo=false;
        while ($part=$result->fetch()) {
            $states[]=$part['status'];
            $payload=json_decode($part['payload'],true,64,JSON_THROW_ON_ERROR);
            $retainUndo = $retainUndo || ($payload['retainUndo'] ?? true);
            foreach ($payload['rows'] as $row) {
                $state=$row['status'];
                if ($state==='ready') $state=$row['selected'] ? 'selected' : 'review';
                $counts[$state]=($counts[$state] ?? 0)+1;
                $rows[]=['id'=>$row['id'],'title'=>$row['title'],'status'=>$state,'applying'=>isset($row['pendingApproval']),'part'=>$part['id'],'reviewVersion'=>$row['reviewVersion'],'syncRun'=>$row['syncRun'] ?? $row['receipt']['syncRun'] ?? null,'fileId'=>$row['receipt']['fileId'] ?? null];
            }
        }
        $result->closeCursor();
        if (!$rows) throw new \OutOfBoundsException();
        $fileIds=array_values(array_filter(array_column($rows,'fileId')));
        $files=[];
        foreach (array_chunk($fileIds,100) as $chunk) $files+=$this->files()->states($uid,$chunk);
        foreach ($rows as &$row) {
            $row['fileStatus']=$files[$row['fileId']]['status'] ?? null;
            unset($row['fileId']);
        }
        return ['id'=>$parent,'rows'=>$rows,'counts'=>$counts,'states'=>array_values(array_unique($states)), 'retainUndo'=>$retainUndo];
    }

    public function controlShelf(string $uid,string $parent,string $action): array {
        if (!in_array($action,['pause','resume','cancel','delete'],true)) throw new \InvalidArgumentException();
        $parts=$this->db->executeQuery('SELECT id,status FROM *PREFIX*library_lookup_jobs WHERE user_id=? AND shelf_parent=? ORDER BY id',[$uid,$parent])->fetchAll();
        if (!$parts) throw new \OutOfBoundsException();
        foreach ($parts as $part) {
            if ($action==='delete' || ($action==='pause' && $part['status']==='running')
                || ($action==='resume' && $part['status']==='paused') || ($action==='cancel' && in_array($part['status'],['running','paused'],true))) {
                if ($action==='delete' && $part['status']==='archived') continue;
                $this->control($uid,$part['id'],$action);
            }
        }
        try { return $this->shelfSummary($uid,$parent); } catch (\OutOfBoundsException) { return ['deleted'=>true]; }
    }

    public function history(string $uid): array {
        $this->expire();
        return self::logicalRuns($this->db,$uid);
    }

    private function archiveEditor(array &$job): void {
        // Older lookups keep their original receipts. New saves keep only a retry acknowledgement.
        if ($job['payload']['retainUndo'] ?? true) {
            if (!$this->archiveReceipts($job)) $job['status'] = 'archived';
            return;
        }
        $this->compactAppliedRow($job['payload']['rows'][0]);
        $job['status'] = 'completed';
    }

    /** Settings and review history count a shelf once, even when its worker checkpoints finish at different times. */
    public static function logicalRuns(IDBConnection $db,string $uid): array {
        $priority=['archived'=>0,'completed'=>0,'cancelled'=>1,'review'=>2,'paused'=>3,'running'=>4];
        $records=$db->executeQuery('SELECT id,status,created_at,expires_at,shelf_parent FROM *PREFIX*library_lookup_jobs WHERE user_id=? AND expires_at>? ORDER BY created_at DESC,id DESC',[$uid,time()]);
        $groups=[];
        while ($row=$records->fetch()) {
            $id=$row['shelf_parent'] ?: $row['id'];
            if (!isset($groups[$id])) $groups[$id]=array_merge($row,['id'=>$id]);
            if (($priority[$row['status']] ?? 0)>($priority[$groups[$id]['status']] ?? 0)) $groups[$id]['status']=$row['status'];
        }
        $records->closeCursor();
        return array_values($groups);
    }
    public function get(string $uid,string $id): array { $this->expire(); return $this->present($this->read($uid,$id)); }

    /** One claimed row per step; a crashed worker's lease can be reclaimed. */
    public function advance(): bool {
        $q=$this->db->getQueryBuilder();
        $r=$q->select('id','user_id')->from('library_lookup_jobs')
            ->where($q->expr()->eq('status',$q->createNamedParameter('running')))
            ->andWhere($q->expr()->lte('wake_at',$q->createNamedParameter(time())))
            ->andWhere($q->expr()->lte('lease_until',$q->createNamedParameter(time())))
            ->orderBy('wake_at','ASC')->addOrderBy('created_at','ASC')->setMaxResults(1)->executeQuery();
        $candidate=$r->fetch(); $r->closeCursor(); if (!$candidate) return false;
        $work=$this->transaction(function() use($candidate) {
            $job=$this->read($candidate['user_id'],$candidate['id'],true);
            if ($job['status']!=='running' || (int)$job['lease_until']>time()) return null;
            $indexes=array_keys($job['payload']['rows']);
            usort($indexes,static fn($a,$b)=>isset($job['payload']['rows'][$b]['pendingApproval']) <=> isset($job['payload']['rows'][$a]['pendingApproval']));
            foreach ($indexes as $index) {
                $row=&$job['payload']['rows'][$index];
                if (isset($job['payload']['resumeAfterApproval']) && !isset($row['pendingApproval'])) continue;
                if (!in_array($row['status'],['queued','working'],true) || $row['retryAt']>time()) continue;
                $row['status']='working'; $row['attempts']++;
                if (!isset($row['pendingApproval']) && $row['attempts']>4) { $row['status']='failed'; $row['error']='retry_limit'; continue; }
                $job['lease_token']=bin2hex(random_bytes(16)); $job['lease_until']=time()+300;
                $this->save($job);
                return [$job,$index,$row];
            }
            unset($row); $this->schedule($job); $this->save($job); return null;
        });
        if (!$work) return false;
        [$job,$index,$row]=$work;
        if (isset($row['pendingApproval'])) {
            $this->finishApproval($job,$index);
            return true;
        }
        $result=null; $error=null; $retryAfter=0; $exhausted=false;
        try {
            if ($row['phase']==='prepare') {
                $uid=$job['user_id'];
                $item=$this->items->findItem($uid,$row['id']);
                $root=$this->db->executeQuery('SELECT root_id FROM *PREFIX*library_files WHERE user_id=? AND id=?',[$uid,$row['source']])->fetchOne();
                if (!$item || !empty($item['markedForDeletionAt']) || (int)$item['libraryFileId']!==$row['source'] || (int)$root!==$job['payload']['shelfRoot']) throw new \OutOfBoundsException();
                $result=['revision'=>$item['metadataRevision'],'file'=>$this->snapshots->snapshot($uid,$row['id'])['file'],
                    'fileEligible'=>$this->writable($uid,$item,'loc'),'before'=>array_intersect_key($item,array_flip(array_merge(self::FIELDS,['identifiers']))),
                    'query'=>ProviderHistory::queryForItem($item)];
            } else {
                $this->assertCurrent($job['user_id'],$row);
                $provider=$this->adapter($row['provider'] ?? $job['payload']['provider']);
                $dispatches=$provider->requestCount();
                $result=match ($row['phase']) {
                    'search' => (new ProviderHistory($this->db))->search($job['user_id'],$row['id'],$row['provider'],$row['query'],$provider,$row['bookQuery'] ?? null),
                    'editions' => $this->openLibrary->editions($job['user_id'],$row['editionWorkId'],$row['editionOffset']),
                    default => $provider->edition($job['user_id'],$row['editionId']),
                };
            }
        } catch (\Throwable $e) {
            $exhausted=$e instanceof \OCA\Library\Exception\MetadataProviderRetryException && $e->budgetExhausted;
            $retryAfter=$e instanceof \OCA\Library\Exception\MetadataProviderRetryException ? $e->retryAfter : 0;
            $error=$e instanceof MetadataConflictException ? 'stale_book' : ($e instanceof \OutOfBoundsException ? 'unavailable' :
                (in_array($e->getMessage(),['rate_limited','provider_disabled','provider_unconfigured','invalid_query'],true) ? $e->getMessage() : 'provider_unavailable'));
        }
        $cached=isset($dispatches) && $error===null && $dispatches===$provider->requestCount();
        // Token comparison prevents a timed-out worker from overwriting its replacement or user decision.
        try { $this->transaction(function() use($job,$index,$result,$error,$retryAfter,$exhausted,$row,$cached) {
            $live=$this->read($job['user_id'],$job['id'],true);
            if (!hash_equals($live['lease_token'],$job['lease_token'])) return;
            $version=(int)($row['reviewVersion'] ?? 0);
            $row=&$live['payload']['rows'][$index];
            if ($row['status']==='working' && (int)($row['reviewVersion'] ?? 0)===$version) {
                if ($error!==null) {
                    if ($exhausted) $row['attempts']--;
                    $retry=in_array($error,['rate_limited','provider_unavailable'],true) && $row['attempts']<4;
                    $row['status']=$retry ? 'queued' : 'failed'; $row['error']=$error;
                    $row['retryAt']=time()+max($retryAfter,min(300,15*(2**$row['attempts'])));
                } elseif ($row['phase']==='prepare') {
                    $row=array_merge($row,$result,['phase'=>'search','status'=>'queued','attempts'=>0]);
                } elseif ($row['phase']==='search') {
                    $row['results']=$result; $row['status']=$result ? 'matches' : 'no_match'; unset($row['error']);
                } elseif ($row['phase']==='editions') {
                    $row['editionPage']=$result; $row['status']='matches'; unset($row['error']);
                } else {
                    (new ProviderHistory($this->db))->record($live['user_id'],$row['id'],$row['provider'],$row['query'],'edition_selected',$cached,$row['editionId'],$live['id']);
                    $row['edition']=$result; $row['status']='ready'; $row['selected']=[]; unset($row['error']);
                }
                if (($live['payload']['mode'] ?? '')==='shelf' && empty($row['manualProvider'])) $this->advanceShelfEvidence($live,$row);
                $row['reviewVersion']=(int)($row['reviewVersion'] ?? 0)+1;
            }
            unset($row); $live['lease_until']=0; $live['lease_token']='';
            $this->schedule($live);
            if ($exhausted && $live['status']==='running') $live['wake_at']=time()+$retryAfter;
            $this->save($live);
        }); } catch (\OutOfBoundsException) { /* expired, deleted or account removed during request */ }
        return true;
    }

    private function advanceShelfEvidence(array $job,array &$row): void {
        if ($row['status']==='matches' && count($row['results'])===1 && ($row['results'][0]['match'] ?? '')==='isbn') {
            $row['editionId']=$row['results'][0]['editionId'];
            $row['phase']='edition'; $row['status']='queued'; $row['attempts']=0;
            return;
        }
        if (!in_array($row['status'],['no_match','matches','ready'],true)) return;
        $provider=$row['provider'];
        $row['evidence'][$provider]=array_intersect_key($row,array_flip(['results','edition','editionId','status']));
        $row['evidence'][$provider]['strong']=$this->strongMissingFields($job,$row);
        if ($provider==='loc') {
            $missing=array_filter(array_intersect(self::SHELF_FIELDS,self::PROVIDER_FIELDS['googlebooks']),fn($key)=>$this->emptyValue($row['before'][$key] ?? null));
            if ($job['payload']['strategy']==='compare' || array_diff($missing,$row['evidence']['loc']['strong'])) {
                $row['provider']='googlebooks'; $row['phase']='search'; $row['status']='queued'; $row['attempts']=0; $row['results']=[];
                unset($row['edition'],$row['editionId']); return;
            }
        }
        $base='loc';
        if (empty($row['evidence']['loc']['edition']) && !empty($row['evidence']['googlebooks']['edition'])) $base='googlebooks';
        elseif (empty($row['evidence']['loc']['results']) && isset($row['evidence']['googlebooks'])) $base='googlebooks';
        $row=array_merge($row,$row['evidence'][$base],['provider'=>$base,'selected'=>[]]);
        if ($row['status']!=='ready') return;
        $row['selected']=$row['evidence'][$base]['strong'];
        $other=$base==='loc' ? 'googlebooks' : 'loc';
        $alternative=$row['evidence'][$other] ?? [];
        foreach ($alternative['strong'] ?? [] as $field) {
            $value=$alternative['edition']['fields'][$field];
            $current=$row['edition']['fields'][$field] ?? null;
            if ($this->emptyValue($current)) {
                $row['edition']['fields'][$field]=$value;
                $row['sources'][$field]=$other;
                $row['selected'][]=$field;
            } elseif ($current!==$value && $job['payload']['strategy']==='compare') {
                $row['selected']=array_values(array_diff($row['selected'],[$field]));
                $row['differences'][$field]=$value;
            }
        }
        if ($job['payload']['strategy']==='compare' && isset($alternative['edition'])) {
            foreach (self::SHELF_FIELDS as $field) {
                if ($job['payload']['policy']==='missing' && !$this->emptyValue($row['before'][$field] ?? null)) continue;
                $left=$row['evidence'][$base]['edition']['fields'][$field] ?? null;
                $right=$alternative['edition']['fields'][$field] ?? null;
                if (!$this->emptyValue($left) && !$this->emptyValue($right) && $left!==$right) $row['differences'][$field]=$right;
            }
        }
        // Ambiguous candidates or competing values require a person's decision.
        if (!empty($row['differences']) || (!empty($alternative['results']) && (empty($alternative['strong']) || empty($row['evidence'][$base]['strong'])))) { $row['selected']=[]; $row['needsEditionReview']=true; }
    }

    public function control(string $uid,string $id,string $action): array {
        $this->expire();
        return $this->transaction(function() use($uid,$id,$action) {
            $job=$this->read($uid,$id,true);
            if ($action==='delete' && $this->archiveReceipts($job)) {
                $this->save($job); return ['deleted'=>true,'receiptsRetained'=>true];
            }
            if ($action==='delete' || ($action==='delete_receipts' && $job['status']==='archived')) {
                $this->covers()->prune($uid,$id);
                $this->db->executeStatement('DELETE FROM *PREFIX*library_lookup_jobs WHERE id=? AND user_id=?',[$id,$uid]);
                return ['deleted'=>true];
            }
            if ($action==='select_missing') {
                if (in_array($job['status'],['archived','completed'],true)) throw new \DomainException('invalid_transition');
                foreach ($job['payload']['rows'] as &$row) {
                    $eligible=$this->strongMissingFields($job,$row);
                    if ($eligible) { $row['selected']=array_values(array_unique(array_merge($row['selected'],$eligible))); $row['reviewVersion']=(int)($row['reviewVersion'] ?? 0)+1; }
                }
                unset($row); $this->save($job); return $this->present($job);
            }
            if (in_array($job['status'],['archived','completed'],true)) throw new \DomainException('invalid_transition');
            if (!in_array($action,['pause','resume','cancel'],true) || ($job['status']==='cancelled' && $action!=='cancel')) throw new \DomainException('invalid_transition');
            $job['status']=match($action) {'pause'=>'paused','cancel'=>'cancelled',default=>'running'};
            // An authorized in-flight request may finish; cancelling never starts another.
            unset($job['payload']['resumeAfterApproval']);
            if ($action==='cancel') foreach ($job['payload']['rows'] as &$row) {
                if ($row['status']==='queued') { $row['status']='cancelled'; unset($row['pendingApproval']); }
            }
            unset($row); $job['wake_at']=0; $this->save($job);
            if ($action === 'resume') $this->workQueue?->wake('MetadataLookupJob');
            return $this->present($job);
        });
    }

    public function review(string $uid,string $id,int $itemId,string $action,array $data): array {
        $this->expire();
        try { return $this->transaction(function() use($uid,$id,$itemId,$action,$data) {
            $job=$this->read($uid,$id,true);
            $index=array_search($itemId,array_column($job['payload']['rows'],'id'),true);
            if ($index===false) throw new \OutOfBoundsException('not_found');
            $row=&$job['payload']['rows'][$index];
            if (isset($row['pendingApproval'])) throw new \DomainException('invalid_transition');
            if ($action==='apply' && !empty($data['inheritShelf'])) {
                $data['writeFile']=!empty($row['fileEligible']) && ManagedShelfEvents::eligibleEdits($this->db,$uid,$itemId)
                    && (bool)array_intersect($row['selected'],array_keys(ProviderPatch::fields()));
            }
            if ($action==='retry_file' && isset($row['receipt']['fileId'])) {
                if (!$this->files()->retry($uid,$itemId,$row['receipt']['fileId'])) throw new \DomainException('invalid_transition');
                return $this->present($job);
            }
            if (($action==='apply' && $row['status']==='applied') || ($action==='undo' && $row['status']==='undone')) return $this->present($job);
            if (($data['reviewVersion'] ?? 0)!==(int)($row['reviewVersion'] ?? 0)) throw new \DomainException('review_changed');
            if ($job['status']==='completed' || ($job['status']==='archived' && $action!=='undo')) throw new \DomainException('invalid_transition');
            unset($row['applyError'], $row['undoFields']);
            if ($action==='undo') {
                if ($row['status']==='undone') return $this->present($job);
                if ($row['status']!=='applied' || !isset($row['receipt'])) throw new \DomainException('invalid_transition');
                if (($row['receipt']['expiresAt'] ?? $row['receipt']['appliedAt']+7776000)<=time()) throw new \DomainException('receipt_expired');
                $this->assertCurrent($uid,$row,$row['receipt']['afterRevision'],true);
                if (isset($row['receipt']['cover'])) {
                    $current=$this->items->findItem($uid,$itemId);
                    if (!hash_equals($row['receipt']['cover']['afterRevision'],$current['coverCacheRevision'])) throw new MetadataConflictException('cover_changed', 0, new UndoConflict($itemId, ['cover']));
                    $original=$row['receipt']['cover']['before'];
                    $content=$original===null ? null : $this->covers()->read($uid,$job['id'],$original);
                }
                $undoLinks = null;
                if (isset($row['receipt']['authorUndo'])) {
                    $current = $this->items->findItem($uid, $itemId);
                    $series = $current['canonicalSeries'][0] ?? null;
                    $genres = array_map('intval', array_column($current['canonicalGenres'], 'id'));
                    $undoLinks = $row['receipt']['authorUndo'] + ['beforeSeries'=>$series ? (int)$series['id'] : null,
                        'series'=>$series ? (int)$series['id'] : null, 'part'=>(string)($series['part'] ?? ''), 'beforePart'=>(string)($series['part'] ?? ''),
                        'beforeGenres'=>$genres, 'genres'=>$genres];
                }
                $this->items->updateItem($uid,$itemId,$row['receipt']['before'],$row['receipt']['afterRevision'],$undoLinks,$row['receipt']['beforeSources'], 'undo', historySource: ['operationId'=>$job['id'], 'provider'=>$row['receipt']['provider']]);
                if (isset($row['receipt']['cover'])) $this->restoreCover($uid,$itemId,$content,$original['mime'] ?? null,$row['receipt']['cover']['beforeSource'] ?? null,$row['receipt']['cover']['beforeUrl'] ?? '');
                $row['status']='undone'; $row['receipt']['undoneAt']=time();
            } elseif ($action==='apply') {
                if ($row['status']==='applied') return $this->present($job);
                $this->applyRow($uid,$job,$row,$data);
            } elseif ($action==='select') {
                if ($row['status']!=='ready' || !is_array($data['fields'] ?? null) || !array_is_list($data['fields'])) throw new \InvalidArgumentException('invalid_selection');
                $allowed=array_column($this->proposals($job,$row),'key');
                if (array_diff($data['fields'],$allowed)) throw new \InvalidArgumentException('invalid_selection');
                $row['selected']=array_values(array_unique($data['fields']));
            } elseif ($action==='skip') {
                if (in_array($row['status'],['applied','undone'],true)) throw new \DomainException('invalid_transition');
                $row['status']='skipped'; $row['selected']=[];
            } elseif ($action==='editions') {
                if (($row['provider'] ?? $job['payload']['provider'])!=='openlibrary'
                    || !in_array($row['status'],['matches','ready'],true)
                    || !is_string($data['workId'] ?? null) || !is_int($data['offset'] ?? null)
                    || $data['offset']<0 || $data['offset']>192 || $data['offset']%8!==0
                    || !in_array($data['workId'],array_column($row['results'],'workId'),true)) throw new \InvalidArgumentException('invalid_edition_page');
                if (in_array($job['status'],['cancelled','paused'],true)) throw new \DomainException('resume_required');
                $this->assertCurrent($uid,$row);
                $row['editionWorkId']=$data['workId']; $row['editionOffset']=$data['offset'];
                $row['phase']='editions'; $row['status']='queued'; $row['attempts']=0; $row['retryAt']=0;
                unset($row['edition'],$row['editionId'],$row['cover'],$row['editionPage']);
                $row['selected']=[]; $job['status']='running';
            } elseif ($action==='field_source') {
                $provider=$data['provider'] ?? '';
                $field=$data['fields'][0] ?? '';
                if ($row['status']!=='ready' || !isset($row['differences'][$field]) || !isset($row['evidence'][$provider]['edition']['fields'][$field])) throw new \DomainException('invalid_transition');
                $this->assertCurrent($uid,$row);
                $row['edition']['fields'][$field]=$row['evidence'][$provider]['edition']['fields'][$field];
                if ($provider===$row['provider']) unset($row['sources'][$field]);
                else $row['sources'][$field]=$provider;
                $row['selected']=array_values(array_diff($row['selected'],[$field]));
                if ($row['edition']['fields'][$field]!==$this->fieldValue($row['before'],$field)) $row['selected'][]=$field;
            } elseif ($action==='provider_view') {
                $provider=$data['provider'] ?? '';
                $evidence=$row['evidence'][$provider] ?? null;
                if (!$evidence || !in_array($row['status'],['ready','matches','no_match','failed'],true)) throw new \DomainException('invalid_transition');
                $this->assertCurrent($uid,$row);
                unset($row['edition'],$row['editionId'],$row['differences'],$row['sources'],$row['needsEditionReview'],$row['error']);
                $row=array_merge($row,$evidence,['provider'=>$provider,'selected'=>[],'manualProvider'=>true]);
            } elseif ($action==='choose') {
                if (!in_array($row['status'],['matches','ready'],true) || !is_string($data['editionId'] ?? null)
                    || !in_array($data['editionId'],array_column(array_merge($row['results'],$row['editionPage']['results'] ?? []),'editionId'),true)) throw new \InvalidArgumentException('invalid_edition');
                if (in_array($job['status'],['cancelled','paused'],true)) throw new \DomainException('resume_required');
                $this->assertCurrent($uid,$row);
                $row['manualProvider']=true; unset($row['sources'],$row['differences']);
                $row['editionId']=$data['editionId']; $row['phase']='edition'; $row['status']='queued'; $row['attempts']=0; $row['retryAt']=0;
                unset($row['edition'],$row['cover']); $row['selected']=[]; $job['status']='running';
            } elseif ($action==='search') {
                if (in_array($row['status'],['applied','undone'],true) || in_array($job['status'],['cancelled','paused'],true)) throw new \DomainException('resume_required');
                $provider=$data['provider'] ?? '';
                if (!in_array($provider,$this->options($uid)['providers'],true)) throw new \InvalidArgumentException('invalid_provider');
                $query=$this->query($data);
                $current=$this->assertCurrent($uid,$row);
                $row['fileEligible']=$this->writable($uid,$current,$provider);
                $row['manualProvider']=true; unset($row['evidence'],$row['sources'],$row['differences'],$row['needsEditionReview']);
                $row['bookQuery']=ProviderHistory::queryForItem($current);
                $row['provider']=$provider; $row['query']=$query; $row['phase']='search';
                $row['results']=[]; $row['selected']=[]; unset($row['edition'],$row['editionId'],$row['error'],$row['cover'],$row['editionPage'],$row['editionWorkId'],$row['editionOffset']);
                $row['status']='queued'; $row['attempts']=0; $row['retryAt']=0; $job['status']='running';
            } elseif ($action==='retry') {
                if (!in_array($row['status'],['failed','no_match','skipped'],true) || in_array($job['status'],['cancelled','paused'],true)) throw new \DomainException('invalid_transition');
                if ($row['phase']!=='prepare') $this->assertCurrent($uid,$row);
                if (($job['payload']['mode'] ?? '')==='shelf' && $row['status']==='no_match' && empty($row['manualProvider'])) {
                    $row['provider']='loc'; $row['phase']='search'; unset($row['evidence']);
                }
                $row['status']='queued'; $row['attempts']=0; $row['retryAt']=0; unset($row['error']); $job['status']='running';
            } else throw new \InvalidArgumentException('invalid_action');
            $row['reviewVersion']=(int)($row['reviewVersion'] ?? 0)+1;
            unset($row);
            if ($action === 'apply' && ($job['payload']['mode'] ?? '') === 'editor') $this->archiveEditor($job);
            $this->schedule($job);
            $this->save($job);
            if ($job['status'] === 'running') $this->workQueue?->wake('MetadataLookupJob', (int)$job['wake_at']);
            return $this->present($job);
        }); } catch (\Throwable $error) {
            if (in_array($action,['apply','undo'],true)) {
                try { $this->transaction(function() use($uid,$id,$itemId,$error) {
                    $job=$this->read($uid,$id,true);
                    foreach ($job['payload']['rows'] as &$row) {
                        if ($row['id'] !== $itemId) continue;
                        $row['applyError'] = $error instanceof MetadataConflictException ? 'stale_book' : 'operation_failed';
                        $reason = $error->getPrevious();
                        if ($reason instanceof UndoConflict) $row['undoFields'] = $reason->fields;
                    }
                    unset($row); $this->save($job);
                }); } catch (\Throwable) { /* Deleted/expired run or unavailable storage: the original failure remains authoritative. */ }
            }
            throw $error;
        }
    }

    /** Freeze the displayed versions across all parts before acknowledging the click. */
    public function queueApprovals(string $uid,string $scope,array $parts,bool $writeFiles,string $group,bool $inheritShelf=false): array {
        if (!preg_match('/^[a-f0-9]{32}$/D',$group) || !$parts || count($parts)>50) throw new \InvalidArgumentException('invalid_selection');
        ksort($parts);
        $accepted=$this->transaction(function() use ($uid,$scope,$parts,$writeFiles,$group,$inheritShelf) {
            $queued=0; $skipped=0;
            foreach ($parts as $id=>$selected) {
                $job=$this->read($uid,(string)$id,true);
                if (($id!==$scope && $job['shelf_parent']!==$scope) || in_array($job['status'],['archived','completed'],true)) throw new \OutOfBoundsException();
                if (!is_array($selected)) throw new \InvalidArgumentException('invalid_selection');
                $versions=$this->selectionVersions($selected);
                foreach ($job['payload']['rows'] as &$row) {
                    if (!array_key_exists($row['id'],$versions)) continue;
                    $version=$versions[$row['id']]; unset($versions[$row['id']]);
                    if (($row['pendingApproval']['approvalGroup'] ?? null)===$group) { ++$queued; continue; }
                    if ($row['status']!=='ready' || !$row['selected'] || $version!==(int)($row['reviewVersion'] ?? 0)) { ++$skipped; continue; }
                    $row['pendingApproval']=['inheritShelf'=>$inheritShelf,'approvalGroup'=>$group,'writeFile'=>($inheritShelf ? ManagedShelfEvents::eligibleEdits($this->db,$uid,(int)$row['id']) : $writeFiles) && !empty($row['fileEligible']) &&
                        (bool)array_intersect($row['selected'],array_keys(ProviderPatch::fields()))];
                    $row['status']='queued'; $row['retryAt']=0; $row['attempts']=0;
                    unset($row['applyError']);
                    ++$queued;
                }
                unset($row);
                if ($versions) throw new \InvalidArgumentException('invalid_selection');
                if (array_filter($job['payload']['rows'],static fn($r)=>isset($r['pendingApproval']))) {
                    if (in_array($job['status'],['paused','cancelled'],true)) $job['payload']['resumeAfterApproval']=$job['status'];
                    $job['status']='running'; $job['wake_at']=0;
                    $this->save($job);
                }
            }
            return ['queued'=>$queued,'skipped'=>$skipped];
        });
        if ($accepted['queued']) $this->workQueue?->wake('MetadataLookupJob');
        return $accepted;
    }

    private function finishApproval(array $claim,int $index): void {
        $finish=function(?string $error) use ($claim,$index) {
            $job=$this->read($claim['user_id'],$claim['id'],true);
            if (!hash_equals($job['lease_token'],$claim['lease_token'])) return;
            $row=&$job['payload']['rows'][$index];
            if ($row['status']==='working' && isset($row['pendingApproval'])) {
                $data=$row['pendingApproval'];
                unset($row['pendingApproval']);
                $row['status']='ready';
                if ($error===null) $this->applyRow($job['user_id'],$job,$row,$data);
                else { $row['applyError']=$error; $row['selected']=[]; }
                ++$row['reviewVersion'];
            }
            $job['lease_until']=0; $job['lease_token']='';
            $this->schedule($job); $this->save($job);
        };
        try { $this->transaction(fn()=>$finish(null)); }
        catch (MetadataConflictException|\OutOfBoundsException|\DomainException) { $this->transaction(fn()=>$finish('stale_book')); }
        catch (\Throwable) { $this->transaction(fn()=>$finish('operation_failed')); }
    }

    private function applyRow(string $uid,array $job,array &$row,array $data): void {
        if ($row['status']!=='ready' || !$row['selected']) throw new \DomainException('nothing_selected');
        $current=$this->assertCurrent($uid,$row,null,true);
        $changes=[]; $before=[];
        foreach ($row['selected'] as $field) {
            if ($field==='cover') continue;
            if ($job['payload']['policy']==='missing' && !$this->emptyValue($this->fieldValue($current,$field))) throw new MetadataConflictException('metadata_changed');
            if (in_array($field,['isbn','ggkey'],true)) {
                $before['identifiers']=$current['identifiers'];
                $identifiers=$changes['identifiers'] ?? $current['identifiers'];
                foreach ($this->identifierValues($row,$field) as $value) $identifiers[]=['scheme'=>$field,'displayValue'=>$value];
                $changes['identifiers']=IdentifierService::normalizeIdentifierList($identifiers,'user',true);
            } else { $changes[$field]=$row['edition']['fields'][$field]; $before[$field]=$current[$field] ?? null; }
        }
        [$after, $approved] = $this->commitChanges($uid,$job,$row,$current,$changes,$before,null,in_array('cover',$row['selected'],true));
        if (array_key_exists('writeFile',$data) && !$data['writeFile'] && empty($data['inheritShelf'])) ManagedShelfEvents::localOnly($this->db,$uid,(int)$row['id'],$current,$after);
        if (($data['writeFile'] ?? false) === true) {
            $this->queueFile($uid, $row, $job['shelf_parent'] ?: $job['id'], $data['approvalGroup'] ?? $job['id'], $approved);
        }
        if (!($job['payload']['retainUndo'] ?? true)) $this->compactAppliedRow($row);
    }

    /** Each book commits separately, so a stale row cannot roll back other approvals. */
    public function applySelected(string $uid,string $id,?array $selection=null,bool $writeFiles=false, ?string $approvalGroup=null,bool $inheritShelf=false): array {
        $this->expire();
        $job=$this->read($uid,$id); $outcomes=[];
        $approvalGroup ??= bin2hex(random_bytes(16));
        if (!preg_match('/^[a-f0-9]{32}$/D', $approvalGroup)) throw new \InvalidArgumentException('invalid_request');
        $versions = $selection === null ? null : $this->selectionVersions($selection);
        foreach ($job['payload']['rows'] as $row) {
            if ($selection!==null && !array_key_exists($row['id'],$versions)) continue;
            if ($selection!==null && $versions[$row['id']]!==(int)($row['reviewVersion'] ?? 0)) { $outcomes[]=['id'=>$row['id'],'status'=>'conflict']; continue; }
            if ($row['status']!=='ready' || !$row['selected']) continue;
            try { $this->review($uid,$id,$row['id'],'apply',['reviewVersion'=>(int)($row['reviewVersion'] ?? 0),'approvalGroup'=>$approvalGroup,'inheritShelf'=>$inheritShelf,'writeFile'=>($inheritShelf ? ManagedShelfEvents::eligibleEdits($this->db,$uid,(int)$row['id']) : $writeFiles) && !empty($row['fileEligible']) && (bool)array_intersect($row['selected'],array_keys(ProviderPatch::fields()))]); $outcomes[]=['id'=>$row['id'],'status'=>'applied']; }
            catch (MetadataConflictException|\OutOfBoundsException|\DomainException $e) { $outcomes[]=['id'=>$row['id'],'status'=>'conflict']; }
            catch (\Throwable) { $outcomes[]=['id'=>$row['id'],'status'=>'failed']; }
        }
        return ['job'=>$this->get($uid,$id),'outcomes'=>$outcomes];
    }

    /** Reuse the per-book Undo transaction so a conflict cannot block another book. */
    public function undoSelected(string $uid, string $id, array $selection): array {
        $versions = $this->selectionVersions($selection);
        $rows = array_column($this->read($uid, $id)['payload']['rows'], null, 'id');
        $outcomes = [];
        foreach ($versions as $itemId => $version) {
            $row = $rows[$itemId] ?? [];
            $status = 'skipped';
            if (($row['status'] ?? '') === 'undone') {
                $status = 'undone';
            } elseif (($row['status'] ?? '') === 'applied' && isset($row['receipt'])
                && ($row['receipt']['expiresAt'] ?? $row['receipt']['appliedAt'] + 7776000) > time()) {
                try {
                    $this->review($uid, $id, $itemId, 'undo', ['reviewVersion' => $version]);
                    $status = 'undone';
                } catch (MetadataConflictException|\OutOfBoundsException|\DomainException) {
                    $status = 'conflict';
                } catch (\Throwable) {
                    $status = 'failed';
                }
            }
            $outcomes[] = ['id' => $itemId, 'status' => $status];
        }
        return ['job' => $this->get($uid, $id), 'outcomes' => $outcomes];
    }

    private function selectionVersions(array $selection): array {
        if (!array_is_list($selection) || count($selection) > 50) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        $versions = [];
        foreach ($selection as $chosen) {
            if (!is_array($chosen) || !is_int($chosen['id'] ?? null) || !is_int($chosen['reviewVersion'] ?? null) || isset($versions[$chosen['id']])) {
                throw new \InvalidArgumentException('invalid_selection');
            }
            $versions[$chosen['id']] = $chosen['reviewVersion'];
        }
        return $versions;
    }

    private function adapter(string $provider): OpenLibraryLookupService|GoogleBooksLookupService|DnbLookupService|LocLookupService {
        return match ($provider) {
            'openlibrary' => $this->openLibrary,
            'googlebooks' => $this->googleBooks,
            'loc' => $this->loc ??= \OC::$server->get(LocLookupService::class),
            'dnb' => $this->dnb ??= \OC::$server->get(DnbLookupService::class),
            default => throw new \InvalidArgumentException('invalid_provider'),
        };
    }

    private function covers(): LookupCoverService { return $this->coverStore ??= \OC::$server->get(LookupCoverService::class); }

    /** Snapshot before remote I/O; stored evidence, never client-supplied provider values. */
    public function prepareEditor(string $uid,int $itemId,string $provider,string $editionId): array {
        $job=$this->create($uid,[$itemId],$provider,self::PROVIDER_FIELDS[$provider] ?? [],'review',null,'editor');
        try {
            $adapter=$this->adapter($provider);
            $dispatches=$adapter->requestCount();
            $edition=$adapter instanceof OpenLibraryLookupService ? $adapter->reviewedEdition($uid,$editionId) : $adapter->edition($uid,$editionId);
            $cached=$adapter->requestCount()===$dispatches;
            return $this->transaction(function() use($uid,$job,$edition,$editionId,$cached) {
                $stored=$this->read($uid,$job['id'],true); $row=&$stored['payload']['rows'][0];
                $this->assertCurrent($uid,$row);
                (new ProviderHistory($this->db))->record($uid,$row['id'],$row['provider'],$row['query'],'edition_selected',$cached,$editionId,$stored['id']);
                $row['edition']=$edition; $row['editionId']=$editionId; $row['status']='ready'; $row['reviewVersion']++;
                $this->save($stored);
                return $edition+['lookup'=>['fileEligible'=>$row['fileEligible'] ?? false,'jobId'=>$stored['id'],'reviewVersion'=>$row['reviewVersion'],'retainUndo'=>$stored['payload']['retainUndo'] ?? true]];
            });
        } catch (\Throwable $error) { $this->control($uid,$job['id'],'delete'); throw $error; }
    }

    /** One editor Save, one transaction. Modified staged values become manual edits. */
    public function saveEditor(string $uid,int $itemId,array $approval,array $draft,string $revision,?array $links, ?string $reviewRevision = null, bool $usePreference = false, ?string &$fileSyncStatus = null, ?string &$syncRun = null, bool $catalogueOnly = false, ?callable $afterSave = null): ?string {
        $result = $this->saveReviewedEditor(new LookupEditorSave($uid,$itemId,$approval,$draft,$revision,$links,$reviewRevision,$usePreference,$catalogueOnly), $afterSave);
        $fileSyncStatus = $result['fileSyncStatus'];
        $syncRun = $result['fileSyncRun'];
        return $result['reviewRevision'];
    }

    public function saveReviewedEditor(LookupEditorSave $editor, ?callable $afterSave = null): array {
        $this->expire();
        return $this->transaction(function() use ($editor, $afterSave) {
            $uid = $editor->uid;
            $itemId = $editor->itemId;
            $approval = $editor->approval;
            $draft = $editor->draft;
            $revision = $editor->revision;
            $reviewRevision = $editor->reviewRevision;
            $links = $editor->links;
            $fileSyncStatus = null;
            if (!is_string($approval['jobId'] ?? null) || !is_int($approval['reviewVersion'] ?? null) || !is_array($approval['fields'] ?? null) || !array_is_list($approval['fields']) || count($approval['fields'])>20) throw new \InvalidArgumentException('lookup_approval');
            $job=$this->read($uid,$approval['jobId'],true);
            if (($job['payload']['mode'] ?? '')!=='editor' || count($job['payload']['rows'])!==1 || $job['payload']['rows'][0]['id']!==$itemId) throw new \OutOfBoundsException('not_found');
            $row=&$job['payload']['rows'][0];
            $identity = [$approval,$draft,$revision,$links];
            if ($editor->destination !== null) $identity[] = $editor->destination;
            if ($editor->outcomeStamp !== null && $editor->destination !== null) $identity[] = $editor->outcomeStamp;
            $hash=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
            if ($row['status']==='applied' && hash_equals($row['editorHash'] ?? '',$hash)) {
                $syncRun = $row['syncRun'] ?? $row['receipt']['syncRun'] ?? null;
                $fileSyncStatus = $row['editorFileSyncStatus'] ?? null;
                return $row['editorResult'] ?? [
                    'reviewRevision' => $row['editorReviewRevision'] ?? null,
                    'metadataRevision' => null,
                    'fileSyncStatus' => $fileSyncStatus,
                    'fileSyncRun' => $syncRun,
                    'refileOffer' => null,
                ];
            }
            if ($row['status']!=='ready' || $approval['reviewVersion']!==$row['reviewVersion']) throw new MetadataConflictException('lookup_changed');
            $current=$this->assertCurrent($uid,$row,null,true);
            if ($editor->outcomeStamp !== null) \OCP\Server::get(EditOutcomePreview::class)->assertCurrent($uid,$itemId,$editor->outcomeStamp);
            if ($reviewRevision !== null && !hash_equals(CurationInboxService::revision($current), $reviewRevision)) throw new MetadataConflictException('metadata_changed');
            if (!hash_equals($revision,$current['metadataRevision'])) throw new MetadataConflictException('metadata_changed');
            $allowed=array_column($this->proposals($job,$row),'key');
            if (!empty($row['edition']['authors'])) $allowed[] = 'authors';
            ReviewedAuthorCredits::validate($links['authors'] ?? [], in_array('authors', $approval['fields'], true) ? ($row['edition']['authors'] ?? []) : []);
            if (array_diff($approval['fields'],$allowed)) throw new \InvalidArgumentException('lookup_approval');
            $before=[]; $cover=in_array('cover',$approval['fields'],true);
            foreach ($approval['fields'] as $field) {
                if ($field==='cover') continue;
                if (in_array($field,['isbn','ggkey'],true)) {
                    // A user may select only one of several provider identifiers. Attribute
                    // the list only when existing identifiers stay intact and every addition
                    // is backed by approved provider evidence.
                    $normalize=static fn(array $values): array => array_map(static fn($v)=>$v['scheme']."\0".$v['displayValue'],IdentifierService::normalizeIdentifierList($values,'user',true));
                    $original=$normalize($current['identifiers']); $evidence=[];
                    foreach (['isbn','ggkey'] as $scheme) if (in_array($scheme,$approval['fields'],true)) foreach ($this->identifierValues($row,$scheme) as $value) $evidence[]=['scheme'=>$scheme,'displayValue'=>$value];
                    if (isset($draft['identifiers'])) {
                        $actual=$normalize($draft['identifiers']); $added=array_diff($actual,$original);
                        if ($added && !array_diff($original,$actual) && !array_diff($added,$normalize($evidence))) $before['identifiers']=$current['identifiers'];
                    }
                } elseif (array_key_exists($field,$draft)) {
                    $expected=$row['edition']['fields'][$field]; $actual=$draft[$field];
                    if (is_string($expected)) { $expected=trim($expected); $actual=is_string($actual) ? trim($actual) : $actual; }
                    if ($actual===$expected) $before[$field]=$current[$field] ?? null;
                }
            }
            [$after, $approved] = $this->commitChanges($uid,$job,$row,$current,$draft,$before,$links,$cover,in_array('authors',$approval['fields'],true));
            if ($editor->catalogueOnly && empty($approval['writeFile'])) ManagedShelfEvents::localOnly($this->db,$uid,$itemId,$current,$after);
            if (($approval['writeFile'] ?? false) === true) {
                $fileSyncStatus = $this->queueFile($uid, $row, $job['id'], $job['id'], $approved);
            } elseif ($editor->writeEligible) {
                $fileSyncStatus = 'unchanged';
                if (empty($row['fileEligible'])) $fileSyncStatus = 'unavailable';
                elseif ($approved !== null && array_intersect(array_keys($before), ProviderPatch::fields())) {
                    try {
                        $fileSyncStatus = $this->queueFile($uid, $row, $job['id'], $job['id'], $approved);
                    } catch (\DomainException) {
                        $fileSyncStatus = 'unavailable';
                    }
                }
            }
            $syncRun=$row['syncRun'] ?? $row['receipt']['syncRun'] ?? null;
            $refileOffer = $afterSave !== null ? $afterSave($current, $after, $syncRun) : null;
            $result = [
                'reviewRevision' => CurationInboxService::revision($after),
                'metadataRevision' => $after['metadataRevision'],
                'fileSyncStatus' => $fileSyncStatus,
                'fileSyncRun' => $syncRun,
                'refileOffer' => $refileOffer,
            ];
            $row['editorResult'] = $result;
            $row['editorHash']=$hash; $row['reviewVersion']++;
            unset($row);
            $this->archiveEditor($job);
            $this->save($job);
            return $result;
        });
    }

    /** Returns the saved book and the transient values needed to queue a file write. */
    private function commitChanges(string $uid,array $job,array &$row,array $current,array $changes,array $before,?array $links,bool $cover,bool $reviewedCredits=false): array {
        $provider=$row['provider'] ?? $job['payload']['provider'];
        $record=$row['edition'];
        $editionId=$row['editionId'];
        if (!empty($row['sources']) && !array_diff(array_keys($changes),array_keys($row['sources']))) {
            $contributors=array_unique(array_intersect_key($row['sources'],$changes));
            if (count($contributors)===1) {
                $provider=reset($contributors);
                $record=$row['evidence'][$provider]['edition'];
                $editionId=$row['evidence'][$provider]['editionId'];
            }
        }
        $sources=array_fill_keys(array_keys($before),'provider:'.$provider);
        foreach ($row['sources'] ?? [] as $field=>$source) if (isset($sources[$field])) $sources[$field]='provider:'.$source;
        $retainUndo = $job['payload']['retainUndo'] ?? true;
        $coverReceipt=null;
        if ($cover) {
            if (!isset($row['cover']) || $row['cover']['expiresAt']<=time()) throw new \DomainException('cover_expired');
            if (!hash_equals($row['cover']['beforeRevision'],$current['coverCacheRevision'])) throw new MetadataConflictException('cover_changed');
            $content=$this->covers()->read($uid,$job['id'],$row['cover']['image']);
            if ($retainUndo) $coverReceipt=['before'=>$row['cover']['before'] ?? null,'beforeSource'=>$current['fieldSources']['cover'] ?? null,'beforeUrl'=>$current['coverOverrideUrl'] ?? '','source'=>$row['edition']['url'],'hash'=>$row['cover']['image']['hash']];
        }
        if (isset($before['identifiers'])) {
            $existing=[];
            foreach ($current['identifiers'] as $identifier) $existing[$identifier['scheme']."\0".$identifier['displayValue']]=$identifier;
            $changes['identifiers']=array_map(static function(array $identifier) use($existing,$provider): array {
                $key=$identifier['scheme']."\0".$identifier['displayValue'];
                if (isset($existing[$key])) return $existing[$key];
                $identifier['source']='provider:'.$provider; $identifier['userEdited']=true; return $identifier;
            },IdentifierService::normalizeIdentifierList($changes['identifiers'],'user',true));
        }
        $this->items->updateItem($uid,$row['id'],$changes,$current['metadataRevision'],$links,$sources, historySource: ['operationId'=>$job['id'], 'provider'=>$provider]);
        if ($cover) $this->restoreCover($uid,$row['id'],$content,$row['cover']['image']['mime'],'provider:'.$provider);
        $after=$this->items->findItem($uid,$row['id']);
        $authorUndo = null;
        if ($reviewedCredits && $links !== null) {
            $savedIds = array_map('intval', array_column($after['canonicalAuthors'], 'id'));
            $newlyLinked = array_diff($savedIds, $links['beforeAuthors']);
            if ($newlyLinked && $provider === 'googlebooks') {
                (new ReviewedAuthorCredits($this->db))->repairInitialSorts($uid, $newlyLinked, $row['edition']['authors'] ?? []);
            }
            if ($savedIds !== $links['beforeAuthors']) $authorUndo = ['beforeAuthors'=>$savedIds, 'authors'=>$links['beforeAuthors']];
        }
        $changed = $before || $cover || $authorUndo;
        (new ProviderHistory($this->db))->record($uid,$row['id'],$provider,$row['query'],$changed ? 'catalogue_saved' : 'no_change',false,$editionId,$job['id']);
        $row['status']='applied';
        if (!$retainUndo) $row['changed']=$changed;
        if (!$changed) { unset($row['receipt']); return [$after, null]; }

        $approved=['provider'=>$provider,'editionId'=>$editionId,'url'=>$record['url'] ?? '', 'before'=>$before,
            'after'=>array_intersect_key($after,$before),'afterRevision'=>$after['metadataRevision']];
        foreach ($row['selected'] as $field) {
            $source=$row['sources'][$field] ?? null;
            if ($source && $source!==$provider) $approved['sources'][$field]=['provider'=>$source,'id'=>$row['evidence'][$source]['editionId'],'url'=>$row['evidence'][$source]['edition']['url']];
        }
        if ($retainUndo) {
            $row['receipt']=$approved+['version'=>1,'appliedAt'=>time(),'expiresAt'=>time()+7776000,
                'beforeSources'=>array_intersect_key($current['fieldSources'] ?? [],$before)];
            if ($authorUndo !== null) $row['receipt']['authorUndo'] = $authorUndo;
            if ($coverReceipt!==null) $row['receipt']['cover']=$coverReceipt+['afterRevision'=>$after['coverCacheRevision']];
        }
        return [$after, $approved];
    }

    private function compactAppliedRow(array &$row): void {
        // Keep catalogue outcomes, file review links and editor save retries.
        $row = array_intersect_key($row, array_flip(['id','title','provider','status','reviewVersion','changed','syncRun',
            'editorHash','editorReviewRevision','editorFileSyncStatus','editorResult'])) + ['before'=>[], 'results'=>[], 'selected'=>[]];
    }

    private function queueFile(string $uid,array &$row,string $scope,string $group,?array $approved): string {
        if ($policy=ManagedShelfEvents::savePolicy($this->db,$uid,(int)$row['id'])) {
            if (!ShelfDirection::supports($policy['sync_mode'],$policy['extension'])) return 'unavailable';
            ManagedShelfEvents::changed($this->db,$uid,(int)$row['id'],$policy);
            return \OCA\Library\Service\ShelfDirection::publishes($policy['sync_mode']) ? 'queued' : 'unavailable';
        }
        if (empty($row['fileEligible']) || $approved === null) throw new \DomainException('no_portable_fields');
        // The file worker consumes the approved values from this copy. The lookup only stores the run link.
        $fileApproval = ['receipt' => $approved] + $row;
        $syncRun = \OCP\Server::get(FileSyncRuns::class)->queueProviderWrite($uid, $scope, $group, $fileApproval);
        if (isset($row['receipt'])) $row['receipt']['syncRun'] = $syncRun;
        else $row['syncRun'] = $syncRun;
        return 'queued';
    }

    private function restoreCover(string $uid,int $itemId,?string $content,?string $mime,?string $source,string $url=''): void {
        if ($content===null) $this->items->clearManualCoverOverride($uid,$itemId);
        else $this->items->setManualCoverOverride($uid,$itemId,base64_encode($content),$mime);
        $current=$this->items->findItem($uid,$itemId); $sources=$current['fieldSources'] ?? [];
        if ($source===null) unset($sources['cover']); else $sources['cover']=$source;
        $this->db->executeStatement('UPDATE *PREFIX*library_items SET field_sources=?,cover_override_url=? WHERE id=? AND user_id=?',[json_encode($sources,JSON_THROW_ON_ERROR),$url ?: null,$itemId,$uid]);
    }

    /** Explicit preview fetch. Network I/O stays outside the locked transaction. */
    public function fetchCover(string $uid,string $id,int $itemId,int $version): array {
        $job=$this->get($uid,$id); $index=array_search($itemId,array_column($job['rows'],'id'),true);
        if ($index===false) throw new \OutOfBoundsException('not_found');
        $row=$job['rows'][$index];
        if (in_array($job['status'],['paused','cancelled','archived'],true) || $row['status']!=='ready' || $row['reviewVersion']!==$version || !in_array('cover',$job['fields'],true)) throw new \DomainException('review_changed');
        $image=$this->covers()->fetch($row['provider'],$row['edition']);
        return $this->transaction(function() use($uid,$id,$itemId,$version,$image) {
            $job=$this->read($uid,$id,true); $index=array_search($itemId,array_column($job['payload']['rows'],'id'),true);
            if ($index===false) throw new \OutOfBoundsException('not_found');
            $row=&$job['payload']['rows'][$index];
            if (in_array($job['status'],['paused','cancelled','archived'],true) || $row['status']!=='ready' || $row['reviewVersion']!==$version) throw new \DomainException('review_changed');
            $current=$this->assertCurrent($uid,$row,null,true);
            $row['cover']=['image'=>$this->covers()->store($uid,$id,$image['content'],$image['mimeType']),'beforeRevision'=>$current['coverCacheRevision'],'expiresAt'=>time()+1800];
            if (($job['payload']['retainUndo'] ?? true) && $current['coverOverrideData']) {
                $row['cover']['before']=$this->covers()->store($uid,$id,base64_decode($current['coverOverrideData'],true),$current['coverOverrideMimeType']);
            }
            $row['selected']=array_values(array_diff($row['selected'],['cover'])); $row['reviewVersion']++;
            unset($row); $this->save($job); return $this->present($job);
        });
    }
    public function coverImage(string $uid,string $id,int $itemId): array {
        $this->expire(); $job=$this->read($uid,$id);
        foreach ($job['payload']['rows'] as $row) if ($row['id']===$itemId && isset($row['cover']) && $row['cover']['expiresAt']>time()) return ['content'=>$this->covers()->read($uid,$id,$row['cover']['image']),'mime'=>$row['cover']['image']['mime']];
        throw new \OutOfBoundsException('not_found');
    }
    public function receiptsForItem(string $uid,int $itemId): array {
        if ($this->items->findItem($uid,$itemId)===null) throw new \OutOfBoundsException('not_found');
        $this->expire(); $q=$this->db->getQueryBuilder();
        $r=$q->select('*')->from('library_lookup_jobs')->where($q->expr()->eq('user_id',$q->createNamedParameter($uid)))
            ->andWhere($q->expr()->gt('expires_at',$q->createNamedParameter(time())))
            ->andWhere($q->expr()->like('payload',$q->createNamedParameter('%"id":'.$itemId.',%')))
            ->andWhere($q->expr()->like('payload',$q->createNamedParameter('%"receipt":{%')))
            ->orderBy('created_at','DESC')->addOrderBy('id','DESC')->setMaxResults(20)->executeQuery();
        $jobs=$r->fetchAll(); $r->closeCursor(); $out=[];
        foreach ($jobs as $job) { $job['payload']=json_decode($job['payload'],true,64,JSON_THROW_ON_ERROR); foreach ($this->present($job)['rows'] as $row) if ($row['id']===$itemId && isset($row['receipt'])) $out[]=['jobId'=>$job['id'],'reviewVersion'=>$row['reviewVersion'],'status'=>$row['status'],'receipt'=>$row['receipt']]; }
        return array_slice($out,0,10);
    }

    private function assertCurrent(string $uid,array $row,?string $revision=null,bool $lock=false): array {
        if (isset($row['shelfRoot']) && (int)$this->db->executeQuery('SELECT root_id FROM *PREFIX*library_files WHERE user_id=? AND id=?',[$uid,$row['source']])->fetchOne() !== $row['shelfRoot']) throw new MetadataConflictException('metadata_changed');
        if (!isset($row['revision'],$row['file'])) throw new MetadataConflictException('metadata_changed');
        $snapshot=$this->snapshots->snapshot($uid,$row['id'],$lock);
        $item=$this->items->findItem($uid,$row['id']) ?? throw new \OutOfBoundsException('not_found');
        if ($snapshot['file']!==$row['file'] || !hash_equals($revision ?? $row['revision'],$item['metadataRevision'])) {
            if ($revision !== null && isset($row['receipt'])) {
                $fields = UndoConflict::changedKeys($row['receipt']['after'] + $row['before'], $item);
                if ($snapshot['file'] !== $row['file']) $fields[] = 'file';
                throw new MetadataConflictException('metadata_changed', 0, new UndoConflict((int)$row['id'], $fields));
            }
            throw new MetadataConflictException('metadata_changed');
        }
        return $item;
    }
    private function proposals(array $job,array $row): array {
        $proposals=[];
        $values=$row['edition']['fields'] ?? [];
        foreach (['isbn','ggkey'] as $scheme) $values[$scheme]=$this->identifierValues($row,$scheme);
        foreach ($values as $key=>$value) {
            if ($key==='ggkey' && ($row['provider'] ?? $job['payload']['provider'])!=='googlebooks') continue;
            if (!in_array($key,$job['payload']['fields'],true) || $this->emptyValue($value) || $value===$this->fieldValue($row['before'],$key)) continue;
            if ($job['payload']['policy']==='missing' && !$this->emptyValue($this->fieldValue($row['before'],$key))) continue;
            $proposals[]=['key'=>$key,'before'=>$this->fieldValue($row['before'],$key),'after'=>$value];
        }
        if (isset($row['cover']) && in_array('cover',$job['payload']['fields'],true) && $row['cover']['expiresAt']>time()) $proposals[]=['key'=>'cover','before'=>'Current cover','after'=>'Selected provider cover'];
        return $proposals;
    }
    private function fieldValue(array $item,string $field): mixed {
        if (!in_array($field,['isbn','ggkey'],true)) return $item[$field] ?? null;
        return array_values(array_map(static fn($identifier)=>$identifier['displayValue'],array_filter($item['identifiers'] ?? [],static fn($identifier)=>$identifier['scheme']===$field)));
    }
    private function identifierValues(array $row,string $scheme): array {
        $values=$scheme==='isbn' ? ($row['edition']['isbn'] ?? []) : (empty($row['edition']['ggkey']) ? [] : [$row['edition']['ggkey']]);
        $current=$this->fieldValue($row['before'],$scheme);
        return array_values(array_filter($values,static function($value) use($scheme,$current) {
            $normalized=IdentifierService::normalizeIdentifier($scheme,$value);
            return $normalized!==null && ($normalized['valid'] ?? false) && !in_array($value,$current,true);
        }));
    }
    private function emptyValue(mixed $value): bool { return $value===null || $value===[] || (is_string($value) && trim($value)===''); }
    private function languageCodes(mixed $value): array {
        $raw=is_array($value) ? implode('; ',array_filter($value,'is_string')) : (is_string($value) ? $value : '');
        $normalized=LanguageNormalizer::normalize($raw);
        if ($normalized===null) return [];
        $codes=explode('; ',$normalized);
        sort($codes,SORT_STRING);
        return $codes;
    }
    private function languageReview(array $row): array {
        $current=(string)($row['before']['language'] ?? '');
        $proposed=(string)($row['edition']['fields']['language'] ?? '');
        $candidate=[];
        foreach ($row['results'] ?? [] as $result) if (($result['editionId'] ?? null)===($row['editionId'] ?? null)) { $candidate=$result['languages'] ?? []; break; }
        $beforeCodes=$this->languageCodes($current);
        $afterCodes=$this->languageCodes($proposed);
        $candidateCodes=$this->languageCodes($candidate);
        return ['current'=>$current,'proposed'=>$proposed,'source'=>$row['edition']['languages'] ?? [],
            'candidate'=>$candidate,'conflict'=>$beforeCodes!==[] && $afterCodes!==[] && $beforeCodes!==$afterCodes,
            'candidateConflict'=>$candidate!==[] && $afterCodes!==[] && ($candidateCodes===[] || $candidateCodes!==$afterCodes)];
    }
    private function schedule(array &$job): void {
        if (isset($job['payload']['resumeAfterApproval']) && !array_filter($job['payload']['rows'],static fn($r)=>isset($r['pendingApproval']))) {
            $job['status']=$job['payload']['resumeAfterApproval'];
            unset($job['payload']['resumeAfterApproval']);
        }
        $pending=array_filter($job['payload']['rows'],static fn($row)=>in_array($row['status'],['queued','working'],true));
        $job['wake_at']=$pending ? max(time(),min(array_column($pending,'retryAt'))) : time();
        if ($job['status']==='running' && !$pending) $job['status']='review';
    }
    private function present(array $job): array {
        $data=$job['payload'];
        $data['retainUndo'] ??= true;
        $fileIds=array_column(array_column($data['rows'],'receipt'),'fileId');
        $states=$fileIds ? $this->files()->states($job['user_id'],$fileIds) : [];
        foreach ($data['rows'] as &$row) {
            $row['provider']=$row['provider'] ?? $job['payload']['provider'];
            $row['reviewVersion']=(int)($row['reviewVersion'] ?? 0);
            $row['proposals']=$this->proposals($job,$row);
            $row['languageReview']=$this->languageReview($row);
            if (isset($row['receipt']['fileId'])) $row['fileWrite']=$states[$row['receipt']['fileId']] ?? null;
            $row['bookIsbns'] = $this->fieldValue($row['before'], 'isbn');
            $row['strongMissingFields']=$this->strongMissingFields($job,$row);
            if (isset($row['cover'])) $row['cover']=['expiresAt'=>$row['cover']['expiresAt']];
            if (isset($row['receipt']['cover'])) $row['receipt']['cover']=['changed'=>true];
            $row['applying']=isset($row['pendingApproval']);
            unset($row['pendingApproval'],$row['file'],$row['revision'],$row['before']);
        }
        unset($row);
        return ['id'=>$job['id'],'status'=>$job['status'],'wakeAt'=>(int)$job['wake_at'],'expiresAt'=>(int)$job['expires_at']]+$data;
    }
    private function read(string $uid,string $id,bool $lock=false,bool $includeExpired=false): array {
        if (preg_match('/^[a-f0-9]{32}$/D',$id)!==1) throw new \OutOfBoundsException('not_found');
        if ($lock && $this->db->getDatabaseProvider()==='sqlite') $this->db->executeStatement('UPDATE *PREFIX*library_lookup_jobs SET id=id WHERE id=? AND user_id=?',[$id,$uid]);
        $q=$this->db->getQueryBuilder();
        $q->select('*')->from('library_lookup_jobs')->where($q->expr()->eq('id',$q->createNamedParameter($id)))
            ->andWhere($q->expr()->eq('user_id',$q->createNamedParameter($uid)));
        if (!$includeExpired) $q->andWhere($q->expr()->gt('expires_at',$q->createNamedParameter(time())));
        if ($lock && $this->db->getDatabaseProvider()!=='sqlite') $q->forUpdate();
        $r=$q->executeQuery(); $job=$r->fetch(); $r->closeCursor();
        if (!$job) throw new \OutOfBoundsException('not_found');
        $job['payload']=json_decode($job['payload'],true,64,JSON_THROW_ON_ERROR); return $job;
    }
    private function save(array $job): void {
        $q=$this->db->getQueryBuilder(); $q->update('library_lookup_jobs');
        foreach (['status','payload','wake_at','lease_until','lease_token','expires_at'] as $key) $q->set($key,$q->createNamedParameter($key==='payload' ? json_encode($job[$key],JSON_THROW_ON_ERROR) : $job[$key]));
        $q->where($q->expr()->eq('id',$q->createNamedParameter($job['id'])))->andWhere($q->expr()->eq('user_id',$q->createNamedParameter($job['user_id'])))->executeStatement();
    }
    private function transaction(callable $work): mixed {
        $this->db->beginTransaction();
        try { $result=$work(); $this->db->commit(); return $result; }
        catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }
    private function query(array $data): array {
        $query=[];
        foreach (['isbn'=>50,'title'=>200,'author'=>200] as $key=>$max) {
            $value=$data[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value)>$max || preg_match('/[\p{Cc}]/u',$value)) throw new \InvalidArgumentException('invalid_query');
            $query[$key]=trim($value);
        }
        if ($query['isbn']!=='') {
            $isbn=IdentifierService::normalizeIdentifier('isbn',$query['isbn']);
            if ($isbn===null || !$isbn['valid']) throw new \InvalidArgumentException('invalid_query');
            $query['isbn']=$isbn['normalizedValue'];
        } elseif (mb_strlen($query['title'])<3) throw new \InvalidArgumentException('invalid_query');
        return $query;
    }

    /** Deliberately narrow: one ISBN result, matching saved title/author and no known edition conflicts. */
    private function strongMissingFields(array $job,array $row): array {
        if (!empty($row['differences']) || !empty($row['needsEditionReview']) || $row['status']!=='ready' || count($row['results'])!==1) return [];
        $match=$row['results'][0];
        if (($match['match'] ?? '')!=='isbn' || ($match['editionId'] ?? '')!==($row['editionId'] ?? '')) return [];
        $isbn=IdentifierService::normalizeIdentifier('isbn',$row['query']['isbn'] ?? '');
        if ($isbn===null || !$isbn['valid']) return [];
        $matches=static function(array $values) use($isbn): bool {
            foreach ($values as $value) { $other=IdentifierService::normalizeIdentifier('isbn',$value); if ($other!==null && $other['valid'] && $other['normalizedValue']===$isbn['normalizedValue']) return true; }
            return false;
        };
        if (!$matches($match['isbn'] ?? []) || !$matches($row['edition']['isbn'] ?? [])) return [];
        $fold=static fn(string $value): string => mb_strtolower(trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$value) ?? ''));
        $title=$fold($row['before']['title'] ?? ''); $author=$fold($row['query']['author'] ?? '');
        if ($title==='' || $title!==$fold($match['title'] ?? '') || $author==='' || !in_array($author,array_map($fold,$match['authors'] ?? []),true)) return [];
        if (isset($row['edition']['fields']['title']) && $title!==$fold($row['edition']['fields']['title'])) return [];
        $year=substr($row['before']['publicationDate'] ?? '',0,4);
        if ($year!=='' && ($year!==substr($match['year'] ?? '',0,4) || $year!==substr($row['edition']['fields']['publicationDate'] ?? '',0,4))) return [];
        // A saved language needs explicit edition review; no guessing between translations.
        if (!$this->emptyValue($row['before']['language'] ?? '')) return [];
        $languageConflict=$this->languageReview($row)['candidateConflict'];
        return array_column(array_filter($this->proposals($job,$row),fn($proposal)=>$proposal['key']!=='cover' && !($proposal['key']==='language' && $languageConflict) && $this->emptyValue($proposal['before'])),'key');
    }

    /** Keep only applied-change evidence and source identity needed for conditional Undo. */
    private function archiveReceipts(array &$job): bool {
        $rows=[]; $expires=0;
        foreach ($job['payload']['rows'] as $row) {
            if (!isset($row['receipt'])) continue;
            $until=$row['receipt']['expiresAt'] ?? $row['receipt']['appliedAt']+7776000;
            if ($until<=time()) continue;
            $row=array_intersect_key($row,array_flip(['id','title','file','revision','provider','reviewVersion','status','receipt','editorHash','editorReviewRevision','editorFileSyncStatus','editorResult']));
            $row['before']=$row['receipt']['before']; $row['selected']=[]; $row['results']=[];
            $row['reviewVersion']=(int)($row['reviewVersion'] ?? 0)+1;
            $rows[]=$row; $expires=$expires===0 ? $until : min($expires,$until);
        }
        if (!$rows) return false;
        $job['payload']['rows']=$rows; $job['status']='archived'; $job['expires_at']=$expires;
        $job['lease_until']=0; $job['lease_token']='';
        return true;
    }

    public function expire(): int {
        // Only due jobs are read; never scan catalogue rows or deserialize every owner's history.
        $q=$this->db->getQueryBuilder();
        $r=$q->select('id','user_id')->from('library_lookup_jobs')->where($q->expr()->lte('expires_at',$q->createNamedParameter(time())))->orderBy('expires_at')->setMaxResults(100)->executeQuery();
        $due=$r->fetchAll(); $r->closeCursor();
        $processed = 0;
        foreach ($due as $candidate) { try { $this->transaction(function() use($candidate) {
            $job=$this->read($candidate['user_id'],$candidate['id'],true,true);
            if ((int)$job['expires_at']>time()) return;
            if ($this->archiveReceipts($job)) $this->save($job);
            else { $this->covers()->prune($job['user_id'],$job['id']); $this->db->executeStatement('DELETE FROM *PREFIX*library_lookup_jobs WHERE id=? AND user_id=?',[$job['id'],$job['user_id']]); }
        }); $processed++; } catch (\OutOfBoundsException) { /* Another worker already removed this expired run. */ } }
        return $processed;
    }
}
