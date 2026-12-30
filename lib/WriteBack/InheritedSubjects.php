<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

use DOMElement;
use DOMXPath;

final class InheritedSubjects {
    public const PROPERTY = 'library:inheritedSubjects';
    public const NS = 'https://github.com/utrost/Library/ns/metadata/1/';

    /** A missing marker means the existing subjects belong to the source. */
    public static function decode(string $json): array {
        $labels = json_decode($json);
        if (!is_array($labels) || !array_is_list($labels) || array_filter($labels, static fn($s) => !is_string($s) || $s === '')) {
            throw new ComplexMetadataException('subjects');
        }
        return $labels;
    }

    /** Keep source-only values and remember precisely which ancestors Library contributed. */
    public static function project(array $existing, array $owned, array $direct, array $parents, array $remove): array {
        $key = static fn(string $s): string => mb_strtolower($s);
        $old = array_fill_keys(array_map($key, $owned), true);
        $removed = array_fill_keys(array_map($key, $remove), true);
        $values = [];
        foreach ($existing as $s) {
            $k = $key($s);
            if (!isset($old[$k]) && !isset($removed[$k])) $values[$k] ??= $s;
        }
        foreach ($direct as $s) $values[$key($s)] ??= $s;
        $inherited = [];
        foreach ($parents as $s) {
            $k = $key($s);
            if (isset($values[$k])) continue;
            $values[$k] = $s;
            $inherited[] = $s;
        }
        return [array_values($values), $inherited];
    }

    public static function edit(DOMXPath $xp, DOMElement $metadata, array $existing, array $direct, array $policy, array $fallback,bool $replace=false): array {
        $doc = $metadata->ownerDocument;
        $nodes = $xp->query('/opf:package/opf:metadata/opf:meta[@name="library:inheritedSubjects" or @property="library:inheritedSubjects"]');
        if ($nodes->length > 1) throw new ComplexMetadataException('subjects');
        $node = $nodes->item(0);
        $old = $node ? self::decode($node->hasAttribute('name') ? $node->getAttribute('content') : $node->textContent) : [];
        if (!$node && !$policy['parents'] && empty($policy['refresh'])) return [$fallback,[],[]];
        [$values,$owned] = self::project($replace ? [] : $existing,$old,$direct,$policy['parents'],$policy['remove']);
        if ($old !== $owned) {
            if ($node && ($node->childElementCount || $node->hasAttribute('id') || $node->hasAttribute('refines'))) throw new ComplexMetadataException('subjects');
            if (!$owned) $metadata->removeChild($node);
            else {
                if (!$node) {
                    $node = $doc->createElementNS(EpubMetadataWriter::OPF,'meta');
                    if ($doc->documentElement->getAttribute('version') === '3.0') {
                        $prefix = $doc->documentElement->getAttribute('prefix');
                        if (preg_match('/(?:^|\s)library:\s+(\S+)/',$prefix,$match)) {
                            if ($match[1] !== self::NS) throw new ComplexMetadataException('subjects');
                        } else $doc->documentElement->setAttribute('prefix',trim($prefix.' library: '.self::NS));
                        $node->setAttribute('property',self::PROPERTY);
                    } else $node->setAttribute('name',self::PROPERTY);
                    $metadata->appendChild($node);
                }
                $json = json_encode($owned,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                if ($node->hasAttribute('name')) $node->setAttribute('content',$json);
                else $node->textContent = $json;
            }
        }
        return [$values,$old,$owned];
    }
}
