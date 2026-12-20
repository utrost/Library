<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** Update one unambiguous representation. Retain unrelated refinements and bibliography keys. */
final class ShelfBookFields {
    public static function edit(DOMDocument $doc, DOMXPath $xp, DOMElement $metadata, string $field, array $values): array {
        $key=match($field) {
            'series'=>'calibre:series','seriesNumber'=>'calibre:series_index',
            'subtitle'=>'calibre:subtitle','genres'=>'ebooksorter:bibliography',
        };
        $aliases=[$key];
        if ($field==='seriesNumber') $aliases[]='library:collectionPosition';
        $nodes=[];
        $meta=$xp->query('opf:meta',$metadata);
        $byId=[];
        foreach ($xp->query('*[@id]',$metadata) as $element) {
            $id=$element->getAttribute('id');
            if (isset($byId[$id])) throw new ComplexMetadataException($field);
            $byId[$id]=$element;
        }
        foreach ($meta as $tag) {
            $property=$tag->getAttribute('property');
            if (in_array($tag->getAttribute('name'),$aliases,true) || in_array($property,$aliases,true)) $nodes[]=$tag;
            $ref=$tag->getAttribute('refines');
            if (!str_starts_with($ref,'#')) continue;
            $target=$byId[substr($ref,1)] ?? null;
            if ($field==='subtitle' && $property==='title-type' && trim($tag->textContent)==='subtitle') {
                if (!$target || $target->namespaceURI!=='http://purl.org/dc/elements/1.1/' || $target->localName!=='title') throw new ComplexMetadataException($field);
                $nodes[]=$target;
            }
            if ($property==='collection-type' && trim($tag->textContent)==='series' && in_array($field,['series','seriesNumber'],true)) {
                if (!$target || $target->getAttribute('property')!=='belongs-to-collection') throw new ComplexMetadataException($field);
                if ($field==='series') $nodes[]=$target;
                else {
                    $positionRef=$ref;
                    foreach ($meta as $part) if ($part->getAttribute('property')==='group-position' && $part->getAttribute('refines')===$ref) $nodes[]=$part;
                }
            }
        }
        if (count($nodes)>1) throw new ComplexMetadataException($field);
        $node=$nodes[0] ?? null;
        if ($node && $node->childElementCount) throw new ComplexMetadataException($field);
        $raw=$node ? ($node->hasAttribute('content') ? $node->getAttribute('content') : $node->textContent) : '';
        $before=$raw==='' ? [] : [$raw];
        if ($field==='genres') {
            $data=$node ? json_decode($raw) : new \stdClass();
            if (!is_object($data)) throw new ComplexMetadataException($field);
            $before=$data->genre ?? [];
            if (!is_array($before) || array_filter($before,static fn($v)=>!is_string($v))) throw new ComplexMetadataException($field);
            sort($before,SORT_STRING);
            $data->genre=$values;
            $new=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        } else {
            $new=$values[0] ?? '';
        }
        if ($values===$before) return [$before,$values];
        if ($new==='') {
            if ($node->hasAttribute('id')) throw new ComplexMetadataException($field);
            $metadata->removeChild($node);
        } else {
            if (!$node) {
                $node=$doc->createElementNS($metadata->namespaceURI,'meta');
                if ($field==='seriesNumber' && isset($positionRef)) {
                    $node->setAttribute('property','group-position');
                    $node->setAttribute('refines',$positionRef);
                } else {
                    $node->setAttribute('name',$key);
                    $node->setAttribute('content','');
                }
                $metadata->appendChild($node);
            }
            if ($node->hasAttribute('content')) $node->setAttribute('content',$new);
            else $node->textContent=$new;
        }
        return [$before,$values];
    }
}
