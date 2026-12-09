<?php

declare(strict_types=1);

namespace OCA\Library\Metadata;

use OCP\Files\File;
use ZipArchive;

final class CbzComicInfoMetadataExtractor {
    private ?string $lastError = null;

    public function getLastError(): ?string {
        return $this->lastError;
    }

/**
 * Extract CBZ ComicInfo.xml metadata and map it into Library's general publication model.
 * ComicInfo fields include <Series>, <Number>, <Writer>, <Year>, <Month>, <Day> and <Publisher>.
 *
 * @return array<string, string>
 */
public function extract(File $file): array {
    $this->lastError = null;
    $limits = new \OCA\Library\Service\ArchiveCoverService();
    $cbr = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) === 'cbr';
    if ($cbr && $file->getSize() > $limits::MAX_SOURCE_BYTES) {
        $this->lastError = 'CBR exceeds archive limits';
        return [];
    }

    $source = $file->fopen('rb');
    if (!is_resource($source)) {
        $this->lastError = 'Could not open CBZ archive';
        return [];
    }
    $temporary = null;
    $local = null;
    $zip = null;
    $opened = false;
    try {
        $magic = fread($source, 8);
        if (is_string($magic) && str_starts_with($magic, "Rar!\x1a\x07")) {
            $result = $limits->readCbr($file, false);
            if ($result['status'] !== 'ok') {
                $this->lastError = $result['reason'];
                return [];
            }
            return $result['content'] === '' ? [] : $this->parseComicInfoMetadata($result['content'], 'cbr-comicinfo');
        }
        if ($cbr && (!is_string($magic) || !str_starts_with($magic, 'PK'))) {
            $this->lastError = 'Unreadable or unsupported CBR archive';
            return [];
        }
        if (!class_exists(ZipArchive::class)) return [];
        $zip = new ZipArchive();
        $local = $limits->openLocalEquivalent($file, $source);
        $path = $this->localDescriptorPath($local ?? $source);
        if ($path === null) {
            if ($file->getSize() > $limits::MAX_SOURCE_BYTES) {
                $this->lastError = 'CBZ metadata exceeds archive limits';
                return [];
            }
            // Reopen non-seekable streams after the format probe.
            if (!stream_get_meta_data($source)['seekable'] || !@rewind($source)) {
                fclose($source);
                $source = $file->fopen('rb');
                if (!is_resource($source)) {
                    $this->lastError = 'Could not open CBZ archive';
                    return [];
                }
            }
            $temporary = tempnam(sys_get_temp_dir(), 'library-cbz-');
            if ($temporary === false || !$limits->copyArchiveSource($source, $temporary)) {
                $this->lastError = 'Could not stage bounded CBZ archive';
                return [];
            }
            $path = $temporary;
        }
        // ZIP's central directory permits a bounded member read without copying a local book.
        $opened = $zip->open($path, ZipArchive::RDONLY) === true;
        if (!$opened) {
            $this->lastError = 'Unsupported or corrupt CBZ archive';
            return [];
        }
        if ($zip->numFiles > $limits::MAX_ENTRY_COUNT) {
            $this->lastError = 'CBZ metadata exceeds archive limits';
            return [];
        }
        $index = $zip->locateName('ComicInfo.xml');
        if ($index === false) $index = $zip->locateName('ComicInfo.xml', ZipArchive::FL_NODIR | ZipArchive::FL_NOCASE);
        if ($index === false) return [];
        $entry = $zip->statIndex($index);
        if (!$entry || $entry['size'] > $limits::MAX_METADATA_BYTES ||
            !$limits->entryWithinBudget($entry['size'], $entry['comp_size'], filesize($path))) {
            $this->lastError = 'CBZ metadata exceeds archive limits';
            return [];
        }
        $xml = $limits->readZipEntryBounded($zip, $entry['name'], $limits::MAX_METADATA_BYTES);
        return $xml === null ? [] : $this->parseComicInfoMetadata($xml);
    } finally {
        if ($opened) $zip->close();
        if (is_resource($local)) fclose($local);
        if (is_resource($source)) fclose($source);
        if (is_string($temporary)) @unlink($temporary);
    }
}

private function localDescriptorPath($source): ?string {
    if (stream_get_meta_data($source)['wrapper_type'] !== 'plainfile') return null;
    $file = fstat($source);
    if (!$file || ($file['mode'] & 0170000) !== 0100000) return null;
    foreach (glob('/proc/self/fd/[0-9]*') ?: [] as $path) {
        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat && $file['dev'] === $stat['dev'] && $file['ino'] === $stat['ino']) return $path;
    }
    return null;
}

/**
 * @return array<string, string>
 */
public function parseComicInfoMetadata(string $comicInfoXml, string $source = 'cbz-comicinfo'): array {
    if (stripos($comicInfoXml, '<!DOCTYPE') !== false) return [];
    $xml = @simplexml_load_string($comicInfoXml, \SimpleXMLElement::class, LIBXML_NONET);
    if ($xml === false) {
        return [];
    }

    $metadata = [
        'metadataSource' => $source,
        'publicationType' => 'comic',
    ];

    $title = $this->comicInfoValue($xml, 'Title');
    if ($title !== null) {
        $metadata['title'] = $title;
    }

    $series = $this->comicInfoValue($xml, 'Series');
    $number = $this->comicInfoValue($xml, 'Number');
    if ($series !== null) {
        $metadata['publication'] = $series;
        $metadata['series'] = $series;
        if ($number !== null) $metadata['seriesNumber'] = $number;
        if (!isset($metadata['title'])) {
            $metadata['title'] = $number !== null ? $series . ' #' . $number : $series;
        }
    }

    if ($number !== null && $title !== null && $series !== null) {
        $metadata['subtitle'] = $series . ' #' . $number;
    }

    $creators = $this->comicInfoCreators($xml);
    if ($creators !== []) {
        $metadata['creators'] = implode('; ', $creators);
        $metadata['authors'] = $creators;
    }

    $publisher = $this->comicInfoValue($xml, 'Publisher');
    if ($publisher !== null) {
        $metadata['publisher'] = $publisher;
    }

    $date = $this->comicInfoDate($xml);
    if ($date !== null) {
        $metadata['publicationDate'] = $date;
    }

    return count($metadata) > 2 ? $metadata : [];
}

private function comicInfoValue(\SimpleXMLElement $xml, string $field): ?string {
    $value = trim((string)($xml->{$field} ?? ''));
    return $value === '' ? null : $value;
}

/**
 * @return array<int, string>
 */
private function comicInfoCreators(\SimpleXMLElement $xml): array {
    $creators = [];
    foreach (['Writer', 'Penciller', 'Inker', 'Colorist', 'Letterer', 'CoverArtist'] as $field) {
        $value = $this->comicInfoValue($xml, $field);
        if ($value === null) {
            continue;
        }
        // A comma can be part of a single person's displayed name: "Doe, John".
        foreach (preg_split('/[;]+/', $value) ?: [] as $creator) {
            $creator = trim($creator);
            if ($creator !== '') {
                $creators[$creator] = $creator;
            }
        }
    }
    return array_values($creators);
}

private function comicInfoDate(\SimpleXMLElement $xml): ?string {
    $year = $this->comicInfoValue($xml, 'Year');
    if ($year === null || !preg_match('/^\d{4}$/', $year)) {
        return null;
    }

    $month = $this->comicInfoValue($xml, 'Month');
    $day = $this->comicInfoValue($xml, 'Day');
    if ($month !== null && preg_match('/^\d{1,2}$/', $month)) {
        $monthNumber = max(1, min(12, (int)$month));
        if ($day !== null && preg_match('/^\d{1,2}$/', $day)) {
            $dayNumber = max(1, min(31, (int)$day));
            return sprintf('%04d-%02d-%02d', (int)$year, $monthNumber, $dayNumber);
        }
        return sprintf('%04d-%02d', (int)$year, $monthNumber);
    }

    return $year;
}

}
