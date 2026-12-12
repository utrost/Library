<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\Files\File;
use OCP\IConfig;

/** Browser rendering is an administrator-enabled alternative to a server PDF provider. */
final class BrowserPdfCover {
    public function __construct(private IConfig $config) {}

    public function enabled(): bool {
        return $this->config->getAppValue('library', 'browser_pdf_covers', '0') === '1'
            && $this->config->getSystemValueBool('enable_previews', true);
    }

    public function allows(File $file): bool {
        return $this->enabled()
            && $file->getMimeType() === 'application/pdf'
            && $file->isReadable()
            && ($file->getMountPoint()?->getOption('previews', true) ?? true);
    }

    /** Re-encode validated pixels before retaining browser output in private appdata. */
    public function jpeg(string $encoded): string {
        if (strlen($encoded) > 4 * (int)ceil(CoverThumbnailService::MAX_BYTES / 3)) {
            throw new \LengthException('thumbnail-size');
        }
        $bytes = base64_decode($encoded, true);
        $info = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if (!$info || strlen($bytes) > CoverThumbnailService::MAX_BYTES || $info[2] !== IMAGETYPE_JPEG
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 360 || $info[1] > 520) {
            throw new \DomainException('thumbnail-image');
        }
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            throw new \DomainException('thumbnail-image');
        }
        ob_start();
        try {
            $ok = imagejpeg($image, null, 80);
            $clean = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !is_string($clean) || strlen($clean) > CoverThumbnailService::MAX_BYTES) {
            throw new \DomainException('thumbnail-image');
        }
        return $clean;
    }
}
