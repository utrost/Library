<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Presentation\PublicationDate;

/** Maintain a catalogue projection of the scanner workbench's current-versus-observed comparison. */
final class ScannerQualityFinding {
    public const COLUMNS = ['publication_type','title','subtitle','creators','publication','series_name','series_number','genre',
        'publication_date','language','publisher','description','subjects_json','classifications_json','field_values','user_edited'];
    public static function matches(array $row): bool {
        if (empty($row['user_edited'])) return false;
        $observed=ItemMetadata::decodeJsonMap($row['field_values'] ?? null);
        foreach (ItemMetadata::PUBLICATION_FIELDS as $field) {
            if (!array_key_exists($field,$observed)) continue;
            $value=match($field) {
                'publicationType'=>$row['publication_type'] ?? '', 'series'=>$row['series_name'] ?? '', 'seriesNumber'=>$row['series_number'] ?? '',
                'publicationDate'=>PublicationDate::forEditor($row['publication_date'] ?? ''),
                'subjects','classifications'=>ItemMetadata::jsonEncodeList(ItemMetadata::decodeJsonList($row[$field.'_json'] ?? null)),
                default=>$row[$field] ?? '',
            };
            if ((string)$value !== (string)($observed[$field] ?? '')) return true;
        }
        return false;
    }
}
