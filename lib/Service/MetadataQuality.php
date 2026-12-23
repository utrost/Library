<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\{IConfig,IDBConnection};

final class MetadataQuality {
    public const CORE = ['author','subject','date','updates','refile'];
    public const OPTIONAL = ['language','outside','early','series','ocr','unassessed','title','cover'];
    private const KEEPABLE = ['outside','early','series','title','cover','refile'];
    private const PAGE = 25;

    public function __construct(private IDBConnection $db, private IConfig $config, private CatalogueQueryService $catalogue,
        private RootService $roots, private InferenceBatchService $batches, private QualityFiling $filing, private ItemService $items) {}

    private function profileKey(int $root): string { return 'quality.profile.'.$root; }
    private function checkRoot(string $uid, int $root): void {
        if ($root !== 0 && !in_array($root,array_map('intval',array_column($this->roots->listRoots($uid),'id')),true)) {
            throw new \OutOfBoundsException('shelf');
        }
    }
    private function profile(string $uid, int $root): array {
        $value = $this->config->getUserValue($uid,'library',$this->profileKey($root),'');
        if ($value === '' && $root !== 0) return $this->profile($uid,0);
        return $value === '' ? ['pins'=>[], 'languages'=>'', 'cutoff'=>1700] : json_decode($value,true,flags:JSON_THROW_ON_ERROR);
    }
    public function saveProfile(string $uid, int $root, array $pins, string $languages, int $cutoff): array {
        $this->checkRoot($uid,$root);
        if (!array_is_list($pins) || count($pins)>count(self::OPTIONAL) || array_filter($pins,fn($p)=>!in_array($p,self::OPTIONAL,true))
            || $cutoff<1 || $cutoff>9999 || strlen($languages)>256) throw new \InvalidArgumentException('settings');
        $languages = trim($languages) === '' ? '' : LanguageNormalizer::reviewedCodes($languages);
        if (in_array('outside',$pins,true) && $languages==='') throw new \InvalidArgumentException('languages');
        $profile = ['pins'=>array_values(array_unique($pins)), 'languages'=>$languages, 'cutoff'=>$cutoff];
        $this->config->setUserValue($uid,'library',$this->profileKey($root),json_encode($profile,JSON_THROW_ON_ERROR));
        return $profile;
    }

    private function scope(string $uid,array $scope): IQueryBuilder {
        $rules = [];
        $formats = (string)($scope['formats'] ?? '');
        if ($formats !== '') {
            $values = preg_split('/[\s,;]+/',strtolower(trim($formats)),-1,PREG_SPLIT_NO_EMPTY);
            if (!$values || count($values)>32 || array_filter($values,fn($v)=>!preg_match('/^[a-z0-9]{1,16}$/D',$v))) throw new \InvalidArgumentException('formats');
            $rules[] = ['field'=>'format','op'=>($scope['formatMode'] ?? '')==='none' ? 'none' : 'any','values'=>$values];
        }
        foreach (['type','folder'] as $field) {
            $value = trim((string)($scope[$field] ?? ''));
            if (mb_strlen($value)>512) throw new \InvalidArgumentException($field);
            if ($value!=='') $rules[] = ['field'=>$field,'op'=>$field==='folder' ? 'within' : 'exact','values'=>[$value]];
        }
        $query=$this->catalogue->qualityScope($uid,$rules);
        $root=(int)($scope['root'] ?? 0);
        if ($root) $query->andWhere($query->expr()->eq('f.root_id',$query->createNamedParameter($root,IQueryBuilder::PARAM_INT)));
        return $query;
    }

    /** Normalize distinct stored labels once, including legacy names and regional variants. */
    private function outside(IQueryBuilder $query, IQueryBuilder $distinct, string $languages): string {
        $preferred = explode('; ', $languages);
        $result=$distinct->select('i.language')->groupBy('i.language')->executeQuery();
        $outside=[];
        try {
            while ($row=$result->fetch()) {
                $raw=trim((string)$row['language']);
                if ($raw==='') continue;
                $codes=[];
                foreach (preg_split('/[;,\r\n]+/u',$raw,-1,PREG_SPLIT_NO_EMPTY) as $token) {
                    $normalized=LanguageNormalizer::normalize($token) ?? trim($token);
                    $codes[]=$normalized;
                    $codes[]=explode('-',$normalized,2)[0];
                }
                if (!array_intersect($codes,$preferred)) $outside[]=$row['language'];
            }
        } finally { $result->closeCursor(); }
        return $outside ? 'i.language IN ('.$query->createNamedParameter($outside,IQueryBuilder::PARAM_STR_ARRAY).')' : '1=0';
    }

    private function conditions(string $uid,IQueryBuilder $query,array $keys,array $profile,array $series,array $scope): array {
        $predicates=[];
        foreach ($keys as $key) {
            $rule=fn($field,$op,$values=[])=>$this->catalogue->qualityPredicate($query,$uid,$field,$op,$values);
            $predicates[$key]=match($key) {
                'author'=>$rule('creator','missing'), 'subject'=>$rule('subject','missing'), 'date'=>$rule('publicationDate','missing'),
                'updates'=>'i.quality_scanner=TRUE', 'language'=>$rule('language','missing'),
                'outside'=>$profile['languages']!=='' ? $this->outside($query,$this->scope($uid,$scope),$profile['languages']) : '1=0',
                'early'=>$rule('year','lt',[sprintf('%04d',$profile['cutoff'])]),
                'series'=>$series ? 'i.id IN ('.implode(',',array_keys($series)).') AND ('.$rule('seriesId','missing').')' : '1=0',
                'refile'=>'qf.item_id IS NOT NULL',
                'ocr'=>"LOWER(f.extension)='pdf' AND oq.quality='needs_ocr'",
                'unassessed'=>"LOWER(f.extension)='pdf' AND COALESCE(oq.quality,'unchecked')='unchecked'",
                'title'=>$rule('titleFromFilename','yes'), 'cover'=>$rule('coverReview','yes'),
            };
        }
        return $predicates;
    }

    private function project(IQueryBuilder $query,bool $filing=false): IQueryBuilder {
        $query->select('i.id','i.title','i.publication_date','i.language','i.cover_revision','i.series_number','f.cached_path','f.root_id','f.etag')
            ->selectAlias('r.path','root_path');
        if ($filing) $query->selectAlias('qf.target_path','filing_target')->selectAlias('qf.context','filing_context');
        return $query;
    }

    private function evidence(string $key,array $row,array $profile,array $series): string {
        $value=match($key) {
            'early'=>[$row['publication_date'],$profile['cutoff']], 'outside'=>[$row['language'],$profile['languages']],
            'series'=>[$row['title'],$row['cached_path'],$series[$row['id']] ?? null],
            'refile'=>[$row['cached_path'],$row['filing_target'] ?? null], 'cover'=>[$row['cover_revision']], 'title'=>[$row['title'],$row['cached_path']], default=>[],
        };
        return hash('sha256',json_encode([$key,$row['etag'],$value],JSON_THROW_ON_ERROR));
    }

    /** Verify previously accepted evidence against the current row before suppressing a finding. */
    private function kept(string $uid,array $scope,array $keys,array $profile,array $series): array {
        $keys=array_intersect($keys,self::KEEPABLE);
        if (!$keys) return [];
        $rows=$this->db->executeQuery("SELECT configkey,configvalue FROM *PREFIX*preferences WHERE userid=? AND appid=? AND configkey LIKE 'quality.keep.%'",[$uid,'library']);
        $saved=[];
        try {
            while ($row=$rows->fetch()) {
                $parts=explode('.',$row['configkey']);
                if (count($parts)===4 && in_array($parts[2],$keys,true)) $saved[(int)$parts[3]][$parts[2]]=$row['configvalue'];
            }
        } finally { $rows->closeCursor(); }
        $kept=[];
        foreach (array_chunk(array_keys($saved),500) as $ids) {
            $subset=$this->scope($uid,$scope);
            if (in_array('refile',$keys,true)) $this->joinFiling($subset);
            $subset=$this->project($subset,in_array('refile',$keys,true))->andWhere('i.id IN ('.implode(',',$ids).')')->executeQuery();
            try {
                while ($row=$subset->fetch()) foreach ($saved[$row['id']] as $key=>$token) {
                    if (hash_equals($token,$this->evidence($key,$row,$profile,$series))) $kept[$key][]=(int)$row['id'];
                }
            } finally { $subset->closeCursor(); }
        }
        return $kept;
    }

    private function joinFiling(IQueryBuilder $base): void {
        $base->leftJoin('r','library_quality_filing','qf',
            'qf.item_id=i.id AND qf.user_id=i.user_id AND qf.root_id=f.root_id AND qf.file_id=f.file_id AND qf.source_path=f.cached_path AND qf.rule_generation=r.filing_generation AND r.enabled=TRUE');
    }

    public function read(string $uid,array $scope,string $queue='',int $page=1,int $onlyId=0): array {
        $root=(int)($scope['root'] ?? 0);
        $this->checkRoot($uid,$root);
        $profile=$this->profile($uid,$root);
        $keys=[...self::CORE,...$profile['pins']];
        if ($queue!=='' && !in_array($queue,$keys,true)) throw new \InvalidArgumentException('queue');
        if ($page<1 || $page>1000000) throw new \InvalidArgumentException('page');
        $base=$this->scope($uid,$scope);
        $active=$queue==='' ? $keys : [$queue];
        $series=in_array('series',$active,true) ? QualitySeriesCandidates::find($this->scope($uid,$scope)) : [];
        if (in_array('refile',$active,true)) $this->joinFiling($base);
        $kept=$this->kept($uid,$scope,$active,$profile,$series);
        if (array_intersect(['ocr','unassessed'],$active)) {
            $base->leftJoin('f','library_ocr_state','oq','oq.user_id=i.user_id AND oq.item_id=i.id AND oq.etag=f.etag AND oq.file_id=f.file_id');
        }
        $conditions=$this->conditions($uid,$base,$active,$profile,$series,$scope);
        foreach ($kept as $key=>$ids) $conditions[$key]='('.$conditions[$key].') AND i.id NOT IN ('.implode(',',$ids).')';
        if ($queue==='') {
            $terms=[]; $bits=[];
            foreach ($keys as $index=>$key) {
                $bit=1<<$index;
                $bits[$key]=$bit;
                $terms[]='CASE WHEN ('.$conditions[$key].') THEN '.$bit.' ELSE 0 END';
            }
            $base->select('f.root_id')->selectAlias($base->createFunction(implode(' + ',$terms)),'finding_mask')
                ->selectAlias($base->createFunction('COUNT(*)'),'books')->groupBy('f.root_id')->addGroupBy('finding_mask');
            $hasOcr=(bool)array_intersect(['ocr','unassessed'],$keys);
            if ($hasOcr) {
                $base->selectAlias($base->createFunction("SUM(CASE WHEN LOWER(f.extension)='pdf' THEN 1 ELSE 0 END)"),'pdfs')
                    ->selectAlias($base->createFunction("SUM(CASE WHEN LOWER(f.extension)='pdf' AND oq.quality IN ('needs_ocr','needs_review','looks_usable') THEN 1 ELSE 0 END)"),'assessed');
            }
            $result=$base->executeQuery();
            $counts=array_fill_keys($keys,0); $total=$pdfs=$assessed=0; $byShelf=[];
            try {
                while ($row=$result->fetch()) {
                    $n=(int)$row['books']; $mask=(int)$row['finding_mask'];
                    if ($mask) $total+=$n;
                    foreach ($bits as $key=>$bit) if ($mask & $bit) $counts[$key]+=$n;
                    if ($mask & $bits['subject']) $byShelf[$row['root_id']]=($byShelf[$row['root_id']] ?? 0)+$n;
                    $pdfs+=(int)($row['pdfs'] ?? 0); $assessed+=(int)($row['assessed'] ?? 0);
                }
            } finally { $result->closeCursor(); }
            $roots=array_map(static fn($r)=>['id'=>(int)$r['id'],'label'=>$r['label'] ?: $r['path'],'path'=>$r['path']],$this->roots->listRoots($uid));
            return compact('total','counts','profile','roots','byShelf','pdfs','assessed');
        }
        $this->project($base,$queue==='refile')->andWhere('('.$conditions[$queue].')');
        if ($onlyId) $base->andWhere('i.id='.(int)$onlyId);
        $result=$base->orderBy($queue==='series' ? 'f.cached_path' : 'i.title','ASC')->addOrderBy('i.id','ASC')
            ->setFirstResult(($page-1)*self::PAGE)->setMaxResults(self::PAGE+1)->executeQuery();
        try { $rows=$result->fetchAll(); } finally { $result->closeCursor(); }
        $more=count($rows)>self::PAGE;
        if ($more) array_pop($rows);
        $items=[];
        foreach ($rows as $row) {
            $id=(int)$row['id'];
            $items[]=['id'=>$id,'title'=>$row['title'],'path'=>$row['cached_path'],'root'=>(int)$row['root_id'],'rootPath'=>$row['root_path'],
                'target'=>$row['filing_target'] ?? null,
                'value'=>match($queue){'early'=>$row['publication_date'],'outside'=>$row['language'],default=>''},
                'series'=>$series[$id] ?? null,'existingNumber'=>$row['series_number'],
                'evidence'=>in_array($queue,self::KEEPABLE,true) ? $this->evidence($queue,$row,$profile,$series) : null];
        }
        if ($queue==='refile' && $items) {
            $books=$this->items->curationItems($uid,array_column($items,'id'));
            foreach ($items as $index=>&$item) if (isset($books[$item['id']])) {
                $item['offer']=$this->filing->offer($uid,$books[$item['id']],json_decode($rows[$index]['filing_context'],true,flags:JSON_THROW_ON_ERROR));
            }
            unset($item);
        }
        if ($queue==='series' && $items) {
            $snapshots=$this->batches->snapshots($uid,array_column($items,'id'));
            foreach ($items as &$item) if (isset($snapshots[$item['id']])) $item['revision']=InferenceChangeSet::fingerprint($snapshots[$item['id']]);
            unset($item);
        }
        return compact('items','more','page');
    }

    /** Check existing paths incrementally. Never rename a file during discovery. */
    public function checkFiling(string $uid,array $scope,int $after): array {
        if ($after<0) throw new \InvalidArgumentException('cursor');
        $query=$this->scope($uid,$scope);
        $query->select('i.id')->andWhere('r.enabled=TRUE')->andWhere('i.id>'.(int)$after)
            ->andWhere("(i.user_edited=TRUE OR r.filing_rule>0 OR EXISTS (SELECT 1 FROM *PREFIX*library_item_authors l JOIN *PREFIX*library_authors a ON a.id=l.author_id AND a.user_id=l.user_id WHERE l.user_id=i.user_id AND l.item_id=i.id AND a.display_name<>l.source_name))")
            ->orderBy('i.id','ASC')->setMaxResults(17);
        $ids=array_map('intval',$query->executeQuery()->fetchFirstColumn());
        $more=count($ids)>16;
        if ($more) array_pop($ids);
        foreach ($ids as $id) $this->filing->checkBook($uid,$id);
        return ['after'=>$ids ? end($ids) : $after,'checked'=>count($ids),'more'=>$more];
    }

    public function keep(string $uid,array $scope,string $queue,int $id,string $token): void {
        if ($id<1 || !in_array($queue,self::KEEPABLE,true)) throw new \InvalidArgumentException('finding');
        $item=$this->read($uid,$scope,$queue,1,$id)['items'][0] ?? null;
        if (!$item || !hash_equals($item['evidence'],$token)) throw new \DomainException('changed');
        $this->config->setUserValue($uid,'library',"quality.keep.$queue.$id",$token);
    }
}
