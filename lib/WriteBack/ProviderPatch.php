<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

/** Only server-attributed, approved edition fields may leave the catalogue. */
final class ProviderPatch {
    public static function fields(): array {
        static $fields;
        return $fields ??= json_decode(file_get_contents(__DIR__ . '/../Service/provider-portable-fields.json'), true, flags: JSON_THROW_ON_ERROR);
    }


    public static function fromReceipt(array $receipt): array {
        if (!in_array($receipt['provider'],['loc','googlebooks'],true)) throw new \DomainException('unsupported_provider');
        $values=[];
        $classes=[];
        foreach ($receipt['after'] as $field=>$value) {
            if ($field === 'classifications') {
                foreach ($value as $label) {
                    if (preg_match('/^(DDC|LCC): (.+)$/uD',$label,$parts)) $classes[$parts[1] === 'DDC' ? 'dewey_decimal_class' : 'lc_classifications'][]=$parts[2];
                }
            } elseif ($field === 'identifiers') {
                $known=[];
                foreach ($receipt['before'][$field] ?? [] as $id) $known[$id['scheme'].':'.$id['normalizedValue']]=true;
                foreach ($value as $id) {
                    $key=$id['scheme'].':'.$id['normalizedValue'];
                    if (($id['valid'] ?? false) && !isset($known[$key]) && in_array($id['scheme'],['isbn','ggkey'],true)) $values[$field][]=strtoupper($id['scheme']).':'.$id['normalizedValue'];
                }
            } elseif (in_array($field,self::fields(),true)) {
                $list=match($field) {
                    'language'=>preg_split('/[;\r\n]+/',(string)$value),
                    'subjects'=>$value,
                    default=>[$value],
                };
                $list=array_values(array_filter(array_map('trim',$list),static fn($v)=>$v!==''));
                if ($list) $values[$field]=$list;
            }
        }
        if (!$values && !$classes) throw new \DomainException('no_portable_fields');
        $additional=[];
        foreach ($receipt['sources'] ?? [] as $field=>$record) {
            if ((isset($values[$field]) || ($field==='classifications' && $classes)) && !in_array($record,$additional,true)) $additional[]=$record;
        }
        $record=['provider'=>$receipt['provider'],'id'=>$receipt['editionId'],'url'=>$receipt['url']];
        $written=array_keys($values);
        if ($classes) $written[]='classifications';
        if ($additional && !array_diff($written,array_keys($receipt['sources'] ?? []))) $record=array_shift($additional);
        return ($additional ? ['additionalRecords'=>$additional] : []) + ['values'=>$values,'classifications'=>$classes,'record'=>$record];
    }

    public static function mergeBibliography(string $raw,array $patch): string {
        try { $json=json_decode($raw,false,64,JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new ComplexMetadataException('classifications'); }
        if (!$json instanceof \stdClass) throw new ComplexMetadataException('classifications');
        foreach ($patch['classifications'] as $key=>$add) {
            $old=property_exists($json,$key) ? $json->$key : [];
            if (!is_array($old) || count(array_filter($old,'is_string')) !== count($old)) throw new ComplexMetadataException('classifications');
            $json->$key=array_merge($old,array_values(array_diff($add,$old)));
        }
        $records=property_exists($json,'provider_records') ? $json->provider_records : [];
        if (!is_array($records)) throw new ComplexMetadataException('provider_records');
        foreach (array_merge([$patch['record']],$patch['additionalRecords'] ?? []) as $entry) {
            $record=(object)$entry;
            if (!in_array($record,$records)) $records[]=$record;
        }
        $json->provider_records=$records;
        return json_encode($json,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
}
