<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

/** Offline discovery proposals. Only explicit owner decisions change discovery settings. */
final class SubjectProposals {
    public function __construct(private IDBConnection $db, private SubjectTopics $topics, private MetadataValueMappingService $mappings) {}

    private function normalize(array $row): array {
        $kind = $row['kind'] ?? '';
        $source = SubjectTopics::label($row['source'] ?? '');
        $target = SubjectTopics::label($row['target'] ?? '');
        if (!in_array($kind,['equivalent','broader','review'],true) || $source === '' || $target === '' ||
            mb_strtolower($source) === mb_strtolower($target)) throw new \InvalidArgumentException('invalid_proposal');
        return ['kind'=>$kind,'source'=>$source,'target'=>$target];
    }

    private function key(array $value): string {
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));
    }

    private function evidence(string $uid, array $row): array {
        $source = $row['source'];
        $target = $row['target'];
        $lower = mb_strtolower($source);
        $upper = mb_strtolower($target);
        $keys = $row['kind'] === 'broader' ? $this->topics->sources($uid,$source) : [$lower];
        $marks = implode(',',array_fill(0,count($keys),'?'));
        $where = " FROM *PREFIX*library_item_facets f JOIN *PREFIX*library_items i ON i.id=f.item_id AND i.user_id=f.user_id
            WHERE f.user_id=? AND f.facet_type='subject' AND f.normalized_value IN ($marks)";
        $args = [$uid,...$keys];
        $count = (int)$this->db->executeQuery('SELECT COUNT(DISTINCT i.id)'.$where,$args)->fetchOne();
        $books = $this->db->executeQuery('SELECT DISTINCT i.id,i.title'.$where.' ORDER BY i.id LIMIT 8',$args)->fetchAllAssociative();
        $problem = '';
        $graph = $this->topics->graph($uid);
        $alias = $this->topics->aliases($uid)[$lower] ?? null;
        $direct = false;
        foreach ($graph as $edge) {
            if (mb_strtolower($edge['child']) === $lower && mb_strtolower($edge['parent']) === $upper) $direct = true;
        }
        $impact = [];
        if ($row['kind'] === 'broader') {
            if ($direct) $problem = 'already_linked';
            if (isset(SubjectTopics::descendants($graph,$source)[$upper])) $problem = 'subject_cycle';
            if ($alias !== null || $this->topics->canonical($uid,$target) !== $target) $problem = 'mapped_label';
        } elseif ($row['kind'] === 'equivalent') {
            $impact = $this->topics->mergeImpact($uid,[$source],$target);
            if (!$count) $problem = 'no_recorded_subject';
            if ($alias !== null || $this->topics->canonical($uid,$target) !== $target) $problem = 'mapped_label';
            if (isset(SubjectTopics::descendants($graph,$source)[$upper]) || isset(SubjectTopics::descendants($graph,$target)[$lower])) $problem='subject_cycle';
        } elseif (!$count) $problem = 'no_recorded_subject';
        return ['impact'=>$impact,'count'=>$count,'books'=>$books,'problem'=>$problem,'alias'=>$alias,'direct'=>$direct];
    }

    public function preview(string $uid, array $input): array {
        $row = $this->normalize($input);
        $key = $this->key($row);
        $saved = $this->db->executeQuery('SELECT decision FROM *PREFIX*library_topic_decisions WHERE user_id=? AND proposal_key=?',[$uid,$key])->fetchOne();
        $evidence = $this->evidence($uid,$row);
        return $row + $evidence + ['key'=>$key, 'decision'=>$saved ?: '', 'token'=>$this->key([$row,$evidence,$saved])];
    }

    public function decide(string $uid, array $input, string $action, string $token): array {
        if (!in_array($action,['approve','reject','undo'],true)) throw new \InvalidArgumentException('invalid_decision');
        return $this->topics->transaction($uid,function () use($uid,$input,$action,$token) {
            $row = $this->normalize($input);
            $preview = $this->preview($uid,$row);
            if ($preview['decision'] === $action) return $preview;
            if ($preview['token'] !== $token) throw new \DomainException('stale_proposal');
            if ($action === 'undo') {
                if (!$preview['decision']) throw new \DomainException('stale_proposal');
                if ($preview['decision'] === 'approve') {
                    if ($row['kind'] === 'broader') {
                        if (!$preview['direct']) throw new \DomainException('stale_proposal');
                        $this->topics->changeLocked($uid,$row['source'],$row['target'],true);
                    } elseif ($row['kind'] === 'equivalent') {
                        if ($preview['alias'] !== $row['target']) throw new \DomainException('stale_proposal');
                        $this->mappings->remove($uid,'subject',hash('sha256','metadata-value-v1:subject:'.$row['source']));
                    }
                }
                $this->db->executeStatement('DELETE FROM *PREFIX*library_topic_decisions WHERE user_id=? AND proposal_key=?',[$uid,$preview['key']]);
            } else {
                if ($preview['decision']) throw new \DomainException('stale_proposal');
                if ($action === 'approve') {
                    if ($preview['problem']) throw new \DomainException($preview['problem']);
                    if ($row['kind'] === 'broader') $this->topics->changeLocked($uid,$row['source'],$row['target'],false);
                    if ($row['kind'] === 'equivalent') $this->mappings->save($uid,'subject',$row['source'],$row['target']);
                }
                $this->db->insertIfNotExist('*PREFIX*library_topic_decisions',['user_id'=>$uid,'proposal_key'=>$preview['key'],'decision'=>$action,'payload'=>json_encode($row,JSON_THROW_ON_ERROR)],['user_id','proposal_key']);
            }
            $this->topics->invalidate($uid);
            return $this->preview($uid,$row);
        });
    }
}
