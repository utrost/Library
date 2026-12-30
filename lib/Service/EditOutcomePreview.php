<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\IDBConnection;
use OCA\Library\WriteBack\EmbeddedMetadataFields;
use OCA\Library\WriteBack\EpubMetadataWriter;

/** Read-only catalogue projection. Workers still compare the live files before writing. */
final class EditOutcomePreview {
    public function __construct(private IDBConnection $db,private ItemService $items) {}

    public function assertCurrent(string $uid, int $item, mixed $stamp): void {
        if ($stamp === null) return;
        $live = (array)$this->forSelection($uid, [$item])['stamps'];
        if (!is_string($stamp) || ($live[$item] ?? null) !== $stamp) {
            throw new \OCA\Library\Exception\MetadataConflictException('metadata_changed');
        }
    }

    public function forSelection(string $uid,array $ids): array {
        if (!array_is_list($ids) || count($ids)>5000) throw new \InvalidArgumentException();
        foreach ($ids as $id) if (!is_int($id) || $id<1) throw new \InvalidArgumentException();
        $groups = $stamps = [];
        foreach (array_chunk(array_unique($ids),ItemService::CURATION_ITEMS_LIMIT) as $chunk) {
            $books = $this->items->curationItems($uid,$chunk);
            $marks = implode(',',array_fill(0,count($chunk),'?'));
            $rows = $this->db->executeQuery("SELECT i.id,f.file_id,f.cached_path,f.extension,r.id AS root,r.path,r.label,r.enabled,r.shelf_edit_write,r.sync_mode,r.sync_epoch,r.filing_generation,c.name,c.revision,c.definition,fc.permissions,fc.etag
                FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id AND f.user_id=i.user_id
                JOIN *PREFIX*library_roots r ON r.id=f.root_id AND r.user_id=i.user_id
                LEFT JOIN *PREFIX*library_filing_rules c ON c.id=r.filing_rule LEFT JOIN *PREFIX*filecache fc ON fc.fileid=f.file_id
                WHERE i.user_id=? AND i.id IN ($marks)", [$uid,...$chunk])->fetchAll();
            foreach ($rows as $row) {
                $book = $books[(int)$row['id']] ?? null;
                if (!$book) continue;
                $stamps[(int)$row['id']] = hash('sha256',json_encode([$row,$book['metadataRevision'],
                    $book['canonicalAuthors'] ?? [],$book['canonicalSeries'] ?? [],$book['canonicalGenres'] ?? []],JSON_THROW_ON_ERROR));
                $format = strtolower((string)$row['extension']);
                $managed = $row['enabled'] && (in_array($row['sync_mode'],['books-import','catalogue','import','export','embedded-import','embedded-two-way'],true) || ShelfDirection::supports($row['sync_mode'],$format));
                $mode = $managed ? ShelfDirection::flow($row['sync_mode']) : 'legacy';
                if ($managed && !ShelfDirection::supports($row['sync_mode'],$format)) $mode='catalogue';
                $tags = $row['enabled'] && $row['definition'] ? FilingConvention::tags(json_decode($row['definition'],true,16,JSON_THROW_ON_ERROR)) : [];
                $group = ['root'=>(int)$row['root'],'shelf'=>$row['label'] ?: $row['path'],'mode'=>$mode,'eligibleEdits'=>(bool)$row['enabled'] && (bool)$row['shelf_edit_write'],'format'=>$format,
                    'writable'=>(bool)((int)$row['permissions'] & \OCP\Constants::PERMISSION_UPDATE),
                    'convention'=>$row['enabled'] ? $row['name'] : null,'tags'=>$tags];
                if ($row['enabled'] && ShelfDirection::embedded($row['sync_mode'])) {
                    $group['embedded']=true;
                    $group['writeFields']=array_values(array_intersect($managed ? ShelfFieldMerge::FIELDS : EpubMetadataWriter::syncFields(),
                        EmbeddedMetadataFields::supported($format,$managed ? ShelfFieldMerge::FIELDS : EpubMetadataWriter::syncFields())));
                }
                $key = json_encode($group,JSON_THROW_ON_ERROR);
                $groups[$key] ??= $group + ['count'=>0];
                $groups[$key]['count']++;
            }
        }
        return ['groups'=>array_values($groups),'stamps'=>(object)$stamps,'fields'=>EpubMetadataWriter::syncFields(),'managedFields'=>ShelfFieldMerge::FIELDS];
    }
}
