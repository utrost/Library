<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use ZipArchive;

final class KoreaderPluginController extends Controller {
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function download(): DataDownloadResponse {
        $base = dirname(__DIR__, 2) . '/reader/koreader/library-annotations.koplugin';
        $file = tmpfile();
        if (!$file) throw new \RuntimeException('Plugin download unavailable');
        $path = stream_get_meta_data($file)['uri'];
        $zip = new ZipArchive();
        try {
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('Plugin download unavailable');
            foreach (['_meta.lua','main.lua','sync.lua','transport.lua'] as $entry) {
                if (!$zip->addFile($base . '/' . $entry, 'library-annotations.koplugin/' . $entry)) {
                    $zip->close();
                    throw new \RuntimeException('Plugin download unavailable');
                }
            }
            $zip->addFile(dirname(__DIR__, 2) . '/LICENSE', 'library-annotations.koplugin/LICENSE');
            if (!$zip->close()) throw new \RuntimeException('Plugin download unavailable');
            // libzip replaces the file on close, so read the new inode by name.
            $bytes = file_get_contents($path);
            if ($bytes === false) throw new \RuntimeException('Plugin download unavailable');
            return new DataDownloadResponse($bytes, 'library-annotations.koplugin.zip', 'application/zip');
        } finally {
            fclose($file);
            if (is_file($path)) unlink($path);
        }
    }
}
