<?php

declare(strict_types=1);

use OCA\Library\Reader\ReaderAnnotations;
use OCA\Library\Reader\RustReaderAnnotationImport as Import;

require __DIR__ . '/../../lib/Reader/ReaderAnnotations.php';
require __DIR__ . '/../../lib/Reader/RustReaderAnnotationImport.php';

function check(bool $want, string $message): void {
    if (!$want) throw new RuntimeException($message);
}

$revision = str_repeat('a', 64);
$otherRevision = str_repeat('b', 64);
$bookmark = ['file' => 'mark-page01.json', 'mark' => ['place' => ['Page'=>3], 'name'=>'Return here']];
$highlight = ['file'=>'mark-passage01.json', 'mark'=>[
    'name'=>'Unter der Brücke', 'place'=>['Passage'=>['spine'=>'Text/next.xhtml','offset'=>108,'figure'=>null]],
    'quote'=>'Über den Fluß blieb die Brücke sichtbar.', 'note'=>'Abschnitt erneut lesen', 'reference'=>'Kapitel 2',
]];
[$first, $second] = Import::entries([$bookmark, $highlight], $revision);
check($first['kind'] === 'bookmark' && $first['external']['anchor'] === ['page'=>3], 'Bookmarks retain their original page.');
check($second['kind'] === 'highlight' && $second['start'] === 0 && $second['end'] === 0, 'Unverified offsets must stay detached.');
check($second['external']['anchor'] === ['spine'=>'Text/next.xhtml','offset'=>108,'figure'=>null], 'RustReader’s native anchor is preserved.');
check($second['quote'] === $highlight['mark']['quote'] && $second['note'] === $highlight['mark']['note'], 'Unicode prose survives.');
$reimported = Import::entries([$highlight], $otherRevision)[0];
check($reimported['id'] === $second['id'] && $reimported['external']['digest'] === $second['external']['digest'], 'Repeat import is stable across Library revisions.');
$changed = $highlight;
$changed['mark']['note'] = 'Später überarbeitet';
$updated = Import::entries([$changed], $revision)[0];
check($updated['id'] === $second['id'] && $updated['external']['digest'] !== $second['external']['digest'], 'Source edits are distinguishable from identical imports.');
$portable = json_decode(json_encode([$first, $second], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
check(ReaderAnnotations::validate($portable) === [$first, $second], 'Curation archive validation preserves external attribution and location.');

foreach ([
    [$bookmark, $bookmark],
    [array_replace($bookmark, ['file'=>'../mark-page01.json'])],
    [array_replace_recursive($bookmark, ['mark'=>['place'=>['Page'=>-1]]])],
    [array_replace_recursive($highlight, ['mark'=>['quote'=>str_repeat('x', 4001)]])],
    array_fill(0, 33, $bookmark),
] as $invalid) {
    try {
        Import::entries($invalid, $revision);
    } catch (LengthException|InvalidArgumentException $expected) {
        continue;
    }
    throw new RuntimeException('Invalid import accepted.');
}
echo "RustReader annotation import passed.\n";
