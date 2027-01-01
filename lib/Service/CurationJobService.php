<?php
declare(strict_types=1);
namespace OCA\Library\Service;
use OCA\Library\Exception\UndoConflict;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCA\Library\Exception\MetadataConflictException;

/** Reviewed organisation jobs. Each book and its receipt commit atomically. */
final class CurationJobService {
    public function __construct(private IDBConnection $db,private ItemService $items,private BookAccessService $access,private ChangeHistoryService $history,private ILockingProvider $locks, private ?WorkerQueue $workQueue = null, private ?MetadataValueMappingService $valueMappings = null, private ?CatalogueQueryService $catalogue = null) {}
    private function rows(string $sql,array $params=[]): array { $r=$this->db->executeQuery($sql,$params);try { return $r->fetchAll(); } finally { $r->closeCursor(); } }
    private function insert(string $table,array $values): void { $q=$this->db->getQueryBuilder();$q->insert($table);foreach($values as $k=>$v)$q->setValue($k,$q->createNamedParameter($v));$q->executeStatement(); }
    private function job(string $uid,string $id): array {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new \OutOfBoundsException('not_found');
        $j=$this->rows('SELECT * FROM *PREFIX*library_curation_jobs WHERE user_id=? AND id=? AND expires_at>?',[$uid,$id,time()])[0] ?? null;
        if (!$j) throw new \OutOfBoundsException('not_found');$j['data']=json_decode($j['payload'],true,64,JSON_THROW_ON_ERROR);return $j;
    }
    public function createSubjectMerge(string $uid, array $labels, string $target, string $requestId): array {
        return $this->createMerge($uid, 'subjects', $labels, $target, $requestId);
    }

    public function createPublisherMerge(string $uid, array $sources, string $target, string $requestId): array {
        return $this->createMerge($uid, 'publisher', [$target, ...$sources], $target, $requestId);
    }

    public function createPublisherRename(string $uid, string $source, string $name, string $requestId): array {
        return $this->createGroupChange($uid, 'publisher', 'rename', $source, $name, $requestId);
    }

    public function createGroupChange(string $uid, string $field, string $action, string $source, string $name, string $requestId): array {
        if (!in_array($field, ['publication','publisher'], true)) throw new \InvalidArgumentException('field');
        if ($action === 'merge') return $this->createMerge($uid, $field, [$name, $source], $name, $requestId);
        if ($action !== 'rename') throw new \InvalidArgumentException('action');
        $source = $this->mergeLabel($source, false);
        $name = $this->mergeLabel($name, false);
        if ($source === '' || $name === '' || $source === $name) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        // Use the reviewed merge operation for its exact-credit checks, receipts and undo.
        return $this->createJob($uid, [], ['field'=>$field, 'mode'=>'merge', 'rename'=>true, 'value'=>[$name, $source]],
            $requestId, [], false, merge: true);
    }

    private function mergeLabel(mixed $value, bool $subject): string {
        if ($subject) return SubjectTopics::label($value, multiline: true);
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}]/u', $value)) return '';
        $name = trim($value);
        return mb_strlen($name) <= \OCA\Library\Metadata\ScannerMetadataFields::LIMITS['publisher'] ? $name : '';
    }

    private function createMerge(string $uid, string $field, array $labels, string $target, string $requestId): array {
        $subjects = $field === 'subjects';
        if (!array_is_list($labels) || count($labels) < 2 || count($labels) > 8) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        $target = $this->mergeLabel($target, $subjects);
        $selected = [];
        foreach ($labels as $label) {
            $label = $this->mergeLabel($label, $subjects);
            if ($label === '') throw new \InvalidArgumentException('invalid_value');
            $selected[$subjects ? mb_strtolower($label) : $label] = $label;
        }
        $targetKey = $subjects ? mb_strtolower($target) : $target;
        if ($target === '' || ($selected[$targetKey] ?? null) !== $target || count($selected) !== count($labels)) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        unset($selected[$targetKey]);
        ksort($selected, SORT_STRING);
        return $this->createJob($uid, [], ['field'=>$field, 'mode'=>'merge', 'value'=>[$target, ...array_values($selected)]],
            $requestId, [], false, merge: true);
    }

    private function mergeSnapshot(string $uid, array $spec): array {
        $values = $spec['value'];
        $catalogue = $this->catalogue ?? \OCP\Server::get(CatalogueQueryService::class);
        if ($spec['field'] === 'publication') {
            return $catalogue->groupChangeSnapshot($uid, 'publication', $values, 5000, $spec['rename'] ?? false);
        }
        if ($spec['field'] === 'publisher') {
            $mappings = $this->valueMappings ?? \OCP\Server::get(MetadataValueMappingService::class);
            if ($mappings->sourcesForSelection($uid, 'publisher', $values[0])[0] !== $values[0]) {
                throw new \DomainException('publisher_merge_target_mapped');
            }
            return $catalogue->groupChangeSnapshot($uid, 'publisher', $values, 5000, $spec['rename'] ?? false);
        }
        $topics = \OCP\Server::get(SubjectTopics::class);
        if (mb_strtolower($topics->canonical($uid, $values[0])) !== mb_strtolower($values[0])) {
            throw new \DomainException('subject_merge_target_mapped');
        }
        if (array_diff(array_map('mb_strtolower', $values), $catalogue->recordedSubjectLabels($uid, $values))) {
            throw new \DomainException('metadata_merge_selection_changed');
        }
        return $catalogue->subjectBulkSnapshot($uid, [], 5000, array_slice($values, 1));
    }

    public function create(string $uid,array $ids,array $spec,string $requestId, ?array $matchingFilters = null, bool $subjectDirectory = false): array {
        return $this->createJob($uid, $ids, $spec, $requestId, $matchingFilters, $subjectDirectory);
    }

    private function createJob(string $uid, array $ids, array $spec, string $requestId, ?array $matchingFilters,
        bool $subjectDirectory, bool $merge = false): array {
        if (!preg_match('/^[a-f0-9]{32}$/D',$requestId) || ($matchingFilters !== null && $ids !== [])) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        if ($subjectDirectory && ($matchingFilters === null || ($spec['field'] ?? '') !== 'subjects'
            || !in_array($spec['mode'] ?? '', ['remove', 'replace'], true))) {
            throw new \InvalidArgumentException('invalid_selection');
        }
        $reviewed = $spec['outcomeStamps'] ?? null;
        if ($reviewed !== null && (!is_array($reviewed) || count($reviewed)>5000)) throw new \InvalidArgumentException();
        $direct = !$merge && ($spec['directApply'] ?? false) === true;
        $replaceAuthor = ($spec['field'] ?? '') === 'authors' && ($spec['mode'] ?? '') === 'replace';
        $direct = $direct && !$replaceAuthor;
        $reviewedAuthorSet = ($spec['field'] ?? '') === 'authors' && ($spec['mode'] ?? '') === 'set' && array_key_exists('writeFiles', $spec);
        $write = ($spec['writeFiles'] ?? false) === true;
        $inherit=($spec['inheritShelf'] ?? false)===true;
        if (!$merge) $spec = $this->validate($spec, $subjectDirectory);
        if ($direct) $spec['directApply'] = true;
        if ($direct || $replaceAuthor || $reviewedAuthorSet) {
            $spec['writeFiles'] = $write;
            if ($inherit) $spec['inheritShelf'] = true;
        }
        if (!$merge && $matchingFilters !== null && $spec['field'] !== 'subjects') throw new \InvalidArgumentException('invalid_selection');
        $selectionKey = $matchingFilters === null ? null : hash('sha256', json_encode(array_diff_key($matchingFilters, ['taggedFileIds' => true]), JSON_THROW_ON_ERROR));
        if ($matchingFilters === null) $ids = $this->validatedIds($ids);
        $this->validateEntities($uid,$spec);$id=substr(hash('sha256',$uid."\0organisation\0".$requestId),0,32);
        $lock='library-curation:'.substr(hash('sha256',$uid),0,46);$this->locks->acquireLock($lock,ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $existing=$this->rows('SELECT payload FROM *PREFIX*library_curation_jobs WHERE user_id=? AND id=?',[$uid,$id]);
            if ($existing) {
                $p=json_decode($existing[0]['payload'],true,64,JSON_THROW_ON_ERROR);
                if (($p['selectionKey'] ?? null) !== $selectionKey || ($p['subjectDirectory'] ?? false) !== $subjectDirectory || $p['spec'] !== $spec
                    || ($matchingFilters === null && $p['ids'] !== $ids)) throw new \DomainException('request_changed');
                return $this->show($uid,$id);
            }
            if ($matchingFilters !== null) {
                $catalogue = $this->catalogue ?? \OCP\Server::get(CatalogueQueryService::class);
                $ids = $merge ? $this->mergeSnapshot($uid, $spec)
                    : $catalogue->subjectBulkSnapshot($uid, $matchingFilters, 5000, $subjectDirectory ? $spec['value'][0] : null);
                if ($subjectDirectory && !$ids) throw new \DomainException('no_recorded_subject');
                $ids = $this->validatedIds($ids);
            }
            if ($reviewed !== null && (count($reviewed) !== count($ids) || array_diff($ids, array_keys($reviewed)))) {
                throw new MetadataConflictException('metadata_changed');
            }
            $count=$this->rows('SELECT COUNT(*) AS n FROM *PREFIX*library_curation_jobs WHERE user_id=? AND expires_at>? AND status NOT IN (\'complete\',\'undone\',\'cancelled\')',[$uid,time()])[0]['n'];
            if ((int)$count>=20) throw new \DomainException('job_limit');
            $revisions=[];
            if ($direct) foreach (array_chunk($ids,ItemService::CURATION_ITEMS_LIMIT) as $chunk) {
                foreach ($this->items->curationItems($uid,$chunk) as $item) $revisions[$item['id']]=$this->selectionRevision($item,$spec['field']);
            }
            $this->insert('library_curation_jobs',['id'=>$id,'user_id'=>$uid,'status'=>'preparing','payload'=>json_encode(['ids'=>$ids,'revisions'=>$revisions,'outcomeStamps'=>$reviewed,'spec'=>$spec,'selectionKey'=>$selectionKey,'subjectDirectory'=>$subjectDirectory],JSON_THROW_ON_ERROR),'created_at'=>time(),'expires_at'=>time()+7776000,'work_cursor'=>0,'lease_until'=>0,'lease_token'=>'']);
        } finally { $this->locks->releaseLock($lock,ILockingProvider::LOCK_EXCLUSIVE); }
        $this->workQueue?->wake('CurationJob');
        return $this->show($uid,$id);
    }
    private function selectionRevision(array $item,string $field): string {
        $links=in_array($field,['authors','genres','series','part'],true) ? $this->history->links($item) : [];
        return hash('sha256',json_encode([$item['metadataRevision'],$item['fileId'],$links],JSON_THROW_ON_ERROR));
    }

    private function validatedIds(array $ids): array {
        if (!array_is_list($ids) || !$ids || count($ids) > 5000) throw new \InvalidArgumentException('invalid_selection');
        foreach ($ids as $itemId) {
            if (!is_int($itemId) || $itemId < 1 || $itemId > 2147483647) throw new \InvalidArgumentException('invalid_selection');
        }
        return array_values(array_unique($ids));
    }

    private function validate(array $spec, bool $subjectDirectory): array {
        $field=$spec['field'] ?? ''; $mode=$spec['mode'] ?? 'set';$value=$spec['value'] ?? null;
        if (in_array($field,['publicationType','subtitle','creators','publication','sourceSeries','sourceSubjects','seriesNumber','genre','classifications'],true)) {
            if ($mode!=='set' || !is_string($value) || mb_strlen($value)>4096) throw new \InvalidArgumentException('invalid_value');
            return ['field'=>$field,'mode'=>'set','value'=>trim($value)];
        }
        if (!in_array($field,['authors','genres','series','part','language','publisher','subjects','title','publicationDate'],true) || ($field !== 'subjects' && !in_array($mode,['set','add','remove'],true) && !($field === 'authors' && $mode === 'replace'))) throw new \InvalidArgumentException('invalid_change');
        if ($field === 'subjects') {
            if (!in_array($mode, ['add', 'remove', 'replace'], true) || !is_array($value) || !array_is_list($value)
                || !$value || count($value) > 64 || ($mode === 'replace' && count($value) !== 2)
                || ($subjectDirectory && $mode === 'remove' && count($value) !== 1)) {
                throw new \InvalidArgumentException('invalid_value');
            }
            foreach ($value as $index => $subject) {
                // Older files can contain a single recorded label with an embedded line break.
                if (SubjectTopics::label($subject, multiline: $subjectDirectory && $index === 0) === '') {
                    throw new \InvalidArgumentException('invalid_value');
                }
            }
            if ($mode === 'replace') {
                $value = array_map('trim', $value);
                if ($value[0] === $value[1]) throw new \InvalidArgumentException('invalid_value');
            } else {
                $value = ItemMetadata::normalizeMultiValueField($value);
            }
        } elseif (in_array($field,['authors','genres'],true)) {
            if (!is_array($value) || !array_is_list($value) || count($value)>128 || (!$value && $mode!=='set')) throw new \InvalidArgumentException('invalid_entities');
            foreach ($value as $id) if (!is_int($id) || $id<1 || $id>2147483647) throw new \InvalidArgumentException('invalid_entities');
            if ($mode === 'replace' && (count($value) !== 2 || $value[0] === $value[1])) throw new \InvalidArgumentException('invalid_entities');
            $value=array_values(array_unique($value));
        } elseif ($field==='series') {
            if ($mode!=='set' || ($value!==null && (!is_int($value) || $value<1 || $value>2147483647))) throw new \InvalidArgumentException('invalid_series');
        } else {
            if ($mode!=='set' || !is_string($value) || !mb_check_encoding($value,'UTF-8') || preg_match('/[\p{Cc}]/u',$value) || mb_strlen($value)>($field==='part' ? 64 : 255)) throw new \InvalidArgumentException('invalid_value');
            $value=trim($value);if ($field==='language' && $value!=='') $value=LanguageNormalizer::reviewedCodes($value);
        }
        return ['field'=>$field,'mode'=>$mode,'value'=>$value];
    }
    private function validateEntities(string $uid,array $spec): void {
        $field=$spec['field'];
        if (!in_array($field,['authors','genres','series'],true)) return;
        $ids=$field==='series' ? ($spec['value']===null ? [] : [$spec['value']]) : $spec['value'];
        $table=['authors'=>'library_authors','genres'=>'library_genres','series'=>'library_series'][$field];
        foreach ($ids as $id) {
            $sql='SELECT id FROM *PREFIX*'.$table.' WHERE user_id=? AND id=?';
            if ($field!=='genres') $sql.=' AND merged_into IS NULL';
            if (!$this->rows($sql,[$uid,$id])) throw new \InvalidArgumentException('invalid_entities');
        }
    }
    private function proposal(string $uid, array $item,array $spec): array {
        $links=$this->history->links($item);$beforeLinks=$links;$metadata=[];$field=$spec['field'];$value=$spec['value'];
        if ($field === 'authors' && $spec['mode'] === 'replace') {
            [$from, $to] = $value;
            $position = array_search($from, $links['authors'], true);
            if ($position !== false) {
                if (in_array($to, $links['authors'], true)) {
                    array_splice($links['authors'], $position, 1);
                } else {
                    $links['authors'][$position] = $to;
                }
            }
        } elseif (in_array($field,['authors','genres'],true)) $links[$field]=match($spec['mode']) { 'add'=>array_values(array_unique(array_merge($links[$field],$value))), 'remove'=>array_values(array_diff($links[$field],$value)), default=>$value };
        elseif ($field==='series') { $links['series']=$value;if ($value===null || $value!==$beforeLinks['series']) $links['part']=''; }
        elseif ($field==='part') { if ($links['series']===null) throw new \DomainException('series_required');$links['part']=$value; }
        elseif ($field === 'subjects') {
            $metadata['subjects'] = $this->proposeSubjects($uid, $item['subjects'], $spec['mode'], $value);
        } elseif ($spec['mode'] === 'merge' && in_array($field, ['publisher','publication'], true)) {
            $metadata[$field] = in_array($item[$field], array_slice($value, 1), true) ? $value[0] : $item[$field];
        } else $metadata[match($field) { 'sourceSeries'=>'series','sourceSubjects'=>'subjects',default=>$field }]=$value;
        foreach ($beforeLinks as $key=>$v) $links['before'.ucfirst($key)]=$v;
        return ['metadata'=>$metadata,'links'=>$links,'before'=>$this->history->snapshot($item),'beforeSources'=>$item['fieldSources'] ?? [],'revision'=>$item['metadataRevision'],'fileId'=>$item['fileId'],'etag'=>$item['liveEtag'],'title'=>$item['title']];
    }
    private function proposeSubjects(string $uid, array $subjects, string $mode, array $values): array {
        if ($mode === 'merge') {
            $target = $values[0];
            $sources = array_fill_keys(array_map('mb_strtolower', array_slice($values, 1)), true);
            if (!array_intersect_key($sources, array_flip(array_map('mb_strtolower', $subjects)))) return $subjects;
            $sources[mb_strtolower($target)] = true;
            return ItemMetadata::normalizeMultiValueField(array_map(
                static fn(string $subject): string => isset($sources[mb_strtolower($subject)]) ? $target : $subject,
                $subjects,
            ));
        }
        if ($mode === 'add') {
            $folded = array_map('mb_strtolower', $subjects);
            foreach ($values as $subject) {
                $equivalents = $this->valueMappings?->sourcesForSelection($uid, 'subject', $subject) ?? [$subject];
                if (!array_intersect(array_map('mb_strtolower', $equivalents), $folded)) {
                    $subjects[] = $equivalents[0];
                    $folded[] = mb_strtolower($equivalents[0]);
                }
            }
        } else {
            // Change the recorded labels even when discovery groups them under a broader topic or mapped name.
            $remove = array_map('mb_strtolower', $mode === 'replace' ? [$values[0]] : $values);
            $remaining = array_filter($subjects, static fn (string $subject): bool => !in_array(mb_strtolower($subject), $remove, true));
            if ($mode === 'replace' && count($remaining) < count($subjects)
                && !in_array(mb_strtolower($values[1]), array_map('mb_strtolower', $remaining), true)) {
                $remaining[] = $values[1];
            }
            $subjects = $remaining;
        }
        return ItemMetadata::normalizeMultiValueField($subjects);
    }
    private function entityNames(string $uid,array $payload): array {
        $out=[];
        foreach (['authors','genres','series'] as $kind) {
            $ids=array_unique(array_filter(array_merge((array)$payload['before']['links'][$kind],(array)$payload['links'][$kind])));
            $out[$kind]=[];if (!$ids) continue;
            $table=['authors'=>'library_authors','genres'=>'library_genres','series'=>'library_series'][$kind];
            $column='display_name';
            foreach ($this->rows('SELECT id,'.$column.' AS name FROM *PREFIX*'.$table.' WHERE user_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')',array_merge([$uid],array_values($ids))) as $row) $out[$kind][(int)$row['id']]=$row['name'];
        }
        return $out;
    }
    /** Only applied rows in the owner's finished subject directory job can enter file review. */
    public function appliedDirectoryItems(string $uid, string $id, string $field): array {
        $job = $this->job($uid, $id);
        $spec = $job['data']['spec'];
        if (!in_array($field, ['publisher', 'subjects', 'publication'], true) || $spec['field'] !== $field
            || (!($job['data']['subjectDirectory'] ?? false) && $spec['mode'] !== 'merge')
            || !in_array($job['status'], ['complete', 'cancelled'], true)) {
            throw new \DomainException('invalid_transition');
        }
        $rows = $this->rows(
            "SELECT item_id FROM *PREFIX*library_curation_rows WHERE job_id=? AND user_id=? AND status='applied' ORDER BY item_id",
            [$id, $uid],
        );
        return array_map('intval', array_column($rows, 'item_id'));
    }

    public function show(string $uid,string $id,int $page=1): array {
        $job=$this->job($uid,$id);$page=max(1,min(100,$page));
        $counts=$this->rows('SELECT status,COUNT(*) AS n FROM *PREFIX*library_curation_rows WHERE job_id=? AND user_id=? GROUP BY status',[$id,$uid]);
        $rows=$this->rows('SELECT c.id,c.item_id,c.status,c.payload,lf.cached_path AS cached_file_path,f.status AS file_status,ms.status AS managed_status,mr.id AS managed_root FROM *PREFIX*library_curation_rows c LEFT JOIN *PREFIX*library_items i ON i.id=c.item_id AND i.user_id=c.user_id LEFT JOIN *PREFIX*library_files lf ON lf.id=i.library_file_id AND lf.user_id=i.user_id LEFT JOIN *PREFIX*library_file_sync_rows f ON f.run_id=c.job_id AND f.item_id=c.item_id LEFT JOIN *PREFIX*library_shelf_sync ms ON ms.item_id=c.item_id AND ms.user_id=c.user_id LEFT JOIN *PREFIX*library_roots mr ON mr.id=ms.root_id AND mr.user_id=c.user_id AND mr.sync_epoch=ms.epoch AND mr.enabled=TRUE WHERE c.job_id=? AND c.user_id=? ORDER BY c.id LIMIT 50 OFFSET '.(($page-1)*50),[$id,$uid]);
        $field = $job['data']['spec']['field'];
        // Replacing a series can also clear the old part number.
        $beforeFields = $field === 'series' ? ['series'=>true, 'part'=>true] : [$field=>true];
        foreach ($rows as &$row) {
            $p = json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR);
            $before = null;
            if (isset($p['before'])) {
                $before = in_array($field, ['authors','genres','series','part'], true)
                    ? ['links'=>array_intersect_key($p['before']['links'], $beforeFields)]
                    : array_intersect_key($p['before'], $beforeFields);
            }
            $row = [
                'id'=>(int)$row['item_id'], 'status'=>$row['status'], 'title'=>$p['title'] ?? '',
                'before'=>$before,'currentPath'=>$row['cached_file_path'],'approvedPath'=>$p['approvedPath'] ?? null,
                'proposed'=>isset($p['links']) ? [
                    'metadata'=>$p['metadata'],
                    'links'=>array_intersect_key($p['links'], array_flip(['authors','series','part','genres'])),
                ] : null,
                'managedSync'=>empty($row['managed_root']) ? null : ['root'=>(int)$row['managed_root'],'status'=>$row['managed_status']],
                'fileStatus'=>$row['file_status'] ?? $p['fileStatus'] ?? null,'error'=>$p['error'] ?? null, 'undoFields'=>$p['undoFields'] ?? null, 'mergeOverlap'=>$p['mergeOverlap'] ?? false, 'names'=>$p['names'] ?? [],
            ];
        }
        $hasFileRun = !empty($job['data']['spec']['writeFiles']) && (bool)$this->rows('SELECT id FROM *PREFIX*library_file_sync WHERE id=? AND user_id=?',[$id,$uid]);
        $spec = $job['data']['spec'];
        $impact = $spec['field'] === 'subjects' && $spec['mode'] === 'merge'
            ? \OCP\Server::get(SubjectTopics::class)->mergeImpact($uid,array_slice($spec['value'],1),$spec['value'][0]) : [];
        return ['canUndo'=>!OperationRetention::workingOnly(),'topicImpact'=>$impact,'hasFileRun'=>$hasFileRun,'id'=>$id,'status'=>$job['status'],'spec'=>$job['data']['spec'],'mergeOverlaps'=>$job['data']['mergeOverlaps'] ?? 0,'subjectDirectory'=>$job['data']['subjectDirectory'] ?? false,'count'=>count($job['data']['ids']),'prepared'=>(int)$job['work_cursor'],'counts'=>$counts,'rows'=>$rows,'page'=>$page,'hasNext'=>$page*50<(int)$job['work_cursor'],'expiresAt'=>(int)$job['expires_at']];
    }
    public function list(string $uid): array { return $this->rows('SELECT id,status,created_at,expires_at FROM *PREFIX*library_curation_jobs WHERE user_id=? AND expires_at>? ORDER BY created_at DESC LIMIT 20',[$uid,time()]); }
    public function control(string $uid,string $id,string $action,int $itemId=0): array {
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET id=id WHERE id=? AND user_id=?',[$id,$uid]);$j=$this->job($uid,$id);$status=$j['status'];
            if (in_array($action,['skip','include'],true) && $status==='review' && ($j['data']['spec']['mode'] ?? '') !== 'merge') {
                $this->db->executeStatement('UPDATE *PREFIX*library_curation_rows SET status=? WHERE job_id=? AND user_id=? AND item_id=? AND status=?',[$action==='skip' ? 'skipped' : 'ready',$id,$uid,$itemId,$action==='skip' ? 'ready' : 'skipped']);
            } elseif ($action==='approve' && $status==='review') {
                $spec = $j['data']['spec'];
                if (($spec['mode'] ?? '') === 'merge' && $this->mergeSnapshot($uid, $spec) !== $j['data']['ids']) {
                    throw new \DomainException('metadata_merge_selection_changed');
                }
                $status='applying';
            }
            elseif ($action==='cancel' && !in_array($status,['complete','undone'],true)) $status='cancelled';
            elseif ($action==='pause' && in_array($status,['preparing','applying'],true)) { $j['data']['resume']=$status;$status='paused'; }
            elseif ($action==='resume' && in_array($status,['paused','failed'],true)) $status=$j['data']['resume'] ?? 'preparing';
            elseif ($action==='undo' && !OperationRetention::workingOnly() && in_array($status,['complete','cancelled'],true)) $status='undoing';
            elseif ($action==='delete' && in_array($status,['complete','cancelled','undone','review'],true)) {
                $this->db->executeStatement('DELETE FROM *PREFIX*library_curation_rows WHERE job_id=? AND user_id=?',[$id,$uid]);
                $this->db->executeStatement('DELETE FROM *PREFIX*library_curation_jobs WHERE id=? AND user_id=?',[$id,$uid]);$this->db->commit();return ['deleted'=>true];
            } else throw new \DomainException('invalid_transition');
            $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET status=?,payload=?,lease_token=?,lease_until=0 WHERE user_id=? AND id=?',[$status,json_encode($j['data'],JSON_THROW_ON_ERROR),'',$uid,$id]);$this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
        if (in_array($status, ['preparing','applying','undoing'], true)) $this->workQueue?->wake('CurationJob');
        return $this->show($uid,$id);
    }
    public function advance(): bool {
        $jobs=$this->rows("SELECT id,user_id FROM *PREFIX*library_curation_jobs WHERE status IN ('preparing','applying','undoing') AND lease_until<? AND expires_at>? ORDER BY created_at LIMIT 1",[time(),time()]);if (!$jobs) return false;
        $uid=$jobs[0]['user_id'];$id=$jobs[0]['id'];$token=bin2hex(random_bytes(16));
        if ($this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET lease_until=?,lease_token=? WHERE id=? AND lease_until<?',[time()+120,$token,$id,time()])!==1) return true;
        $failedRow=null;$j=null;
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET id=id WHERE id=?',[$id]);$j=$this->job($uid,$id);
            if (!hash_equals($token,$j['lease_token']) || !in_array($j['status'],['preparing','applying','undoing'],true)) { $this->db->commit();return true; }
            $merge = ($j['data']['spec']['mode'] ?? '') === 'merge';
            if ($j['status']==='preparing') {
                $cursor=(int)$j['work_cursor'];$itemId=$j['data']['ids'][$cursor] ?? null;
                if ($itemId===null) $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET status=? WHERE id=?',[!empty($j['data']['spec']['directApply']) ? 'applying' : 'review',$id]);
                else {
                    try {
                        $item=$this->access->require($uid,$itemId);
                        if (!empty($j['data']['spec']['directApply']) && ($j['data']['revisions'][$itemId] ?? null) !== $this->selectionRevision($item,$j['data']['spec']['field'])) throw new \DomainException('metadata_changed');
                        $payload=$this->proposal($uid,$item,$j['data']['spec']);
                        $payload['approvedPath']=$item['cachedPath'] ?? null;
                        $payload['names']=$this->entityNames($uid,$payload);
                        $field = $j['data']['spec']['field'];
                        if ($merge && $field === 'subjects') {
                            $payload['mergeOverlap'] = count($payload['metadata']['subjects']) < count($item['subjects']);
                        }
                        $unchanged = ($field === 'subjects' || $merge) && $payload['metadata'][$field] === $item[$field];
                        if ($field === 'authors' && in_array($j['data']['spec']['mode'], ['set', 'replace'], true)) {
                            $unchanged = $payload['links']['authors'] === $payload['links']['beforeAuthors'];
                        }
                        $status = $unchanged ? 'unchanged' : 'ready';
                    }
                    catch (\OutOfBoundsException|\DomainException|\InvalidArgumentException $e) { $stale=$e->getMessage()==='metadata_changed'; $payload=['error'=>$stale ? 'changed_or_unavailable' : ($e->getMessage()==='series_required' ? 'series_required' : 'unavailable_or_invalid')];$status=$stale ? 'conflict' : 'failed'; }
                    $this->insert('library_curation_rows',['user_id'=>$uid,'job_id'=>$id,'item_id'=>$itemId,'created_at'=>time(),'status'=>$status,'payload'=>json_encode($payload,JSON_THROW_ON_ERROR)]);
                    if (!empty($payload['mergeOverlap'])) {
                        $j['data']['mergeOverlaps'] = ($j['data']['mergeOverlaps'] ?? 0) + 1;
                        $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET payload=? WHERE id=?',
                            [json_encode($j['data'], JSON_THROW_ON_ERROR), $id]);
                    }
                    $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET work_cursor=work_cursor+1 WHERE id=?',[$id]);
                }
            } else {
                $undo=$j['status']==='undoing';$row=$this->rows('SELECT * FROM *PREFIX*library_curation_rows WHERE job_id=? AND status=? ORDER BY id LIMIT 1',[$id,$undo ? 'applied' : 'ready'])[0] ?? null;
                if (!$row) $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET status=? WHERE id=?',[$undo ? 'undone' : 'complete',$id]);
                else {
                    $p=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);$itemId=(int)$row['item_id'];$failedRow=$row;
                    {
                        $this->db->executeStatement('UPDATE *PREFIX*library_items SET id=id WHERE user_id=? AND id=?',[$uid,$itemId]);
                        $item=$this->access->require($uid,$itemId);
                        if (!$undo && isset($j['data']['outcomeStamps'])) {
                            $live = (array)\OCP\Server::get(EditOutcomePreview::class)->forSelection($uid,[$itemId])['stamps'];
                            if (!isset($live[$itemId]) || $live[$itemId] !== ($j['data']['outcomeStamps'][$itemId] ?? null)) throw new MetadataConflictException('metadata_changed');
                        }
                        if (!$undo && $merge && $j['data']['spec']['field'] === 'publication'
                            && !($this->catalogue ?? \OCP\Server::get(CatalogueQueryService::class))->isEditablePeriodical($uid, $itemId)) {
                            throw new MetadataConflictException('metadata_changed');
                        }
                        if ($undo) {
                            $current = $this->history->snapshot($item);
                            $fields = UndoConflict::changedKeys(array_diff_key($p['after'], ['links'=>true]), $current);
                            $fields = array_merge($fields, UndoConflict::changedKeys($p['after']['links'], $current['links']));
                            if ((int)$item['fileId'] !== (int)$p['fileId'] || $item['liveEtag'] !== $p['etag']) $fields[] = 'file';
                            if ($fields || $current !== $p['after'] || $item['metadataRevision'] !== $p['afterRevision']) throw new UndoConflict($itemId, $fields);
                        } elseif ((int)$item['fileId'] !== (int)$p['fileId'] || $item['liveEtag'] !== $p['etag'] || $item['metadataRevision'] !== $p['revision']) {
                            throw new MetadataConflictException('metadata_changed');
                        }
                        if ($undo && $merge) {
                            $field = $j['data']['spec']['field'];
                            $this->items->updateItem($uid, $itemId, [$field=>$p['before'][$field]],
                                $item['metadataRevision'], null, $p['beforeSources'], 'undo');
                        } elseif ($undo) {
                            $metadata=$p['before'];$links=$metadata['links'];$metadata=array_diff_key($metadata,array_flip(['links','starred','workflowStatus','markedForDeletionAt','coverRevision']));
                            foreach ($this->history->links($item) as $key=>$v) $links['before'.ucfirst($key)]=$v;
                            $this->items->updateItem($uid,$itemId,$metadata,$item['metadataRevision'],$links,$p['beforeSources'],'undo');
                        } else $this->items->updateItem($uid,$itemId,$p['metadata'],$p['revision'],in_array($j['data']['spec']['field'],['authors','genres','series','part'],true) ? $p['links'] : null,null,'organisation');
                        $after=$this->items->findItem($uid,$itemId);$p['after']=$this->history->snapshot($after);$p['afterRevision']=$after['metadataRevision'];$status=$undo ? 'undone' : 'applied';
                        if ($merge) ManagedShelfEvents::localOnly($this->db, $uid, $itemId, $item, $after);
                        if (!$undo && array_key_exists('writeFiles',$j['data']['spec']) && !$j['data']['spec']['writeFiles'] && empty($j['data']['spec']['inheritShelf'])) ManagedShelfEvents::localOnly($this->db,$uid,$itemId,$item,$after);
                        if (!$undo && (!empty($j['data']['spec']['inheritShelf']) ? ManagedShelfEvents::eligibleEdits($this->db,$uid,$itemId) : !empty($j['data']['spec']['writeFiles']))) {
                            $field = $j['data']['spec']['field'];
                            if ($field==='sourceSubjects') $field='subjects';
                            if (!in_array($field,\OCA\Library\WriteBack\EpubMetadataWriter::syncFields(),true)) $p['fileStatus']='catalogue_only';
                            else try {
                                $p['fileStatus']=\OCP\Server::get(FileSyncRuns::class)->queueOrganisation($uid,$id,$itemId,$item,$after,$field,$j['data']['spec']);
                            } catch (\DomainException|\LengthException|\OutOfBoundsException|\OCP\Files\NotPermittedException|\OCP\Files\NotFoundException|\OCP\Files\StorageNotAvailableException $e) {
                                $p['fileStatus']='unavailable';
                            }
                        }
                    }
                    $this->db->executeStatement('UPDATE *PREFIX*library_curation_rows SET status=?,payload=? WHERE id=?',[$status,json_encode($p,JSON_THROW_ON_ERROR),$row['id']]);
                }
            }
            $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET lease_token=?,lease_until=0 WHERE id=? AND lease_token=?',['',$id,$token]);$this->db->commit();
        } catch (\Throwable $e) {
            // Roll back failed nested item mutations before recording a conflict.
            $this->db->rollBack();
            $this->db->beginTransaction();
            try {
                $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET id=id WHERE id=?',[$id]);
                $current=$this->job($uid,$id);
                if (hash_equals($token,$current['lease_token'])) {
                    if ($failedRow && ($e instanceof MetadataConflictException || $e instanceof \OutOfBoundsException || $e instanceof \InvalidArgumentException || $e instanceof \DomainException)) {
                        $p=json_decode($failedRow['payload'],true,64,JSON_THROW_ON_ERROR);$p['error']='changed_or_unavailable';
                        if ($e instanceof UndoConflict) $p['undoFields']=$e->fields;
                        $this->db->executeStatement('UPDATE *PREFIX*library_curation_rows SET status=?,payload=? WHERE id=?',[$current['status']==='undoing' ? 'undo_conflict' : 'conflict',json_encode($p,JSON_THROW_ON_ERROR),$failedRow['id']]);
                    } else {
                        $current['data']['resume']=$current['status'];
                        $this->db->executeStatement("UPDATE *PREFIX*library_curation_jobs SET status='failed',payload=? WHERE id=?",[json_encode($current['data'],JSON_THROW_ON_ERROR),$id]);
                    }
                    $this->db->executeStatement("UPDATE *PREFIX*library_curation_jobs SET lease_token='',lease_until=0 WHERE id=?",[$id]);
                }
                $this->db->commit();
            } catch (\Throwable $recordError) { $this->db->rollBack();throw $recordError; }
            if (!$failedRow || !($e instanceof MetadataConflictException || $e instanceof \OutOfBoundsException || $e instanceof \InvalidArgumentException || $e instanceof \DomainException)) throw $e;
        }
        return true;
    }
    public function expire(): int {
        $deleted = 0;
        foreach ($this->rows('SELECT id FROM *PREFIX*library_curation_jobs WHERE expires_at<? ORDER BY expires_at LIMIT 5',[time()]) as $job) {
            $this->db->beginTransaction();
            try {
                $this->db->executeStatement('UPDATE *PREFIX*library_curation_jobs SET id=id WHERE id=?',[$job['id']]);
                if ($this->rows('SELECT id FROM *PREFIX*library_curation_jobs WHERE id=? AND expires_at<?',[$job['id'],time()])) {
                    $deleted += $this->db->executeStatement('DELETE FROM *PREFIX*library_curation_rows WHERE job_id=?',[$job['id']]);
                    $deleted += $this->db->executeStatement('DELETE FROM *PREFIX*library_curation_jobs WHERE id=?',[$job['id']]);
                }
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
        }
        return $deleted;
    }
}
