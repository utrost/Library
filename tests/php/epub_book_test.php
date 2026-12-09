<?php

declare(strict_types=1);

use OCA\Library\Service\ArchiveCoverService;
use OCA\Library\Service\EpubBook;

foreach (['ManualCoverValidator', 'ArchiveCoverService', 'EpubResources', 'EpubBook'] as $class) {
    require_once __DIR__ . '/../../lib/Service/' . $class . '.php';
}
function check(bool $value, string $message): void {
    if (!$value) throw new RuntimeException($message);
}
$path = tempnam(sys_get_temp_dir(), 'library-reader-test-');
try {
    $z = new ZipArchive();
    $z->open($path, ZipArchive::OVERWRITE);
    $z->addFromString('META-INF/container.xml', '<container><rootfile full-path="Book/package.opf"/></container>');
    $z->addFromString('Book/package.opf', '<package><manifest>
        <item id="a" media-type="application/xhtml+xml" href="Text/first.xhtml"/>
        <item id="b" media-type="application/xhtml+xml" href="Text/broken.xhtml"/>
        <item id="c" media-type="application/xhtml+xml" href="Text/long.xhtml"/>
        <item id="art" media-type="image/png" href="Art/river%20sketch.png"/>
        </manifest><spine><itemref idref="a"/><itemref idref="b"/><itemref idref="c"/></spine></package>');
    $z->addFromString('Book/Text/first.xhtml', '<html><body><h1 id="creek">River &amp; creek</h1>
        <a href="#creek">Beginning</a><a href="broken.xhtml">Next</a>
        <a href="https://example.invalid/">Publisher</a>
        <img src="https://example.invalid/photo.png"/><svg><image href="../Art/river%20sketch.png"/></svg></body></html>');
    $z->addFromString('Book/Text/broken.xhtml', '<html><body>');
    $z->addFromString('Book/Text/long.xhtml', str_repeat(' ', ArchiveCoverService::MAX_METADATA_BYTES + 1));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $z->addFromString('Book/Art/river sketch.png', $png);
    $z->close();
    $z->open($path, ZipArchive::RDONLY);
    $book = new EpubBook(new ArchiveCoverService(), $z, filesize($path));
    $book->load();
    $chapter = $book->chapter(0, '/read', '/image');
    $markup = $chapter['markup'];
    check($chapter['total'] === 3 && str_contains($markup, 'River &amp; creek'), 'Valid chapter');
    check(!str_contains($markup, 'example.invalid') && substr_count($markup, '<img') === 1, 'Local resources only');
    check(str_contains($markup, '/image?resource=Book%2FArt%2Friver%20sketch.png'), 'Illustration URL');
    check(str_contains($markup, '/read?chapter=0#ep-' . hash('sha256','creek')), 'In-chapter target');
    check(str_contains($markup, '/read?chapter=1'), 'Chapter link');
    check($book->image('Book/Art/river sketch.png') === [$png, 'image/png'], 'Raster bytes and type');
    foreach ([1, 2] as $i) {
        $section = $book->chapter($i, '/read', '/image');
        check($section['markup'] === null && $section['total'] === 3, 'Unreadable section retains navigation');
    }
    try {
        $book->image('Book/package.opf');
        throw new RuntimeException('Unexpected non-image response');
    } catch (OutOfBoundsException) {}
    $z->close();
    echo "EPUB book rendering checks passed\n";
} finally {
    unlink($path);
}
