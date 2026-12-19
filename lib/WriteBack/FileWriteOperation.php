<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

/** Stored run intent and the concrete operation approved for each destination. */
enum FileWriteOperation: string {
    case Metadata = 'update_metadata';
    case UpdateRar = 'update_rar';
    case ConvertToCbz = 'convert_to_cbz';

    public static function forRequest(array $selection): self {
        return empty($selection['convertCbr']) ? self::UpdateRar : self::ConvertToCbz;
    }

    /** Old seeds stored a boolean in position 2, and the earliest seeds omitted it. */
    public static function fromSeed(array $seed): self {
        $mode = $seed[2] ?? false;
        return is_string($mode) ? self::from($mode) : self::legacyRar($mode);
    }

    public static function fromRun(array $payload): self {
        return isset($payload['operation']) ? self::from($payload['operation']) : self::legacyRar(!empty($payload['directRar']));
    }

    public static function fromDestination(string $format, array $part): self {
        return $format === 'cbr' ? self::fromRun($part) : self::Metadata;
    }

    public static function fromReceipt(array $payload): self {
        if (isset($payload['operation'])) return self::from($payload['operation']);
        if (isset($payload['conversionPath'])) return self::ConvertToCbz;
        return !empty($payload['directRar']) ? self::UpdateRar : self::Metadata;
    }

    private static function legacyRar(bool $direct): self {
        return $direct ? self::UpdateRar : self::ConvertToCbz;
    }
}
