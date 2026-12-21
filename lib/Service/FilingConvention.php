<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\Files\IFilenameValidator;

/** Render metadata as path components; only separators in the folder template create directories. */
final class FilingConvention {
    public const TAGS = ['title', 'subtitle', 'year', 'author', 'author_sort', 'author_surname_initial', 'author_last_initial', 'author_given_family', 'publisher', 'language', 'subject', 'genre', 'series', 'series_number', 'dewey', 'lcc', 'extension'];
    private const MULTIPLE = ['language','subject','genre','dewey','lcc'];
    private const TOKEN = '/%([a-z_]+)%/';

    public function __construct(private IFilenameValidator $names) {}

    public function validate(array $data): array {
        $result=[];
        foreach (['folder','filename','missing','fallback'] as $key) {
            $value=$data[$key] ?? ($key==='missing' ? 'hold' : '');
            if (!is_string($value) || strlen($value)>1024) throw new \InvalidArgumentException('Invalid template');
            $result[$key]=trim($value);
        }
        if (!in_array($result['missing'],['hold','skip','fallback'],true)) throw new \InvalidArgumentException('Invalid missing-value policy');
        if ($result['missing']==='fallback') $this->component($result['fallback']);
        foreach (['folder','filename'] as $key) {
            $template=$result[$key];
            if ($template==='') continue;
            $pieces=explode('/',$template);
            if (count($pieces)>12 || ($key==='filename' && count($pieces)!==1)) throw new \InvalidArgumentException('Invalid path template');
            foreach ($pieces as $piece) {
                if ($piece==='' || preg_match('~[\\\\:\x00-\x1f<>|?*"]~u',$piece)) throw new \InvalidArgumentException('Invalid path component');
                preg_match_all(self::TOKEN,$piece,$matches);
                $unknown=array_values(array_diff($matches[1],self::TAGS));
                if ($unknown || str_contains(preg_replace(self::TOKEN,'',$piece),'%')) throw new \InvalidArgumentException('Unknown template tag: '.($unknown[0] ?? $piece));
                if (str_contains($piece,'%extension%') && ($key!=='filename' || !str_ends_with($piece,'.%extension%') || substr_count($piece,'%extension%')!==1)) throw new \InvalidArgumentException('Place the extension at the end of the filename');
                $plain=preg_replace('/\[[^\[\]]+\]/','',$piece);
                if (strpbrk($plain,'[]')!==false || preg_match('/\[[^\]]*\[[^\]]*\]/',$piece)) throw new \InvalidArgumentException('Invalid optional group');
                $this->component(preg_replace(self::TOKEN,'value',str_replace(['[',']'],'',$piece)));
            }
        }
        $preferences=$data['preferences'] ?? [];
        if (!is_array($preferences) || array_diff(array_keys($preferences),self::MULTIPLE)) throw new \InvalidArgumentException('Invalid value preferences');
        foreach ($preferences as $tag=>$values) {
            if (!is_array($values) || !array_is_list($values) || count($values)>50) throw new \InvalidArgumentException('Invalid value preferences');
            foreach ($values as $v) if (!is_string($v) || trim($v)==='' || strlen($v)>255) throw new \InvalidArgumentException('Invalid preferred value');
        }
        return $result+['preferences'=>$preferences];
    }

    private function component(string $value): string {
        if ($value==='' || in_array($value,['.','..'],true) || strlen($value)>255 ||
            preg_match('~[/\\\\\x00-\x1f<>:"|?*]~u',$value) || preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i',$value) || !$this->names->isFilenameValid($value)) {
            throw new \InvalidArgumentException('Invalid or overlong path component');
        }
        return $value;
    }

    public static function tags(array $rule): array {
        preg_match_all(self::TOKEN,$rule['folder'].'/'.$rule['filename'],$m);
        return array_values(array_unique($m[1]));
    }

    public function values(array $book,array $rule): array {
        $author=$book['canonicalAuthors'][0] ?? [];
        $name=$author['name'] ?? $book['authors'][0] ?? '';
        $sort=trim((string)($author['sortName'] ?? '')) ?: $name;
        $recordedFamily = trim((string)($author['familyName'] ?? ''));
        $family=$recordedFamily ?: explode(',',$sort,2)[0];
        $initial=mb_strtoupper(mb_substr(trim($family),0,1));
        $given = trim((string)($author['givenName'] ?? ''));
        $naturalName = trim($name);
        $filenameFamily = $recordedFamily;
        if ($given !== '' && $recordedFamily !== '') {
            $naturalName = $given . ' ' . $recordedFamily;
        } elseif (substr_count($naturalName, ',') === 1) {
            [$firstPart, $secondPart] = array_map('trim', explode(',', $naturalName, 2));
            if ($firstPart !== '' && $secondPart !== '') {
                $naturalName = $secondPart . ' ' . $firstPart;
                $filenameFamily = $filenameFamily ?: $firstPart;
            }
        }
        if ($filenameFamily === '' && str_contains($sort, ',')) {
            $filenameFamily = trim(explode(',', $sort, 2)[0]);
        }
        if ($filenameFamily === '') {
            $words = preg_split('/\s+/u', $naturalName);
            $filenameFamily = end($words);
        }
        $classification=['dewey'=>[],'lcc'=>[]];
        foreach ($book['classifications'] ?? [] as $c) {
            if (is_string($c) && preg_match('/^(DDC|Dewey(?: Decimal)?|LCC)\s*[: ]\s*(.+)$/iu',$c,$m)) {
                $classification[strtolower($m[1])==='lcc'?'lcc':'dewey'][]=$m[2];
            }
        }
        $genres=array_column($book['canonicalGenres'] ?? [],'name');
        $many=$classification+['language'=>preg_split('/\s*;\s*/',(string)($book['language'] ?? '')),
            'subject'=>$book['subjects'] ?? [],'genre'=>$genres ?: [$book['genre'] ?? '']];
        $values=[];
        foreach ($many as $tag=>$list) {
            $list=array_values(array_filter(array_map('trim',$list),static fn($v)=>$v!==''));
            sort($list,SORT_STRING);
            $values[$tag]=$list[0] ?? '';
            foreach ($rule['preferences'][$tag] ?? [] as $preferred) {
                foreach ($list as $v) if (mb_strtolower($v)===mb_strtolower($preferred)) { $values[$tag]=$v; break 2; }
            }
        }
        $series=$book['canonicalSeries'][0] ?? [];
        $values+=['title'=>$book['title'] ?? '', 'subtitle'=>$book['subtitle'] ?? '',
            'year'=>preg_match('/^(\d{4})(?:$|[-T])/',(string)($book['publicationDate'] ?? ''),$m)?$m[1]:'',
            'author_given_family'=>$naturalName,'author_last_initial'=>mb_strtoupper(mb_substr($filenameFamily,0,1)),
            'author'=>$name,'author_sort'=>$sort,'author_surname_initial'=>$initial,'publisher'=>$book['publisher'] ?? '',
            'series'=>$series['name'] ?? $book['series'] ?? '', 'series_number'=>$series['part'] ?? $book['seriesNumber'] ?? ''];
        foreach ($values as &$v) $v=trim(preg_replace('~[/\\\\\x00-\x1f<>:"|?*]+~u','-',(string)$v));
        unset($v);
        return $values;
    }

    public function examplePath(array $rule,string $sample='fiction'): string {
        $book=match($sample) {
            'nonfiction'=>['title'=>'Maps of the World','publisher'=>'Field Press','language'=>'de; en','subjects'=>['History','Geography'],'classifications'=>['DDC: 912','LCC: G1021']],
            'standalone'=>['title'=>'A Quiet Harbor','authors'=>['River Collective'],'subjects'=>['Literature']],
            default=>['title'=>'A Wizard of Earthsea','publicationDate'=>'1968','canonicalAuthors'=>[['name'=>'Ursula K. Le Guin','sortName'=>'Le Guin, Ursula K.','familyName'=>'Le Guin']],
                'series'=>'Earthsea','seriesNumber'=>'01','publisher'=>'Parnassus Press','language'=>'en','genre'=>'Fantasy','classifications'=>['DDC: 813','LCC: PZ7'],'subjects'=>['Fantasy','Adventure']],
        };
        $path=$this->render($rule,$this->values($book,$rule),'sample.epub');
        return implode('/',[...($path['folders'] ?? ['Incoming']),$path['name']]);
    }

    public function render(array $rule,array $values,string $source): array {
        $ext=pathinfo($source,PATHINFO_EXTENSION);
        $values['extension']=$ext;
        $expand=function(string $part) use($values,$rule): string {
            $part=preg_replace_callback('/\[([^\[\]]+)\]/',static function($group) use($values) {
                preg_match_all(self::TOKEN,$group[1],$m);
                foreach ($m[1] as $tag) if (($values[$tag] ?? '')==='') return '';
                return $group[1];
            },$part);
            $skip=false;
            $part=preg_replace_callback(self::TOKEN,static function($m) use($values,$rule,&$skip) {
                $value=$values[$m[1]] ?? '';
                if ($value!=='') return $value;
                if ($rule['missing']==='fallback') return $rule['fallback'];
                if ($rule['missing']==='skip') { $skip=true; return ''; }
                throw new \DomainException('Missing filing value: '.$m[1]);
            },$part);
            return $skip ? '' : trim($part);
        };
        $path=[];
        if ($rule['folder']!=='') foreach (explode('/',$rule['folder']) as $part) {
            $value=$expand($part);
            if ($value!=='') $path[]=$this->component($value);
        }
        $name=$source;
        if ($rule['filename']!=='') {
            $stem=$expand(preg_replace('/\.%extension%$/D','',$rule['filename']));
            if ($stem==='' && $rule['missing']!=='skip') throw new \DomainException('The filename is empty');
            if ($stem!=='') {
                $suffix=$ext===''?'':'.'.$ext;
                while ($suffix!=='' && str_ends_with(mb_strtolower($stem),mb_strtolower($suffix))) $stem=substr($stem,0,-strlen($suffix));
                $name=$this->component($this->component($stem).$suffix);
            }
        }
        if (strlen(implode('/',$path).'/'.$name)>1024) throw new \DomainException('Destination path is too long');
        return ['folders'=>$rule['folder']==='' ? null : $path,'name'=>$name];
    }
}
