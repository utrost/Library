<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\{IConfig, IDBConnection};

final class ImportedCreditReview {
    private const PAGE = 20;
    private const BOOKS = 5;
    private const EXTENSIONS = ['epub', 'pdf', 'cbz', 'cbr', 'mobi', 'azw', 'azw3', 'opf', 'djvu', 'fb2'];

    public function __construct(private IDBConnection $db, private IConfig $config) {}

    private function tables(string $kind): array {
        return match ($kind) {
            'authors' => ['library_item_authors', 'author_id', 'library_authors'],
            'series' => ['library_item_series', 'series_id', 'library_series'],
            default => throw new \InvalidArgumentException('kind'),
        };
    }

    private function reason(string $credit): ?string {
        $credit = trim($credit);
        if ($credit === '') return null;
        if (!preg_match('/\p{L}/u', $credit)) return 'no_letters';
        return in_array(strtolower(pathinfo($credit, PATHINFO_EXTENSION)), self::EXTENSIONS, true) ? 'filename' : null;
    }

    private function selection(string $kind): string {
        [$links, $identity, $names] = $this->tables($kind);
        return " FROM *PREFIX*$links l
            JOIN *PREFIX*$names n ON n.user_id=l.user_id AND n.id=l.$identity
            JOIN *PREFIX*library_items i ON i.id=l.item_id AND i.user_id=l.user_id
            JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
            WHERE l.user_id=? AND l.assignment_source='import' AND n.merged_into IS NULL
            AND i.marked_for_deletion_at IS NULL AND f.scan_status NOT IN ('missing','sidecar')";
    }

    // A case-insensitive database collation must not merge two original credits.
    private function creditKey(): string {
        return $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_POSTGRES
            ? "UPPER(ENCODE(CONVERT_TO(l.source_name,'UTF8'),'hex'))" : 'HEX(l.source_name)';
    }

    private function decisionKey(string $kind, int $id, string $credit): string {
        return 'credit.keep.' . substr(hash('sha256', "$kind/$id/$credit"), 0, 40);
    }

    private function finding(string $kind, array $row): ?array {
        $reason = $this->reason($row['source_name']);
        if (!$reason || !$this->reason($row['display_name'])) return null;
        $id = (int)$row['id'];
        $credit = $row['source_name'];
        $display = $row['display_name'];
        $token = hash('sha256', json_encode([$kind, $id, $credit, $display, $reason], JSON_THROW_ON_ERROR));
        return compact('id', 'credit', 'display', 'reason', 'token');
    }

    public function page(string $uid, string $kind, int $after, string $credit): array {
        if ($after < 0 || mb_strlen($credit) > 255 || ($after === 0 && $credit !== '')) throw new \InvalidArgumentException('cursor');
        $from = $this->selection($kind);
        // This portable prefilter can admit uncased scripts. The Unicode test decides the finding.
        $suffixes = array_map(static fn(string $ext): string => '%.' . $ext, self::EXTENSIONS);
        $like = implode(' OR ', array_fill(0, count($suffixes), 'LOWER(TRIM(l.source_name)) LIKE ?'));
        $uncased = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL
            ? 'BINARY LOWER(l.source_name)=BINARY UPPER(l.source_name)' : 'LOWER(l.source_name)=UPPER(l.source_name)';
        $keySql = $this->creditKey();
        $sql = "SELECT n.id,n.display_name,l.source_name $from
            AND (n.id>? OR (n.id=? AND $keySql>?))
            AND ($uncased OR $like)
            GROUP BY n.id,n.display_name,l.source_name,$keySql ORDER BY n.id,$keySql LIMIT 128";
        $items = [];
        do {
            $rows = $this->db->executeQuery($sql, [$uid,$after,$after,strtoupper(bin2hex($credit)),...$suffixes])->fetchAllAssociative();
            $candidates = [];
            foreach ($rows as $row) {
                $after = (int)$row['id'];
                $credit = $row['source_name'];
                $item = $this->finding($kind, $row);
                if ($item !== null) $candidates[$this->decisionKey($kind, $after, $credit)] = $item;
            }
            if ($candidates) {
                $slots = implode(',', array_fill(0, count($candidates), '?'));
                $kept = $this->db->executeQuery("SELECT configkey,configvalue FROM *PREFIX*preferences
                    WHERE userid=? AND appid='library' AND configkey IN ($slots)", [$uid,...array_keys($candidates)])->fetchAllAssociative();
                $kept = array_column($kept, 'configvalue', 'configkey');
                foreach ($candidates as $key => $item) {
                    if (($kept[$key] ?? null) === $item['token']) continue;
                    $items[] = $item;
                    if (count($items) > self::PAGE) break 2;
                }
            }
        } while (count($rows) === 128);
        $next = null;
        if (count($items) > self::PAGE) {
            array_pop($items);
            $last = end($items);
            $next = ['after'=>$last['id'], 'credit'=>$last['credit']];
        }
        foreach ($items as &$item) {
            $item += $this->books($uid, $kind, $item['id'], $item['credit'], 0);
        }
        unset($item);
        return compact('items','next');
    }

    public function books(string $uid, string $kind, int $id, string $credit, int $after): array {
        if ($id < 1 || $after < 0 || mb_strlen($credit) > 255) throw new \InvalidArgumentException('scope');
        $from = $this->selection($kind);
        $rows = $this->db->executeQuery("SELECT DISTINCT i.id,i.title $from AND n.id=? AND {$this->creditKey()}=? AND i.id>?
            ORDER BY i.id LIMIT " . (self::BOOKS + 1), [$uid,$id,strtoupper(bin2hex($credit)),$after])->fetchAllAssociative();
        $moreBooks = count($rows) > self::BOOKS;
        return ['books'=>array_slice($rows,0,self::BOOKS), 'moreBooks'=>$moreBooks];
    }

    public function keep(string $uid, string $kind, int $id, string $credit, string $token): void {
        if ($id < 1 || mb_strlen($credit) > 255) throw new \InvalidArgumentException('scope');
        $from = $this->selection($kind);
        $row = $this->db->executeQuery("SELECT n.id,n.display_name,l.source_name $from AND n.id=? AND {$this->creditKey()}=? LIMIT 1", [$uid,$id,strtoupper(bin2hex($credit))])->fetchAssociative();
        if (!$row) throw new \OutOfBoundsException('credit');
        $item = $this->finding($kind,$row);
        if (!$item || !hash_equals($item['token'],$token)) throw new \DomainException('changed');
        $this->config->setUserValue($uid,'library',$this->decisionKey($kind,$id,$item['credit']),$token);
    }
}
