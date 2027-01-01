<?php

declare(strict_types=1);

namespace OCA\Library\Metadata;

use OCP\Files\File;
use ZipArchive;

final class OpfEpubMetadataExtractor {
private ?string $lastError = null;

public function getLastError(): ?string {
    return $this->lastError;
}

/**
 * @return array<string, mixed>
 */
public function extractEpub(File $file): array {
    $this->lastError = null;
    if (!class_exists(ZipArchive::class)) {
        return [];
    }

    $temporaryPath = tempnam(sys_get_temp_dir(), 'library-epub-');
    if ($temporaryPath === false) {
        return [];
    }

    try {
        // Stream the archive to the temporary file, avoiding a whole-book PHP buffer.
        if (method_exists($file, 'fopen')) {
            $source = $file->fopen('rb');
            if (!is_resource($source)) { throw new \RuntimeException('Unable to open archive metadata stream'); }
            try {
                $target = fopen($temporaryPath, 'wb');
                if (!is_resource($target)) { throw new \RuntimeException('Unable to open temporary metadata archive'); }
                try {
                    if (stream_copy_to_stream($source, $target) === false) {
                        throw new \RuntimeException('Unable to copy metadata archive');
                    }
                } finally { fclose($target); }
            } finally { fclose($source); }
        } elseif (file_put_contents($temporaryPath, $file->getContent()) === false) {
            throw new \RuntimeException('Unable to copy metadata archive');
        }
        $zip = new ZipArchive();
        if ($zip->open($temporaryPath) !== true) {
            $this->lastError = 'Unsupported or corrupt EPUB archive';
            return [];
        }

        $containerXml = $zip->getFromName('META-INF/container.xml');
        if (!is_string($containerXml) || $containerXml === '') {
            $zip->close();
            return [];
        }

        $opfPath = $this->findRootfilePath($containerXml);
        if ($opfPath === null) {
            $zip->close();
            return [];
        }

        $opfXml = $zip->getFromName($opfPath);
        $zip->close();
        if (!is_string($opfXml) || $opfXml === '') {
            return [];
        }

        $metadata = $this->parseOpfMetadata($opfXml, 'epub-opf');
        if ($metadata !== []) {
            $metadata['publicationType'] = $metadata['publicationType'] ?? 'book';
        }
        return $metadata;
    } finally {
        @unlink($temporaryPath);
    }
}

/**
 * @return array<string, mixed>
 */
public function extractStandaloneOpf(File $file): array {
    return $this->parseOpfMetadata($file->getContent(), 'opf'); // metadataSource' => 'opf'
}

private function findRootfilePath(string $containerXml): ?string {
    $xml = @simplexml_load_string($containerXml);
    if ($xml === false) {
        return null;
    }

    foreach ($xml->xpath('//*[local-name()="rootfile"]') ?: [] as $rootfile) {
        $attributes = $rootfile->attributes();
        if (isset($attributes['full-path'])) {
            $path = trim((string)$attributes['full-path']);
            if ($path !== '') {
                return $path;
            }
        }
    }

    return null;
}

/**
 * OPF package metadata, including dc:title, dc:creator, dc:language, dc:publisher and dc:date.
 *
 * @return array<string, mixed>
 */
public function parseOpfMetadata(string $opfXml, string $source): array {
    $xml = @simplexml_load_string($opfXml);
    if ($xml === false) {
        return [];
    }

    $dc = $xml->children('http://purl.org/dc/elements/1.1/');
    if (isset($xml->metadata)) {
        $dc = $xml->metadata->children('http://purl.org/dc/elements/1.1/');
    }

    $metadata = [
        'metadataSource' => $source,
    ];

    $title = $this->firstXmlValue($dc->title ?? null);
    if ($title !== null) {
        $metadata['title'] = $title;
    }

    $creators = $this->xmlValues($dc->creator ?? null);
    if ($creators !== []) {
        $metadata['creators'] = implode('; ', $creators);
        $metadata['authors'] = $creators;
        $sortById = [];
        foreach ($xml->xpath('//*[local-name()="metadata"]/*[local-name()="meta"]') ?: [] as $meta) {
            if (strtolower(trim((string)($meta['property'] ?? ''))) !== 'file-as') continue;
            $refines = trim((string)($meta['refines'] ?? ''));
            if (!str_starts_with($refines, '#')) continue;
            $sortById[substr($refines, 1)] = trim((string)$meta);
        }
        $sortNames = [];
        foreach ($dc->creator as $creator) {
            $credit = trim((string)$creator);
            if ($credit === '') continue;
            $id = trim((string)($creator->attributes()['id'] ?? ''));
            $opfAttributes = $creator->attributes('http://www.idpf.org/2007/opf');
            $sort = $id !== '' && isset($sortById[$id]) ? $sortById[$id] : trim((string)($opfAttributes['file-as'] ?? ''));
            if ($sort !== '' && mb_check_encoding($sort, 'UTF-8') && mb_strlen($sort) <= 255 && !preg_match('/[\x00-\x1f\x7f]/u', $sort)) $sortNames[$credit] = $sort;
        }
        if ($sortNames) $metadata['authorSortNames'] = $sortNames;
    }

    $language = $this->firstXmlValue($dc->language ?? null);
    if ($language !== null) {
        $metadata['language'] = $language;
    }

    $publisher = $this->firstXmlValue($dc->publisher ?? null);
    if ($publisher !== null) {
        $metadata['publisher'] = $publisher;
    }

    foreach ($dc->date ?? [] as $date) {
        $event = strtolower(trim((string)$date->attributes('http://www.idpf.org/2007/opf')['event']));
        if (!in_array($event, ['modification', 'creation'], true) && trim((string)$date) !== '') {
            $metadata['publicationDate'] = trim((string)$date);
            break;
        }
    }

    $xml->registerXPathNamespace('pkg', 'http://www.idpf.org/2007/opf');
    foreach ($xml->xpath('/pkg:package/pkg:metadata/pkg:meta[@name="ebooksorter:bibliography" or @property="ebooksorter:bibliography"]') ?: [] as $entry) {
        $data = json_decode(isset($entry['content']) ? (string)$entry['content'] : (string)$entry, true);
        foreach (['dewey_decimal_class' => 'DDC', 'lc_classifications' => 'LCC'] as $field => $scheme) {
            foreach (is_array($data[$field] ?? null) ? $data[$field] : [] as $code) {
                if (is_string($code) && trim($code) !== '') $metadata['classifications'][] = $scheme . ': ' . trim($code);
            }
        }
        foreach (is_array($data['genre'] ?? null) ? $data['genre'] : [] as $genre) {
            if (is_string($genre) && trim($genre)!=='') $metadata['genres'][]=trim($genre);
        }
        if (is_string($data['genre'][0] ?? null) && trim($data['genre'][0]) !== '') $metadata['genre'] = trim($data['genre'][0]);
    }

    $xml->registerXPathNamespace('dc', 'http://purl.org/dc/elements/1.1/');
    $subtitles=[]; $subtitleIds=[];
    foreach ($xml->xpath('/pkg:package/pkg:metadata/pkg:meta[@property="title-type"]') ?: [] as $type) {
        if (trim((string)$type)!=='subtitle') continue;
        $ref=(string)$type['refines'];
        if (!str_starts_with($ref,'#') || strlen($ref)<2) continue;
        foreach ($dc->title as $part) if ($ref==='#'.(string)$part['id']) {
            $subtitles[]=trim((string)$part);
            $subtitleIds[substr($ref,1)]=true;
        }
    }
    foreach ($xml->xpath('/pkg:package/pkg:metadata/pkg:meta[@name="calibre:subtitle" or @property="calibre:subtitle"]') ?: [] as $part) $subtitles[]=trim((string)($part['content'] ?? $part));
    if ($subtitleIds) foreach ($dc->title as $part) {
        if (!isset($subtitleIds[(string)$part['id']])) { $metadata['title']=trim((string)$part); break; }
    }
    if ($subtitles) $metadata['subtitle']=$subtitles[0];
    if (count(array_unique(array_map(UnicodeText::nfc(...), $subtitles)))>1) $metadata['_ambiguous']['subtitle']=['embedded'=>$subtitles];

    $description = $this->firstXmlValue($dc->description ?? null);
    if ($description !== null) {
        $description = self::normalizeDescription($description);
        if ($description !== null) {
            $metadata['description'] = $description;
        }
    }

    $subjects = $this->xmlValues($dc->subject ?? null);
    if ($subjects !== []) {
        $marker = $xml->xpath('/pkg:package/pkg:metadata/pkg:meta[@name="library:inheritedSubjects" or @property="library:inheritedSubjects"]') ?: [];
        if (count($marker) === 1) {
            $entry = $marker[0];
            $owned = json_decode(isset($entry['content']) ? (string)$entry['content'] : (string)$entry,true);
            if (is_array($owned) && array_is_list($owned) && !array_filter($owned, static fn($s)=>!is_string($s))) {
                $subjects = array_values(array_diff($subjects,$owned));
            }
        }
        $metadata['subjects'] = $subjects;
    }

    $series = $this->extractSeries($xml,$metadata);
    if ($series !== null) {
        $metadata['publication'] = $series['name'];
        $metadata['series'] = $series['name'];
        if ($series['number'] !== null) {
            $metadata['seriesNumber'] = $series['number'];
        }
    }

    foreach (\OCA\Library\WriteBack\EpubMetadataWriter::PERIODICAL as $field=>$name) {
        $nodes=$xml->xpath('/pkg:package/pkg:metadata/pkg:meta[@name="'.$name.'" or @property="'.$name.'"]') ?: [];
        if (count($nodes)===1) {
            $value=trim((string)($nodes[0]['content'] ?? $nodes[0]));
            if ($value!=='') $metadata[$field]=$value;
        }
    }

    $publicationType = $this->normalizePublicationType($this->firstXmlValue($dc->type ?? null));
    if ($publicationType !== null) {
        $metadata['publicationType'] = $publicationType;
    }

    $identifiers = $this->extractIdentifiers($dc->identifier ?? null, $source);
    if ($identifiers !== []) {
        $metadata['identifiers'] = $identifiers;
    }

    return count($metadata) > 1 ? $metadata : [];
}

/**
 * @return array<int, array{scheme:string,displayValue:string,source:string,userEdited:bool}>
 */
private function extractIdentifiers(mixed $nodes, string $source): array {
    $identifiers = [];
    if ($nodes === null) {
        return [];
    }

    foreach ($nodes as $node) {
        $value = trim((string)$node);
        if ($value === '') {
            continue;
        }
        // The dc namespace can hide an unprefixed attribute from direct
        // SimpleXML array access; read it from the node's own attributes.
        $attributes = $node->attributes();
        $scheme = strtolower(trim((string)($attributes['scheme'] ?? '')));
        $opfAttributes = $node->attributes('http://www.idpf.org/2007/opf');
        if ($scheme === '' && isset($opfAttributes['scheme'])) {
            $scheme = strtolower(trim((string)$opfAttributes['scheme']));
        }

        $compact = strtoupper((string)preg_replace('/[\s-]+/u', '', $value));
        if ($scheme === '' && preg_match('/^(ASIN|GGKEY)\s*:\s*([A-Za-z0-9_-]+)$/iu', $value, $labelled) === 1) {
            $scheme = strtolower($labelled[1]);
        }
        // Eight digits alone are common vendor IDs; require an ISSN label.
        if (($scheme === 'isbn' || ($scheme === '' && preg_match('/^(?:(?:URN:)?ISBN:?)?(\d{9}[\dX]|\d{13})$/i', $compact) === 1))
            && preg_match('/(\d{9}[\dX]|\d{13})$/i', $compact) === 1) {
            $identifiers[] = ['scheme' => 'isbn', 'displayValue' => $value, 'source' => $source, 'userEdited' => false];
        } elseif (($scheme === 'issn' || ($scheme === '' && preg_match('/^(?:URN:)?ISSN:?(\d{7}[\dX])$/i', $compact) === 1))
            && preg_match('/(\d{7}[\dX])$/i', $compact) === 1) {
            $identifiers[] = ['scheme' => 'issn', 'displayValue' => $value, 'source' => $source, 'userEdited' => false];
        } elseif (in_array($scheme, ['asin', 'ggkey'], true)) {
            $identifiers[] = ['scheme' => $scheme, 'displayValue' => $value, 'source' => $source, 'userEdited' => false];
        }
    }
    return $identifiers;
}

/** @return array{name:string, number:?string}|null */
private function extractSeries(\SimpleXMLElement $xml, array &$metadata): ?array {
    $calibreSeries = null;
    $calibreNumber = null;
    $variants=['series'=>[],'seriesNumber'=>[]];
    $opf3Collections = [];
    $opf3SeriesIds = [];
    $opf3Positions = [];

    foreach ($xml->xpath('//*[local-name()="metadata"]/*[local-name()="meta"]') ?: [] as $meta) {
        $name = strtolower(trim((string)($meta['name'] ?? '')));
        $property = strtolower(trim((string)($meta['property'] ?? '')));
        $value = trim((string)($meta['content'] ?? ''));
        if ($value === '') {
            $value = trim((string)$meta);
        }
        if ($value === '') {
            continue;
        }

        if ($name === 'calibre:series' || $property === 'calibre:series') {
            $calibreSeries ??= $value;
            $variants['series'][]=$value;
        } elseif ($name === 'calibre:series_index' || $property === 'calibre:series_index') {
            $calibreNumber ??= $value;
            $variants['seriesNumber'][]=$value;
        }

        $refines = trim((string)($meta['refines'] ?? ''));
        $refinedId = str_starts_with($refines, '#') ? substr($refines, 1) : '';
        if ($property === 'belongs-to-collection') {
            $id = trim((string)($meta['id'] ?? ''));
            if ($id !== '') {
                $opf3Collections[$id] = $value;
            }
        } elseif ($property === 'collection-type' && strtolower($value) === 'series' && $refinedId !== '') {
            $opf3SeriesIds[] = $refinedId;
        } elseif ($property === 'group-position' && $refinedId !== '') {
            $opf3Positions[$refinedId] = $value;
        }
    }

    foreach ($opf3SeriesIds as $id) {
        if (isset($opf3Collections[$id])) $variants['series'][]=$opf3Collections[$id];
        if (isset($opf3Positions[$id])) $variants['seriesNumber'][]=$opf3Positions[$id];
    }
    foreach ($variants as $field=>$entries) {
        $distinct=array_values(array_unique($entries));
        if (count(array_unique(array_map(UnicodeText::nfc(...), $distinct)))>1) $metadata['_ambiguous'][$field]=['embedded'=>$distinct];
    }
    // Preserve the existing Calibre-name precedence and keep its position paired
    // with that name. A missing position stays unknown (never implicitly book 1).
    if ($calibreSeries !== null) {
        return ['name' => $calibreSeries, 'number' => $calibreNumber];
    }
    foreach ($opf3SeriesIds as $id) {
        if (isset($opf3Collections[$id])) {
            return ['name' => $opf3Collections[$id], 'number' => $opf3Positions[$id] ?? null];
        }
    }
    return null;
}

private function normalizePublicationType(?string $type): ?string {
    if ($type === null) {
        return null;
    }

    return match (strtolower(trim($type))) {
        'book', 'text' => 'book',
        'comic', 'comic book' => 'comic',
        'magazine' => 'magazine',
        'journal' => 'journal',
        'manual' => 'manual',
        'catalog', 'catalogue' => 'catalogue',
        'other' => 'other',
        default => null,
    };
}

public static function normalizeDescription(string $value): ?string {
    $text = trim($value);
    if ($text === '') {
        return null;
    }
    for ($i = 0; $i < 2; $i++) {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        if ($decoded === $text) {
            break;
        }
        $text = $decoded;
    }
    $text = preg_replace('/<\s*(script|style)\b[^>]*>[\s\S]*?<\s*\/\s*\1\s*>/iu', '', $text) ?? $text;
    $text = preg_replace('/<\s*(br|hr)\b[^>]*\/?>/iu', "\n", $text) ?? $text;
    $text = preg_replace('/<\s*\/\s*(p|div|section|article|blockquote|li|tr|h[1-6])\s*>/iu', "\n\n", $text) ?? $text;
    $text = preg_replace('/<\s*(p|div|section|article|blockquote|ul|ol|li|table|tbody|thead|tr|td|th|h[1-6])\b[^>]*>/iu', '', $text) ?? $text;
    $text = strip_tags($text);
    $text = str_replace("\u{00a0}", ' ', $text);
    $text = preg_replace('/[^\S\r\n]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/[ \t]*\n[ \t]*/u', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
    $text = trim($text);
    return $text === '' ? null : $text;
}

private function firstXmlValue(mixed $nodes): ?string {
    foreach ($this->xmlValues($nodes) as $value) {
        return $value;
    }
    return null;
}

/**
 * @return array<int, string>
 */
private function xmlValues(mixed $nodes): array {
    if ($nodes === null) {
        return [];
    }

    $values = [];
    foreach ($nodes as $node) {
        $value = trim((string)$node);
        if ($value !== '') {
            $values[] = $value;
        }
    }
    return $values;
}
}
