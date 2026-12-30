<?php
declare(strict_types=1);

namespace OCA\Library\WriteBack;

/** Field selection for an explicitly reviewed write to a single publication. */
final class EmbeddedMetadataFields {
    public static function supported(string $format,array $bookFields): array {
        return match($format) {
            'epub','pdf'=>$bookFields,
            'cbz','cbr','rar'=>[...array_keys(ComicInfoWriter::FIELDS),'authors'],
            default=>[],
        };
    }

    public static function select(string $format,array $requested,array $values,array $bookFields): array {
        $comic=in_array($format,['cbz','cbr','rar'],true);
        $supported=self::supported($format,$bookFields);
        $write=[];
        $local=[];
        foreach ($requested as $field) {
            $destination=!$comic && $field==='genre' ? 'genres' : $field;
            if ($comic && $field==='printedIssue' && ($values['printedIssue'] ?? [])===($values['seriesNumber'] ?? [])) $destination='seriesNumber';
            if ($comic && in_array($field,['publication','series'],true) && in_array('publication',$requested,true)
                && in_array('series',$requested,true) && ($values['publication'] ?? [])!==($values['series'] ?? [])) {
                $local[]=$field;
            } elseif (in_array($destination,$supported,true) && array_key_exists($destination,$values)) {
                $write[$destination]=true;
            } else {
                $local[]=$field;
            }
        }
        return [array_keys($write),$local];
    }
}
