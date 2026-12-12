<?php
declare(strict_types=1);
// Run on a disposable Nextcloud with Library enabled and no CBZ or EPUB preview provider.
use OCA\Library\Controller\CoverController;
use OCA\Library\Service\{ArchiveCoverService, CoverThumbnailService, LibraryScanner, RootService};
use OCP\Server;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});

function expect(bool $condition, string $test): void {
    if (!$condition) {
        throw new RuntimeException($test);
    }
    echo "PASS $test\n";
}

$uid = getenv('LIBRARY_FIXTURE_USER') ?: throw new RuntimeException('fixture user required');
$folder = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->newFolder('Large cover fixture ' . bin2hex(random_bytes(5)));
$archive = tempnam(sys_get_temp_dir(), 'library-large-cover-');
$padding = tmpfile();
try {
    ftruncate($padding, ArchiveCoverService::MAX_SOURCE_BYTES + 1);
    $image = imagecreatetruecolor(12, 12);
    imagefill($image, 0, 0, imagecolorallocate($image, 30, 70, 180));
    ob_start();
    imagepng($image);
    $png = ob_get_clean();

    $zip = new ZipArchive();
    $zip->open($archive, ZipArchive::OVERWRITE);
    $zip->addFromString('mimetype', 'application/epub+zip');
    $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
    $zip->addFromString('META-INF/container.xml', '<container><rootfile full-path="package.opf"/></container>');
    $zip->addFromString('package.opf', '<package><manifest><item id="cover" href="2.png" properties="cover-image"/></manifest></package>');
    $zip->addFromString('10.png', 'later page must not be used');
    $zip->addFromString('2.png', $png);
    $zip->addFile(stream_get_meta_data($padding)['uri'], 'appendix.bin');
    $zip->setCompressionName('appendix.bin', ZipArchive::CM_STORE);
    expect($zip->close(), 'fixture ZIP written');

    $files = [];
    foreach (['cbz', 'epub'] as $extension) {
        $source = fopen($archive, 'rb');
        try {
            $files[$extension] = $folder->newFile('large.' . $extension, $source);
        } finally {
            if (is_resource($source)) fclose($source);
        }
    }

    $root = Server::get(RootService::class)->saveRoot($uid, '/' . $folder->getName());
    Server::get(LibraryScanner::class)->scan($uid, $root['id']);
    $db = Server::get(\OCP\IDBConnection::class);
    $covers = Server::get(CoverController::class);
    $cache = Server::get(CoverThumbnailService::class);
    foreach ($files as $extension => $file) {
        expect($file->getSize() > ArchiveCoverService::MAX_SOURCE_BYTES, "$extension exceeds the staging limit");
        $row = $db->executeQuery('SELECT i.id, i.cover_revision FROM *PREFIX*library_items i'
            . ' JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?', [$uid, $file->getId()])
            ->fetchAssociative();
        expect((bool)$row, "$extension indexed");
        $id = (int)$row['id'];
        $oldVersion = $extension === 'cbz' ? 'v3-comic|' : 'v2|';
        $oldRevision = hash('sha256', $oldVersion . $file->getId() . '|' . $file->getEtag() . '|' . $row['cover_revision']);
        $cache->put($uid, $id, $oldRevision, [
            'content' => '<svg/>', 'filename' => 'placeholder.svg', 'mime' => 'image/svg+xml',
            'status' => 'placeholder', 'reason' => 'blocked-resource-limit',
        ]);
        expect($cache->get($uid, $id, $oldRevision) !== null, "$extension old placeholder seeded");
        $expected = $extension === 'cbz' ? 'cbz-first-image' : 'epub-cover';
        $cover = $covers->coverForAccount($uid, $id);
        $headers = array_change_key_case($cover->getHeaders());
        expect(($headers['x-library-cover-status'] ?? '') === $expected && $cover->render() === $png,
            "$extension replaces stale placeholder with the selected PNG");
        $warm = $covers->coverForAccount($uid, $id);
        expect((array_change_key_case($warm->getHeaders())['x-library-thumbnail-cache'] ?? '') === 'hit',
            "$extension warm thumbnail reused");
    }
} finally {
    fclose($padding);
    unlink($archive);
}
