<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\IConfig;

/** Fixed-size, installation-private cache of rendered resources. The caller must hold a fresh source lease. */
final class RenderedResourceCache {
    public const SLOTS = 64;
    public const MAX_BYTES = 524288;
    private const CHAPTER_VERSION = 'epub-render-2';
    private const IMAGE_VERSION = 'epub-render-1';
    private const MAX_AGE = 86400;

    public function __construct(private IConfig $config) {}

    /** @param callable():array $render */
    public function remember(array $identity, bool $image, callable $render): array {
        return $this->cached($identity, $image, $render, false);
    }

    /** Separate slots keep large comic pages out of the EPUB cache. */
    public function comic(array $identity, bool $image, callable $render): array {
        return $this->cached($identity, $image, $render, true);
    }

    private function cached(array $identity, bool $image, callable $render, bool $comic): array {
        $limit = $comic ? ($image ? 10 : 2) * 1024 * 1024 : self::MAX_BYTES;
        // Use the administrator's local temporary directory. No catalogue-sized index or cleanup job is required.
        $secret = $this->config->getSystemValueString('secret', '');
        if ($secret === '') return $render();
        $base = $this->config->getSystemValueString('tempdirectory', sys_get_temp_dir());
        $dir = rtrim($base, '/') . '/library-render-' . substr(hash_hmac('sha256', 'cache directory', $secret),0,32);
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) return $render();
        if (is_link($dir) || (fileperms($dir) & 0077) !== 0) return $render();
        $key = hash_hmac('sha256', json_encode([$image ? self::IMAGE_VERSION : self::CHAPTER_VERSION, $image, $identity], JSON_THROW_ON_ERROR), $secret);
        // Reserve independent slots for text and images so a page and its own illustration can both stay warm.
        $half = intdiv(self::SLOTS, 2);
        $slot = hexdec(substr($key, 0, 4)) % $half + ($image ? $half : 0);
        $path = $comic ? $dir.'/comic-'.($image ? 'p' : 'i').($slot % ($image ? 16 : 8)) : $dir.'/'.$slot;
        $handle = @fopen($path, 'c+b');
        if (!$handle) return $render();

        try {
            // Access was checked before entering this short critical section. Only requests for one slot contend.
            $deadline = hrtime(true)+10_000_000_000;
            do {
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    $stored = $this->read($handle, $key, $image, $limit, $comic);
                    if ($stored!==null) return $stored;
                    $value = $render();
                    if (!$comic && !$image && ($value['markup'] ?? null)===null) return $value;
                    $data = $image ? $value[1]."\n".$value[0] : json_encode($value,JSON_THROW_ON_ERROR);
                    if (strlen($data)<=$limit) {
                        rewind($handle);
                        ftruncate($handle, 0);
                        // Store length as well as key. A process interrupted mid-write leaves an ordinary miss.
                        fwrite($handle,$key."\n".strlen($data)."\n".$data);
                        fflush($handle);
                    }
                    return $value;
                }
                usleep(10000);
            } while (hrtime(true)<$deadline);
            if ($comic) throw new \RuntimeException('cache-busy');
            // A stalled worker or a slot collision must not make an otherwise readable book unavailable.
            return $render();
        } finally { fclose($handle); }
    }

    private function read($handle, string $key, bool $image, int $limit, bool $comic): ?array {
        $stat = fstat($handle);
        if (!$stat || $stat['mtime']<time() - self::MAX_AGE || $stat['size']>$limit + 80) return null;
        rewind($handle);
        if (fgets($handle, 66)!==$key."\n") return null;
        $size = trim((string)fgets($handle, 12));
        if (!ctype_digit($size) || (int)$size>$limit) return null;
        $data = stream_get_contents($handle,$limit + 1);
        if ($data===false || strlen($data)!==(int)$size) return null;
        if (!$image) {
            $result = json_decode($data, true, 32);
            return is_array($result) && ($comic ? is_array($result['pages'] ?? null) : is_string($result['markup'] ?? null)) ? $result : null;
        }
        $parts = explode("\n", $data, 2);
        if (count($parts)!==2 || !in_array($parts[0],['image/gif','image/jpeg','image/webp','image/png'],true)) return null;
        return [$parts[1],$parts[0]];
    }
}
