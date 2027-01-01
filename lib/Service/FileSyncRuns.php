<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\WriteBack\{EpubMetadataWriter,FileWriteOperation};
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;

/** Durable selection approvals. A worker handles one item per lease, including its paired OPF. */
final class FileSyncRuns {
    private const RUN='*PREFIX*library_file_sync';
    private const ROW='*PREFIX*library_file_sync_rows';
    // A previous release stored owner pauses and operational failures as 1. Only a new automatic wait may resume itself.
    private const CAPACITY_WAIT=2;
    private const SEED_SIZE=100;
    public function __construct(private IDBConnection $db,private NamingRunService $selections,
        private FileSyncDocuments $documents,private BookAccessService $access,private ILockingProvider $locks, private ?WorkerQueue $workQueue = null, private ?ChangeHistoryService $history = null) {}

    /** Book details sorts same-second runs by ID. Include microseconds before the random suffix. */
    private function newRunId(): string {
        return sprintf('%014x', (int)(microtime(true) * 1000000)).bin2hex(random_bytes(9));
    }

    private function run(string $uid,string $id): array {
        return $this->db->executeQuery('SELECT * FROM '.self::RUN.' WHERE user_id=? AND id=?',[$uid,$id])->fetchAssociative() ?: throw new \OutOfBoundsException();
    }

    private function exclusive(string $id,callable $work): mixed {
        $key='library-file-sync:'.$id;
        $this->locks->acquireLock($key,ILockingProvider::LOCK_EXCLUSIVE);
        try { return $work(); } finally { $this->locks->releaseLock($key,ILockingProvider::LOCK_EXCLUSIVE); }
    }

    public function create(string $uid,array $filters,array $input): string {
        $naming=$input['namingRun']??'';
        $refresh = ($input['refreshParents'] ?? false) === true;
        if ($refresh && ($naming !== '' || ($input['fields'] ?? null) !== ['subjects'])) throw new \InvalidArgumentException('select_fields');
        $fields=$input['fields']??[];
        if (!is_string($naming) || !is_array($fields) || !array_is_list($fields) || array_filter($fields,static fn($f)=>!is_string($f)) ||
            array_diff($fields,EpubMetadataWriter::syncFields()) || (!$naming && !$fields)) throw new \InvalidArgumentException('select_fields');
        $selection=(function() use ($uid,$filters,$input,$naming,$fields) {
            foreach ($this->selections->syncSelection($uid,$filters,$input['ids']??null,$naming) as $item=>$changed) {
                $chosen=$changed===null ? $fields : array_values(array_intersect($changed,$fields ?: EpubMetadataWriter::syncFields()));
                if ($chosen) yield $item=>$chosen;
            }
        })();
        return $this->freeze($uid,$selection,'previewing',FileWriteOperation::forRequest($input),$refresh);
    }

    /** Freeze the successful catalogue rows for a separate, single-field file comparison. */
    public function previewDirectoryEdits(string $uid, array $ids, string $field): string {
        $selection = (static function () use ($ids, $field): iterable {
            foreach ($ids as $item) yield $item => [$field];
        })();
        return $this->freeze($uid, $selection);
    }

    public function compareEdited(string $uid, array $filters, mixed $ids, bool $catalogueWins=false): string {
        if ($ids === null && ($filters['manuallyEdited'] ?? '') !== '1') throw new \InvalidArgumentException('choose_edited_books');
        $selection=$this->selections->editedSnapshots($uid,$filters,$ids);
        return $this->freeze($uid,$selection,catalogueWins:$catalogueWins);
    }

    public function syncManualEdits(string $uid, array $filters, mixed $ids): string {
        if ($ids === null && ($filters['manuallyEdited'] ?? '') !== '1') throw new \InvalidArgumentException('choose_edited_books');
        $supported = EpubMetadataWriter::editedSyncFields();
        $selection = (function () use ($uid, $filters, $ids, $supported) {
            foreach ($this->selections->editedSelection($uid, $filters, $ids) as $item => $fields) {
                if ($fields !== null && in_array('creators', $fields, true)) $fields[] = 'authors';
                yield $item => $fields === null ? null : array_values(array_intersect($supported, $fields));
            }
        })();
        return $this->freeze($uid, $selection, 'manual_compare');
    }

    /** The owner explicitly identifies writable fields on a legacy record. */
    public function chooseFields(string $uid, string $id, array $selection): void {
        $item = $selection['item'] ?? null;
        $fields = $selection['fields'] ?? null;
        if ((!is_int($item) && $item!=='unknownGroup') || !is_array($fields) || !array_is_list($fields) || !$fields
            || array_filter($fields, static fn($f) => !is_string($f)) || array_diff($fields, EpubMetadataWriter::historicalFields())) {
            throw new \InvalidArgumentException('select_fields');
        }
        $this->exclusive($id, function () use ($uid, $id, $item, $fields) {
            if ($this->run($uid, $id)['phase'] !== 'review') throw new \DomainException('invalid_transition');
            if ($item!=='unknownGroup') $this->access->require($uid, $item);
            $this->db->beginTransaction();
            try {
                $group=$item==='unknownGroup';
                $sql='SELECT item_id,payload FROM '.self::ROW." WHERE run_id=? AND status='fields_needed'";
                $rows=$this->db->executeQuery($sql.($group ? '' : ' AND item_id=?'),$group ? [$id] : [$id,$item]);
                $changed=0;
                $embedded=true;
                while ($row=$rows->fetchAssociative()) {
                    $data=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                    if ($group && (empty($data['embeddedOnly']) || empty($data['snapshotRevision']))) continue;
                    $embedded=!empty($data['embeddedOnly']);
                    $data['fields']=array_values(array_unique([...($data['knownEdits'] ?? []),...$fields]));
                    $this->save($id,(int)$row['item_id'],'queued',$data);
                    ++$changed;
                }
                $rows->closeCursor();
                if (!$changed) throw new \DomainException('invalid_transition');
                $this->phase($id,$embedded ? 'previewing' : 'manual_compare');
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        });
        $this->workQueue?->wake('FileSyncJob');
    }

    public function chooseCredits(string $uid, string $id, array $selection): void {
        $this->exclusive($id, function () use ($uid, $id, $selection) {
            $item = $selection['item'] ?? null;
            $roles = $selection['roles'] ?? null;
            if (!is_int($item) || !is_array($roles) || $this->run($uid,$id)['phase'] !== 'review') throw new \DomainException('invalid_credit_roles');
            $json = $this->db->executeQuery('SELECT payload FROM '.self::ROW." WHERE run_id=? AND item_id=? AND status='conflict'", [$id,$item])->fetchOne();
            if (!$json) throw new \DomainException('invalid_transition');
            $row = json_decode($json,true,64,JSON_THROW_ON_ERROR);
            $format = isset($row['destinations']['cbr']) ? 'cbr' : 'cbz';
            $previous = $row['destinations'][$format] ?? null;
            if (!$previous || !isset($row['values']['authors'])) throw new \DomainException('invalid_credit_roles');
            $review = $this->documents->inspect($uid,$item,$row['fields'],isset($row['source']) ? $row : null,$roles,FileWriteOperation::fromDestination($format,$previous),embeddedOnly:!empty($row['embeddedOnly']));
            if ($review['revision'] !== $row['revision'] || $previous['hash'] !== $review['destinations'][$format]['hash']
                || $previous['fileId'] !== $review['destinations'][$format]['fileId'] || $previous['etag'] !== $review['destinations'][$format]['etag']) throw new \DomainException('source_changed');
            $row = array_replace($row,$review,['creditRoles'=>$roles]);
            $this->db->executeStatement('UPDATE '.self::ROW.' SET status=?,payload=?,backup_bytes=?,stage_bytes=? WHERE run_id=? AND item_id=?',
                [$review['status'],json_encode($row,JSON_THROW_ON_ERROR),$row['bytes'],$row['stagingBytes'],$id,$item]);
        });
    }

    /** Called inside the catalogue save transaction, with the owned item locked. */
    public function queueEdit(string $uid, int $item, array $before, array $after, ?string &$runId=null): bool {
        if ($policy=ManagedShelfEvents::savePolicy($this->db,$uid,$item)) {
            if (!ShelfDirection::supports($policy['sync_mode'],$policy['extension']) || !ShelfFieldMerge::changes($before,$after)) return false;
            if (ShelfDirection::publishes($policy['sync_mode'])) $this->history?->requestShelfWrite($uid,$item,$after,null);
            ManagedShelfEvents::changed($this->db,$uid,$item,$policy);
            return \OCA\Library\Service\ShelfDirection::publishes($policy['sync_mode']);
        }
        $edit = $this->documents->captureEdit($uid, $item, $before, $after);
        if ($edit === null) return false;

        $candidate = $this->db->executeQuery(
            'SELECT r.id FROM '.self::RUN.' r JOIN '.self::ROW." s ON s.run_id=r.id WHERE r.user_id=? AND r.phase='edit_queued' AND r.paused=0 AND s.item_id=? AND s.status='queued' ORDER BY r.created_at DESC,r.id DESC LIMIT 1",
            [$uid, $item],
        )->fetchOne();
        if (is_string($candidate)) {
            try {
                $merged = $this->exclusive($candidate, function () use ($uid, $candidate, $item, $before, $edit): ?bool {
                    $run = $this->run($uid, $candidate);
                    if ($run['phase'] !== 'edit_queued' || (bool)$run['paused']) return null;
                    $linked=FilingJobs::linkedId($candidate,$item);
                    if ($this->db->executeQuery('SELECT id FROM *PREFIX*library_filing_jobs WHERE user_id=? AND id=?',[$uid,$linked])->fetchOne() !== false) return null;
                    $payload = $this->db->executeQuery('SELECT payload FROM '.self::ROW." WHERE run_id=? AND item_id=? AND status='queued'", [$candidate, $item])->fetchOne();
                    if ($payload === false) return null;
                    $previous = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
                    if ($previous['source'] !== $edit['source'] || $previous['revision'] !== $before['metadataRevision']) return null;

                    $baseline = $previous['editBaseline'] + $edit['editBaseline'];
                    $values = array_replace($previous['values'], $edit['values']);
                    $values = array_filter($values, static fn (array $value, string $field): bool => $value !== $baseline[$field], ARRAY_FILTER_USE_BOTH);
                    $edit['operation'] = FileWriteOperation::fromRun($previous)->value;
                    $edit['fields'] = array_keys($values);
                    $edit['values'] = $values;
                    $edit['editBaseline'] = array_intersect_key($baseline, $values);
                    if (!$this->replaceQueuedEdit($candidate, $item, $payload, $values === [] ? 'unchanged' : 'queued', $edit)) return null;
                    if ($values === []) $this->phase($candidate, 'complete');
                    if ($values) $this->workQueue?->wake('FileSyncJob');
                    return $values !== [];
                });
                if ($merged !== null) {
                    if ($merged) $runId=$candidate;
                    if ($merged) $this->history?->linkQueuedEdit($uid, $item, $edit, $candidate);
                    return $merged;
                }
            } catch (\OCP\Lock\LockedException) {
                // A worker already took this run. Its saved revision still guards its write.
            }
        }

        $id = $this->newRunId();
        $this->db->executeStatement('INSERT INTO '.self::RUN.' (id,user_id,phase,created_at,paused,reason) VALUES (?,?,?,?,0,?)', [$id, $uid, 'edit_queued', time(), '']);
        $runId=$id;
        $this->insert($id, $item, 'queued', $edit);
        $this->history?->linkQueuedEdit($uid, $item, $edit, $id);
        $this->workQueue?->wake('FileSyncJob');
        return true;
    }

    public function queueOrganisation(string $uid, string $run, int $item, array $before, array $after, ?string $field, ?array $subjectOperation=null): string {
        try {
            if ($policy=ManagedShelfEvents::savePolicy($this->db,$uid,$item)) {
                if (!ShelfDirection::supports($policy['sync_mode'],$policy['extension'])) return 'catalogue_only';
                if (!ShelfFieldMerge::changes($before,$after)) return 'unchanged';
                if (ShelfDirection::publishes($policy['sync_mode'])) $this->history?->requestShelfWrite($uid,$item,$after,$field);
                ManagedShelfEvents::changed($this->db,$uid,$item,$policy);
                return \OCA\Library\Service\ShelfDirection::publishes($policy['sync_mode']) ? 'queued':'catalogue_only';
            }
            $payload=$this->documents->captureEdit($uid,$item,$before,$after,$field);
        } catch (\DomainException|\LengthException|\OutOfBoundsException|\OCP\Files\NotPermittedException|\OCP\Files\NotFoundException|\OCP\Files\StorageNotAvailableException) {
            $this->appendApproved($uid,$run,$item,['fields'=>$field===null ? [] : [$field],'explicitEdit'=>true,'name'=>$after['title'],'reason'=>'access_changed'],'unsupported');
            return 'unavailable';
        }
        if ($payload === null) return 'unchanged';
        if ($field === 'subjects') {
            $old=$payload['editBaseline']['subjects'];
            $new=$payload['values']['subjects'];
            $payload['subjectDelta']=['remove'=>array_values(array_diff($old,$new)),'add'=>array_values(array_diff($new,$old))];
            if (($subjectOperation['mode'] ?? null) === 'replace') {
                [$source,$replacement]=$subjectOperation['value'];
                $payload['subjectDelta']=['remove'=>[$source],'add'=>[$replacement],'requireRemoved'=>true];
            }
        }
        $this->appendApproved($uid,$run,$item,$payload+['explicitEdit'=>true]);
        return 'queued';
    }

    public function queueManualEpub(string $uid, int $item, array $fields, string $revision): string {
        $row = $this->documents->captureManualEpub($uid,$item,$fields,$revision);
        $id = $this->newRunId();
        $this->db->beginTransaction();
        try {
            $this->appendApproved($uid,$id,$item,$row);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        return $id;
    }

    /** The caller commits this row and its reviewed catalogue receipt in the same transaction. */
    public function queueProviderWrite(string $uid, string $scope, string $group, array $row): string {
        $patch = \OCA\Library\WriteBack\ProviderPatch::fromReceipt($row['receipt']);
        $id = substr(hash('sha256', json_encode(['provider', $uid, $scope, $group], JSON_THROW_ON_ERROR)), 0, 32);
        $this->appendApproved($uid,$id,$row['id'],[
            'fields'=>array_merge(array_keys($patch['values']), $patch['classifications'] ? ['classifications'] : []), 'revision'=>$row['receipt']['afterRevision'],
            'name'=>$row['title'], 'providerPatch'=>$patch, 'providerSource'=>$row['file'],
            'shelfEpoch'=>ManagedShelfEvents::embeddedEpoch($this->db,$uid,(int)$row['id']),
        ]);
        return $id;
    }

    private function appendApproved(string $uid, string $id, int $item, array $payload, string $status='pending'): void {
        $this->db->insertIgnoreConflict('library_file_sync', ['id'=>$id, 'user_id'=>$uid, 'phase'=>'applying', 'created_at'=>time(), 'paused'=>0, 'reason'=>'']);
        // A worker can finish between two HTTP chunks of the same approval.
        $this->db->executeStatement('UPDATE '.self::RUN." SET phase='applying' WHERE id=? AND user_id=? AND phase IN ('complete','applying')", [$id,$uid]);
        if ($this->run($uid,$id)['phase'] !== 'applying') throw new \DomainException('invalid_transition');
        $this->insert($id,$item,$status,$payload);
        $this->workQueue?->wake('FileSyncJob');
    }

    private function firstPayload(string $id): array {
        $payload = $this->db->executeQuery('SELECT payload FROM '.self::ROW.' WHERE run_id=? AND item_id>0 ORDER BY item_id LIMIT 1', [$id])->fetchOne();
        return $payload ? json_decode($payload,true,64,JSON_THROW_ON_ERROR) : [];
    }

    private function requiresFreshApproval(array $row): bool {
        return isset($row['providerPatch']) || !empty($row['explicitEdit']) || !empty($row['primaryOnly']);
    }

    public function reviewChanged(string $uid,string $prior): string {
        if ($this->run($uid,$prior)['phase']!=='complete' || $this->requiresFreshApproval($this->firstPayload($prior))
            || !$this->db->executeQuery("SELECT 1 FROM ".self::ROW." WHERE run_id=? AND status IN ('changed','inaccessible') LIMIT 1", [$prior])->fetchOne()) throw new \DomainException('invalid_transition');
        $selection=(function() use ($prior) {
            $rows=$this->db->executeQuery("SELECT item_id,payload FROM ".self::ROW." WHERE run_id=? AND status IN ('changed','inaccessible') ORDER BY item_id",[$prior]);
            try {
                while ($row=$rows->fetchAssociative()) {
                    $previous=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                    yield (int)$row['item_id']=>['fields'=>$previous['fields'],'operation'=>FileWriteOperation::fromRun($previous)->value,'refreshParents'=>$previous['refreshParents'] ?? false,'embeddedOnly'=>!empty($previous['embeddedOnly'])];
                }
            } finally { $rows->closeCursor(); }
        })();
        return $this->freeze($uid,$selection);
    }

    public function outcomeReport(string $uid,string $id): array {
        $this->run($uid,$id);
        $report=FileSyncRunReport::summarize($this->db,$id);
        $groups=[];
        foreach ($report['groups'] as $reason=>$count) $groups[]=['reason'=>$reason,'count'=>$count,'label'=>$this->archiveReason($reason)];
        return ['groups'=>$groups,'io'=>$report['io']];
    }

    public function compareGroup(string $uid,string $id,string $reason): string {
        if (!in_array($this->run($uid,$id)['phase'],['review','complete'],true) || !preg_match('/^[a-z_]{1,60}$/D',$reason)) throw new \DomainException('invalid_transition');
        $selection=(function() use ($uid,$id,$reason) {
            $page=[];
            foreach (FileSyncRunReport::rows($this->db,$id,true) as $item=>[$status,$row]) {
                if (!FileSyncRunReport::retryable($status,$row) || ($row['reason'] ?? $status)!==$reason) continue;
                $page[$item]=$row;
                if (count($page)===self::SEED_SIZE) {
                    yield from $this->refreshGroupPage($uid,$page);
                    $page=[];
                }
            }
            if ($page) yield from $this->refreshGroupPage($uid,$page);
        })();
        return $this->freeze($uid,$selection);
    }

    private function refreshGroupPage(string $uid,array $page): iterable {
        foreach ($this->selections->editedSnapshots($uid,[],array_keys($page)) as $item=>$snapshot) {
            $prior=$page[$item];
            if ($snapshot['snapshotRevision']===$prior['snapshotRevision']) {
                // An owner may have selected fields explicitly for a legacy edit.
                $snapshot['fields']=$prior['fields'];
            } elseif ($snapshot['fields']!==null) {
                $snapshot['fields']=array_values(array_intersect($snapshot['fields'],$prior['fields']));
            }
            $snapshot['catalogueWins']=!empty($prior['catalogueWins']);
            yield $item=>$snapshot;
        }
    }

    public function prepareOpfRepair(string $uid,string $id,int $item,array $fields,string $revision,string $epoch): string {
        return $this->freeze($uid,[$item=>['fields'=>$fields,'embeddedOnly'=>true,'operation'=>FileWriteOperation::UpdateRar->value,
            'snapshotRevision'=>$revision,'expectedShelfEpoch'=>$epoch]],id:$id);
    }

    private function freeze(string $uid,iterable $selection,string $phase = 'previewing',FileWriteOperation $operation=FileWriteOperation::UpdateRar,bool $refreshParents=false,?string $id=null,bool $catalogueWins=false): string {
        $id??=$this->newRunId();
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('INSERT INTO '.self::RUN.' (id,user_id,phase,created_at,paused,reason) VALUES (?,?,?,?,0,?)',[$id,$uid,$phase,time(),'']);
            $chunk=[];$seed=0;
            foreach ($selection as $item=>$chosen) {
                $chunk[]=is_array($chosen) && array_key_exists('operation',$chosen)
                    ? [$item,$chosen['fields'],$chosen['operation'],$chosen['refreshParents'] ?? false,$chosen['embeddedOnly'] ?? false,$chosen['snapshotRevision'] ?? null,$chosen['expectedShelfEpoch'] ?? null,$catalogueWins || !empty($chosen['catalogueWins']),$chosen['knownEdits'] ?? []] : [$item,$chosen,$operation->value,$refreshParents];
                if (count($chunk)===self::SEED_SIZE) { $this->insert($id,--$seed,'seed',$chunk);$chunk=[]; }
            }
            if ($chunk) $this->insert($id,--$seed,'seed',$chunk);
            if ($seed===0) throw new \DomainException('empty_selection');
            $this->db->commit();
            $this->workQueue?->wake('FileSyncJob');
            return $id;
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }

    private function insert(string $id,int $item,string $status,array $data): void {
        $this->db->executeStatement('INSERT INTO '.self::ROW.' (run_id,item_id,status,payload) VALUES (?,?,?,?)',[$id,$item,$status,json_encode($data,JSON_THROW_ON_ERROR)]);
    }
    private function save(string $id,int $item,string $status,array $data): void {
        $this->db->executeStatement('UPDATE '.self::ROW.' SET status=?,payload=? WHERE item_id=? AND run_id=?',[$status,json_encode($data,JSON_THROW_ON_ERROR),$item,$id]);
    }

    private function replaceQueuedEdit(string $id, int $item, string $previous, string $status, array $data): bool {
        return $this->db->executeStatement(
            'UPDATE '.self::ROW." SET status=?,payload=?,backup_bytes=?,stage_bytes=? WHERE run_id=? AND item_id=? AND status='queued' AND payload=?",
            [$status, json_encode($data, JSON_THROW_ON_ERROR), $data['bytes'] ?? 0, $data['stagingBytes'] ?? 0, $id, $item, $previous],
        ) > 0;
    }

    private function archiveReason(string $reason): string {
        if ($reason === '') return '';
        $l = \OCP\Server::get(\OCP\L10N\IFactory::class)->get('library');
        return match ($reason) {
            'pdf_encrypted' => $l->t('Encrypted PDF'),
            'pdf_signature' => $l->t('PDF signature indicators'),
            'pdf_permissions' => $l->t('PDF permission or signature dictionary'),
            'pdf_active_form' => $l->t('Interactive PDF form'),
            'pdf_unknown_form' => $l->t('Unrecognized PDF form structure'),
            'protected_pdf' => $l->t('PDF protection detected by an earlier comparison'),
            'complex_metadata' => $l->t('Existing metadata cannot be replaced without losing structure'),
            'unsupported_pdf' => $l->t('Unsupported PDF structure'),
            'rar_writer_unavailable' => $l->t('The worker needs Python rarfile and UnRAR. Keep the catalogue edit or review conversion to CBZ.'),
            'rar_variant_unsupported' => $l->t('This RAR variant cannot be updated directly. Keep the catalogue edit or review conversion to CBZ.'),
            'rar_verification_failed' => $l->t('The staged RAR did not pass verification.'),
            'cbr_conversion_unavailable' => $l->t('This server could not safely read and convert the CBR archive.'),
            'conversion_shared_file' => $l->t('This file has a direct Files share. Its shared filename cannot be converted safely.'),
            'conversion_name_taken' => $l->t('A file already uses the proposed name.'),
            'conversion_read_only' => $l->t('The source cannot be renamed in this folder.'),
            default => '',
        };
    }

    /** Return only snapshots verified by this operation, scoped to the owner and book. */
    public function filingBaseline(string $uid, string $id, int $item): ?array {
        $this->run($uid,$id);
        $row=$this->db->executeQuery('SELECT status,payload FROM '.self::ROW.' WHERE run_id=? AND item_id=?',[$id,$item])->fetchAssociative();
        if (!$row) throw new \DomainException('File change unavailable');
        if (in_array($row['status'],['pending','queued','ready'],true)) return null;
        if ($row['status']==='unchanged') return [];
        if ($row['status']!=='applied') throw new \DomainException('File metadata needs attention');
        $data=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        return $data['verifiedFiles'] ?? throw new \DomainException('File changed');
    }

    public function latestForBook(string $uid, int $item): ?array {
        $row = $this->db->executeQuery(
            'SELECT r.id,r.paused,r.created_at,s.status,s.payload FROM '.self::RUN.' r JOIN '.self::ROW.' s ON s.run_id=r.id
             WHERE r.user_id=? AND s.item_id=? ORDER BY r.created_at DESC,r.id DESC LIMIT 1',
            [$uid, $item],
        )->fetchAssociative();
        if (!$row) return null;
        $data = json_decode($row['payload'], true);
        $comicCredits = isset($data['values']['authors']) && (isset($data['destinations']['cbz']) || isset($data['destinations']['cbr']) || in_array(strtolower(pathinfo($data['name'] ?? '',PATHINFO_EXTENSION)),['cbz','cbr','rar'],true));
        return ['reasonText'=>$this->archiveReason($data['reason'] ?? ''), 'comicCredits' => $comicCredits, 'id' => $row['id'], 'status' => $row['paused'] ? 'paused' : $row['status'], 'created' => (int)$row['created_at']];
    }

    public function recent(string $uid): array {
        $runs = $this->db->executeQuery('SELECT id,phase,created_at,paused,reason FROM '.self::RUN.' WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 50', [$uid])->fetchAllAssociative();
        $ids = array_column(array_filter($runs, static fn($run) => $run['phase'] === 'restored'), 'id');
        if (!$ids) return $runs;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->executeQuery("SELECT run_id,status,COUNT(*) AS n FROM ".self::ROW." WHERE run_id IN ($marks) GROUP BY run_id,status", $ids)->fetchAllAssociative();
        $counts = [];
        foreach ($rows as $row) $counts[$row['run_id']][$row['status']] = (int)$row['n'];
        foreach ($runs as &$run) $run['counts'] = $counts[$run['id']] ?? [];
        return $runs;
    }

    public function detail(string $uid,string $id,int $page,string $status='',int $focusItem=0): array {
        $run=$this->run($uid,$id);
        // A live run polls often. Keep those counts on the run/status index.
        $settled=in_array($run['phase'],['review','complete','restored'],true);
        $partial=$settled ? ",SUM(CASE WHEN status IN ('applied','unchanged') AND payload LIKE ? THEN 1 ELSE 0 END) AS partial" : '';
        $counts=$this->db->executeQuery('SELECT status,COUNT(*) AS n'.$partial.' FROM '.self::ROW.' WHERE run_id=? GROUP BY status',
            $settled ? ['%"unsupportedFields":["%',$id] : [$id])->fetchAllAssociative();
        $first=$this->firstPayload($id);
        $linkedJob=null;
        if (array_sum(array_column($counts,'n'))===1 && $first) {
            $only=(int)$this->db->executeQuery('SELECT item_id FROM '.self::ROW.' WHERE run_id=?',[$id])->fetchOne();
            $linked=FilingJobs::linkedId($id,$only);
            $linkedJob=$this->db->executeQuery('SELECT r.status,j.id FROM *PREFIX*library_filing_jobs j JOIN *PREFIX*library_filing_rows r ON r.job_id=j.id WHERE j.user_id=? AND j.id=? AND r.item_id=?',[$uid,$linked,$only])->fetchAssociative() ?: null;
        }
        $filingException=in_array($linkedJob['status'] ?? '', ['blocked','attention','collision','cleanup'],true);
        $params=[$id];$where='run_id=? AND item_id>0';
        if ($focusItem > 0) { $where .= ' AND item_id=?'; $params[] = $focusItem; }
        if ($status==='attention' && !$filingException) $where.=" AND status IN ('failed','changed','inaccessible','unsupported','conflict','fields_needed','recovery_required','restore_failed')";
        elseif (in_array($status,['full_applied','full_unchanged','partial_applied','partial_unchanged'],true)) {
            [$scope,$state]=explode('_',$status,2);
            $where.=' AND status=? AND payload '.($scope==='full' ? 'NOT LIKE' : 'LIKE').' ?';
            array_push($params,$state,'%"unsupportedFields":["%');
        }
        elseif ($status!=='' && $status!=='attention') { $where.=' AND status=?';$params[]=$status; }
        $rows=$this->db->executeQuery('SELECT item_id,status,payload FROM '.self::ROW.' WHERE '.$where.' ORDER BY item_id LIMIT 21 OFFSET '.(20*(max(1,min(10000000,$page))-1)),$params)->fetchAllAssociative();
        $more=count($rows)>20;$view=[];
        foreach (array_slice($rows,0,20) as $row) {
            $item=(int)$row['item_id'];$d=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            $visible=$this->access->find($uid,$item);
            $parts=[];
            foreach ($visible ? ($d['destinations']??[]) : [] as $format=>$part) {
                $receipt=$this->documents->destinationState($uid,$id,$item,$format,$part['fileId']);
                if ($receipt===null) continue;
                $conversion = FileWriteOperation::fromDestination($format,$part) === FileWriteOperation::ConvertToCbz;
                $parts[]=$receipt+['format'=>$format,'selected'=>!isset($d['approvedFormats']) || in_array($format,$d['approvedFormats'],true),'conversion'=>$conversion,'differs'=>$conversion || $part['review']['before']!==$part['review']['after'],'needsRoles'=>!empty($part['review']['needsRoles']),'name'=>$part['name'],'before'=>$part['review']['before'],'after'=>$part['review']['after']];
            }
            $actions = [];
            if ($visible && $row['status'] === 'failed' && $run['phase'] === 'complete') $actions[] = 'retryItem';
            if ($visible && $run['phase'] === 'review') {
                if ($row['status'] === 'fields_needed') $actions[] = 'chooseFields';
                if (in_array(true, array_column($parts, 'needsRoles'), true)) $actions[] = 'chooseCredits';
            }
            $view[]=['allowedActions'=>$actions,'item'=>$item,'name'=>$visible ? ($d['name']??$visible['title']) : '', 'status'=>$row['status'],
                'knownEdits'=>$visible ? ($d['knownEdits'] ?? []) : [],'unsupportedFields'=>$visible ? ($d['unsupportedFields'] ?? []) : [],
                'values'=>$visible ? ($d['values']??[]) : [],'destinations'=>$parts,'reason'=>$d['reason']??'','reasonField'=>$d['reasonField']??'','reasonText'=>$this->archiveReason($d['reason']??'')];
        }
        $space=$this->db->executeQuery('SELECT SUM(backup_bytes) AS backup,MAX(stage_bytes) AS staging FROM '.self::ROW.' WHERE run_id=?',[$id])->fetchAssociative();
        $catalogue=(int)$this->db->executeQuery("SELECT COUNT(*) FROM *PREFIX*library_curation_rows WHERE job_id=? AND user_id=? AND status='applied'",[$id,$uid])->fetchOne();
        $pendingIndex=(int)$this->db->executeQuery('SELECT COUNT(*) FROM '.self::ROW.' s JOIN *PREFIX*library_items i ON i.id=s.item_id AND i.user_id=? WHERE s.run_id=? AND (i.search_index_version IS NULL OR i.search_index_version<>? OR i.author_sync_status=1 OR i.series_sync_status=1)',[$uid,$id,ItemDerivedIndex::SEARCH_INDEX_VERSION])->fetchOne();
        $partials=$settled ? array_map('intval',array_column($counts,'partial','status')) : [];
        $counts=array_map('intval',array_column($counts,'n','status'));
        if (!empty($counts['seed'])) {
            // Seeds are expanded from -1 downwards. Only the last chunk can be short.
            $last=$this->db->executeQuery('SELECT payload FROM '.self::ROW." WHERE run_id=? AND status='seed' ORDER BY item_id LIMIT 1",[$id])->fetchOne();
            if ($last !== false) {
                $key=$run['phase']==='complete' ? 'skipped' : 'queued';
                $counts[$key]=($counts[$key] ?? 0)+($counts['seed']-1)*self::SEED_SIZE+count(json_decode($last,true,64,JSON_THROW_ON_ERROR));
            }
            unset($counts['seed']);
        }
        $outcomes=$counts;
        foreach (['applied','unchanged'] as $key) {
            if (!empty($partials[$key])) {
                $outcomes[$key]-=$partials[$key];
                $outcomes['partial_'.$key]=$partials[$key];
            }
        }
        $exceptions=array_sum(array_intersect_key($counts,array_flip(['changed','conflict','unsupported','failed','fields_needed','recovery_required','restore_failed'])));
        if ($filingException) $exceptions=max(1,$exceptions);
        if (isset($first['providerPatch']) || isset($first['editBaseline']) || !empty($first['explicitEdit'])) {
            $catalogue=max($catalogue,array_sum($counts));
        }
        return ['allowedActions'=>$this->runActions($run, $counts, $first), 'catalogueApplied'=>$catalogue,'pendingIndex'=>$pendingIndex,'filing'=>$linkedJob,'exceptions'=>$exceptions,'freshApproval'=>$this->requiresFreshApproval($first),'providerRun'=>isset($first['providerPatch']),'catalogueWins'=>!empty($first['catalogueWins']),'fields'=>EpubMetadataWriter::historicalFields(),'id'=>$id,'phase'=>$run['phase'],'capacityWait'=>(int)$run['paused']===self::CAPACITY_WAIT,'paused'=>(bool)$run['paused'],'reason'=>$run['reason'],'more'=>$more,'rows'=>$view,
            'counts'=>$counts,'outcomes'=>array_filter($outcomes),'backupBytes'=>(int)$space['backup'],'stagingBytes'=>(int)$space['staging']];
    }

    private const ACTIVE_PHASES = ['edit_queued', 'manual_compare', 'previewing', 'applying', 'restoring'];

    private const RESTORABLE = "(status IN ('recovery_required','restore_failed') OR (status='applied' AND payload NOT LIKE '%\"verifiedWithoutUndo\":true%'))";

    private function restorable(): string {
        return OperationRetention::workingOnly() ? "status IN ('recovery_required','restore_failed')" : self::RESTORABLE;
    }

    private function runActions(array $run, array $counts, array $first): array {
        $phase = $run['phase'];
        $actions = [];
        if (in_array($phase, ['review', 'previewing'], true)) $actions[] = 'cancel';
        if (in_array($phase, self::ACTIVE_PHASES, true)) $actions[] = $run['paused'] ? 'resume' : 'pause';
        if ((int)$run['paused']===self::CAPACITY_WAIT) $actions[]='pause';
        if ($phase === 'review') $actions[] = 'approve';
        if ($phase === 'complete' && (!empty($counts['changed']) || !empty($counts['inaccessible'])) && !isset($first['providerPatch']) && !$this->requiresFreshApproval($first)) $actions[] = 'recheck';
        if ($phase === 'complete' && (!empty($counts['recovery_required']) || !empty($counts['failed']))) $actions[] = 'retry';
        if (in_array($phase, ['complete', 'restored'], true) && (!empty($counts['applied']) || !empty($counts['recovery_required']) || !empty($counts['restore_failed']))
            && $this->db->executeQuery('SELECT 1 FROM '.self::ROW.' WHERE run_id=? AND '.$this->restorable().' LIMIT 1',[$run['id']])->fetchOne()) $actions[] = 'restore';
        return $actions;
    }

    public function command(string $uid,string $id,string $action,array $destinations=[]): void {
        $this->exclusive($id,function () use($uid,$id,$action,$destinations) {
            $this->db->beginTransaction();
            try {
                // Appending another approved lookup chunk must serialize with restore and resume.
                $this->db->executeStatement('UPDATE '.self::RUN.' SET phase=phase WHERE id=? AND user_id=?', [$id,$uid]);
                $run=$this->run($uid,$id);$phase=$run['phase'];
                if ($action==='pause' || $action==='resume') {
                    if (!in_array($phase, self::ACTIVE_PHASES, true) || ((int)$run['paused']!==self::CAPACITY_WAIT && (bool)$run['paused'] !== ($action === 'resume'))) throw new \DomainException('invalid_transition');
                    $this->db->executeStatement('UPDATE '.self::RUN.' SET paused=?,reason=? WHERE id=?',[(int)($action==='pause'),'',$id]);
                } elseif ($action==='cancel' && in_array($phase,['previewing','review'],true)) {
                    $this->db->executeStatement('UPDATE '.self::ROW." SET status='skipped' WHERE run_id=? AND status IN ('queued','ready','conflict','fields_needed')", [$id]);
                    $this->db->executeStatement('UPDATE '.self::RUN." SET paused=0,reason='' WHERE id=?",[$id]);
                    $this->phase($id,'complete');
                } elseif ($action==='approve' && $phase==='review') {
                    $this->approveDestinations($id, $destinations);
                    $this->phase($id,'applying');
                } elseif ($action==='restore' && in_array($phase,['complete','restored'],true)) {
                    $n=$this->db->executeStatement('UPDATE '.self::ROW." SET status='restore_pending' WHERE run_id=? AND ".$this->restorable(),[$id]);
                    if (!$n) throw new \DomainException('nothing_to_restore');
                    $this->phase($id,'restoring');
                } elseif ($action==='retryItem' && $phase==='complete' && count($destinations)===1) {
                    $n=$this->db->executeStatement("UPDATE ".self::ROW." SET status='pending' WHERE run_id=? AND item_id=? AND status='failed'",[$id,(int)$destinations[0]]);
                    if (!$n) throw new \DomainException('nothing_to_retry');
                    $this->phase($id,'applying');
                } elseif ($action==='retry' && $phase==='complete') {
                    $n=$this->db->executeStatement('UPDATE '.self::ROW." SET status='pending' WHERE run_id=? AND status IN ('failed','recovery_required')",[$id]);
                    if (!$n) throw new \DomainException('nothing_to_retry');
                    $this->phase($id,'applying');
                } else throw new \DomainException('invalid_transition');
                $this->db->commit();
                if ($action !== 'pause') $this->workQueue?->wake('FileSyncJob');
            } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
        });
    }

    /** Called under the run lock and transaction. A selection belongs to this frozen preview. */
    private function approveDestinations(string $id, array $choices): void {
        $byItem = [];
        foreach ($choices as $choice) {
            if (!is_string($choice) || !preg_match('/^([1-9][0-9]*):(epub|pdf|opf|cbz|cbr)$/D', $choice, $match)) {
                throw new \InvalidArgumentException('invalid_destination');
            }
            $byItem[(int)$match[1]][$match[2]] = true;
        }

        $ready = $this->db->executeStatement('UPDATE '.self::ROW." SET status='pending' WHERE run_id=? AND status='ready'", [$id]);
        foreach ($byItem as $item => $formats) {
            $json = $this->db->executeQuery('SELECT payload FROM '.self::ROW." WHERE run_id=? AND item_id=? AND status='conflict'", [$id, $item])->fetchOne();
            if ($json === false) throw new \DomainException('invalid_destination');
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            foreach (array_keys($formats) as $format) {
                $part = $data['destinations'][$format] ?? null;
                if (!$part || !empty($part['review']['needsRoles']) || (FileWriteOperation::fromDestination($format,$part) !== FileWriteOperation::ConvertToCbz && $part['review']['before'] === $part['review']['after'])) throw new \DomainException('invalid_destination');
            }
            $data['approvedFormats'] = array_keys($formats);
            $this->save($id, $item, 'pending', $data);
        }
        if (!$ready && !$byItem) throw new \DomainException('nothing_to_apply');
        $this->db->executeStatement('UPDATE '.self::ROW." SET status='skipped' WHERE run_id=? AND status='conflict'", [$id]);
    }

    private function phase(string $id,string $phase): void {
        $this->db->executeStatement('UPDATE '.self::RUN.' SET phase=?,paused=0,reason=? WHERE id=?',[$phase,'',$id]);
    }

    public function advance(string $uid,string $id): void {
        $this->exclusive('worker',fn()=>$this->exclusive($id,fn()=>$this->step($uid,$id)));
    }

    /** Inspect and write only the book whose move the reader just approved. */
    public function advanceForFiling(string $uid, string $id, int $item): void {
        $this->exclusive('worker', fn() => $this->exclusive($id, function () use ($uid, $id, $item) {
            // Approved edits can need one comparison and one write.
            for ($phase = 0; $phase < 2; $phase++) {
                $this->step($uid, $id, $item);
            }
        }));
    }

    /** Recompare a pre-cutover approval in place. A sidecar-only approval never authorizes writing a publication. */
    private function migratedComparison(string $uid,int $item,array &$data): ?string {
        if (isset($data['shelfEpoch']) || isset($data['expectedShelfEpoch'])) return null;
        $policy=ManagedShelfEvents::embeddedPolicy($this->db,$uid,$item);
        if (!$policy || !str_starts_with($policy['sync_mode'],'books-')) return null;
        if ($policy['sync_mode']==='books-import') throw new \DomainException('review_changed');
        $frozen=$data['destinations'] ?? null;
        $original=$frozen ?? $data['source'] ?? [];
        if (isset($data['providerSource']) && !$frozen) {
            $data['shelfEpoch']=$policy['id'].':'.$policy['sync_epoch'];
            return null; // inspectProvider verifies the frozen source and catalogue revision.
        }
        $primary=array_diff_key($original,['opf'=>true]);
        if (count($primary)!==1) throw new \DomainException('no_writable_edits');
        $format=array_key_first($primary);
        if (isset($data['approvedFormats']) && !in_array($format,$data['approvedFormats'],true)) throw new \DomainException('no_writable_edits');
        $data['shelfEpoch']=$policy['id'].':'.$policy['sync_epoch'];
        if (isset($data['source'])) $data['source']=array_intersect_key($data['source'],$primary);
        if (!$frozen) return null; // The normal edit comparison validates the saved Files id, path, size, ETag and catalogue revision.
        $part=$primary[$format];
        $review=isset($data['providerPatch']) ? $this->documents->inspectProvider($uid,$item,$data)
            : $this->documents->inspect($uid,$item,$data['fields'],isset($data['source']) ? $data : null,$data['creditRoles'] ?? null,
                FileWriteOperation::fromRun($data),refreshParents:!empty($data['refreshParents']),embeddedOnly:true,expectedRevision:$data['revision']);
        if (($review['status'] ?? '')==='unsupported') { $data=array_replace($data,$review); return 'unsupported'; }
        $current=$review['destinations'][$format] ?? throw new \DomainException('source_changed');
        foreach (['fileId','path','etag','hash','size'] as $key) if ($part[$key]!==$current[$key]) throw new \DomainException('source_changed');
        unset($data['approvedFormats'],$data['comicSidecarOnly']);
        $data=array_replace($data,$review);
        $data['embeddedOnly']=true;
        if (!$review['bytes']) return 'unchanged';
        $data['destinations'][$format]['comparison']='conflict';
        return 'conflict'; // A new decision is bound to the embedded-only comparison.
    }

    private function step(string $uid,string $id,?int $onlyItem=null): void {
        $run=$this->run($uid,$id);
        if ($run['paused']) return;
        $phase=$run['phase'];
        $edit = $phase === 'edit_queued';
        $status=match($phase){'previewing','manual_compare','edit_queued'=>'queued','applying'=>'pending','restoring'=>'restore_pending',default=>null};
        if (!$status) return;
        if ($onlyItem !== null && !$edit && $phase !== 'applying') return;
        $query = 'SELECT item_id,payload FROM '.self::ROW.' WHERE run_id=? AND status=?';
        $params = [$id, $status];
        if ($onlyItem !== null) {
            $query .= ' AND item_id=?';
            $params[] = $onlyItem;
        }
        $row=$this->db->executeQuery($query.' ORDER BY item_id LIMIT 1',$params)->fetchAssociative();
        if (!$row && $onlyItem !== null) return;
        if (!$row) {
            if ($phase==='previewing' || $phase==='manual_compare') {
                $seed=$this->db->executeQuery("SELECT item_id,payload FROM ".self::ROW." WHERE run_id=? AND status='seed' ORDER BY item_id DESC LIMIT 1",[$id])->fetchAssociative();
                if ($seed) {
                    $this->db->beginTransaction();
                    try {
                        foreach (json_decode($seed['payload'],true,64,JSON_THROW_ON_ERROR) as $seedRow) {
                            [$item,$fields] = $seedRow;
                            $initial = match ($fields) { null => 'fields_needed', [] => 'unsupported', default => 'queued' };
                            $this->insert($id,$item,$initial,['knownEdits'=>$seedRow[8] ?? [],'catalogueWins'=>$seedRow[7] ?? false,'refreshParents'=>$seedRow[3] ?? false,'embeddedOnly'=>$seedRow[4] ?? false,'snapshotRevision'=>$seedRow[5] ?? null,'expectedShelfEpoch'=>$seedRow[6] ?? null,'operation'=>FileWriteOperation::fromSeed($seedRow)->value,'fields'=>$fields, 'reason'=>$fields === [] ? 'no_writable_edits' : '']);
                        }
                        $this->db->executeStatement('DELETE FROM '.self::ROW.' WHERE run_id=? AND item_id=?',[$id,$seed['item_id']]);
                        $this->db->commit();
                    } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
                    return;
                }
            }
            $finishedPreview = $phase === 'previewing' && !empty($this->firstPayload($id)['embeddedOnly'])
                && !$this->db->executeQuery('SELECT 1 FROM '.self::ROW." WHERE run_id=? AND status IN ('ready','conflict','fields_needed') LIMIT 1",[$id])->fetchOne();
            $next = match ($phase) {
                'previewing' => $finishedPreview ? 'complete' : 'review',
                'manual_compare' => 'applying',
                'applying' => $this->db->executeQuery('SELECT 1 FROM '.self::ROW." WHERE run_id=? AND status IN ('conflict','fields_needed') LIMIT 1", [$id])->fetchOne() ? 'review' : 'complete',
                'restoring' => 'restored',
                default => 'complete',
            };
            if ($phase === 'applying' && $next === 'complete') {
                // Serialize with appends and recheck after holding the run row lock.
                $this->db->beginTransaction();
                try {
                    $this->db->executeStatement('UPDATE '.self::RUN.' SET phase=phase WHERE id=?', [$id]);
                    if (!$this->db->executeQuery('SELECT 1 FROM '.self::ROW." WHERE run_id=? AND status='pending' LIMIT 1", [$id])->fetchOne()) $this->phase($id, $next);
                    $this->db->commit();
                } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
                return;
            }
            $this->phase($id, $next);
            return;
        }
        $item=(int)$row['item_id'];$data=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        try {
            $migrated=($edit || $phase==='applying') ? $this->migratedComparison($uid,$item,$data) : null;
            if ($migrated!==null) {
                $status=$migrated;
                $this->db->executeStatement('UPDATE '.self::ROW.' SET backup_bytes=?,stage_bytes=? WHERE run_id=? AND item_id=?',[$data['bytes'],$data['stagingBytes'],$id,$item]);
            } elseif ($phase==='previewing' || $phase==='manual_compare' || $edit) {
                if (isset($data['expectedShelfEpoch'])) {
                    $policy=ManagedShelfEvents::savePolicy($this->db,$uid,$item);
                    if (!$policy || $policy['id'].':'.$policy['sync_epoch']!==$data['expectedShelfEpoch'] || !ShelfDirection::publishes($policy['sync_mode'])) {
                        throw new \DomainException('review_changed');
                    }
                }
                $data = array_replace($data, $this->documents->inspect($uid, $item, $data['fields'], $edit ? $data : null,null,FileWriteOperation::fromRun($data),refreshParents:!empty($data['refreshParents']),embeddedOnly:!empty($data['embeddedOnly']),expectedRevision:$data['snapshotRevision'] ?? null,catalogueWins:!empty($data['catalogueWins'])));
                if (isset($data['expectedShelfEpoch']) && ($data['shelfEpoch'] ?? null)!==$data['expectedShelfEpoch']) throw new \DomainException('review_changed');
                $status=$data['status'];
                if ($phase === 'manual_compare' && $status === 'ready') $status = 'pending';
                if (!$edit) $this->db->executeStatement('UPDATE '.self::ROW.' SET backup_bytes=?,stage_bytes=? WHERE run_id=? AND item_id=?',[$data['bytes'],$data['stagingBytes'],$id,$item]);
            } elseif ($phase === 'applying' && (isset($data['providerPatch']) || !empty($data['primaryOnly']) || !empty($data['explicitEdit'])) && !isset($data['destinations'])) {
                $inspection = isset($data['providerPatch']) ? $this->documents->inspectProvider($uid,$item,$data) : $this->documents->inspect($uid,$item,$data['fields'],$data,null,FileWriteOperation::fromRun($data));
                $data = array_replace($data, $inspection);
                $status = $data['bytes'] ? 'pending' : 'unchanged';
                foreach ($data['destinations'] as $part) if (!empty($part['review']['needsRoles'])) throw new \DomainException('ambiguous_credits');
                $this->db->executeStatement('UPDATE '.self::ROW.' SET backup_bytes=?,stage_bytes=? WHERE run_id=? AND item_id=?', [$data['bytes'],$data['stagingBytes'],$id,$item]);
            } else {
                $verified=[];
                $this->documents->execute($uid,$id,$item,$data,$phase==='restoring',$destination,$verified);
                if ($verified) $data['verifiedFiles']=$verified;
                $status=$phase==='restoring'?'restored':'applied';
            }
            unset($data['capacityWait']);
            if ($status!=='unsupported') unset($data['reason']);
        } catch (\OCP\Lock\LockedException|\OCP\DB\Exception|\Doctrine\DBAL\Exception|\PDOException $e) { throw $e; }
        catch (\Throwable $e) {
            $reason=$e instanceof \OCP\Files\NotPermittedException || $e instanceof \OCP\Files\NotFoundException || $e instanceof \OutOfBoundsException ? 'access_changed' : $e->getMessage();
            if ($e instanceof \OCA\Library\Exception\SyncCapacityException) {
                $this->db->beginTransaction();
                try {
                    $pending=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                    $pending['capacityWait']=['reason'=>$reason,'bytes'=>$e->bytes,'retain'=>$e->retain];
                    $this->db->executeStatement('UPDATE '.self::ROW.' SET payload=? WHERE run_id=? AND item_id=?',
                        [json_encode($pending,JSON_THROW_ON_ERROR),$id,$item]);
                    $this->db->executeStatement('UPDATE '.self::RUN.' SET paused=?,reason=? WHERE id=?',[self::CAPACITY_WAIT,$reason,$id]);
                    $this->db->commit();
                } catch (\Throwable $error) { $this->db->rollBack(); throw $error; }
                return;
            }
            if ($e instanceof \OCA\Library\WriteBack\ComplexMetadataException) $data['reasonField']=$e->field;
            $data['reason']=preg_match('/^[a-z_]{1,60}$/D',$reason) ? $reason : 'file_unavailable';
            $status=match(true) {
                $phase==='restoring'=>'restore_failed',
                $phase==='applying' && $this->documents->hasWritten($uid,$id,$item,$data)=>'recovery_required',
                !empty($data['embeddedOnly']) && in_array($reason,['metadata_changed','review_changed'],true)=>'changed',
                !empty($data['embeddedOnly']) && in_array($reason,['access_changed','storage_not_supported','read_only','not_found'],true)=>'inaccessible',
                in_array($phase, ['previewing','manual_compare'], true)=>'unsupported',
                in_array($reason,['metadata_changed','source_changed','preview_expired','review_changed','access_changed','ambiguous_sidecar','shared_sidecar','storage_not_supported'],true)=>'changed',
                $edit || str_starts_with($reason,'pdf_') || in_array($reason,['complex_metadata','ambiguous_credits','unsupported_format','protected_epub','protected_pdf'],true)=>'unsupported',
                default=>'failed'
            };
        }
        $release=[];
        $this->db->beginTransaction();
        try {
            if ($edit) {
                if (!$this->replaceQueuedEdit($id, $item, $row['payload'], $status === 'ready' ? 'pending' : $status, $data)) {
                    $this->db->rollBack();
                    return;
                }
                $this->phase($id, match ($status) { 'ready' => 'applying', 'conflict' => 'review', default => 'complete' });
            }
            $context = ['runId'=>$id, 'fields'=>$data['fields'] ?? [], 'revision'=>$data['revision'] ?? '', 'catalogueEventId'=>$data['catalogueEventId'] ?? null];
            if (isset($data['reason'])) {
                // Keep a group-level failure when destination checks have not started.
                $failureKey = $phase.':'.$status.':'.($destination['format'] ?? 'book');
                if (($data['historyFailures'][$failureKey] ?? null) !== $data['reason']) {
                    $this->history?->sourceWrite($uid, $item, $id, $status, [], $context + ($destination ?? []) + ['reason'=>$data['reason']], 'file_check');
                    $data['historyFailures'][$failureKey] = $data['reason'];
                }
            } elseif (in_array($phase, ['previewing','manual_compare','edit_queued'], true)) {
                foreach ($data['destinations'] as $format=>$part) {
                    $this->history?->sourceWrite($uid, $item, $id, $part['comparison'], $part['review'],
                        $context + ['format'=>$format, 'name'=>$part['name']], 'file_check');
                }
            }
            if (in_array($status,['applied','restored'],true)) {
                $release=$this->documents->acknowledgeRecovery($uid,$id,$item,$data,$status==='restored');
                if ($release) $data['verifiedWithoutUndo']=true;
            }
            $this->save($id,$item,$edit && $status === 'ready' ? 'pending' : $status,$data);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        if ($release) $this->documents->releaseAcknowledged($uid,$release);
    }

    /** Recheck a bounded, rotating page during scheduled queue recovery, without opening book files. */
    public function recoverCapacity(): int {
        $config=\OCP\Server::get(\OCP\IConfig::class);
        $cursor=$config->getAppValue('library','file_sync_capacity_cursor','');
        $list=fn(string $after)=>$this->db->executeQuery('SELECT id,user_id,reason FROM '.self::RUN.' WHERE paused=? AND id>? ORDER BY id LIMIT 32',
            [self::CAPACITY_WAIT,$after])->fetchAllAssociative();
        $waiting=$list($cursor);
        if (!$waiting && $cursor!=='') $waiting=$list('');
        $next=count($waiting)===32 ? end($waiting)['id'] : '';
        if ($next!==$cursor) $config->setAppValue('library','file_sync_capacity_cursor',$next);
        // Reclaim expired backups once per affected owner, before taking any waiting-run locks.
        $owners=[];
        foreach ($waiting as $candidate) if ($candidate['reason']==='backup_budget') $owners[$candidate['user_id']]=true;
        foreach (array_keys($owners) as $owner) \OCP\Server::get(WriteBackService::class)->expire((string)$owner);
        $released=0;
        $observations=[];
        foreach ($waiting as $candidate) {
            $id=$candidate['id']; $uid=$candidate['user_id'];
            try {
                $released+=$this->exclusive($id,function() use($uid,$id,&$observations): int {
                    $run=$this->run($uid,$id);
                    if ((int)$run['paused']!==self::CAPACITY_WAIT) return 0;
                    $state=match($run['phase']) {
                        'previewing','manual_compare','edit_queued'=>'queued','applying'=>'pending','restoring'=>'restore_pending',default=>null,
                    };
                    if ($state===null) return 0;
                    $raw=$this->db->executeQuery('SELECT payload FROM '.self::ROW.' WHERE run_id=? AND status=? ORDER BY item_id LIMIT 1',[$id,$state])->fetchOne();
                    $wait=$raw===false ? null : (json_decode($raw,true,64,JSON_THROW_ON_ERROR)['capacityWait'] ?? null);
                    if ($wait!==null && !$this->documents->capacityAvailable($uid,$wait,$observations)) return 0;
                    return $this->db->executeStatement("UPDATE ".self::RUN." SET paused=0,reason='' WHERE user_id=? AND id=? AND paused=?",[$uid,$id,self::CAPACITY_WAIT]);
                });
            } catch (\OCP\Lock\LockedException) { continue; }
        }
        return $released;
    }

    /** Give the oldest saved edit and the oldest bulk run a turn before checking the time budget. */
    public function background(int $roundLimit=PHP_INT_MAX): int {
        $processed=0;
        $deadline=microtime(true)+20;
        for ($round=0; $round<$roundLimit; $round++) {
            $before=$processed;
            foreach (["phase='edit_queued'", "phase IN ('previewing','manual_compare','applying','restoring')"] as $lane=>$eligible) {
                $runs=$this->db->executeQuery('SELECT id,user_id FROM '.self::RUN." WHERE paused=0 AND $eligible ORDER BY created_at,id LIMIT 4")->fetchAllAssociative();
                foreach ($runs as $run) {
                    $id=$run['id'];
                    $uid=$run['user_id'];
                    try {
                        $this->exclusive('worker',fn()=>$this->exclusive($id,function () use ($uid,$id,$lane) {
                            $savedEdit=$lane===0 && $this->run($uid,$id)['phase']==='edit_queued';
                            $this->step($uid,$id);
                            // A saved edit has one book. Finish its approved write in the same turn if comparison allows it.
                            if ($savedEdit && $this->run($uid,$id)['phase']==='applying') $this->step($uid,$id);
                        }));
                        $processed++;
                        break;
                    } catch (\OCP\Lock\LockedException) {
                        continue;
                    }
                }
            }
            if ($before===$processed || microtime(true)>=$deadline) break;
        }
        return $processed;
    }
}
