<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\Security\ICrypto;

/** Carry the original author folder and any pending file write across the two user actions. */
final class SavedBookFiling {
    public function __construct(private FilingTransfer $files, private FilingJobs $jobs, private ItemService $items, private ICrypto $crypto, private \OCP\IDBConnection $db) {}

    public function offer(string $uid, array $before, array $saved, ?string $syncRun): ?array {
        $filenameOnly = array_column($before['canonicalAuthors'] ?? [], 'id') === array_column($saved['canonicalAuthors'] ?? [], 'id');
        if ($filenameOnly && $before['title'] === $saved['title']
            && substr((string)$before['publicationDate'], 0, 4) === substr((string)$saved['publicationDate'], 0, 4)) return null;
        ManagedShelfEvents::keepSavedPath($this->db, $uid, $saved);
        if ($syncRun !== null) {
            $context=$this->db->executeQuery('SELECT context FROM *PREFIX*library_quality_filing WHERE user_id=? AND item_id=? AND source_path=?',
                [$uid,$saved['id'],$saved['cachedPath']])->fetchOne();
            if ($context) {
                $values=json_decode($context,true,flags:JSON_THROW_ON_ERROR);
                $values['syncRun']=$syncRun;
                $this->db->executeStatement('UPDATE *PREFIX*library_quality_filing SET context=? WHERE user_id=? AND item_id=? AND source_path=?',
                    [json_encode($values,JSON_THROW_ON_ERROR),$uid,$saved['id'],$saved['cachedPath']]);
            }
        }
        return $this->fromContext($uid,$saved,$this->files->inlineOrigin($uid,$before),$filenameOnly,$syncRun);
    }

    public function fromContext(string $uid,array $saved,array $previous,bool $filenameOnly,?string $syncRun): array {
        $claim = ['purpose'=>'library-saved-refile', 'uid'=>$uid, 'item'=>(int)$saved['id'],
            'revision'=>$saved['metadataRevision'], 'file'=>(int)$saved['fileId'], 'source'=>$saved['cachedPath'],
            'previous'=>$previous, 'filenameOnly'=>$filenameOnly, 'syncRun'=>$syncRun];
        return ['item'=>$claim['item'], 'token'=>$this->crypto->encrypt(json_encode($claim, JSON_THROW_ON_ERROR))];
    }

    private function claim(string $uid, int $item, string $token): array {
        try {
            if ($token === '' || strlen($token) > 32768) throw new \UnexpectedValueException();
            $claim = json_decode($this->crypto->decrypt($token), true, 16, JSON_THROW_ON_ERROR);
            if (($claim['purpose'] ?? null) !== 'library-saved-refile' || $claim['uid'] !== $uid || $claim['item'] !== $item) throw new \UnexpectedValueException();
        } catch (\Throwable) { throw new \DomainException('Invalid selection'); }
        $book = $this->items->findItem($uid, $item);
        if (!$book || $book['metadataRevision'] !== $claim['revision'] || $book['cachedPath'] !== $claim['source']
            || (int)$book['fileId'] !== $claim['file']) throw new \DomainException('Book or sidecar changed');
        return $claim;
    }

    public function preview(string $uid, int $item, string $token, string $rename): array {
        $claim = $this->claim($uid, $item, $token);
        return $this->files->inlinePreview($uid, $item, [], $claim['filenameOnly'], $rename, $claim['previous']);
    }

    public function refile(string $uid, int $item, string $token, string $rename, string $approval): array {
        $claim = $this->claim($uid, $item, $token);
        return $this->jobs->queueInline($uid, $item, $claim['previous'], $claim['filenameOnly'], $rename, $approval, $claim['syncRun'], immediate: true);
    }
}
