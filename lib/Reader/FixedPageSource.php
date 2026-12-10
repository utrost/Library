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
        $size = (int)$file->getSize();
        if (!self::isPdf($file) || !preg_match('/^bytes=(\d{1,12})-(\d{1,12})$/D', $range, $m)) throw new \OutOfBoundsException();
        $start = (int)$m[1];
        $end = (int)$m[2];
        $length = $end - $start + 1;
        if ($length < 1 || $length > self::RANGE_LIMIT || $end >= $size) throw new \OutOfBoundsException();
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
            if ($start && !stream_get_meta_data($handle)['seekable']) {
                // A fresh non-seekable stream starts at zero. Only small sources reach this fallback.
                for ($left = $start; $left > 0; $left -= strlen($skip)) {
                    $skip = fread($handle, min(65536, $left));
                    if ($skip === false || $skip === '') throw new \UnexpectedValueException('source');
                }
            } elseif ($start && fseek($handle, $start) !== 0) {
                throw new \LengthException('seek');
            }
            $bytes = stream_get_contents($handle, $length);
            if ($bytes === false || strlen($bytes) !== $length) throw new \UnexpectedValueException('source');
            return [$bytes, "bytes $start-$end/$size"];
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
