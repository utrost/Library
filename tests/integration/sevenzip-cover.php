<?php
declare(strict_types=1);

// Run inside the comic-archives image with the checkout mounted at /repo.
use OCA\Library\Service\ArchiveCoverService;
require_once __DIR__ . '/../../lib/Service/ManualCoverValidationException.php';
require_once __DIR__ . '/../../lib/Service/ManualCoverValidator.php';
require_once __DIR__ . '/../../lib/Service/ArchiveCoverService.php';

$directory = sys_get_temp_dir() . '/comic-7z-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
try {
    $image = imagecreatetruecolor(5, 6);
    imagepng($image, "$directory/page2.png");
    file_put_contents("$directory/page10.png", 'second page');
    $archive = "$directory/comic.cbz";
    $process = proc_open(['7z', 'a', '-t7z', $archive, 'page10.png', 'page2.png'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => STDERR], $pipes, $directory);
    if (!is_resource($process) || proc_close($process) !== 0) throw new RuntimeException('Fixture creation failed');
    $hash = hash_file('sha256', $archive);
    $validator = new \OCA\Library\Service\ManualCoverValidator(static function (string $content): ?array {
        $decoded = imagecreatefromstring($content);
        return $decoded ? ['width' => imagesx($decoded), 'height' => imagesy($decoded), 'mimeType' => 'image/png'] : null;
    });
    $reader = new ArchiveCoverService($validator);
    $cover = $reader->firstImageCover($archive, 'application/x-7z-compressed');
    if ($cover['entryName'] !== 'page2.png' || $cover['content'] !== file_get_contents("$directory/page2.png")) {
        throw new RuntimeException('7z first-page extraction failed: ' . $cover['status']);
    }
    $bounded = new ArchiveCoverService(null, ['maxUncompressedBytes' => 5]);
    if ($bounded->firstImageCover($archive, 'application/x-7z-compressed')['status'] !== 'blocked-resource-limit') {
        throw new RuntimeException('Expected bounded archive rejection');
    }
    if ($hash !== hash_file('sha256', $archive)) throw new RuntimeException('Source changed');
    echo "Real 7z cover, natural order, archive limit and source preservation passed\n";
} finally {
    foreach (glob($directory . '/*') as $path) unlink($path);
    rmdir($directory);
}
