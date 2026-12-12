<?php

declare(strict_types=1);

namespace OCA\Library\Service;

final class ItemSearchGrams {
    public const LENGTH = 3;

    /** @return array<int, string> */
    public static function forText(string $text): array {
        $normalized = mb_strtolower($text);
        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized) ?? '';
        $grams = [];
        foreach (preg_split('/\s+/u', trim($normalized)) ?: [] as $token) {
            $length = mb_strlen($token);
            if ($length < self::LENGTH) {
                continue;
            }
            for ($i = 0; $i <= $length - self::LENGTH; $i++) {
                $grams[mb_substr($token, $i, self::LENGTH)] = true;
            }
        }
        return array_keys($grams);
    }
}
