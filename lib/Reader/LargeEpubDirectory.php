<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\ArchiveCoverService;

/** Bound the ZIP index libzip will open, without reading any chapter or illustration. */
final class LargeEpubDirectory {
    private const MAX_DIRECTORY_BYTES = 8 * 1024 * 1024;

    /** @param resource $handle Verified seekable local file already held by the reader. */
    public static function check($handle, int $size): void {
        $end = $size - 22;
        $record = self::at($handle, $end, 22);
        if (!str_starts_with($record, "PK\x05\x06") || substr($record, 20, 2) !== "\0\0") {
            $length = min($size, 65535 + 22);
            $tail = self::at($handle, $size - $length, $length);
            $index = 0;
            do {
                $index = strpos($tail, "PK\x05\x06", $index);
                if ($index === false || $index + 22 > $length) throw new \UnexpectedValueException();
                $record = substr($tail, $index, 22);
                $comment = unpack('vlength', substr($record, 20))['length'];
                if ($index + 22 + $comment === $length) break;
                $index++;
            } while (true);
            $end = $size - $length + $index;
        }

        $directory = unpack('vdisk/vstart/vhere/vcount/Vlength/Voffset', substr($record, 4));
        $locator = self::at($handle, $end - 20, 20);
        if (str_starts_with($locator, "PK\x06\x07")) {
            $location = unpack('Vdisk/Poffset/Vdisks', substr($locator, 4));
            if ($location['disk'] !== 0 || $location['disks'] !== 1 || $location['offset'] < 0
                || $location['offset'] > $end - 20 - 56) throw new \UnexpectedValueException();
            $zip64 = self::at($handle, $location['offset'], 56);
            $length = unpack('Psize', substr($zip64, 4, 8))['size'];
            if ($length > 65536) throw new \LengthException();
            if (!str_starts_with($zip64, "PK\x06\x06") || $length !== $end - 20 - $location['offset'] - 12) {
                throw new \UnexpectedValueException();
            }
            $directory64 = unpack('Vdisk/Vstart/Phere/Pcount/Plength/Poffset', substr($zip64, 16));
            foreach ($directory as $field => $value) {
                $sentinel = in_array($field, ['length','offset'], true) ? 0xffffffff : 0xffff;
                if ($value !== $sentinel && $value !== $directory64[$field]) throw new \UnexpectedValueException();
            }
            $directory = $directory64;
            $end = $location['offset'];
        }

        if ($directory['count'] > ArchiveCoverService::MAX_ENTRY_COUNT || $directory['length'] > self::MAX_DIRECTORY_BYTES) {
            throw new \LengthException();
        }
        if ($directory['disk'] !== 0 || $directory['start'] !== 0 || $directory['count'] < 1 ||
            $directory['here'] !== $directory['count'] || $directory['length'] < 46 * $directory['count'] ||
            $directory['offset'] < 0 || $directory['offset'] !== $end - $directory['length']) {
            throw new \UnexpectedValueException();
        }
    }

    private static function at($handle, int $offset, int $length): string {
        if ($offset < 0 || fseek($handle, $offset) !== 0) throw new \UnexpectedValueException();
        $data = fread($handle, $length);
        if ($data === false || strlen($data) !== $length) throw new \UnexpectedValueException();
        return $data;
    }
}
