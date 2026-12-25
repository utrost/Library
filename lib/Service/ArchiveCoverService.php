<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Reader\LargeEpubDirectory;
use OCP\Files\File;
use Throwable;
use ZipArchive;

/**
 * Read-only archive inspection with one shared resource and image policy.
 *
 * Whole-source staging is capped at 256 MiB. Seekable local ZIPs can be
 * larger. Solid and external archive extraction also bounds total declared
 * expansion. Individual cover reads and image decoding have separate limits.
 */
final class ArchiveCoverService {
    public const MAX_SOURCE_BYTES = 256 * 1024 * 1024;
    public const MAX_LOCAL_ZIP_BYTES = 2147483648;
    public const MAX_ENTRY_COUNT = 10_000;
    public const MAX_METADATA_BYTES = 2 * 1024 * 1024;
    public const MAX_EXTRACTED_BYTES = ManualCoverValidator::MAX_BYTES;
    public const MAX_UNCOMPRESSED_BYTES = 100 * 1024 * 1024;
    public const MAX_EXPANSION_RATIO = 200;
    public const WALL_TIMEOUT_SECONDS = 8.0;
    public const TERMINATE_GRACE_SECONDS = 0.25;
    private const MAX_STDERR_BYTES = 64 * 1024;

    private ManualCoverValidator $coverValidator;
    /** @var array<string,int|float> */
    private array $limits;

    /** @param array<string,int|float> $limits Test-only limit overrides are supported without changing production defaults. */
    public function __construct(?ManualCoverValidator $coverValidator = null, array $limits = []) {
        $this->coverValidator = $coverValidator ?? new ManualCoverValidator();
        $this->limits = array_merge([
            'wallTimeoutSeconds' => self::WALL_TIMEOUT_SECONDS,
            'terminateGraceSeconds' => self::TERMINATE_GRACE_SECONDS,
            'maxSourceBytes' => self::MAX_SOURCE_BYTES,
            'maxEntries' => self::MAX_ENTRY_COUNT,
            'maxMetadataBytes' => self::MAX_METADATA_BYTES,
            'maxExtractedBytes' => self::MAX_EXTRACTED_BYTES,
            'maxUncompressedBytes' => self::MAX_UNCOMPRESSED_BYTES,
            'maxExpansionRatio' => self::MAX_EXPANSION_RATIO,
        ], $limits);
    }

    /** @return array{status:string,reason:string,content:string|null,mimeType:string|null,entryName:string|null} */
    public function firstImageCover(string $archivePath, string $actualContainerType): array {
        if (!$this->sourceWithinBudget($archivePath)) {
            return $this->blocked('blocked-resource-limit', 'Archive source byte limit exceeded.');
        }
        if ($actualContainerType === 'application/x-7z-compressed') {
            return $this->firstExternalImageCover($archivePath, ['7z', '7za', '7zr', 'bsdtar'], 'sevenzip-first-image-fallback', 'Library read-only 7z cover fallback found the first image; files are left as-is.');
        }
        if ($actualContainerType === 'application/x-rar-compressed') {
            return $this->firstExternalImageCover($archivePath, ['7z', '7za', 'unrar', 'bsdtar'], 'rar-first-image-fallback', 'Library read-only RAR cover fallback found the first image; files are left as-is.');
        }
        return $this->blocked('unsupported-container', 'Read-only archive cover extraction only handles 7z/RAR containers after the ZIP fallback.');
    }

    public function localDescriptorPath($source): ?string {
        if (stream_get_meta_data($source)['wrapper_type'] !== 'plainfile') return null;
        return $this->descriptorForStat(fstat($source));
    }

    private function descriptorForStat(array|false $file): ?string {
        if (!$file || ($file['mode'] & 0170000) !== 0100000 || !$file['ino']) return null;
        foreach (glob('/proc/self/fd/[0-9]*') ?: [] as $path) {
            clearstatcache(true, $path);
            $stat = @stat($path);
            if ($stat && $file['dev'] === $stat['dev'] && $file['ino'] === $stat['ino']
                && $file['size'] === $stat['size']) return $path;
        }
        return null;
    }

    /** Obtain an owned native handle for a Files-wrapped local stream, retaining its original access lock. */
    public function openLocalEquivalent(\OCP\Files\File $file, mixed $source, bool $existingDescriptorOnly = false): mixed {
        if (stream_get_meta_data($source)['wrapper_type'] === 'plainfile') return null;
        $expected = fstat($source);
        if (!$expected || ($expected['mode'] & 0170000) !== 0100000 || !$expected['ino']) return null;
        $storage = $file->getStorage();
        if (!$storage->isLocal() || $file->isEncrypted()) return null;
        // A storage implementation may materialize getLocalFile(). The reader can use only an already-open inode.
        $path = $existingDescriptorOnly ? $this->descriptorForStat($expected) : $storage->getLocalFile($file->getInternalPath());
        if (!is_string($path) || !str_starts_with($path, '/')) return null;
        $local = @fopen($path, 'rb');
        if (!$local) return null;
        $actual = fstat($local);
        if ($actual && $actual['dev'] === $expected['dev'] && $actual['ino'] === $expected['ino']
            && $actual['size'] === $expected['size']) return $local;
        fclose($local);
        return null;
    }

    /** @return array{status:string,image:?array} */
    public function cbzFirstImage(File $file): array {
        $content = $this->withZip($file, function (ZipArchive $zip, int $bytes, int $deadline): ?string {
            $first = null;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                if (hrtime(true) >= $deadline) throw new \LengthException();
                $name = $zip->getNameIndex($index);
                if (is_string($name) && !str_ends_with($name, '/') && $this->coverMimeType($name) !== null
                    && ($first === null || strnatcasecmp($name, $first) < 0)) {
                    $first = $name;
                }
            }
            if ($first === null) {
                return null;
            }
            $stat = $zip->statName($first);
            if (!$stat || $stat['size'] > self::MAX_EXTRACTED_BYTES
                || !$this->entryWithinBudget($stat['size'], $stat['comp_size'], $bytes)) {
                throw new \LengthException();
            }
            return $this->readZipEntryBounded($zip, $first, self::MAX_EXTRACTED_BYTES, $deadline) ?? '';
        }, checkDirectory: true);
        if ($content === null) return ['status' => 'blocked-no-image-entry', 'image' => null];
        $image = $this->validateExtractedCover($content);
        return ['status' => $image === null ? 'blocked-invalid-cover' : 'cbz-first-image-fallback', 'image' => $image];
    }

    /** Open the ZIP from the authorized local handle, or from a bounded temporary copy. */
    public function withZip(File $file, callable $read, bool $checkDirectory = false): mixed {
        $reported = $file->getSize();
        $copyLimit = self::MAX_SOURCE_BYTES;
        if ($reported > self::MAX_LOCAL_ZIP_BYTES) throw new \LengthException();
        if ($reported > $copyLimit && (!$file->getStorage()->isLocal() || $file->isEncrypted())) throw new \LengthException();
        $deadline = hrtime(true) + 10_000_000_000;
        $source = $file->fopen('rb');
        if (!is_resource($source)) throw new \UnexpectedValueException();
        $local = $temporary = $staged = null;
        $zip = new ZipArchive();
        $opened = false;
        try {
            $local = $this->openLocalEquivalent($file, $source, existingDescriptorOnly: true);
            $path = $this->localDescriptorPath($local ?? $source);
            if ($path === null) {
                if ($reported > $copyLimit) throw new \LengthException();
                $temporary = tempnam(sys_get_temp_dir(), 'library-read-');
                if (!$temporary || !$this->copyArchiveSource($source, $temporary,$deadline)) throw new \UnexpectedValueException();
                $path = $temporary;
            }
            clearstatcache(true, $path);
            $bytes = filesize($path);
            if ($bytes === false || $bytes <= 0 || $bytes > self::MAX_LOCAL_ZIP_BYTES) throw new \LengthException();
            $large = $bytes > $copyLimit || $reported > $copyLimit;
            if ($large) {
                if ($temporary !== null || $bytes != $reported) {
                    throw new \LengthException();
                }
            }
            if ($large || $checkDirectory) {
                if ($temporary !== null) {
                    $staged = fopen($temporary, 'rb');
                    if (!is_resource($staged)) throw new \UnexpectedValueException();
                }
                LargeEpubDirectory::check($staged ?? $local ?? $source, $bytes);
            }
            $opened = $zip->open($path, ZipArchive::RDONLY) === true;
            if (!$opened) throw new \UnexpectedValueException();
            if ($zip->numFiles > self::MAX_ENTRY_COUNT) throw new \LengthException();
            if (hrtime(true) >= $deadline) throw new \LengthException();
            if ($checkDirectory) $this->checkZipNames($zip, $deadline);
            return $read($zip, $bytes, $deadline);
        } finally {
            if ($opened) $zip->close();
            if (is_resource($staged)) fclose($staged);
            if (is_resource($local)) fclose($local);
            fclose($source);
            if (is_string($temporary)) unlink($temporary);
        }
    }

    /** Bound member names before consulting cover metadata or decompressing an image. */
    private function checkZipNames(ZipArchive $zip, int $deadline): void {
        $remaining = self::MAX_METADATA_BYTES;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (!is_string($name) || !$this->isSafeZipMemberName($name)) {
                throw new \UnexpectedValueException();
            }
            $remaining -= strlen($name);
            if ($remaining < 0 || hrtime(true) >= $deadline) {
                throw new \LengthException();
            }
        }
    }

    /** @return array<string,mixed> */
    public function readCbr(\OCP\Files\File $file, bool $cover): array {
        $limit = (int)$this->limits['maxSourceBytes'];
        if ($file->getSize() > $limit) {
            return $this->blocked('blocked-resource-limit', 'CBR exceeds archive limits');
        }
        $source = $file->fopen('rb');
        if (!is_resource($source)) {
            return $this->blocked('blocked-read', 'Could not open CBR archive');
        }
        $temporary = null;
        $local = null;
        try {
            // Pass local streams by descriptor. Spool other backends with the same byte ceiling.
            $stat = fstat($source);
            if (($stat['size'] ?? 0) > $limit) return $this->blocked('blocked-resource-limit', 'CBR exceeds archive limits');
            $local = $this->openLocalEquivalent($file, $source);
            if ($local === null && (stream_get_meta_data($source)['wrapper_type'] !== 'plainfile' || (($stat['mode'] ?? 0) & 0170000) !== 0100000)) {
                $temporary = tempnam(sys_get_temp_dir(), 'library-cbr-');
                if ($temporary === false || !$this->copyArchiveSource($source, $temporary)) return $this->blocked('blocked-read', 'Could not stage bounded CBR archive');
                fclose($source);
                $source = fopen($temporary, 'rb');
                if (!is_resource($source)) return $this->blocked('blocked-read', 'Could not open CBR archive');
            }
            $outputLimit = (int)$this->limits[$cover ? 'maxExtractedBytes' : 'maxMetadataBytes'];
            $result = $this->runCommand(['/usr/bin/python3', '-I', __DIR__ . '/../Metadata/reader/cbr.py', $cover ? 'cover' : 'metadata',
                (string)$limit, (string)$this->limits['maxEntries'], (string)$this->limits['maxMetadataBytes'], (string)$outputLimit,
                (string)$this->limits['maxExpansionRatio'], (string)$this->limits['maxUncompressedBytes']], $outputLimit, $local ?? $source);
            if ($result['timedOut']) return $this->blocked('blocked-extractor-timeout', 'CBR extractor timed out');
            if ($result['limitExceeded'] || $result['exitCode'] === 3) return $this->blocked('blocked-resource-limit', 'CBR exceeds archive limits');
            if ($result['exitCode'] === 4 || $result['exitCode'] === 127) return $this->blocked('blocked-missing-archive-extractor', 'CBR extractor unavailable');
            if ($result['exitCode'] !== 0) return $this->blocked('blocked-invalid-archive', 'Unreadable or unsupported CBR archive');
            return ['status' => 'ok', 'content' => $result['stdout']];
        } finally {
            if (is_resource($local)) fclose($local);
            if (is_resource($source)) fclose($source);
            if (is_string($temporary)) @unlink($temporary);
        }
    }

    /** Return a bounded index or one validated raster page from the current file. */
    public function comicResource(\OCP\Files\File $file, ?array $member): array {
        $size = (int)$file->getSize();
        if ($size <= 0 || $size > 2147483648) throw new \LengthException('archive-size');
        if ($size > self::MAX_SOURCE_BYTES && (!$file->getStorage()->isLocal() || $file->isEncrypted())) throw new \LengthException('archive-size');
        $source = $file->fopen('rb');
        if (!is_resource($source)) throw new \UnexpectedValueException('source');
        $native = $temp = $copy = null;
        try {
            $native = $this->openLocalEquivalent($file, $source, existingDescriptorOnly: true);
            $handle = $native ?? $source;
            if ($this->localDescriptorPath($handle) === null) {
                if ($size > self::MAX_SOURCE_BYTES) throw new \LengthException('archive-size');
                $temp = tempnam(sys_get_temp_dir(), 'library-comic-');
                if (!$temp || !$this->copyArchiveSource($source, $temp, hrtime(true) + 10_000_000_000)) throw new \UnexpectedValueException('source');
                $copy = fopen($temp, 'rb');
                if (!$copy) throw new \UnexpectedValueException('source');
                $handle = $copy;
            }
            if (fstat($handle)['size'] !== $size) throw new \DomainException('edition');
            if (fread($handle, 4) === "PK\x03\x04") LargeEpubDirectory::check($handle, $size);
            rewind($handle);
            $command = ['/usr/bin/python3', '-I', __DIR__ . '/../Metadata/reader/comic_pages.py'];
            if ($member !== null) $command[] = base64_encode(json_encode($member, JSON_THROW_ON_ERROR));
            $result = $this->runCommand($command, $member === null ? self::MAX_METADATA_BYTES : self::MAX_EXTRACTED_BYTES, $handle);
            if ($result['timedOut'] || $result['limitExceeded'] || $result['exitCode'] === 3) throw new \LengthException('archive-budget');
            if ($result['exitCode'] === 4) throw new \UnexpectedValueException('decoder-unavailable');
            if ($result['exitCode'] !== 0) throw new \UnexpectedValueException('damaged');
            if ($member === null) return json_decode($result['stdout'], true, 12, JSON_THROW_ON_ERROR);
            $image = $this->validateExtractedCover($result['stdout']);
            if ($image === null) throw new \UnexpectedValueException('damaged-page');
            return [$image['content'], $image['mimeType']];
        } finally {
            if (is_resource($copy)) fclose($copy);
            if (is_string($temp)) unlink($temp);
            if (is_resource($native)) fclose($native);
            fclose($source);
        }
    }


    public function environmentCapabilities(): array {
        return [
            'phpZipArchive' => class_exists(\ZipArchive::class),
            'sevenZipCommand' => $this->firstAvailableCommand(['7z', '7za', '7zr']),
            'rarCommand' => $this->firstAvailableCommand(['7z', '7za', 'unrar']),
            'bsdtarCommand' => $this->firstAvailableCommand(['bsdtar']),
            'policy' => 'inspect-only; files are left as-is',
        ];
    }

    public function commandAvailable(string $command): bool {
        return $this->firstAvailableCommand([$command]) !== null;
    }

    /** Copy a Nextcloud source stream without ever creating an oversized temporary archive. */
    public function copyArchiveSource(mixed $source, string $destination, ?int $deadline = null): bool {
        if (!is_resource($source)) {
            @unlink($destination);
            return false;
        }
        $target = @fopen($destination, 'wb');
        if (!is_resource($target)) {
            @unlink($destination);
            return false;
        }
        $written = 0;
        $ok = true;
        try {
            while (!feof($source)) {
                if ($deadline !== null && hrtime(true)>=$deadline) throw new \LengthException();
                $remaining = (int)$this->limits['maxSourceBytes'] - $written;
                $chunk = fread($source, min(65536, max(1, $remaining + 1)));
                if ($chunk === false) { $ok = false; break; }
                if ($chunk === '') { $ok = feof($source); break; }
                $written += strlen($chunk);
                if ($written > (int)$this->limits['maxSourceBytes'] || fwrite($target, $chunk) !== strlen($chunk)) {
                    $ok = false;
                    break;
                }
            }
        } catch (Throwable) {
            $ok = false;
        } finally {
            fclose($target);
        }
        if (!$ok) { @unlink($destination); }
        return $ok;
    }

    /** External extractors can interpret brackets as pattern syntax, even after --. */
    public function isSafeEntryName(string $name): bool {
        return strpbrk($name, '[]') === false && $this->isSafeZipMemberName($name);
    }

    /** ZipArchive stats and opens literal member names. Square brackets have no special meaning. */
    public function isSafeZipMemberName(string $name): bool {
        if ($name === '' || strlen($name) > 4096 || str_starts_with($name, '-') || str_starts_with($name, '/') || str_starts_with($name, '\\')) {
            return false;
        }
        // Extractors differ in how they interpret these names even after an option
        // delimiter: 7z supports @listfiles, and glob/colon forms can be expanded or
        // treated as drive/stream syntax. Archive member names never need them here.
        if (preg_match('//u', $name) !== 1
            || preg_match('/[\p{Cc}\p{Cf}]/u', $name) === 1
            || strpbrk($name, '*?') !== false
            || str_contains($name, ':')
            || str_contains($name, '\\')) {
            return false;
        }
        $candidate = str_ends_with($name, '/') ? substr($name, 0, -1) : $name;
        if ($candidate === '') { return false; }
        foreach (explode('/', $candidate) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '@') || str_starts_with($segment, '-')) { return false; }
        }
        return true;
    }

    public function entryWithinBudget(int $uncompressedBytes, int $compressedBytes, int $sourceBytes): bool {
        if ($uncompressedBytes < 0 || $uncompressedBytes > (int)$this->limits['maxUncompressedBytes']) { return false; }
        $basis = $compressedBytes > 0 ? $compressedBytes : max(1, $sourceBytes);
        return $this->withinExpansionRatio($uncompressedBytes, $basis);
    }

    /** Return the new aggregate, or null if addition/limits/ratio would overflow or be exceeded. */
    public function addUncompressedToAggregate(int $totalBytes, int $additionalBytes, int $sourceBytes): ?int {
        $maximum = (int)$this->limits['maxUncompressedBytes'];
        if ($totalBytes < 0 || $additionalBytes < 0 || $totalBytes > $maximum || $additionalBytes > $maximum - $totalBytes) {
            return null;
        }
        $newTotal = $totalBytes + $additionalBytes;
        return $this->withinExpansionRatio($newTotal, max(1, $sourceBytes)) ? $newTotal : null;
    }

    private function withinExpansionRatio(int $bytes, int $basis): bool {
        $ratio = (int)$this->limits['maxExpansionRatio'];
        if ($bytes < 0 || $basis < 1 || $ratio < 1) { return false; }
        // bytes <= basis * ratio, expressed without an overflowing multiplication.
        return $bytes === 0 || intdiv($bytes - 1, $ratio) < $basis;
    }

    /** @return array{content:string,mimeType:string,width:int,height:int}|null */
    public function validateExtractedCover(string $content): ?array {
        if (strlen($content) > (int)$this->limits['maxExtractedBytes']) { return null; }
        try { return $this->coverValidator->validate($content); } catch (ManualCoverValidationException) { return null; }
    }

    /** Read a ZIP member through a bounded stream rather than ZipArchive::getFromName(). */
    public function readZipEntryBounded(\ZipArchive $zip, string $name, int $limit, ?int $deadline = null): ?string {
        if (!$this->isSafeZipMemberName($name)) { return null; }
        $stream = $zip->getStream($name);
        if (!is_resource($stream)) { return null; }
        $content = '';
        try {
            while (!feof($stream) && strlen($content) <= $limit) {
                if ($deadline !== null && hrtime(true)>=$deadline) throw new \LengthException();
                $chunk = fread($stream, min(65536, $limit + 1 - strlen($content)));
                if ($chunk === false) { return null; }
                if ($chunk === '' && !feof($stream)) { return null; }
                $content .= $chunk;
            }
        } finally { fclose($stream); }
        return strlen($content) <= $limit ? $content : null;
    }

    /** @param array<int,string> $candidateCommands */
    private function firstExternalImageCover(string $archivePath, array $candidateCommands, string $successStatus, string $successReason): array {
        $command = $this->firstAvailableCommand($candidateCommands);
        if ($command === null) {
            return $this->blocked('blocked-missing-archive-extractor', 'No read-only archive extractor command is available for this container; install 7z/7za/7zr, unrar, or bsdtar to let Library inspect it without converting files.');
        }
        $listing = $this->imageEntries($command, $archivePath);
        if ($listing['status'] !== 'ok') { return $this->blocked($listing['status'], $listing['reason']); }
        $entries = $listing['entries'];
        if ($entries === []) { return $this->blocked('blocked-no-image-entry', 'Archive listing succeeded, but no JPEG/PNG/WEBP image entry was found.'); }
        natcasesort($entries);
        $entryName = (string)reset($entries);
        $extracted = $this->extractEntry($command, $archivePath, $entryName);
        if ($extracted['status'] !== 'ok') { return $this->blocked($extracted['status'], $extracted['reason'], $entryName); }
        $validated = $this->validateExtractedCover($extracted['content']);
        if ($validated === null) { return $this->blocked('blocked-invalid-cover', 'Extracted archive entry did not pass the manual cover image policy.', $entryName); }
        return ['status' => $successStatus, 'reason' => $successReason, 'content' => $validated['content'], 'mimeType' => $validated['mimeType'], 'entryName' => $entryName];
    }

    private function sourceWithinBudget(string $archivePath): bool {
        $size = @filesize($archivePath);
        return is_int($size) && $size >= 0 && $size <= (int)$this->limits['maxSourceBytes'];
    }

    /** @param array<int,string> $commands */
    private function firstAvailableCommand(array $commands): ?string {
        $paths = explode(PATH_SEPARATOR, (string)getenv('PATH'));
        foreach ($commands as $command) {
            if ($command === '' || basename($command) !== $command) { continue; }
            foreach ($paths as $path) {
                if ($path === '') { continue; }
                $candidate = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $command;
                $absolute = realpath($candidate);
                if ($absolute !== false && str_starts_with($absolute, DIRECTORY_SEPARATOR) && is_file($absolute) && is_executable($absolute)) { return $absolute; }
            }
        }
        return null;
    }

    /** @return array{status:string,reason:string,entries:array<int,string>} */
    private function imageEntries(string $command, string $archivePath): array {
        $kind = basename($command);
        if ($kind === 'bsdtar') {
            $result = $this->runCommand([$command, '-tf', $archivePath, '--'], (int)$this->limits['maxMetadataBytes']);
        } elseif ($kind === 'unrar') {
            $result = $this->runCommand([$command, 'lb', $archivePath], (int)$this->limits['maxMetadataBytes']);
        } else {
            $result = $this->runCommand([$command, 'l', '-slt', '--', $archivePath], (int)$this->limits['maxMetadataBytes']);
        }
        if ($result['timedOut']) { return ['status' => 'blocked-extractor-timeout', 'reason' => 'Archive extractor listing exceeded its wall-clock timeout.', 'entries' => []]; }
        if ($result['limitExceeded']) { return ['status' => 'blocked-resource-limit', 'reason' => 'Archive listing metadata byte limit exceeded.', 'entries' => []]; }
        if ($result['exitCode'] !== 0) { return ['status' => 'blocked-no-image-entry', 'reason' => 'Archive listing failed.', 'entries' => []]; }

        $records = [];
        if ($kind === '7z' || $kind === '7za' || $kind === '7zr') {
            $current = null;
            foreach (preg_split('/\R/', $result['stdout']) ?: [] as $line) {
                if (str_starts_with($line, 'Path = ')) {
                    if ($current !== null) { $records[] = $current; }
                    $current = ['name' => substr($line, 7), 'size' => null];
                } elseif ($current !== null && preg_match('/^Size = ([0-9]+)$/', $line, $match) === 1) {
                    $current['size'] = $match[1];
                }
            }
            if ($current !== null) { $records[] = $current; }
        } else {
            foreach (preg_split('/\R/', $result['stdout']) ?: [] as $name) { if ($name !== '') { $records[] = ['name' => $name, 'size' => null]; } }
        }
        if (count($records) > (int)$this->limits['maxEntries']) { return ['status' => 'blocked-resource-limit', 'reason' => 'Archive entry count limit exceeded.', 'entries' => []]; }
        $sourceSize = max(1, (int)filesize($archivePath));
        $entries = [];
        $totalUncompressed = 0;
        foreach ($records as $record) {
            $name = (string)$record['name'];
            if ($name === $archivePath) { continue; }
            if (!$this->isSafeEntryName($name)) { return ['status' => 'blocked-unsafe-entry', 'reason' => 'Archive contains an unsafe entry name.', 'entries' => []]; }
            if (str_ends_with($name, '/')) { continue; }
            if ($kind === '7z' || $kind === '7za' || $kind === '7zr') {
                $size = $this->parseDeclaredSize($record['size']);
                if ($size === null) { return ['status' => 'blocked-resource-limit', 'reason' => 'Archive listing omitted or overflowed declared size metadata.', 'entries' => []]; }
                $totalUncompressed = $this->addUncompressedToAggregate($totalUncompressed, $size, $sourceSize);
                if ($totalUncompressed === null) { return ['status' => 'blocked-resource-limit', 'reason' => 'Archive aggregate uncompressed expansion limit exceeded.', 'entries' => []]; }
            }
            if ($this->coverMimeType($name) !== null) { $entries[] = $name; }
        }
        return ['status' => 'ok', 'reason' => '', 'entries' => $entries];
    }

    private function parseDeclaredSize(mixed $value): ?int {
        if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1) { return null; }
        $normalized = ltrim($value, '0');
        if ($normalized === '') { return 0; }
        $maximum = (string)PHP_INT_MAX;
        if (strlen($normalized) > strlen($maximum)
            || (strlen($normalized) === strlen($maximum) && strcmp($normalized, $maximum) > 0)) {
            return null;
        }
        return (int)$normalized;
    }

    /** @return array{status:string,reason:string,content:string} */
    private function extractEntry(string $command, string $archivePath, string $entryName): array {
        if (!$this->isSafeEntryName($entryName)) { return ['status' => 'blocked-unsafe-entry', 'reason' => 'Archive contains an unsafe entry name.', 'content' => '']; }
        $kind = basename($command);
        if ($kind === 'bsdtar') { $args = [$command, '-xOf', $archivePath, '--', $entryName]; }
        elseif ($kind === 'unrar') { $args = [$command, 'p', '-inul', $archivePath, $entryName]; }
        else { $args = [$command, 'x', '-so', '--', $archivePath, $entryName]; }
        // Bounding the actual stdout by source expansion also covers extractors
        // (notably unrar's simple name listing) that do not report entry sizes.
        $sourceBytes = max(1, (int)filesize($archivePath));
        $extractionLimit = min(
            (int)$this->limits['maxExtractedBytes'],
            (int)$this->limits['maxUncompressedBytes'],
            $sourceBytes * (int)$this->limits['maxExpansionRatio'],
        );
        $result = $this->runCommand($args, $extractionLimit);
        if ($result['timedOut']) { return ['status' => 'blocked-extractor-timeout', 'reason' => 'Archive entry extraction exceeded its wall-clock timeout.', 'content' => '']; }
        if ($result['limitExceeded']) { return ['status' => 'blocked-resource-limit', 'reason' => 'Extracted cover byte limit exceeded.', 'content' => '']; }
        if ($result['exitCode'] !== 0 || $result['stdout'] === '') { return ['status' => 'blocked-entry-extract-failed', 'reason' => 'Archive listing found an image entry, but read-only extraction to stdout failed.', 'content' => '']; }
        return ['status' => 'ok', 'reason' => '', 'content' => $result['stdout']];
    }

    /** Reuse the bounded process group and inherited input handle for page tools. */
    public function research(string $operation,array $arguments,mixed $source): array {
        if (!in_array($operation,['ocr','annotate'],true)) throw new \InvalidArgumentException();
        $result=$this->runCommand(['python3','-I','-B',dirname(__DIR__).'/Metadata/reader/research.py',$operation,...$arguments],1048576,$source);
        if ($result['exitCode']!==0) throw new \LengthException('research-unavailable');
        return json_decode($result['stdout'],true,16,JSON_THROW_ON_ERROR);
    }

    /** @param array<int,string> $command @return array{exitCode:int,stdout:string,stderr:string,timedOut:bool,limitExceeded:bool} */
    private function runCommand(array $command, int $stdoutLimit, mixed $source = null): array {
        $empty = ['exitCode' => 127, 'stdout' => '', 'stderr' => '', 'timedOut' => false, 'limitExceeded' => false];
        $process = null;
        $pipes = [];
        $processGroup = null;
        try {
            $setsid = $this->setsidCommand();
            if ($setsid === null) {
                $empty['stderr'] = 'Archive extractor process isolation is unavailable.';
                return $empty;
            }
            $spawnCommand = [$setsid, '--', ...$command];
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            if (is_resource($source)) $descriptors[3] = $source;
            $process = proc_open($spawnCommand, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($process)) { return $empty; }
            $initialStatus = proc_get_status($process);
            $processGroup = (int)($initialStatus['pid'] ?? 0);
            if ($processGroup < 2 || !$this->waitForOwnProcessGroup($processGroup, $process)) {
                $this->terminateAndReapDirectProcess($process, $pipes);
                $process = null;
                $empty['stderr'] = 'Archive extractor process isolation could not be established.';
                return $empty;
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $stdout = ''; $stderr = ''; $timedOut = false; $limitExceeded = false; $knownExit = null;
            $deadline = hrtime(true) + (int)((float)$this->limits['wallTimeoutSeconds'] * 1_000_000_000);
            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) { $knownExit = (int)$status['exitcode']; }
                $read = [];
                foreach ([1, 2] as $index) { if (isset($pipes[$index]) && is_resource($pipes[$index]) && !feof($pipes[$index])) { $read[] = $pipes[$index]; } }
                if ($read !== []) { $write = null; $except = null; @stream_select($read, $write, $except, 0, 50_000); }
                foreach ($read as $stream) {
                    $chunk = (string)fread($stream, 65536);
                    if ($stream === $pipes[1]) {
                        $stdout .= $chunk;
                        if (strlen($stdout) > $stdoutLimit) { $limitExceeded = true; }
                    } else {
                        // Keep draining to avoid pipe deadlock, but retain only a bounded diagnostic prefix.
                        if (strlen($stderr) < self::MAX_STDERR_BYTES) { $stderr .= substr($chunk, 0, self::MAX_STDERR_BYTES - strlen($stderr)); }
                    }
                }
                if ($limitExceeded) { break; }
                if (hrtime(true) >= $deadline) { $timedOut = true; break; }
                if (!$status['running'] && $read === []) { break; }
            }
            if ($timedOut || $limitExceeded) { $this->terminateAndReap($process, $pipes, $processGroup); $process = null; }
            else {
                foreach ([1, 2] as $index) {
                    if (isset($pipes[$index]) && is_resource($pipes[$index])) {
                        $tail = (string)stream_get_contents($pipes[$index]);
                        if ($index === 1) {
                            $stdout .= $tail;
                            if (strlen($stdout) > $stdoutLimit) { $limitExceeded = true; }
                        } else {
                            $stderr .= substr($tail, 0, max(0, self::MAX_STDERR_BYTES - strlen($stderr)));
                        }
                        fclose($pipes[$index]);
                    }
                }
                $closed = proc_close($process); $process = null;
                if ($knownExit === null || $knownExit < 0) { $knownExit = is_int($closed) ? $closed : 1; }
            }
            return ['exitCode' => $timedOut || $limitExceeded ? 124 : (int)$knownExit, 'stdout' => $limitExceeded ? '' : $stdout, 'stderr' => $stderr, 'timedOut' => $timedOut, 'limitExceeded' => $limitExceeded];
        } catch (Throwable $e) {
            if (is_resource($process)) {
                if ($processGroup !== null && $processGroup > 1) { $this->terminateAndReap($process, $pipes, $processGroup); }
                else { $this->terminateAndReapDirectProcess($process, $pipes); }
            }
            $empty['stderr'] = $e->getMessage(); return $empty;
        }
    }

    /** @param array<int,resource> $pipes */
    private function terminateAndReap(mixed $process, array &$pipes, int $processGroup): void {
        // The group identity was verified immediately after spawn. Signal that
        // group even if its leader has exited: descendants may still own the
        // pipes and keep consuming resources.
        @posix_kill(-$processGroup, 15);
        $deadline = hrtime(true) + (int)((float)$this->limits['terminateGraceSeconds'] * 1_000_000_000);
        do {
            foreach ([1, 2] as $index) { if (isset($pipes[$index]) && is_resource($pipes[$index])) { @fread($pipes[$index], 65536); } }
            $status = proc_get_status($process);
            usleep(10_000);
        } while (hrtime(true) < $deadline);
        // KILL the group even when its leader honored TERM: a descendant may not have.
        @posix_kill(-$processGroup, 9);
        $reapDeadline = hrtime(true) + (int)((float)$this->limits['terminateGraceSeconds'] * 1_000_000_000);
        do {
            $status = proc_get_status($process);
            if (!(bool)($status['running'] ?? false)) { break; }
            usleep(10_000);
        } while (hrtime(true) < $reapDeadline);
        foreach ($pipes as $pipe) { if (is_resource($pipe)) { @fclose($pipe); } }
        // proc_close() waits without a timeout. Only call it after observed exit.
        if (!(bool)($status['running'] ?? true)) { @proc_close($process); }
    }

    /** @param array<int,resource> $pipes */
    private function terminateAndReapDirectProcess(mixed $process, array &$pipes): void {
        @proc_terminate($process, 15);
        $deadline = hrtime(true) + (int)((float)$this->limits['terminateGraceSeconds'] * 1_000_000_000);
        do {
            $status = proc_get_status($process);
            if (!(bool)($status['running'] ?? false)) { break; }
            usleep(10_000);
        } while (hrtime(true) < $deadline);
        if ((bool)($status['running'] ?? false)) { @proc_terminate($process, 9); }
        foreach ($pipes as $pipe) { if (is_resource($pipe)) { @fclose($pipe); } }
        $status = proc_get_status($process);
        if (!(bool)($status['running'] ?? true)) { @proc_close($process); }
    }

    private function setsidCommand(): ?string {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_kill')) { return null; }
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $candidate) {
            $path = realpath($candidate);
            if ($path !== false && is_file($path) && is_executable($path)) { return $path; }
        }
        return null;
    }

    private function processHasOwnGroup(int $pid): bool {
        if ($pid < 2 || !function_exists('posix_kill')) { return false; }
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (!is_string($stat) || preg_match('/^\d+ \(.*\) \S+ \d+ (\d+) (\d+) /', $stat, $match) !== 1) { return false; }
        return (int)$match[1] === $pid && (int)$match[2] === $pid;
    }

    private function waitForOwnProcessGroup(int $pid, mixed $process): bool {
        $deadline = hrtime(true) + 100_000_000;
        do {
            if ($this->processHasOwnGroup($pid)) { return true; }
            $status = proc_get_status($process);
            if (!(bool)($status['running'] ?? false)) { return false; }
            usleep(1_000);
        } while (hrtime(true) < $deadline);
        return false;
    }

    /** @return array{status:string,reason:string,content:null,mimeType:null,entryName:string|null} */
    private function blocked(string $status, string $reason, ?string $entryName = null): array {
        return ['status' => $status, 'reason' => $reason, 'content' => null, 'mimeType' => null, 'entryName' => $entryName];
    }

    private function coverMimeType(string $name): ?string {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) { 'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', default => null };
    }
}
