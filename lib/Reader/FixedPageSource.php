<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\ArchiveCoverService;
use OCA\Library\Service\SharedFileLease;
use OCP\Files\File;
use OCP\Files\NotFoundException;

final class FixedPageSource {
    public const FORMATS = ['pdf', 'cbz', 'cbr', 'cb7'];
    public const RANGE_LIMIT = 524288;
    private const RANGE_BATCH_LIMIT = 8;
    public const REMOTE_PDF_LIMIT = 8388608;

    public function __construct(private ReadingFileAccess $access, private ArchiveCoverService $archives) {}

    public function lease(string $uid, int $item, int $grant, ?string $revision = null): SharedFileLease {
        $lease = $this->access->lease($uid, $grant, $item);
        if (!$lease || !in_array(strtolower(pathinfo($lease->file->getName(), PATHINFO_EXTENSION)), self::FORMATS, true)) {
            throw new NotFoundException();
        }
        if ($revision !== null && !hash_equals(self::revision($lease->file), $revision)) throw new \DomainException('edition');
        return $lease;
    }

    public static function revision(File $file): string {
        return hash('sha256', $file->getId() . ':' . $file->getEtag());
    }

    public static function isPdf(File $file): bool {
        return strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) === 'pdf';
    }

    /** Fetch exactly one explicit, bounded interval from the authorized edition. */
    public function range(File $file, string $range): array {
        if (!str_starts_with($range, 'bytes=') || str_contains($range, ',')) throw new \OutOfBoundsException();
        return $this->ranges($file, substr($range, 6));
    }

    /** Read ordered, non-overlapping intervals through one authorized descriptor. */
    public function ranges(File $file, string $ranges): array {
        $size = (int)$file->getSize();
        if (!self::isPdf($file) || strlen($ranges) > 26 * self::RANGE_BATCH_LIMIT) throw new \OutOfBoundsException();
        $parts = explode(',', $ranges);
        if (count($parts) > self::RANGE_BATCH_LIMIT) throw new \OutOfBoundsException();
        $intervals = $normalized = [];
        $previousEnd = -1;
        $total = 0;
        foreach ($parts as $part) {
            if (!preg_match('/^(\d{1,12})-(\d{1,12})$/D', $part, $match)) throw new \OutOfBoundsException();
            $start = (int)$match[1];
            $end = (int)$match[2];
            $length = $end - $start + 1;
            $total += $length;
            if ($start <= $previousEnd || $length < 1 || $total > self::RANGE_LIMIT || $end >= $size) {
                throw new \OutOfBoundsException();
            }
            $intervals[] = [$start, $length];
            $normalized[] = "$start-$end";
            $previousEnd = $end;
        }
        $direct = $file->getStorage()->isLocal() && !$file->isEncrypted();
        if (!$direct && $size > self::REMOTE_PDF_LIMIT) throw new \LengthException('remote-pdf');
        $stream = $file->fopen('rb');
        if (!is_resource($stream)) throw new \UnexpectedValueException('source');
        $native = null;
        try {
            if ($direct) $native = $this->archives->openLocalEquivalent($file, $stream, existingDescriptorOnly: true);
            $handle = $native ?? $stream;
            if ($size > self::REMOTE_PDF_LIMIT && $this->archives->localDescriptorPath($handle) === null) {
                throw new \LengthException('remote-pdf');
            }
            $seekable = stream_get_meta_data($handle)['seekable'];
            $bytes = '';
            $position = 0;
            foreach ($intervals as [$start, $length]) {
                if (!$seekable) {
                    // Only small sources can reach the non-seekable fallback.
                    for ($left = $start - $position; $left > 0; $left -= strlen($skip)) {
                        $skip = fread($handle, min(65536, $left));
                        if ($skip === false || $skip === '') throw new \UnexpectedValueException('source');
                    }
                } elseif ($start !== $position && fseek($handle, $start) !== 0) {
                    throw new \LengthException('seek');
                }
                $data = stream_get_contents($handle, $length);
                if ($data === false || strlen($data) !== $length) throw new \UnexpectedValueException('source');
                $bytes .= $data;
                $position = $start + $length;
            }
            return [$bytes, 'bytes ' . implode(',', $normalized) . "/$size"];
        } finally {
            if (is_resource($native)) fclose($native);
            fclose($stream);
        }
    }

    /** External decoders inherit the verified descriptor, never a user-controlled filename. */
    public function comic(File $file, ?array $member): array {
        if (self::isPdf($file)) throw new NotFoundException();
        return $this->archives->comicResource($file, $member);
    }
}
