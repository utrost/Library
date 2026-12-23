<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;

/** Numbered siblings must share a folder and stem. Explicit issue/volume markers stand on their own. */
final class QualitySeriesCandidates {
    public static function find(IQueryBuilder $query): array {
        // Project only candidate names when this optional check is enabled.
        $digits = [];
        for ($digit = 0; $digit <= 9; $digit++) {
            $digits[] = "i.title LIKE '%$digit%' OR f.cached_path LIKE '%$digit%'";
        }
        $rows = $query->select('i.id','i.title','f.cached_path','f.root_id')->andWhere('(' . implode(' OR ', $digits) . ')')->executeQuery();
        $groups = [];
        try {
            while ($row = $rows->fetch()) {
                $filename = pathinfo($row['cached_path'], PATHINFO_FILENAME);
                $part = self::parse($filename) ?? self::parse($row['title'] ?? '');
                if (!$part) continue;
                $key = $row['root_id'] . "\0" . dirname($row['cached_path']) . "\0" . mb_strtolower($part['series']);
                $groups[$key][(int)$row['id']] = $part;
            }
        } finally { $rows->closeCursor(); }
        $matches = [];
        foreach ($groups as $key => $members) {
            $numbers = array_fill_keys(array_map('intval', array_column($members, 'number')), true);
            foreach ($members as $id => $part) {
                $n = (int)$part['number'];
                if ($part['explicit'] || isset($numbers[$n-1]) || isset($numbers[$n+1])) {
                    $matches[$id] = $part + ['group'=>hash('sha256',$key), 'siblings'=>count($numbers)];
                }
            }
        }
        return $matches;
    }

    public static function parse(string $name): ?array {
        $name = trim(preg_replace('/(?:\s*[\[(][^\[\]()]*[\])])+\s*$/u', '', $name));
        $explicit = preg_match('/^(.+?)[\s._–—-]+(?:vol(?:ume)?\.?\s*|issue\s*|no\.\s*|#\s*)([0-9]{1,4})(?:\b.*)?$/iuD', $name, $match) === 1;
        if (!$explicit && !preg_match('/^(.+?)[\s._–—-]+([0-9]{1,3})$/uD', $name, $match)) return null;
        $series = trim(str_replace('_',' ', $match[1]), " \t.-");
        if (!preg_match('/\p{L}/u', $series) || mb_strlen($series)>255) return null;
        return ['series'=>$series, 'number'=>$match[2], 'explicit'=>$explicit];
    }
}
