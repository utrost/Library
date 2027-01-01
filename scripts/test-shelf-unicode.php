<?php
declare(strict_types=1);

use OCA\Library\Metadata\OpfEpubMetadataExtractor;
use OCA\Library\Service\ShelfFieldMerge;

spl_autoload_register(static function (string $class): void {
    $prefix = 'OCA\\Library\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__).'/lib/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    }
});

function check(bool $passed, string $case): void {
    if (!$passed) throw new RuntimeException($case);
}

$composed = 'Bücher';
$decomposed = "Bu\u{0308}cher";
foreach (ShelfFieldMerge::FIELDS as $field) {
    $action = ShelfFieldMerge::decide($field, null, [$composed], [$decomposed], 'export', null);
    check($action === 'agree', "$field canonical agreement");
}
foreach (['genres','classifications','subjects','identifiers'] as $field) {
    check(ShelfFieldMerge::sameValues($field, [$composed,'Z',$decomposed], ['Z',$composed]), "$field set");
}
check(!ShelfFieldMerge::sameValues('authors', ['A',$composed], [$decomposed,'A']), 'credit order');
foreach (['Bucher','bücher','Ｂücher'] as $different) {
    check(!ShelfFieldMerge::sameValues('title', [$composed], [$different]), 'distinct titles');
}
check(ShelfFieldMerge::sameValues('description', ['<p>Bu&#x308;cher</p>'], [$composed]), 'HTML entity');
check(ShelfFieldMerge::values('title', $decomposed) === [$decomposed], 'original spelling');
$opf = <<<XML
<package xmlns="http://www.idpf.org/2007/opf" xmlns:dc="http://purl.org/dc/elements/1.1/">
<metadata><dc:title>Test</dc:title>
<meta name="calibre:subtitle" content="$decomposed"/><meta name="calibre:subtitle" content="$composed"/>
<meta name="calibre:series" content="$decomposed"/><meta name="calibre:series" content="$composed"/>
</metadata></package>
XML;
$reader = new OpfEpubMetadataExtractor();
$meta = $reader->parseOpfMetadata($opf, 'sidecar-opf');
check(($meta['subtitle'] ?? null) === $decomposed && empty($meta['_ambiguous']), 'equivalent OPF variants');
$meta = $reader->parseOpfMetadata(str_replace($composed, 'Bucher', $opf), 'sidecar-opf');
check(isset($meta['_ambiguous']['subtitle'], $meta['_ambiguous']['series']), 'distinct OPF variants');
echo "Shelf Unicode checks passed.\n";
