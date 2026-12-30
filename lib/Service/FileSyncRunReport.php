<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;

/** Owner-scoped, on-demand details. Ordinary progress polling only reads the status totals. */
final class FileSyncRunReport {
    private const TABLE='*PREFIX*library_file_sync_rows';

    public static function retryable(string $status,array $row): bool {
        return in_array($status,['unsupported','failed','inaccessible','changed'],true)
            && !empty($row['embeddedOnly']) && !empty($row['snapshotRevision']) && !empty($row['fields'])
            && empty($row['providerPatch']) && empty($row['explicitEdit']);
    }

    public static function rows(IDBConnection $db,string $id,bool $failuresOnly=false): iterable {
        $after=0;
        $filter=$failuresOnly ? " AND status IN ('unsupported','failed','inaccessible','changed')" : '';
        do {
            $page=$db->executeQuery('SELECT item_id,status,payload FROM '.self::TABLE.' WHERE run_id=? AND item_id>?'.$filter.' ORDER BY item_id LIMIT 100',[$id,$after])->fetchAllAssociative();
            foreach ($page as $row) {
                $after=(int)$row['item_id'];
                yield $after=>[$row['status'],json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR)];
            }
        } while (count($page)===100);
    }

    public static function summarize(IDBConnection $db,string $id): array {
        $groups=[];
        $io=['compared'=>0,'sourceBytes'=>0,'pdfReaderBytes'=>0,'stagedBytes'=>0,'installedBytes'=>0,'installed'=>0];
        foreach (self::rows($db,$id) as [$status,$data]) {
            if (self::retryable($status,$data)) {
                $reason=$data['reason'] ?? $status;
                $groups[$reason]=($groups[$reason] ?? 0)+1;
            }
            foreach ($data['destinations'] ?? [] as $part) {
                if (isset($part['comparisonSourceBytes'],$part['comparisonStagedBytes'])) {
                    ++$io['compared'];
                    $io['sourceBytes']+=$part['comparisonSourceBytes'];
                    $io['pdfReaderBytes']+=$part['review']['readerBytes'] ?? 0;
                    $io['stagedBytes']+=$part['comparisonStagedBytes'];
                }
                $verified=$data['verifiedFiles'][$part['fileId']] ?? null;
                if ($status==='applied' && $verified && $part['review']['before']!==$part['review']['after']) {
                    $io['installedBytes']+=$verified['size'];
                    ++$io['installed'];
                }
            }
        }
        ksort($groups);
        return ['groups'=>$groups,'io'=>$io];
    }
}
