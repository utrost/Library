<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

use DOMDocument;
use DOMElement;
use OCA\Library\Service\ArchiveCoverService;
use ZipArchive;

/** Edits only flat ComicInfo fields on the file-sync worker's private staged copy. */
final class ComicInfoWriter {
    public const FIELDS = ['title'=>'Title', 'publisher'=>'Publisher', 'publication'=>'Series', 'series'=>'Series',
        'seriesNumber'=>'Number', 'description'=>'Summary', 'language'=>'LanguageISO'];

    public static function prepare(string $path, array $values, bool $inspect, ?array $baseline = null, ?array $roles = null): array {
        $zip = new ZipArchive();
        if ($zip->open($path, $inspect ? ZipArchive::RDONLY : 0) !== true) throw new \DomainException('unsupported_format');
        try {
            if ($zip->numFiles < 1 || $zip->numFiles > ArchiveCoverService::MAX_ENTRY_COUNT) throw new \LengthException('file_limit');
            $member = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!$stat || ($stat['encryption_method'] ?? 0) !== 0) throw new \DomainException('unsupported_format');
                if (strcasecmp(basename($stat['name']), 'ComicInfo.xml') !== 0) continue;
                if ($member !== null || $stat['size'] > ArchiveCoverService::MAX_METADATA_BYTES) throw new \DomainException('unsupported_format');
                $member = $stat['name'];
            }
            $raw = $member === null ? '<ComicInfo/>' : $zip->getFromName($member, ArchiveCoverService::MAX_METADATA_BYTES + 1);
            [$review, $xml] = self::prepareXml($raw, $values, $inspect, $baseline, $roles);
            if ($xml !== null && !$zip->addFromString($member ?? 'ComicInfo.xml', $xml)) throw new \RuntimeException('staging_failed');
        } finally {
            if (!$zip->close()) throw new \RuntimeException('staging_failed');
        }
        if ($xml !== null) {
            $verified = self::prepare($path, $values, true, $baseline, $roles);
            if ($verified['before'] !== $review['after']) throw new \RuntimeException('staging_failed');
        }
        return ['entry'=>$member ?? 'ComicInfo.xml'] + $review;
    }

    /** Both archive formats use the same validated XML mutation and role comparison. */
    public static function prepareXml(string|false $raw, array $values, bool $inspect, ?array $baseline, ?array $roles): array {
        $doc = new DOMDocument();
        if (!is_string($raw) || $raw === '' || stripos($raw, '<!DOCTYPE') !== false
            || !@$doc->loadXML($raw, LIBXML_NONET) || $doc->doctype
            || $doc->documentElement->tagName !== 'ComicInfo' || $doc->documentElement->namespaceURI !== null) {
            throw new \DomainException('unsupported_format');
        }

        // Both catalogue fields occupy the same ComicInfo element.
        if (isset($values['series'], $values['publication'])) {
            if ($values['series'] !== $values['publication']) throw new ComplexMetadataException('series');
            unset($values['publication']);
        }
        $root = $doc->documentElement;
        $before = $after = [];
        foreach (array_intersect_key($values, self::FIELDS) as $field => $proposed) {
            $tag = self::FIELDS[$field];
            $node = null;
            foreach ($root->childNodes as $child) {
                if (!$child instanceof DOMElement || $child->tagName !== $tag || $child->namespaceURI !== null) continue;
                if ($node || $child->childElementCount || $child->hasAttributes()) throw new ComplexMetadataException($field);
                $node = $child;
            }
            if (count($proposed) > 1) throw new ComplexMetadataException($field);
            $before[$field] = $node ? [$node->textContent] : [];
            $after[$field] = $proposed;
            if ($before[$field] === $proposed || $inspect) continue;
            if (!$proposed) {
                $node?->parentNode->removeChild($node);
            } else {
                $node ??= $root->appendChild($doc->createElement($tag));
                $node->textContent = $proposed[0];
            }
        }
        $needsRoles = false;
        if (isset($values['authors'])) {
            $credits = ComicCredits::read($root);
            [$selected, $needsRoles] = ComicCredits::compare($credits, $values['authors'], $baseline, $roles);
            if (!$inspect) {
                if ($needsRoles) throw new \DomainException('choose_credit_roles');
                ComicCredits::write($root, $credits, $selected);
            }
            $before += $credits;
            $after += $selected;
        }
        $changed = $before !== $after;
        $xml = $changed && !$inspect ? $doc->saveXML() : null;
        if ($xml === false || ($xml !== null && strlen($xml) > ArchiveCoverService::MAX_METADATA_BYTES)) throw new \RuntimeException('staging_failed');
        return [['before'=>$before, 'after'=>$after, 'modified'=>$changed, 'needsRoles'=>$needsRoles], $xml];
    }
}
