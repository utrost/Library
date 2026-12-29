<?php
declare(strict_types=1);

namespace OCA\Library\Exception;

final class SyncCapacityException extends \LengthException {
    public function __construct(string $reason,public readonly int $bytes,public readonly bool $retain) {
        parent::__construct($reason);
    }
}
