<?php

declare(strict_types=1);

use OCA\Library\Service\ArchiveCoverService;
use OCA\Library\Service\EpubCoverReader;
use OCA\Library\Service\ManualCoverValidator;

require_once __DIR__ . '/../../lib/Service/ManualCoverValidationException.php';
require_once __DIR__ . '/../../lib/Service/ManualCoverValidator.php';
require_once __DIR__ . '/../../lib/Service/ArchiveCoverService.php';
require_once __DIR__ . '/../../lib/Service/EpubResources.php';
require_once __DIR__ . '/../../lib/Service/EpubCoverReader.php';

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
$decoder = static fn(string $bytes): ?array => $bytes === $png ? ['width' => 1, 'height' => 1, 'mimeType' => 'image/png'] : null;
$archives = new ArchiveCoverService(new ManualCoverValidator($decoder));

function epubCase(string $name, ?string $expected, array $parts = []): void {
    global $png, $archives;
    $path = tempnam(sys_get_temp_dir(), 'library-cover-fixture');
    $zip = new ZipArchive();
    try {
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('META-INF/container.xml', '<container><rootfile full-path="Book/package.opf"/></container>');
        $manifest = '<item id="open" href="Text/open.xhtml"/><item id="img" href="Art/blue%20cover.png" '
            . ($parts['properties'] ?? '') . '/>' . ($parts['extraItem'] ?? '');
        $zip->addFromString('Book/package.opf', '<package><metadata>' . ($parts['meta'] ?? '') . '</metadata><manifest>'
            . $manifest . '</manifest><spine>' . ($parts['nonlinear'] ?? '') . '<itemref idref="open"/></spine>' . ($parts['guide'] ?? '') . '</package>');
        $image = '<img src="../Art/blue%20cover.png"/>';
        $zip->addFromString('Book/Text/open.xhtml', $parts['page'] ?? '<html><body>' . ($parts['body'] ?? $image) . '</body></html>');
        $zip->addFromString('Book/Text/cover.xhtml', '<html><body><svg xmlns:xlink="http://www.w3.org/1999/xlink">'
            . '<image xlink:href="../Art/blue%20cover.png"/></svg></body></html>');
        $zip->addFromString('Book/Art/blue cover.png', $png);
        $zip->addFromString('Book/Art/[plates]/blue.png', $png);
        if (isset($parts['navigation'])) {
            $zip->addFromString('Book/navigation.xhtml', $parts['navigation']);
        }
        $zip->close();
        $zip->open($path);
        $cover = (new EpubCoverReader($archives, $zip, filesize($path)))->cover();
        $zip->close();
        if (($cover['reason'] ?? null) !== $expected || ($cover !== null && $cover['content'] !== $png)) {
            throw new RuntimeException('Unexpected result for ' . $name);
        }
    } finally {
        unlink($path);
    }
}

epubCase('EPUB 2', 'epub-manifest-cover-image', ['meta' => '<meta content="img" name="cover"/>']);
epubCase('EPUB 3', 'epub-manifest-cover-image', ['properties' => 'properties="large cover-image"']);
epubCase('guide and SVG wrapper', 'epub-guide-cover', ['guide' => '<guide><reference type="cover" href="Text/cover.xhtml#cover"/></guide>']);
epubCase('landmark before spine', 'epub-landmark-cover', ['extraItem' => '<item id="nav" properties="nav" href="navigation.xhtml"/>',
    'navigation' => '<html xmlns:epub="http://www.idpf.org/2007/ops"><body><nav epub:type="landmarks"><a epub:type="cover" href="Text/cover.xhtml">Cover</a></nav></body></html>']);
epubCase('literal bracketed ZIP member', 'epub-opening-image', ['body' => '<img src="../Art/[plates]/blue.png"/>']);
if ($archives->isSafeEntryName('Book/Art/[plates]/blue.png')) {
    throw new RuntimeException('External archive tools must keep their wildcard checks');
}
epubCase('first linear page with table layout', 'epub-opening-image', [
    'nonlinear' => '<itemref idref="extra" linear="no"/>',
    'extraItem' => '<item id="extra" href="unavailable.xhtml"/>',
    'body' => '<table><tr><td><img src="../Art/blue%20cover.png"/></td></tr></table>',
]);
epubCase('single image', 'epub-opening-image');
epubCase('broken declaration', 'epub-opening-image', ['meta' => '<meta name="cover" content="open"/>']);
epubCase('text', null, ['body' => '<p>Chapter one</p><img src="../Art/blue%20cover.png"/>']);
epubCase('two illustrations', null, ['body' => str_repeat('<img src="../Art/blue%20cover.png"/>', 2)]);
epubCase('competing SVG shape', null, ['body' => '<svg><rect/><image href="../Art/blue%20cover.png"/></svg>']);
epubCase('external image', null, ['body' => '<img src="https://example.invalid/cover.png"/>']);
epubCase('invalid XML', null, ['page' => '<html><body>']);
epubCase('oversized page', null, ['body' => str_repeat(' ', ArchiveCoverService::MAX_METADATA_BYTES)]);
echo "EPUB cover reader cases passed\n";
