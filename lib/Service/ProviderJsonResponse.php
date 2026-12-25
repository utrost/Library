<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\Http\Client\IResponse;

final class ProviderJsonResponse {
    private const MAX_BYTES = 524288;

    public static function decode(IResponse $response): array {
        $stream = $response->getBody();
        if (!is_resource($stream)) throw new \RuntimeException('provider_unavailable');
        try {
            $length = $response->getHeader('content-length');
            if (is_array($length)) $length = $length[0] ?? '';
            if (is_string($length) && ctype_digit($length) && (float)$length > self::MAX_BYTES) {
                throw new \RuntimeException('provider_unavailable');
            }
            $body = stream_get_contents($stream, self::MAX_BYTES + 1);
            if ($body === false || strlen($body) > self::MAX_BYTES) throw new \RuntimeException('provider_unavailable');
            $json = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($json)) throw new \RuntimeException('provider_unavailable');
            return $json;
        } finally {
            fclose($stream);
        }
    }

    public static function discard(IResponse $response): void {
        $stream = $response->getBody();
        if (is_resource($stream)) fclose($stream);
    }
}
