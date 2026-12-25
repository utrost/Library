<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\{IDBConnection, IUserManager};
use OCP\Lock\ILockingProvider;
use OCP\Files\{NotFoundException, NotPermittedException};
use Psr\Log\LoggerInterface;

/** The preview and execution share immutable item IDs and per-file checkpoints. */
final class FilingJobs {
    public function __construct(private IDBConnection $db,private FilingTransfer $transfer,private ILockingProvider $locks,
        private IUserManager $users, private LoggerInterface $logger,private ScanChangeJournal $changes, private DuplicateIndexService $duplicates, private ?WorkerQueue $workQueue = null) {}

    private function rows(string $sql,array $args): array {
        $result=$this->db->executeQuery($sql,$args);
        try { return $result->fetchAll(); } finally { $result->closeCursor(); }
    }
    private function job(string $uid,string $id): array {
        $j=$this->rows('SELECT * FROM *PREFIX*library_filing_jobs WHERE user_id=? AND id=?',[$uid,$id])[0] ?? null;
        if (!$j) throw new \OutOfBoundsException();
        $j['dest']=json_decode($j['destination'],true,32,JSON_THROW_ON_ERROR);
        return $j;
    }
    private function status(string $id,string $status): void {
        $this->db->executeStatement('UPDATE *PREFIX*library_filing_jobs SET status=? WHERE id=?',[$status,$id]);
    }
    public function recent(string $uid): array {
        $jobs = $this->rows("SELECT id,status,created_at,destination FROM *PREFIX*library_filing_jobs WHERE user_id=?
            ORDER BY CASE WHEN status IN ('moving','paused') THEN 0 ELSE 1 END, created_at DESC,id DESC LIMIT 50", [$uid]);
        if (!$jobs) return [];
        $ids = array_column($jobs, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $grouped = [];
        foreach ($this->rows("SELECT job_id,status,COUNT(*) AS n FROM *PREFIX*library_filing_rows WHERE job_id IN ($marks) GROUP BY job_id,status", $ids) as $row) {
            $grouped[$row['job_id']][$row['status']] = (int)$row['n'];
        }
        foreach ($jobs as &$job) {
            $dest = json_decode($job['destination'], true, 32, JSON_THROW_ON_ERROR);
            $counts = $grouped[$job['id']] ?? [];
            $job['destination'] = $dest['path'];
            $job['counts'] = $counts;
            $job += $this->progress($job['status'], $dest, $counts);
        }
        return $jobs;
    }

    private function eligibleItems(string $uid, array $ids): array {
        $eligible = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $busy = $this->rows("SELECT DISTINCT r.item_id FROM *PREFIX*library_filing_rows r
                JOIN *PREFIX*library_filing_jobs j ON j.id=r.job_id
                WHERE j.user_id=? AND j.status='moving' AND r.status IN ('ready','active') AND r.item_id IN ($marks)", [$uid, ...$chunk]);
            $excluded = array_fill_keys(array_column($busy, 'item_id'), true);
            foreach ($chunk as $id) if (!isset($excluded[$id])) $eligible[] = $id;
        }
        return $eligible;
    }

    public function itemStatus(string $uid, array $ids): array {
        // Match the catalogue's maximum page size.
        if (count($ids) > 500) throw new \InvalidArgumentException();
        foreach ($ids as $id) if (!is_int($id) || $id < 1) throw new \InvalidArgumentException();
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $statuses = [];
        foreach ($this->rows("SELECT r.item_id,r.status AS row_status,j.id,j.status,j.destination
            FROM *PREFIX*library_filing_rows r JOIN *PREFIX*library_filing_jobs j ON j.id=r.job_id
            WHERE j.user_id=? AND r.item_id IN ($marks) AND j.status IN ('moving','paused','finished')
            AND r.status IN ('ready','active','attention','cleanup','moved')
            ORDER BY CASE WHEN j.status='moving' AND r.status IN ('ready','active') THEN 0 ELSE 1 END,
                j.created_at DESC,j.id DESC", [$uid, ...$ids]) as $row) {
            $item = (int)$row['item_id'];
            if (isset($statuses[$item])) continue;
            $state = match ($row['row_status']) {
                'moved' => 'moved',
                'cleanup' => 'cleanup',
                'ready' => $row['status'] === 'moving' ? 'queued' : 'attention',
                'active' => $row['status'] !== 'moving' ? 'attention' : $this->progress('moving', json_decode($row['destination'], true, 32, JSON_THROW_ON_ERROR), ['active'=>1])['state'],
                default => 'attention',
            };
            $statuses[$item] = ['item'=>$item, 'state'=>$state, 'job'=>$row['id']];
        }
        return array_values($statuses);
    }

    private function progress(string $status, array $dest, array $counts): array {
        $timing = array_intersect_key($dest, array_flip(['queuedAt','startedAt','finishedAt']));
        // A move approved before these timestamps were introduced can already be in progress.
        $started = isset($timing['startedAt']) || (!isset($timing['queuedAt']) && array_intersect_key($counts, array_flip(['active','moved','attention','cleanup'])));
        return ['state'=>$status === 'moving' && !$started ? 'queued' : $status, 'timing'=>(object)$timing];
    }

    private function markMove(string $id, string $status, array $dest): void {
        $this->db->executeStatement('UPDATE *PREFIX*library_filing_jobs SET status=?,destination=? WHERE id=?',
            [$status,json_encode($dest,JSON_THROW_ON_ERROR),$id]);
    }

    private function queueMove(string $id, array $dest): void {
        $dest['queuedAt'] = (int)floor(microtime(true) * 1000);
        unset($dest['startedAt'], $dest['finishedAt']);
        $this->markMove($id, 'moving', $dest);
    }
    public function preview(string $uid,callable $selection,int $rootId,string $path,string $name,string $authorLayout='', string $rename='',string $convention=''): array {
        if (!in_array($authorLayout, ['', 'name', 'initial'], true) || ($authorLayout !== '' && $name !== '')) {
            throw new \DomainException('Invalid author folder layout');
        }
        if (!in_array($rename, ['', 'destination', 'author-title-year'], true)) throw new \InvalidArgumentException();
        $dest=$this->transfer->destination($uid,$rootId,$path,$name);
        if ($convention!=='') {
            if ($convention==='0' || $convention!==$dest['ruleStamp']) throw new \DomainException('Shelf convention changed');
            $dest['directConvention']=true;
        }
        if ($dest['ruleStamp'] !== '0') {
            // Each book has its own rendered destination, including for callers using the older preview workflow.
            $dest['multiple'] = true;
        } else {
            if ($rename !== '') $dest['rename'] = $rename;
            if ($authorLayout !== '') $dest += ['multiple'=>true, 'authorLayout'=>$authorLayout];
        }
        return $this->create($uid,$selection(),$dest);
    }
    public function reviewedShelfPreview(string $uid, array $rows, string $rename = '', array $rules = []): array {
        if (!in_array($rename, ['', 'destination', 'author-title-year'], true)) throw new \InvalidArgumentException();
        if (!$rows || count($rows) > 50) throw new \InvalidArgumentException();
        $destinations = [];
        $entries = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $root = $row['target'] ?? null;
            if (!is_int($id) || !is_int($root) || isset($entries[$id]) || !is_int($row['decision'] ?? null)) throw new \InvalidArgumentException();
            $shelf = $this->rows('SELECT path FROM *PREFIX*library_roots WHERE user_id=? AND id=? AND enabled=TRUE', [$uid, $root])[0] ?? null;
            if (!$shelf) throw new \OutOfBoundsException();
            if (!isset($destinations[$root])) {
                try { $destinations[$root] = $this->transfer->destination($uid, $root, $shelf['path'], ''); }
                catch (\DomainException $error) { $destinations[$root] = ['path'=>$shelf['path'], 'error'=>$error->getMessage()]; }
                if ($rename !== '') $destinations[$root]['rename'] = $rename;
            }
            $entries[$id] = ['destination'=>$destinations[$root], 'decision'=>$row['decision']];
        }
        if (count($rules) > 500) throw new \InvalidArgumentException();
        foreach ($rules as $genre => $root) {
            if (!is_int($genre) || $genre < 1 || !is_int($root) || $root < 0
                || !$this->rows('SELECT id FROM *PREFIX*library_genres WHERE id=? AND user_id=?', [$genre,$uid])
                || ($root && !$this->rows('SELECT id FROM *PREFIX*library_roots WHERE id=? AND user_id=? AND enabled=TRUE', [$root,$uid]))) {
                throw new \InvalidArgumentException();
            }
        }
        return $this->create($uid, array_keys($entries), ['multiple'=>true, 'path'=>'', 'name'=>'', 'genreChanges'=>$rules], [], $entries);
    }

    public function authorChangePreview(string $uid, array $ids, array $previous, string $operation, bool $filenameOnly = false): array {
        $entries = [];
        if ($operation !== '') {
            $saved = (new DirectoryChangeBooks($this->db))->snapshot($uid, 'authors', $operation);
            foreach ($saved['links'] as $item => $links) {
                $entries[$item] = ['authorOperation'=>$operation, 'authorLinks'=>$links];
            }
            $ids = array_keys($entries);
            $previous = [$saved['source']['display_name'], $saved['source']['sort_name']];
        }
        $names = AuthorNames::normalize(array_values(array_unique($previous)));
        return $this->create($uid, $ids, ['multiple'=>true, 'path'=>'', 'name'=>'', 'previousAuthors'=>$names, 'filenameOnly'=>$filenameOnly], [], $entries);
    }

    public function seriesChangePreview(string $uid, string $operation): array {
        $revisions = (new DirectoryChangeBooks($this->db))->revisions($uid, 'series', $operation);
        $entries = [];
        foreach ($revisions as $item => $revision) $entries[$item] = ['seriesOperation'=>$operation, 'seriesRevision'=>$revision];
        return $this->create($uid, array_keys($entries), ['multiple'=>true, 'path'=>'', 'name'=>'', 'previousAuthors'=>[]], [], $entries);
    }

    public static function linkedId(string $run, int $item): string {
        return substr(hash('sha256','filing:'.$run.':'.$item),0,32);
    }

    public function queueInline(string $uid, int $item, array $previous, bool $filenameOnly, string $mode, string $approval, ?string $syncRun=null, ?array $shelfPolicy=null, bool $immediate=false): array {
        if (!in_array($mode, ['current-shelf','author-title-year','convention'], true) || !preg_match('/^[a-f0-9]{64}$/D', $approval)) throw new \InvalidArgumentException();
        $job = $this->create($uid, [$item], ['multiple'=>true, 'path'=>'', 'name'=>'', 'previousAuthors'=>$previous,
            'filenameOnly'=>$filenameOnly,'inlineRename'=>$mode,'approvedPath'=>$approval,'syncRun'=>$syncRun,'shelfPolicy'=>$shelfPolicy, 'immediate'=>$immediate]);
        if ($immediate) {
            $id = $job['id'];
            try {
                $this->locked($id, function () use ($uid, $item, $id, $syncRun) {
                    $job = $this->job($uid, $id);
                    if ($job['status'] === 'preparing') {
                        $this->step($uid, $job);
                        $job = $this->job($uid, $id);
                    }
                    if ($job['status'] !== 'moving') return;
                    if ($syncRun !== null) \OCP\Server::get(FileSyncRuns::class)->advanceForFiling($uid, $syncRun, $item);
                    $this->step($uid, $job);
                });
            } catch (\OCP\Lock\LockedException|\UnderflowException) {
                // A worker can already own the file or its pending metadata write.
            }
            return $this->show($uid, $id);
        }
        $job = $this->control($uid, $job['id'], 'advance', 0, 1);
        if (($job['rows'][0]['status'] ?? '') === 'ready') $job = $this->control($uid, $job['id'], 'confirm', 0, 1);
        return $job;
    }

    private function checkDecision(string $uid, int $item, array $payload): void {
        if (isset($payload['authorOperation'])) {
            $links = $this->rows('SELECT l.* FROM *PREFIX*library_item_authors l JOIN *PREFIX*library_author_operations o ON o.user_id=l.user_id WHERE l.user_id=? AND l.item_id=? AND o.id=? AND o.undone=0 ORDER BY l.position',
                [$uid, $item, $payload['authorOperation']]);
            if (!$links || $links !== $payload['authorLinks']) throw new \DomainException('assignment_changed');
        }
        if (isset($payload['seriesOperation'])) {
            $current = $this->db->executeQuery('SELECT l.revision FROM *PREFIX*library_item_series l JOIN *PREFIX*library_series_operations o ON o.user_id=l.user_id WHERE l.user_id=? AND l.item_id=? AND l.slot=0 AND o.id=? AND o.undone=0',
                [$uid, $item, $payload['seriesOperation']])->fetchOne();
            if ($current === false || (int)$current !== $payload['seriesRevision']) throw new \DomainException('assignment_changed');
        }
        if (!isset($payload['decision'])) return;
        $state = $this->rows('SELECT id,state,revision FROM *PREFIX*library_inbox_state WHERE user_id=? AND item_id=?', [$uid,$item])[0] ?? [];
        $current = \OCP\Server::get(ItemService::class)->findItem($uid, $item);
        if (!$current || ($state['state'] ?? '') !== 'done' || (int)$state['id'] !== $payload['decision']
            || $state['revision'] !== CurationInboxService::revision($current)) throw new \DomainException('Review decision changed');
    }

    public function create(string $uid,array $ids,array $dest,array $initial=[],array $entries=[]): array {
        if (!$ids) throw new \DomainException('No books selected');
        foreach ($ids as $id) if (!is_int($id) || $id<1) throw new \InvalidArgumentException();
        $ids = isset($dest['previousAuthors']) ? array_unique($ids) : $this->eligibleItems($uid, array_unique($ids));
        if (!$ids) throw new \DomainException('Another move is in progress');
        $job=isset($dest['shelfPolicy']) ? substr($dest['shelfPolicy']['request'],0,32)
            : (empty($dest['syncRun']) ? bin2hex(random_bytes(16)) : self::linkedId($dest['syncRun'],$ids[0]));
        if ((isset($dest['shelfPolicy']) || !empty($dest['syncRun'])) && $this->rows('SELECT id FROM *PREFIX*library_filing_jobs WHERE user_id=? AND id=?',[$uid,$job])) return $this->show($uid,$job);
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('INSERT INTO *PREFIX*library_filing_jobs (id,user_id,status,created_at,destination) VALUES (?,?,?,?,?)',
                [$job,$uid,'preparing',time(),json_encode($dest,JSON_THROW_ON_ERROR)]);
            foreach (array_chunk($ids,100) as $chunk) {
                $values=[];
                foreach ($chunk as $id) {
                    array_push($values,$job,$id,'waiting',json_encode($entries[$id] ?? $initial,JSON_THROW_ON_ERROR));
                }
                $this->db->executeStatement('INSERT INTO *PREFIX*library_filing_rows (job_id,item_id,status,payload) VALUES '.implode(',',array_fill(0,count($chunk),'(?,?,?,?)')),$values);
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        $this->workQueue?->wake('FilingJob');
        return $this->show($uid,$job);
    }
    public function show(string $uid,string $id,int $page=1): array {
        $j=$this->job($uid,$id); $page=max(1,$page);
        $counts=[];
        foreach ($this->rows('SELECT status,COUNT(*) AS n FROM *PREFIX*library_filing_rows WHERE job_id=? GROUP BY status',[$id]) as $r) $counts[$r['status']]=(int)$r['n'];
        $rows=[];
        foreach ($this->rows('SELECT item_id,status,payload FROM *PREFIX*library_filing_rows WHERE job_id=? ORDER BY item_id LIMIT 40 OFFSET '.(40*($page-1)),[$id]) as $r) {
            $p=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);
            $rows[]=['id'=>(int)$r['item_id'],'status'=>$r['status'],'source'=>$p['source']??null,'title'=>$p['title']??null,
                'canPreviewStandardName'=>$this->canPreviewStandardName($j, $r['status'], $p),
                'target'=>$p['target']??null,'numbered'=>isset($p['conventionTarget']),'renameSkipped'=>$p['renameSkipped']??null,'destination'=>$p['destination']['path'] ?? null,
                'newFolder'=>($p['destination']['name'] ?? '') !== '' && ($p['destination']['id'] ?? null) === null,'gains'=>$p['gains']??[],'losses'=>$p['losses']??[],
                'atDestination'=>isset($p['parts']['book']['dest']),'linked'=>!empty($p['linked']),
                'staging'=>array_merge($p['parts']['book']['unverified']??[],$p['parts']['opf']['unverified']??[]),'opf'=>$p['parts']['opf']['source']['path']??null,'crossMount'=>$p['crossMount']??false,'error'=>$p['error']??null];
        }
        return ['id'=>$id,'status'=>$j['status'],'hasGenreChanges'=>!empty($j['dest']['genreChanges']),'counts'=>$counts,'rows'=>$rows,'page'=>$page,'pages'=>(int)ceil(array_sum($counts)/40),
            'destination'=>$j['dest']['path'],'newFolder'=>$j['dest']['name']!=='','error'=>$j['dest']['error']??null]
            + $this->progress($j['status'], $j['dest'], $counts);
    }
    private function canPreviewStandardName(array $job, string $status, array $row): bool {
        return $job['status'] === 'review' && $status === 'blocked' && isset($job['dest']['previousAuthors'])
            && !isset($job['dest']['approvedPath']) && (($row['renameSkipped'] ?? '') === 'pattern' || isset($row['reviewRename']));
    }

    /** Rebuild one preview under the existing job lock. Saving the catalogue or moving files is a separate action. */
    private function previewStandardName(string $uid, array $job, int $item): void {
        $id = $job['id'];
        $row = $this->rows('SELECT status,payload FROM *PREFIX*library_filing_rows WHERE job_id=? AND item_id=?', [$id,$item])[0] ?? null;
        if (!$row || !$this->canPreviewStandardName($job, $row['status'], json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR))) {
            throw new \DomainException('Action unavailable');
        }
        $this->db->beginTransaction();
        try {
            $this->saveRow($id, $item, 'waiting', ['reviewRename'=>'author-title-year']);
            $job['status'] = 'preparing';
            $this->step($uid, $job);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function saveRow(string $job,int $item,string $status,array $p): void {
        $this->db->executeStatement('UPDATE *PREFIX*library_filing_rows SET status=?,payload=? WHERE job_id=? AND item_id=?',
            [$status,json_encode($p,JSON_THROW_ON_ERROR),$job,$item]);
    }
    private function locked(string $id,callable $fn): mixed {
        $key='library-filing:'.$id;
        $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE);
        try { return $fn(); } finally { $this->locks->releaseLock($key,ILockingProvider::LOCK_EXCLUSIVE); }
    }
    public function control(string $uid,string $id,string $action,int $item,int $page,bool $rememberRules=false): array {
        return $this->locked($id,function() use($uid,$id,$action,$item,$page,$rememberRules) {
            $j=$this->job($uid,$id);
            if ($action==='advance') {
                // A browser may accelerate preview. File I/O belongs to the background worker.
                if ($j['status']==='preparing') $this->step($uid,$j);
            }
            elseif ($action==='previewStandardName') $this->previewStandardName($uid, $j, $item);
            elseif ($action==='confirm' && $j['status']==='review') {
                $this->approve($uid, $id, $j['dest'], false, $rememberRules);
            } elseif ($action==='exclude' && $j['status']==='review') {
                $this->db->executeStatement("UPDATE *PREFIX*library_filing_rows SET status='excluded' WHERE job_id=? AND item_id=? AND status='ready'",[$id,$item]);
            } elseif ($action==='cancel' && in_array($j['status'],['review','preparing','moving','paused'],true)) {
                $this->db->executeStatement("UPDATE *PREFIX*library_filing_rows SET status='excluded' WHERE job_id=? AND status IN ('waiting','ready')",[$id]);
                $this->db->executeStatement("UPDATE *PREFIX*library_filing_rows SET status='attention' WHERE job_id=? AND status='active'",[$id]);
                $dest = $j['dest'];
                if (isset($dest['queuedAt'])) $dest['finishedAt'] = (int)floor(microtime(true) * 1000);
                $this->markMove($id, 'finished', $dest);
            } elseif ($action==='retry' && in_array($j['status'],['finished','paused'],true)) {
                $this->approve($uid, $id, $j['dest'], true);
            } elseif ($action==='undo' && $j['status']==='finished') {
                $row=$this->rows("SELECT payload FROM *PREFIX*library_filing_rows WHERE job_id=? AND item_id=? AND status='moved'",[$id,$item])[0]??null;
                if (!$row) throw new \DomainException('Undo unavailable');
                $p=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                $dest=$this->transfer->destination($uid,$p['srcRoot'],$p['srcParent'],'');
                if ($dest['id']!==$p['srcParentId']) throw new \DomainException('Original folder changed');
                return $this->create($uid,[$item],$dest,['undoParts'=>$p['parts']]);
            } else throw new \DomainException('Action unavailable');
            return $this->show($uid,$id,$page);
        });
    }
    private function approveInline(string $uid, string $id, array $dest): void {
        $row = $this->rows("SELECT item_id,payload FROM *PREFIX*library_filing_rows WHERE job_id=? AND status='ready'", [$id])[0] ?? null;
        if ($row) {
            try {
                $this->approve($uid, $id, $dest, false);
                return;
            } catch (\DomainException $error) {
                // Another move may have claimed this book since preview.
                $payload = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
                $payload['error'] = $error->getMessage();
                $this->saveRow($id, (int)$row['item_id'], 'blocked', $payload);
            }
        }
        $this->status($id, 'finished');
    }

    private function approve(string $uid, string $id, array $dest, bool $retry, bool $rememberRules=false): void {
        // Approvals for different batches must agree on which one owns the book.
        $key = 'library-filing-approve:' . $uid;
        $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $filter = $retry ? "'ready','attention','cleanup'" : "'ready'";
            $rows = $this->rows("SELECT item_id,status,payload FROM *PREFIX*library_filing_rows WHERE job_id=? AND status IN ($filter)", [$id]);
            if (!$rows) throw new \DomainException('No eligible books');
            $eligible = array_fill_keys($this->eligibleItems($uid, array_map('intval', array_column($rows, 'item_id'))), true);
            if (!$eligible) throw new \DomainException('Another move is in progress');
            $this->db->beginTransaction();
            try {
                foreach ($rows as $row) {
                    $item = (int)$row['item_id'];
                    if (isset($eligible[$item]) && (!$retry || $row['status'] === 'ready')) continue;
                    $payload = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
                    if (isset($eligible[$item])) $this->saveRow($id, $item, 'active', $payload);
                    elseif ($row['status'] === 'ready') {
                        $payload['error'] = 'Another move is in progress';
                        $this->saveRow($id, $item, 'blocked', $payload);
                    }
                }
                $this->queueMove($id, $dest);
                if ($rememberRules && !empty($dest['genreChanges'])) {
                    $config = \OCP\Server::get(\OCP\IConfig::class);
                    $saved = json_decode($config->getUserValue($uid,'library','filing_genre_rules','{}'), true) ?: [];
                    foreach ($dest['genreChanges'] as $genre => $root) {
                        if ($root) $saved[$genre] = $root;
                        else unset($saved[$genre]);
                    }
                    $config->setUserValue($uid,'library','filing_genre_rules',json_encode($saved,JSON_THROW_ON_ERROR));
                }
                $this->db->commit();
            } catch (\Throwable $error) {
                $this->db->rollBack();
                throw $error;
            }
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
        $this->workQueue?->wake('FilingJob');
    }

    public function background(): int {
        $processed = 0;
        // Drain more than one batch per cron tick while giving other jobs a turn.
        // A single large file may outlast the time budget and still finishes its checkpoint.
        $deadline = hrtime(true) + 20_000_000_000;
        $cursor = '';
        $progress = false;
        while (hrtime(true) < $deadline) {
            $jobs = $this->rows("SELECT id,user_id FROM *PREFIX*library_filing_jobs WHERE status IN ('preparing','moving') AND id>? ORDER BY id LIMIT 10", [$cursor]);
            if (!$jobs) {
                if (!$progress) return $processed;
                $cursor = '';
                $progress = false;
                continue;
            }
            foreach ($jobs as $job) {
                $cursor = $job['id'];
                $uid = $job['user_id'];
                if (!$this->users->get($uid)?->isEnabled()) continue;
                try {
                    $this->locked($cursor, fn() => $this->step($uid, $this->job($uid, $cursor)));
                    $progress = true;
                    $processed++;
                } catch (\OCP\Lock\LockedException|\UnderflowException) {
                    // Waiting for metadata sync or another worker or preview request is handling this job.
                } catch (\Throwable $error) {
                    $this->logger->error('Filing worker failed', ['exception'=>$error, 'app'=>'library']);
                }
                if (hrtime(true) >= $deadline) return $processed;
            }
        }
        return $processed;
    }
    private function reason(\Throwable $e): string {
        if ($e instanceof \DomainException) return $e->getMessage();
        if ($e instanceof NotFoundException || $e instanceof \OutOfBoundsException) return 'File or shelf unavailable';
        if ($e instanceof NotPermittedException) return 'Permission denied';
        $this->logger->warning('Filing operation requires review',['exception'=>$e,'app'=>'library']);
        return 'Storage or catalogue operation failed';
    }
    private function step(string $uid,array $j): void {
        $id=$j['id']; $dest=$j['dest'];
        if ($j['status']==='preparing') {
            $rows=$this->rows("SELECT item_id,payload FROM *PREFIX*library_filing_rows WHERE job_id=? AND status='waiting' ORDER BY item_id LIMIT 25",[$id]);
            $eligible = array_fill_keys($this->eligibleItems($uid, array_map('intval', array_column($rows, 'item_id'))), true);
            foreach ($rows as $row) {
                $item=(int)$row['item_id']; $p=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                try {
                    if (!isset($eligible[$item])) throw new \DomainException('Another move is in progress');
                    if (isset($p['destination']['error'])) throw new \DomainException($p['destination']['error']);
                    $this->checkDecision($uid,$item,$p);
                    $base = isset($dest['previousAuthors'])
                        ? $this->transfer->currentAuthorDestination($uid, $item, $dest['previousAuthors'], $p, $dest['filenameOnly'] ?? false)
                        : ($p['destination'] ?? $dest);
                    $rename = $p['reviewRename'] ?? $dest['inlineRename'] ?? null;
                    if ($rename !== null) {
                        $base['rename'] = $p['inlineRename'] = $rename;
                        $p['numberCollisions'] = isset($dest['approvedPath']) && empty($dest['shelfPolicy']) && empty($p['undoParts']);
                    }
                    $plan=isset($base['authorLayout'])
                        ? $this->transfer->planByAuthor($uid,$item,$base,$p)
                        : $this->transfer->plan($uid,$item,$base,$p);
                    $p=array_merge($p,$plan);
                    if (!empty($dest['directConvention']) && (!empty($p['gains']) || !empty($p['losses']))) throw new \DomainException('Move would change shelf access');
                    if (isset($dest['approvedPath']) && FilingTransfer::inlineApproval($p) !== $dest['approvedPath']) {
                        // A fast sync worker can finish between catalogue commit and filing preparation.
                        $verified = !empty($dest['syncRun']) ? \OCP\Server::get(FileSyncRuns::class)->filingBaseline($uid,$dest['syncRun'],$item) : [];
                        $original=$p;
                        foreach ($original['parts'] as &$part) {
                            $source=&$part['source']; $revision=$verified[$source['id']] ?? null;
                            if ($revision && $source['etag']===$revision['etag'] && $source['size']===$revision['size']) {
                                $source['etag']=$revision['originalEtag']; $source['size']=$revision['originalSize'];
                            }
                            unset($source);
                        }
                        unset($part);
                        if (FilingTransfer::inlineApproval($original)!==$dest['approvedPath']) throw new \DomainException('Destination changed');
                        $p['syncVerified']=true;
                    }
                    if (isset($p['undoParts'])) {
                        foreach ($p['undoParts'] as $kind=>$original) {
                            if (($p['parts'][$kind]['source']??null)!==$original['dest']) throw new \DomainException('Moved file changed');
                        }
                        if (array_keys($p['parts'])!==array_keys($p['undoParts'])) throw new \DomainException('Sidecars changed');
                    }
                    $key=hash('sha256',mb_strtolower($p['target']));
                    $this->db->executeStatement('UPDATE *PREFIX*library_filing_rows SET target_key=?,stem_key=?,has_opf=? WHERE job_id=? AND item_id=?',
                        [$key,hash('sha256',mb_strtolower(dirname($p['target']).'/'.pathinfo($p['target'],PATHINFO_FILENAME))),isset($p['parts']['opf'])?1:0,$id,$item]);
                    $this->saveRow($id,$item,'ready',$p);
                } catch (\Throwable $e) {
                    $p['error']=$this->reason($e);
                    $this->saveRow($id,$item,$p['error']==='Already here'?'already':'blocked',$p);
                }
            }
            if (count($rows)<25) {
                foreach ($this->rows("SELECT target_key FROM *PREFIX*library_filing_rows WHERE job_id=? AND status IN ('ready','collision') GROUP BY target_key HAVING COUNT(*)>1",[$id]) as $r)
                    $this->db->executeStatement("UPDATE *PREFIX*library_filing_rows SET status='collision' WHERE job_id=? AND status='ready' AND target_key=?",[$id,$r['target_key']]);
                foreach ($this->rows("SELECT stem_key FROM *PREFIX*library_filing_rows WHERE job_id=? AND status IN ('ready','collision') GROUP BY stem_key HAVING COUNT(*)>1 AND MAX(has_opf)>0",[$id]) as $r) {
                    $this->db->executeStatement("UPDATE *PREFIX*library_filing_rows SET status='collision' WHERE job_id=? AND status='ready' AND stem_key=?",[$id,$r['stem_key']]);
                }
                if (!empty($dest['directConvention'])) $this->queueMove($id,$dest);
                elseif (!empty($dest['immediate'])) $this->approveInline($uid, $id, $dest);
                else $this->status($id,'review');
            }
            return;
        }
        if ($j['status']!=='moving') return;
        if (!isset($dest['startedAt'])) {
            $dest['startedAt'] = (int)floor(microtime(true) * 1000);
            $this->markMove($id, 'moving', $dest);
        }
        if (empty($dest['multiple'])) {
            try {
                $folder=$this->transfer->openDestination($uid,$dest,true);
                if ($dest['id']===null || isset($dest['error'])) {
                    $dest['id']=$folder->getId(); unset($dest['error']);
                    $this->db->executeStatement('UPDATE *PREFIX*library_filing_jobs SET destination=? WHERE id=?',[json_encode($dest,JSON_THROW_ON_ERROR),$id]);
                }
            } catch (\Throwable $e) {
                $dest['error']=$this->reason($e);
                $this->db->executeStatement("UPDATE *PREFIX*library_filing_jobs SET destination=?,status='paused' WHERE id=?",[json_encode($dest,JSON_THROW_ON_ERROR),$id]);
                return;
            }
        }
        $rows=$this->rows("SELECT item_id,payload FROM *PREFIX*library_filing_rows WHERE job_id=? AND status IN ('ready','active') ORDER BY item_id LIMIT 5",[$id]);
        foreach ($rows as $row) {
            $item=(int)$row['item_id']; $p=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            unset($p['error']);
            $shelfLock=null; $ruleLock=false;
            try {
                if (isset($dest['shelfPolicy'])) {
                    $key=hash('sha256','library-managed/shelf/'.$dest['shelfPolicy']['root']);
                    $this->locks->acquireLock($key,ILockingProvider::LOCK_SHARED);
                    $shelfLock=$key;
                }
                $this->locks->acquireLock(FilingConventions::LOCK,ILockingProvider::LOCK_SHARED);
                $ruleLock=true;
                $rowDest = $p['destination'] ?? $dest;
                if (isset($p['conventionBase']) && $rowDest['id']===null && isset($dest['createdFolders'][$rowDest['path']])) {
                    $rowDest['id']=$dest['createdFolders'][$rowDest['path']];
                    $p['destination']=$rowDest;
                }
                if (empty($p['started'])) {
                    if (isset($dest['shelfPolicy'])) {
                        $guard=$dest['shelfPolicy'];
                        $policy=ManagedShelfEvents::policy($this->db,$uid,$item,true);
                        $live=\OCP\Server::get(ItemService::class)->findItem($uid,$item);
                        if (!$policy || (int)$policy['id']!==$guard['root'] || (int)$policy['sync_epoch']!==$guard['epoch']
                            || (isset($guard['filingGeneration']) && (int)$policy['filing_generation']!==$guard['filingGeneration'])
                            || $guard['revision']!==($live['metadataRevision'] ?? null) || !empty($p['gains']) || !empty($p['losses'])) throw new \DomainException('Shelf policy or access changed');
                    }
                    if (!empty($dest['syncRun']) && empty($p['syncVerified'])) {
                        $verified = \OCP\Server::get(FileSyncRuns::class)->filingBaseline($uid,$dest['syncRun'],$item);
                        if ($verified === null) throw new \UnderflowException('waiting_for_sync');
                        foreach ($p['parts'] as &$part) {
                            $source=&$part['source'];
                            $revision=$verified[$source['id']] ?? null;
                            if ($revision !== null) {
                                // Accept the exact source either before or after this operation's verified write.
                                $alreadyWritten = $source['etag']===$revision['etag'] && $source['size']===$revision['size'];
                                if (!$alreadyWritten && ($source['etag']!==$revision['originalEtag'] || $source['size']!==$revision['originalSize'])) throw new \DomainException('File changed');
                                $source['etag']=$revision['etag'];
                                $source['size']=$revision['size'];
                            }
                            unset($source);
                        }
                        unset($part);
                        $p['syncVerified']=true;
                    }
                    $this->checkDecision($uid,$item,$p);
                    if (empty($p['undoParts'])) $this->transfer->checkConvention($uid,$item,$p,$rowDest);
                    if (isset($dest['previousAuthors']) && !isset($p['conventionBase'])) $this->transfer->checkCurrentAuthorDestination($uid, $item, $p);
                    $layout = $p['refileLayout'] ?? $dest['authorLayout'] ?? null;
                    if ($layout !== null) $this->transfer->checkAuthorRoute($uid,$item,$layout,$p['authorRoute']);
                }
                $this->reserve($uid,$id,$item,$p,$rowDest);
                if (isset($p['conventionBase']) && $rowDest['id']===null) {
                    if (isset($rowDest['components'])) {
                        $rowDest['id']=$this->transfer->openDestination($uid,$rowDest,true)->getId();
                    } else {
                        $rowDest=$this->openJobFolder($uid,$id,$dest,$rowDest);
                    }
                    $p['destination']=$rowDest;
                    $this->transfer->checkConvention($uid,$item,$p,$rowDest);
                }
                if ((isset($dest['authorLayout']) || isset($p['refileLayout'])) && $rowDest['id'] === null) {
                    $rowDest = $this->openJobFolder($uid, $id, $dest, $rowDest);
                    $p['destination'] = $rowDest;
                }
                $save=fn(array $plan)=>$this->saveRow($id,$item,'active',$plan);
                $save($p);
                $this->transfer->execute($uid,$item,$rowDest,$p,$save);
                $this->duplicates->changed($uid,$item);
                $this->db->beginTransaction();
                try {
                    $this->saveRow($id,$item,'moved',$p);
                    $this->release($id,$item);
                    foreach ([$p['source'],$p['target']] as $path) $this->changes->recordNodePath('/'.$uid.'/files'.$path);
                    $this->db->commit();
                } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
            } catch (\UnderflowException $e) { throw $e; }
            catch (\Throwable $e) {
                $p['error']=$this->reason($e);
                if (empty($p['started'])) $this->release($id,$item);
                $this->saveRow($id,$item,empty($p['linked'])?'attention':'cleanup',$p);
            } finally {
                if ($ruleLock) $this->locks->releaseLock(FilingConventions::LOCK,ILockingProvider::LOCK_SHARED);
                if ($shelfLock!==null) $this->locks->releaseLock($shelfLock,ILockingProvider::LOCK_SHARED);
            }
        }
        if (count($rows)<5) {
            $dest['finishedAt'] = (int)floor(microtime(true) * 1000);
            $this->markMove($id, 'finished', $dest);
        }
    }
    private function openJobFolder(string $uid, string $job, array &$dest, array $route): array {
        $path = $route['path'];
        if (isset($dest['createdFolders'][$path])) {
            $route['id'] = $dest['createdFolders'][$path];
            $this->transfer->openDestination($uid, $route, false);
            return $route;
        }
        $route['id'] = $this->transfer->openDestination($uid, $route, true)->getId();
        // Persist the exact folder identity before any file is moved into it.
        $updated = $dest;
        $updated['createdFolders'][$path] = $route['id'];
        $this->db->executeStatement('UPDATE *PREFIX*library_filing_jobs SET destination=? WHERE id=?', [json_encode($updated, JSON_THROW_ON_ERROR), $job]);
        $dest = $updated;
        return $route;
    }

    private function release(string $id,int $item): void {
        $this->db->executeStatement('DELETE FROM *PREFIX*library_filing_paths WHERE job_id=? AND item_id=?',[$id,$item]);
    }
    private function reserve(string $uid,string $job,int $item,array $p,array $dest): void {
        $this->db->beginTransaction();
        try {
            $roots=array_unique([$p['srcRoot'],$dest['root']]); sort($roots);
            foreach ($roots as $root) RootLifetimeGuard::lock($this->db,$uid,$root);
            foreach ($p['parts'] as $part) foreach ([$part['source']['path'],rtrim($dest['path'],'/').'/'.$part['name']] as $path) {
                $key=hash('sha256',$path);
                $held=$this->rows('SELECT job_id,item_id FROM *PREFIX*library_filing_paths WHERE user_id=? AND path_hash=?',[$uid,$key]);
                if ($held) {
                    if ($held[0]['job_id']!==$job || (int)$held[0]['item_id']!==$item) throw new \DomainException('Another move is in progress');
                } else $this->db->executeStatement('INSERT INTO *PREFIX*library_filing_paths (user_id,path_hash,job_id,item_id,library_file_id) VALUES (?,?,?,?,?)',
                    [$uid,$key,$job,$item,$p['fileRow']]);
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }
}
