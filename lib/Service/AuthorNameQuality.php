<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\{IConfig, IDBConnection};

final class AuthorNameQuality {
    private const PAGE = 25;
    private const CHUNK = 512;
    private const KEEP_PREFIX = 'authorQuality.keep.';

    public function __construct(private IDBConnection $db, private IConfig $config, private DirectoryPreviewService $previews) {}

    /** Only report observable signals. A manual correction takes precedence for that field. */
    public static function reasons(string $display, string $sort, array $sources): array {
        $reasons = [];
        if (($sources['display_name'] ?? '') !== 'manual' &&
            preg_match('/^(?:the (?:best|adventures|collected works) of\s|die abenteuer (?:von|des)\s)|\s[\[(](?:1[5-9]|20)\d{2}[\])]$/iu', $display)) {
            $reasons[] = 'title';
        }
        if (($sources['sort_name'] ?? '') !== 'file-as') return $reasons;
        if (preg_match('/^\s*\([^()]+\)\s*,/u', $sort)) $reasons[] = 'qualifier';
        if (preg_match('/^\s*([\x{27}"“‘„«]).+?[\x{27}"”’“»]\s*,/u', $sort)) $reasons[] = 'quoted';
        // Compare whole Latin-script words independent of order, case and accents.
        // Initials and names in different scripts offer too little evidence for this check.
        if (preg_match('/\p{Latin}/u', $display) && preg_match('/\p{Latin}/u', $sort)
            && !preg_match('/[^\p{Latin}\p{M}\p{Z}\p{P}\d]/u', $display . $sort)) {
            $left = self::words($display);
            $right = self::words($sort);
            if (count($left) >= 2 && count($right) >= 2 && !array_intersect($left, $right)) $reasons[] = 'different';
        }
        return $reasons;
    }

    private static function words(string $value): array {
        $value = \Normalizer::normalize(mb_convert_case($value, MB_CASE_FOLD, 'UTF-8'), \Normalizer::FORM_D);
        preg_match_all('/\p{L}{2,}/u', preg_replace('/\p{M}+/u', '', $value), $matches);
        return $matches[0];
    }

    private function finding(array $row): ?array {
        $sources = json_decode($row['field_sources'] ?? '', true) ?: [];
        $reasons = self::reasons($row['display_name'], $row['sort_name'], $sources);
        if (!$reasons) return null;
        $imported = ($sources['sort_name'] ?? '') === 'file-as';
        $token = hash('sha256', json_encode([(int)$row['id'], $row['display_name'], $row['sort_name'], $imported, $reasons], JSON_THROW_ON_ERROR));
        return ['id'=>(int)$row['id'], 'display'=>$row['display_name'], 'sort'=>$row['sort_name'], 'imported'=>$imported, 'reasons'=>$reasons, 'token'=>$token];
    }

    public function page(string $uid, string $search, int $after, int $before): array {
        if (mb_strlen($search) > 255 || min($after, $before) < 0 || ($before && $after)) throw new \InvalidArgumentException('scope');
        $backwards = $before > 0;
        $direction = $backwards ? 'DESC' : 'ASC';
        $comparison = $backwards ? '<' : '>';
        $cursor = $backwards ? $before : $after;
        $where = '';
        $params = [$uid];
        if (trim($search) !== '') {
            $like = '%' . strtr(mb_strtolower(trim($search)), ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%';
            $where = " AND (LOWER(display_name) LIKE ? ESCAPE '!' OR LOWER(sort_name) LIKE ? ESCAPE '!')";
            array_push($params, $like, $like);
        }
        $kept = $this->db->executeQuery("SELECT configkey,configvalue FROM *PREFIX*preferences WHERE userid=? AND appid='library' AND configkey LIKE 'authorQuality.keep.%'", [$uid])->fetchAllAssociative();
        $kept = array_column($kept, 'configvalue', 'configkey');
        $items = [];
        do {
            $rows = $this->db->executeQuery("SELECT id,display_name,sort_name,field_sources FROM *PREFIX*library_authors
                WHERE user_id=? AND merged_into IS NULL $where AND id $comparison ? ORDER BY id $direction LIMIT " . self::CHUNK, [...$params, $cursor])->fetchAllAssociative();
            foreach ($rows as $row) {
                $cursor = (int)$row['id'];
                $item = $this->finding($row);
                if (!$item || ($kept[self::KEEP_PREFIX . $cursor] ?? '') === $item['token']) continue;
                $items[] = $item;
                if (count($items) > self::PAGE) break 2;
            }
        } while (count($rows) === self::CHUNK);
        $more = count($items) > self::PAGE;
        if ($more) array_pop($items);
        if ($backwards) $items = array_reverse($items);
        $books = $this->previews->books($uid, array_column($items, 'id'), 'author');
        foreach ($items as &$item) $item['books'] = $books[$item['id']] ?? [];
        unset($item);
        return ['items'=>$items, 'previous'=>$items && ($backwards ? $more : $after > 0) ? $items[0]['id'] : null,
            'next'=>$items && ($backwards || $more) ? end($items)['id'] : null];
    }

    public function keep(string $uid, int $id, string $token): void {
        $row = $this->db->executeQuery('SELECT id,display_name,sort_name,field_sources FROM *PREFIX*library_authors WHERE id=? AND user_id=? AND merged_into IS NULL', [$id,$uid])->fetchAssociative();
        if (!$row) throw new \OutOfBoundsException('author');
        $finding = $this->finding($row);
        if (!$finding || !hash_equals($finding['token'], $token)) throw new \DomainException('changed');
        $this->config->setUserValue($uid,'library',self::KEEP_PREFIX . $id,$token);
    }
}
