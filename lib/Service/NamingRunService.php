<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\{IDBConnection, IUserManager};
use OCA\Library\WriteBack\EpubMetadataWriter;

/** Frozen catalogue selections and their private, grouped undo journals. */
final class NamingRunService {
    private const RUN = '*PREFIX*library_naming_runs';
    private const ROW = '*PREFIX*library_naming_rows';
    private const EVENTS = '*PREFIX*library_naming_events';
    private const PAGE = 25;

    public function __construct(private IDBConnection $db, private ItemService $items,
        private InferenceBatchService $batches, private FileTagService $tags, private IUserManager $users, private ?WorkerQueue $workQueue = null) {}

    private function query(string $sql, array $params = []): array {
        return $this->db->executeQuery($sql, $params)->fetchAllAssociative();
    }

    private function transaction(callable $fn): mixed {
        $this->db->beginTransaction();
        try { $result = $fn(); $this->db->commit(); return $result; }
        catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    private function run(string $uid, string $id, bool $lock = false): array {
        if ($lock) $this->db->executeStatement('UPDATE '.self::RUN.' SET enabled=enabled WHERE user_id=? AND id=?', [$uid,$id]);
        $row = $this->query('SELECT * FROM '.self::RUN.' WHERE user_id=? AND id=?', [$uid,$id])[0] ?? throw new \OutOfBoundsException();
        $row['spec'] = json_decode($row['spec'], true, 64, JSON_THROW_ON_ERROR);
        return $row;
    }

    private function selectionRows(string $uid, array $spec, ?array $ids): iterable {
        $filters = $spec['filters'];
        if (!empty($filters['tag'])) {
            $owner = $this->users->get($uid);
            if (!$owner) return [];
            $filters['taggedFileIds'] = $this->tags->fileIdsForExactVisibleTag($filters['tag'], $owner);
        }
        return $this->items->namingRows($uid, $filters, $spec['filename'], $ids);
    }

    private function matches(string $uid, array $spec, ?array $ids): array {
        $matches = [];
        foreach ($this->selectionRows($uid,$spec,$ids) as $row) {
            if (!empty($spec['group'])) {
                $pattern = MagazineRuleDiscovery::pattern($row['cached_path'],$row['naming_root']);
                if ($pattern['key'] !== $spec['group'] || !in_array($pattern['kind'],['rule','number_year'],true)
                    || !in_array($spec['convention'],$pattern['choices'],true)) continue;
            }
            $matches[(int)$row['id']] = true;
        }
        return array_keys($matches);
    }

    private function selection(array $filters, array $input): array {
        unset($filters['view'], $filters['sort']);
        $filters = array_filter($filters, static fn($v)=>$v !== '' && $v !== [] && $v !== null);
        $spec = MagazineNamingRule::definition($input);
        $ids = $input['ids'] ?? null;
        if ($ids !== null && (!is_array($ids) || !$ids || !array_is_list($ids)
            || array_filter($ids, static fn($id)=>!is_int($id) || $id < 1))) throw new \InvalidArgumentException('Invalid checked selection');
        if (!$filters && $ids === null && $spec['filename'] === '') throw new \InvalidArgumentException('Choose a filter, filename or checked books first');
        $spec += ['filters'=>$filters, 'checked'=>$ids !== null];
        return [$spec,$ids === null ? null : array_values(array_unique($ids))];
    }

    /** Return the owner's edited publications, including legacy rows without a field list. */
    public function editedSelection(string $uid, array $filters, mixed $ids,bool $includeKnown=false): iterable {
        if (!empty($filters['share']) || !empty($filters['sharedFolder'])) throw new \InvalidArgumentException('owned_books_only');
        $filters = $ids === null ? ['manuallyEdited' => '1'] + $filters : [];
        [$spec, $checked] = $this->selection($filters, ['ids' => $ids]);
        $batch = [];
        foreach ($this->selectionRows($uid, $spec, $checked) as $row) {
            $id = (int)$row['id'];
            $fields = json_decode($row['protected_fields_json'] ?? 'null', true);
            if (!in_array($row['user_edited'], [true, 1, '1', 't', 'true'], true)) yield $id => [];
            elseif ($includeKnown && is_array($fields['knownEdits'] ?? null)) yield $id=>['knownEdits'=>$fields['knownEdits']];
            elseif (!is_array($fields) || !array_is_list($fields)) yield $id => null;
            elseif (!in_array('classifications', $fields, true)) yield $id => $fields;
            else {
                $batch[$id] = [$fields, EpubMetadataWriter::classificationValues(ItemMetadata::decodeJsonList($row['classifications_json'] ?? null))];
                if (count($batch) === 200) {
                    yield from $this->editedClassificationFields($uid, $batch);
                    $batch = [];
                }
            }
        }
        if ($batch) yield from $this->editedClassificationFields($uid, $batch);
    }

    /** Capture the catalogue revision used to select each book's fields, in bounded pages. */
    public function editedSnapshots(string $uid, array $filters, mixed $ids): iterable {
        $page = [];
        foreach ($this->editedSelection($uid,$filters,$ids,true) as $item => $fields) {
            $page[$item] = $fields;
            if (count($page) === ItemService::CURATION_ITEMS_LIMIT) {
                yield from $this->snapshotPage($uid,$page);
                $page = [];
            }
        }
        if ($page) yield from $this->snapshotPage($uid,$page);
    }

    private function snapshotPage(string $uid, array $page): iterable {
        $items = $this->items->curationItems($uid,array_keys($page));
        foreach ($page as $id => $fields) {
            if (!isset($items[$id])) throw new \DomainException('selection_changed');
            $known=$fields['knownEdits'] ?? [];
            if ($known) $fields=null;
            if ($fields !== null) {
                $fields=array_values(array_unique(array_map(static fn(string $field): string=>$field==='creators' ? 'authors' : $field,
                    array_filter($fields,'is_string'))));
            }
            yield $id => ['fields'=>$fields,'knownEdits'=>array_values(array_unique(array_map(static fn($field)=>$field==='creators' ? 'authors' : $field,array_filter($known,'is_string')))),
                'operation'=>\OCA\Library\WriteBack\FileWriteOperation::UpdateRar->value,'embeddedOnly'=>true,
                'snapshotRevision'=>$items[$id]['metadataRevision']];
        }
    }

    /** The protection flag covers the whole list. Only select schemes with a recorded edit to their current value. */
    private function editedClassificationFields(string $uid, array $batch): iterable {
        $params = array_keys($batch);
        $placeholders = implode(',', array_fill(0, count($params), '?'));
        $events = $this->db->executeQuery("SELECT item_id,kind,payload FROM *PREFIX*library_change_history
            WHERE user_id=? AND item_id IN ($placeholders) AND kind IN ('manual','provider','sync_state') AND undone=FALSE ORDER BY id DESC", [$uid, ...$params]);
        $latest = [];
        try {
            while ($row = $events->fetchAssociative()) {
                $event = json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR);
                if ($row['kind']==='sync_state') {
                    foreach ($event['classification'] ?? [] as $scheme=>$codes) $latest[(int)$row['item_id']][$scheme] ??= $codes;
                    continue;
                }
                if (!is_array($event['before']['classifications'] ?? null) || !is_array($event['after']['classifications'] ?? null)) continue;
                $id = (int)$row['item_id'];
                $latest[$id] ??= [];
                $before = EpubMetadataWriter::classificationValues($event['before']['classifications']);
                $after = EpubMetadataWriter::classificationValues($event['after']['classifications']);
                foreach ($after as $scheme => $codes) {
                    if ($codes !== $before[$scheme]) $latest[$id][$scheme] ??= $codes;
                }
            }
        } finally { $events->closeCursor(); }
        foreach ($batch as $id => [$fields, $current]) {
            $recorded = $latest[$id] ?? null;
            if ($recorded === null || array_filter($recorded, static fn(array $codes, string $scheme): bool => $codes !== $current[$scheme], ARRAY_FILTER_USE_BOTH)) {
                yield $id => null;
                continue;
            }
            yield $id => [...array_diff($fields, ['classifications']), ...array_keys($latest[$id])];
        }
    }

    /** Returns the current selection or the exact applied fields from an owned naming run. */
    public function syncSelection(string $uid,array $filters,mixed $ids,string $naming): iterable {
        if ($naming === '') {
            [$spec,$checked]=$this->selection($filters,['ids'=>$ids]);
            foreach ($this->selectionRows($uid,$spec,$checked) as $row) yield (int)$row['id']=>null;
            return;
        }
        $run=$this->run($uid,$naming,true);
        if ($run['status']!=='applied') throw new \DomainException('naming_run_incomplete');
        $rows=$this->db->executeQuery('SELECT item_id,payload FROM '.self::ROW." WHERE run_id=? AND status='applied' ORDER BY item_id",[$naming]);
        try {
            while ($row=$rows->fetchAssociative()) yield (int)$row['item_id']=>array_keys(json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR)['changes']);
        } finally { $rows->closeCursor(); }
    }

    public function discover(string $uid, array $filters, array $input, int $page=1): array {
        [$spec,$ids] = $this->selection($filters,$input);
        return MagazineRuleDiscovery::summarize($this->selectionRows($uid,$spec,$ids),$spec,$page);
    }

    public function start(string $uid, array $filters, array $input): string {
        [$spec,$ids] = $this->selection($filters,$input);
        $id = bin2hex(random_bytes(16));
        $result = $this->transaction(function () use ($uid,$spec,$ids,$id) {
            $matches = $this->matches($uid, $spec, $ids);
            if (!$matches) throw new \DomainException('No matching books');
            if ($spec['group'] !== '') {
                foreach ($this->selectionRows($uid,$spec,[$matches[0]]) as $row) {
                    $spec['groupLabel'] = MagazineRuleDiscovery::pattern($row['cached_path'],$row['naming_root'])['template'];
                }
            }
            $this->db->executeStatement('INSERT INTO '.self::RUN.' (id,user_id,status,spec,enabled,created_at) VALUES (?,?,?,?,0,?)',
                [$id,$uid,'previewing',json_encode($spec,JSON_THROW_ON_ERROR),time()]);
            // Seed compact chunks of IDs. Later files can never join this approval.
            foreach (array_chunk($matches, self::PAGE) as $i=>$chunk) $this->insertRow($id, -1-$i, 'seed', $chunk);
            return $id;
        });
        $this->workQueue?->wake('NamingRunJob');
        return $result;
    }

    private function insertRow(string $run, int $item, string $status, array $payload): void {
        $this->db->executeStatement('INSERT INTO '.self::ROW.' (run_id,item_id,status,payload) VALUES (?,?,?,?)',
            [$run,$item,$status,json_encode($payload,JSON_THROW_ON_ERROR)]);
    }

    private function updateRow(string $run, int $item, string $status, array $payload): void {
        $this->db->executeStatement('UPDATE '.self::ROW.' SET status=?,payload=? WHERE run_id=? AND item_id=?',
            [$status,json_encode($payload,JSON_THROW_ON_ERROR),$run,$item]);
    }

    public function enabledRules(string $uid): array {
        $rules = $this->query('SELECT id,spec FROM '.self::RUN.' WHERE user_id=? AND enabled=1 ORDER BY created_at,id', [$uid]);
        foreach ($rules as &$rule) $rule['spec'] = json_decode($rule['spec'],true,64,JSON_THROW_ON_ERROR);
        return $rules;
    }

    public function recent(string $uid): array {
        $runs = $this->query('SELECT id,status,spec,enabled,created_at FROM '.self::RUN.' WHERE user_id=? ORDER BY created_at DESC,id DESC', [$uid]);
        foreach ($runs as &$run) $run['spec'] = json_decode($run['spec'],true,64,JSON_THROW_ON_ERROR);
        return $runs;
    }

    public function detail(string $uid, string $id, int $page, string $status): array {
        $run = $this->run($uid,$id);
        $counts = $this->query('SELECT status,COUNT(*) AS n FROM '.self::ROW.' WHERE run_id=? GROUP BY status', [$id]);
        $page = max(1,min(10000000,$page));
        $params = [$id];
        $where = 'run_id=? AND item_id>0';
        if ($status !== '') { $where .= ' AND status=?'; $params[] = $status; }
        $rows = $this->query('SELECT item_id,status,payload FROM '.self::ROW.' WHERE '.$where.' ORDER BY item_id LIMIT 26 OFFSET '.(($page-1)*self::PAGE),$params);
        $more = count($rows)>self::PAGE;
        $rows = array_slice($rows,0,self::PAGE);
        $live = $this->batches->snapshots($uid,array_map('intval',array_column($rows,'item_id')));
        $view = [];
        foreach ($rows as $row) {
            $item = (int)$row['item_id'];
            $data = json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            $view[] = isset($live[$item]) ? ['id'=>$item,'path'=>$live[$item]['file']['path'],'status'=>$row['status'],
                'changes'=>$data['changes'] ?? [], 'evidence'=>$data['evidence'] ?? ''] : ['id'=>$item,'status'=>'unavailable','path'=>'','changes'=>[]];
        }
        return ['id'=>$id,'status'=>$run['status'],'spec'=>$run['spec'],'enabled'=>(bool)$run['enabled'],
            'counts'=>array_map('intval',array_column($counts,'n','status')),'rows'=>$view,'more'=>$more];
    }

    public function command(string $uid, string $id, string $action, int $item, bool $remember): void {
        $this->transaction(function () use ($uid,$id,$action,$item,$remember) {
            $run = $this->run($uid,$id,true);
            $state = $run['status'];
            if (in_array($action,['exclude','include'],true) && $state === 'review') {
                [$from,$to] = $action === 'exclude' ? ['ready','excluded'] : ['excluded','ready'];
                $this->db->executeStatement('UPDATE '.self::ROW.' SET status=? WHERE run_id=? AND item_id=? AND status=?',[$to,$id,$item,$from]);
                return;
            }
            if ($action === 'disable') {
                $this->db->executeStatement('UPDATE '.self::RUN.' SET enabled=0 WHERE id=?',[$id]);
                return;
            }
            if ($action === 'approve' && $state === 'review') {
                if ($remember && $run['spec']['checked']) throw new \DomainException('Future rules require a search selection');
                $this->db->executeStatement('UPDATE '.self::RUN.' SET status=?,enabled=? WHERE id=?',['applying',(int)$remember,$id]);
            } elseif ($action === 'undo' && $state === 'applied') {
                $this->db->executeStatement('UPDATE '.self::RUN.' SET status=?,enabled=0 WHERE id=?',['undoing',$id]);
            } else throw new \DomainException('This run has already changed. Refresh the preview.');
        });
        if (in_array($action, ['approve', 'undo'], true)) $this->workQueue?->wake('NamingRunJob');
    }

    /** One bounded transaction, also usable by the review screen while waiting for cron. */
    public function advance(string $uid, string $id): void {
        $this->transaction(function () use ($uid,$id) {
            $run = $this->run($uid,$id,true);
            $state = $run['status'];
            if ($state === 'previewing') {
                $seed = $this->query('SELECT item_id,payload FROM '.self::ROW.' WHERE run_id=? AND status=? ORDER BY item_id DESC LIMIT 1',[$id,'seed'])[0] ?? null;
                if ($seed) {
                    $ids = json_decode($seed['payload'],true,32,JSON_THROW_ON_ERROR);
                    $live = $this->batches->snapshots($uid,$ids);
                    foreach ($ids as $item) {
                        $result = isset($live[$item]) ? MagazineNamingRule::evaluate($run['spec'],$live[$item]) : ['status'=>'unavailable'];
                        $this->insertRow($id,$item,$result['status'],$result);
                    }
                    $this->db->executeStatement('DELETE FROM '.self::ROW.' WHERE run_id=? AND item_id=?',[$id,$seed['item_id']]);
                    return;
                }
                $next = 'review';
            } elseif ($state === 'applying' || $state === 'undoing') {
                $undo = $state === 'undoing';
                $rows = $this->query('SELECT item_id,payload FROM '.self::ROW.' WHERE run_id=? AND status=? ORDER BY item_id LIMIT 10',[$id,$undo?'applied':'ready']);
                if ($rows) {
                    $members = $undo ? [] : array_flip($this->matches($uid,$run['spec'],array_map('intval',array_column($rows,'item_id'))));
                    foreach ($rows as $row) {
                        $item = (int)$row['item_id'];
                        $data = json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                        if (!$undo && !isset($members[$item])) $status = 'left_search';
                        else $status = $this->write($uid,$run,$item,$data,$undo);
                        $this->updateRow($id,$item,$status,$data);
                    }
                    return;
                }
                $next = $undo ? 'undone' : 'applied';
            } else return;
            $this->db->executeStatement('UPDATE '.self::RUN.' SET status=? WHERE id=?',[$next,$id]);
        });
    }

    private function write(string $uid, array $run, int $item, array &$data, bool $undo): string {
        try { $live = $this->batches->snapshot($uid,$item,true); }
        catch (\OutOfBoundsException) { return 'unavailable'; }
        $expected = $undo ? $data['afterRevision'] : $data['revision'];
        if (!hash_equals($expected,InferenceChangeSet::fingerprint($live))) return 'changed';
        $protection = $this->query('SELECT protected_fields_json FROM *PREFIX*library_items WHERE user_id=? AND id=?',[$uid,$item])[0]['protected_fields_json'];
        if ($undo) {
            if ($protection !== $data['afterProtection']) return 'changed';
            $this->items->writeInferenceState($uid,$item,$data['restore'],$data['priorProtection']);
            return 'undone';
        }
        foreach ($this->active($uid) as $other) {
            if ($other['id'] === $run['id'] || !$this->matches($uid,$other['spec'],[$item])) continue;
            $otherRow = $this->query('SELECT status FROM '.self::ROW.' WHERE run_id=? AND item_id=?',[$other['id'],$item])[0] ?? [];
            if (($otherRow['status'] ?? '') === 'excluded') continue;
            $otherResult = MagazineNamingRule::evaluate($other['spec'],$live);
            if (MagazineNamingRule::disagree($data['values'],$otherResult['values'])) return 'overlap';
        }
        $sources = json_decode($live['state']['field_sources'] ?: '{}',true,64,JSON_THROW_ON_ERROR);
        $write = [];
        foreach ($data['changes'] as $field=>$change) {
            $write[InferenceChangeSet::FIELDS[$field][0]] = $change['after'];
            $sources[$field] = 'path-inference';
        }
        $write += ['metadata_source'=>'user','user_edited'=>'1','field_sources'=>json_encode($sources,JSON_THROW_ON_ERROR)];
        $data['restore'] = array_intersect_key($live['state'],$write);
        $data['priorProtection'] = $protection;
        $data['afterProtection'] = json_encode(array_keys($data['changes']),JSON_THROW_ON_ERROR);
        $this->items->writeInferenceState($uid,$item,$write,$data['afterProtection']);
        $data['afterRevision'] = InferenceChangeSet::fingerprint($this->batches->snapshot($uid,$item,true));
        return 'applied';
    }

    private function active(string $uid): array {
        $rows = $this->query('SELECT id,spec FROM '.self::RUN.' WHERE user_id=? AND enabled=1 ORDER BY id',[$uid]);
        foreach ($rows as &$row) $row['spec'] = json_decode($row['spec'],true,64,JSON_THROW_ON_ERROR);
        return $rows;
    }

    private array $scanWakeSent = [];

    /** Only actual scanner refreshes enqueue work, including a changed file's new path. */
    public function scanned(string $uid, int $libraryFileId): void {
        $rules = $this->query('SELECT id FROM '.self::RUN.' WHERE user_id=? AND enabled=1',[$uid]);
        foreach ($rules as $rule) {
            $this->db->insertIgnoreConflict('library_naming_events',['user_id'=>$uid,'run_id'=>$rule['id'],'file_id'=>$libraryFileId]);
        }
        if ($rules && !isset($this->scanWakeSent[$uid])) {
            $this->scanWakeSent[$uid] = true;
            $this->workQueue?->wake('NamingRunJob');
        }
    }

    private function consume(string $uid, string $id, int $file): void {
        $this->transaction(function () use ($uid,$id,$file) {
            if (!$this->db->executeStatement('DELETE FROM '.self::EVENTS.' WHERE user_id=? AND run_id=? AND file_id=?',[$uid,$id,$file])) return;
            $run = $this->run($uid,$id,true);
            if (!(int)$run['enabled']) return;
            $item = (int)($this->query('SELECT id FROM *PREFIX*library_items WHERE user_id=? AND library_file_id=?',[$uid,$file])[0]['id'] ?? 0);
            if (!$item || !$this->matches($uid,$run['spec'],[$item])) return;
            $prior = $this->query('SELECT status FROM '.self::ROW.' WHERE run_id=? AND item_id=?',[$id,$item])[0]['status'] ?? '';
            if (in_array($prior,['excluded','applied','ready'],true)) return;
            try { $live = $this->batches->snapshot($uid,$item,true); }
            catch (\OutOfBoundsException) { return; }
            $data = MagazineNamingRule::evaluate($run['spec'],$live);
            $status = $data['status'];
            if ($status === 'ready') $status = $this->write($uid,$run,$item,$data,false);
            if ($prior === '') $this->insertRow($id,$item,$status,$data);
            else $this->updateRow($id,$item,$status,$data);
        });
    }

    public function background(): int {
        $processed = 0;
        $deadline = microtime(true)+15;
        do {
            $runs = $this->query('SELECT id,user_id FROM '.self::RUN." WHERE status IN ('previewing','applying','undoing') ORDER BY created_at,id LIMIT 10");
            foreach ($runs as $run) {
                $this->advance($run['user_id'],$run['id']);
                $processed++;
                if (microtime(true)>=$deadline) return $processed;
            }
            $events = $this->query('SELECT user_id,run_id,file_id FROM '.self::EVENTS.' ORDER BY user_id,file_id LIMIT 10');
            foreach ($events as $event) {
                $this->consume($event['user_id'],$event['run_id'],(int)$event['file_id']);
                $processed++;
                if (microtime(true)>=$deadline) return $processed;
            }
        } while ($runs || $events);
        return $processed;
    }
}
