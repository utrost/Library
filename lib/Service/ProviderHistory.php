<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

final class ProviderHistory {
    public function __construct(private IDBConnection $db) {}

    public static function queryForItem(array $item): array {
        $isbn='';
        foreach ($item['identifiers'] ?? [] as $identifier) {
            if ($identifier['scheme']==='isbn' && ($identifier['valid'] ?? false)) { $isbn=$identifier['displayValue']; break; }
        }
        return ['isbn'=>$isbn,'title'=>mb_substr($item['title'],0,200),'author'=>mb_substr($item['canonicalAuthors'][0]['name'] ?? $item['authors'][0] ?? '',0,200)];
    }

    private function fingerprint(array $query): string {
        $parts = [];
        foreach (['isbn','title','author'] as $key) {
            $value = mb_strtolower(trim((string)($query[$key] ?? '')));
            $parts[] = preg_replace($key === 'isbn' ? '/[-\s]+/u' : '/\s+/u',$key === 'isbn' ? '' : ' ',$value);
        }
        return hash('sha256',json_encode($parts,JSON_THROW_ON_ERROR));
    }
    public function record(string $uid,int $item,string $provider,array $query,string $outcome,bool $cached=false,string $edition='',string $lookupId=''): void {
        $this->db->executeStatement('INSERT INTO *PREFIX*library_provider_runs (id,user_id,item_id,provider,fingerprint,started,outcome,cached,record_id,adapter_version,lookup_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [bin2hex(random_bytes(16)),$uid,$item,$provider,$this->fingerprint($query),(int)(microtime(true)*1000000),$outcome,(int)$cached,$edition,1,$lookupId]);
    }
    public function search(string $uid,int $item,string $provider,array $query,object $adapter,?array $bookQuery=null): array {
        $before = $adapter->requestCount();
        try {
            $result = $adapter->search($uid,$query['isbn'],$query['title'],$query['author']);
        } catch (\RuntimeException $error) {
            $this->record($uid,$item,$provider,$bookQuery ?? $query,'failed');
            throw $error;
        }
        $this->record($uid,$item,$provider,$bookQuery ?? $query,match(count($result)) {0=>'no_match',1=>'one_match',default=>'multiple_matches'},$before === $adapter->requestCount());
        return $result;
    }
    public function include(string $uid,int $item,string $provider,array $query,string $filter): bool {
        if ($filter === 'all') return true;
        $result = $this->db->executeQuery("SELECT outcome,fingerprint FROM *PREFIX*library_provider_runs WHERE user_id=? AND item_id=? AND provider=? AND outcome IN ('no_match','one_match','multiple_matches','failed') ORDER BY started DESC,id DESC LIMIT 1",[$uid,$item,$provider]);
        try { $row = $result->fetch(); } finally { $result->closeCursor(); }
        return match($filter) {
            'never' => !$row,
            'changed' => $row && $row['fingerprint'] !== $this->fingerprint($query),
            'failed' => $row && $row['outcome'] === 'failed',
            default => throw new \InvalidArgumentException('invalid_filter')
        };
    }
    public function last(string $uid,int $item,string $provider): ?array {
        $result=$this->db->executeQuery('SELECT started,outcome FROM *PREFIX*library_provider_runs WHERE user_id=? AND item_id=? AND provider=? ORDER BY started DESC,id DESC LIMIT 1',[$uid,$item,$provider]);
        try { return $result->fetch() ?: null; } finally { $result->closeCursor(); }
    }
    public function recent(string $uid,int $item): array {
        $result = $this->db->executeQuery('SELECT provider,started,outcome,cached,record_id,adapter_version,lookup_id FROM *PREFIX*library_provider_runs WHERE user_id=? AND item_id=? ORDER BY started DESC,id DESC LIMIT 50',[$uid,$item]);
        try { return $result->fetchAll(); } finally { $result->closeCursor(); }
    }
}
