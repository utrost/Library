<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\Files\File;
use OCP\Http\Client\IClientService;
use OCP\IConfig;

/** Render a bounded page derivative using the administrator's configured PDF preview service. */
final class PdfFirstPageCover {
    private const LARGE_PDF_BYTES = 32 * 1024 * 1024;
    private const PAGE_LIMIT = 16777216;
    private const IMAGE_LIMIT = 524288;

    public function __construct(private IConfig $config, private IClientService $clients, private ArchiveCoverService $archives) {}

    public function prefers(File $file): bool {
        return $file->getMimeType() === 'application/pdf' && $file->getSize() >= self::LARGE_PDF_BYTES
            && $file->getStorage()->isLocal() && !$file->isEncrypted();
    }

    public function render(File $file, bool $large = false): ?string {
        $width = $large ? CoverThumbnailService::LARGE_WIDTH : 360;
        $height = $large ? CoverThumbnailService::LARGE_HEIGHT : 520;
        $url = $this->config->getSystemValueString('preview_imaginary_url', '');
        $providers = $this->config->getSystemValue('enabledPreviewProviders', []);
        if ($url === '' || !is_array($providers) || !in_array('OC\Preview\ImaginaryPDF', $providers, true)) return null;
        $page = $this->extract($file, self::PAGE_LIMIT);
        if (!$page) return null;
        try {
            $operations = [['operation'=>'fit', 'params'=>['width'=>$width, 'height'=>$height, 'type'=>'jpeg', 'quality'=>82, 'stripmeta'=>true]]];
            $response = $this->clients->newClient()->post(rtrim($url,'/').'/pipeline', [
                'query'=>['operations'=>json_encode($operations, JSON_THROW_ON_ERROR), 'key'=>$this->config->getSystemValueString('preview_imaginary_key','')],
                'headers'=>['Content-Type'=>'application/pdf'], 'body'=>$page, 'stream'=>true,
                'nextcloud'=>['allow_local_address'=>true], 'allow_redirects'=>false, 'connect_timeout'=>3, 'timeout'=>20,
            ]);
            if ($response->getStatusCode() !== 200) return null;
            $body = $response->getBody();
            if (is_resource($body)) {
                try { $image = stream_get_contents($body, self::IMAGE_LIMIT + 1); } finally { fclose($body); }
            } else {
                $image = $body;
            }
            if (!is_string($image) || strlen($image) > self::IMAGE_LIMIT) return null;
            $info = @getimagesizefromstring($image);
            return $info && $info[2] === IMAGETYPE_JPEG && $info[0] <= $width && $info[1] <= $height ? $image : null;
        } finally {
            // The HTTP client may already have closed the request stream.
            if (is_resource($page)) fclose($page);
        }
    }

    /** Return a temporary stream containing only page one. The caller closes it. */
    public function extract(File $file, int $limit) {
        $maxMiB = $this->config->getSystemValueInt('preview_max_filesize_image', 50);
        if (!$this->config->getSystemValueBool('enable_previews', true) || $maxMiB === 0
            || !function_exists('proc_open') || $file->getMimeType() !== 'application/pdf'
            || !($file->getMountPoint()?->getOption('previews', true) ?? true)
            || !$file->isReadable() || !$file->getStorage()->isLocal() || $file->isEncrypted()
            || $file->getSize() <= 0 || $file->getSize() > 2147483648) return null;

        $source = $file->fopen('rb');
        if (!is_resource($source)) return null;
        $native = null;
        $page = null;
        try {
            $native = $this->archives->openLocalEquivalent($file, $source, existingDescriptorOnly: true);
            if (!$native && stream_get_meta_data($source)['wrapper_type'] !== 'plainfile') return null;
            $handle = $native ?? $source;
            $stat = fstat($handle);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] !== $file->getSize()) return null;

            $page = tmpfile();
            if (!$page) return null;
            $process = proc_open(['python3', '-I', '-B', dirname(__DIR__).'/Metadata/reader/pdf_cover_page.py'],
                [0 => ['file','/dev/null','r'], 1 => $page, 2 => ['file','/dev/null','w'], 3 => $handle], $pipes);
            if (!is_resource($process) || proc_close($process) !== 0) return null;
            $bytes = fstat($page)['size'];
            if ($bytes <= 0 || $bytes > $limit || ($maxMiB > 0 && $bytes > $maxMiB * 1048576) || !rewind($page)) return null;

            $result = $page;
            $page = null;
            return $result;
        } finally {
            if (is_resource($page)) fclose($page);
            if (is_resource($native)) fclose($native);
            fclose($source);
        }
    }
}
