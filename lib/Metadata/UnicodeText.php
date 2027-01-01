<?php
declare(strict_types=1);

namespace OCA\Library\Metadata;

final class UnicodeText {
    /** Canonical comparison only. Keep the original value if ICU cannot normalize it. */
    public static function nfc(string $value): string {
        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_C);
        return $normalized === false ? $value : $normalized;
    }
}
