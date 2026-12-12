<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Metadata\MagazineIssue;

/** Group indexed names within their publication folder. Signatures can also scope future imports. */
final class MagazineRuleDiscovery {
    public static function pattern(string $path, string $root): array {
        $relative = ltrim(substr($path,strlen(rtrim($root,'/'))),'/');
        $literal = MagazineIssue::read($relative,'literal');
        $values = $literal['values'];
        $issue = $values['printedIssue'] ?? '';
        $date = $values['coverDateLabel'] ?? '';
        $ambiguous = $literal['ambiguous'];
        $name = pathinfo($relative,PATHINFO_FILENAME);
        $folder = dirname($relative);
        $kind = 'rule';
        $evidence = array_values(array_filter([$issue,$date,$ambiguous], 'strlen'));
        $choices = ['literal'];
        preg_match_all('~(?<!\d)\d{1,2}[/_.-]\d{4}(?!\d)~',$relative,$numericLabels);
        $multipleReadings = $ambiguous !== '' && count(array_unique($numericLabels[0])) > 1;
        if (preg_match('~(?<![\pL\d])(annual|yearbook|special|supplement|sonderheft|sonderausgabe|jahrbuch|index)(?![\pL\d])~iu',$relative,$m)) {
            $kind = 'special';
            $evidence[] = $m[0];
        } elseif ($multipleReadings || (isset($values['publicationDate']) && !MagazineIssue::validDate($values['publicationDate']))) {
            $kind = 'conflicting_name';
        } elseif ($ambiguous !== '' && preg_match('~^\d{1,2}[/_.-]\d{4}$~D',$ambiguous)) {
            $kind = 'number_year';
            $choices = ['issue'];
            if (MagazineIssue::read($relative,'month')['ambiguous'] === '') array_unshift($choices,'month');
        } elseif ($ambiguous !== '') $kind = 'conflicting_name';
        elseif (!$values) $kind = 'unmatched';

        // Keep full series names distinct. Replace the matched tokens in both filename and folder
        // so a year directory or a split 11/2006 label does not create one group per issue.
        $stem = ($folder==='.'?'':$folder.'/').$name;
        $parts = [];
        if ($issue !== '') $parts[$issue] = preg_replace('/\d+/u','N',$issue);
        if ($date !== '') $parts[$date] = isset($values['coverDateEnd']) ? '{month range}' :
            (preg_match('/^\d{4}$/D',$date) ? '{year}' : (preg_match('/^\d/u',$date) ? '{numeric date}' : '{month name and year}'));
        if ($kind==='number_year') $parts[$ambiguous] = '{number-year}';
        $template = strtr($stem,$parts);
        $template = preg_replace('~(^|/)\d{4}/~','$1{year}/',$template);
        // An optional OCR suffix describes the copy rather than its bibliographic designation.
        $template = preg_replace('~[ _.-]+ocr$~iu','',$template);
        if (in_array($kind,['unmatched','conflicting_name','special'],true)) $template = $folder;
        $key = hash('sha256',json_encode([$root,mb_strtolower($template),$kind,$choices],JSON_THROW_ON_ERROR));
        return compact('key','kind','template','choices','evidence','relative','literal');
    }

    /** Counts cover the whole search. Keep bounded samples and paginate the ranked groups. */
    public static function summarize(iterable $rows, array $spec, int $page): array {
        $groups = []; $totals = []; $seen = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            $pattern = self::pattern($row['cached_path'],$row['naming_root']);
            $key = $pattern['key'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['key'=>$key,'kind'=>$pattern['kind'],'pattern'=>$pattern['template'],
                    'count'=>0,'counts'=>[],'options'=>[],'samples'=>[]];
            }
            $g = &$groups[$key];
            $g['count']++;
            $state = $row;
            $state['user_edited'] = in_array($row['user_edited'],[true,1,'1','t','true'],true) ? '1' : '0';
            $status = ($row['scan_status'] ?? '') === 'missing' ? 'unavailable' : $pattern['kind'];
            $alternatives = [];
            if (in_array($status,['rule','number_year'],true)) {
                $statuses = [];
                foreach ($pattern['choices'] as $choice) {
                    $match = $choice === 'literal' ? $pattern['literal'] : MagazineIssue::read($pattern['relative'],$choice);
                    $result = MagazineNamingRule::assess($spec,$state,$match);
                    $s = $result['status'];
                    $g['options'][$choice][$s] = 1+($g['options'][$choice][$s] ?? 0);
                    $statuses[] = $s;
                    $alternatives[$choice] = $result['values'];
                }
                $status = $pattern['kind'] === 'number_year' && in_array('ready',$statuses,true) ? 'decision' : $statuses[0];
            }
            $g['counts'][$status] = 1+($g['counts'][$status] ?? 0);
            $totals[$status] = 1+($totals[$status] ?? 0);
            if (count($g['samples'])<3) $g['samples'][] = ['name'=>$pattern['relative'],'evidence'=>$pattern['evidence'],'alternatives'=>$alternatives];
            unset($g);
        }
        usort($groups,static fn($a,$b)=>($b['counts']['ready']??0)<=>($a['counts']['ready']??0)
            ?: ($b['counts']['decision']??0)<=>($a['counts']['decision']??0) ?: $b['count']<=>$a['count'] ?: strcmp($a['key'],$b['key']));
        $page = max(1,min(10000000,$page));
        return ['total'=>count($seen),'counts'=>$totals,'groupCount'=>count($groups),'page'=>$page,
            'groups'=>array_slice($groups,($page-1)*20,20),'more'=>count($groups)>$page*20];
    }
}
