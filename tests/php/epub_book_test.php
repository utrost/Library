<?php

declare(strict_types=1);

use OCA\Library\Service\ArchiveCoverService;
use OCA\Library\Service\EpubBook;

require_once __DIR__ . '/../../lib/Exception/FixedLayoutEpubException.php';
require_once __DIR__ . '/../../lib/Exception/ProtectedEpubException.php';
foreach (['ManualCoverValidator', 'ArchiveCoverService', 'EpubResources', 'EpubFixedPage', 'EpubBook'] as $class) {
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
        <item id="names" media-type="application/xhtml+xml" href="Text/names.xhtml"/>
        <item id="drawing" media-type="application/xhtml+xml" href="Text/drawing.xhtml"/>
        <item id="positioned" media-type="application/xhtml+xml" href="Text/positioned.xhtml"/>
        <item id="nav" media-type="application/xhtml+xml" properties="nav" href="nav.xhtml"/>
        <item id="art" media-type="image/png" href="Art/river%20sketch.png"/>
        </manifest><spine><itemref idref="a"/><itemref idref="b"/><itemref idref="c"/><itemref idref="names"/><itemref idref="drawing" properties="rendition:layout-pre-paginated"/><itemref idref="positioned" properties="rendition:layout-pre-paginated"/></spine></package>');
    $z->addFromString('Book/nav.xhtml', '<html xmlns:epub="http://www.idpf.org/2007/ops"><body>
        <nav epub:type="toc"><ol><li><a href="Text/first.xhtml">First section</a></li></ol></nav>
        <nav epub:type="page-list"><ol><li><a href="Text/first.xhtml#creek">iv</a></li></ol></nav>
        </body></html>');
    $z->addFromString('Book/Text/drawing.xhtml', '<html><body>
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 500" onclick="alert(1)">
        <title>Atlas page</title>
        <image href="../Art/river%20sketch.png" width="100" height="100" x="30" y="20"/>
        <rect x="30" y="140" width="100" height="100" fill="#123"/>
        <text x="35" y="175" font-size="16">Atlas label</text>
        </svg></body></html>');
    $z->addFromString('Book/Text/positioned.xhtml', '<html><head><meta name="viewport" content="width=500,height=600"/></head>
        <body><img src="../Art/river%20sketch.png" style="position:absolute;left:25px;top:125px;width:50px;height:50px"/>
        <p style="position:absolute;left:20px;top:35px;font-size:17px;background:url(https://example.invalid)">Positioned caption</p></body></html>');
    $z->addFromString('Book/Text/first.xhtml', '<html><body><h1 id="creek">River &amp; creek</h1>
        <a href="#creek">Beginning</a><a href="broken.xhtml">Next</a>
        <a href="https://example.invalid/">Publisher</a>
        <img src="https://example.invalid/photo.png"/><svg xmlns="http://www.w3.org/2000/svg"><title>River sketch</title><image href="../Art/river%20sketch.png"/></svg></body></html>');
    $z->addFromString('Book/Text/names.xhtml', '<html><body>
        <svg xmlns="http://www.w3.org/2000/svg" aria-label="River &amp; bridge"><title>Printed title</title><image href="../Art/river%20sketch.png"/></svg>
        <svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><title>Decorative border</title><image href="../Art/river%20sketch.png"/></svg>
        </body></html>');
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
    check($chapter['total'] === 6 && str_contains($markup, 'River &amp; creek'), 'Valid chapter');
    check($chapter['contents'] === [[0,'','First section']], 'EPUB 3 contents');
    check($chapter['printPages'] === [[0,'#ep-'.hash('sha256','creek'),'iv']], 'Author-provided print coordinates');
    $drawing = $book->chapter(4, '/read', '/image')['markup'];
    check(str_contains($drawing, '<rect ') && str_contains($drawing, 'Atlas label'), 'Safe fixed SVG drawing');
    check(str_contains($drawing, '/image?resource=Book%2FArt%2Friver%20sketch.png') && !str_contains($drawing, 'onclick'), 'SVG source references and event attributes are sanitized');
    $positioned = $book->chapter(5, '/read', '/image')['markup'];
    check(str_contains($positioned, 'left:20px;top:35px;font-size:17px') && str_contains($positioned, 'Positioned caption'), 'Safe fixed XHTML geometry');
    check(!str_contains($positioned, 'example.invalid'), 'Ignore unsafe publisher CSS');
    check(!str_contains($markup, 'example.invalid') && substr_count($markup, '<img') === 1, 'Local resources only');
    $html = new DOMDocument();
    $html->loadHTML($markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $named = (new DOMXPath($html))->query('//*[@role="img" and @aria-label="River sketch"]//img | //img[@alt="River sketch"]');
    check($named->length === 1, 'Preserve the labelled raster illustration');
    check(str_contains($markup, '/image?resource=Book%2FArt%2Friver%20sketch.png'), 'Illustration URL');
    check(str_contains($markup, '/read?chapter=0#ep-' . hash('sha256','creek')), 'In-chapter target');
    check(str_contains($markup, '/read?chapter=1'), 'Chapter link');
    check($book->image('Book/Art/river sketch.png') === [$png, 'image/png'], 'Raster bytes and type');
    $html->loadHTML($book->chapter(3, '/read', '/image')['markup'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $names = new DOMXPath($html);
    check($names->query('//*[@role="img" and @aria-label="River & bridge"]//img')->length === 1, 'Explicit illustration name takes precedence');
    check($names->query('//*[@aria-hidden="true"]//img')->length === 1, 'Decorative group remains hidden from assistive technology');
    foreach ([1, 2] as $i) {
        $section = $book->chapter($i, '/read', '/image');
        check($section['markup'] === null && $section['total'] === 6, 'Unreadable section retains navigation');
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
