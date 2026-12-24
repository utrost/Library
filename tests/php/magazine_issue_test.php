<?php
declare(strict_types=1);
require __DIR__.'/../../lib/Metadata/MagazineIssue.php';
require __DIR__.'/../../lib/Metadata/ComicIssuePath.php';
use OCA\Library\Metadata\MagazineIssue;
use OCA\Library\Metadata\ComicIssuePath;
foreach (['01 (2005) (Resin-DCP)' => '2005', '02 (2005) (Resin-DCP)' => '2005', '03 (2005-11)' => '2005-11', '04 (2006) (Oroboros-DCP)' => '2006'] as $label => $date) {
    $values = ComicIssuePath::values('DC/2005 Jack Cross/Jack Cross '.$label.'.cbr');
    if ($values !== ['series'=>'Jack Cross', 'printedIssue'=>substr($label, 0, 2), 'publicationDate'=>$date, 'publisher'=>'DC']) throw new RuntimeException($label);
}
foreach (['Jack Cross 01 (2005).pdf', 'Jack Cross (2005).cbz', 'Jack Cross 01 (2005-13).cbr', 'Jack Cross 01 (2005) (2006).cbr'] as $path) {
    if (ComicIssuePath::values($path)) throw new RuntimeException($path);
}
foreach ([
    ['Run/Journal July 2008.pdf','', ['publicationDate'=>'2008-07','coverDateLabel'=>'July 2008']],
    ['Run/Journal No. 064 – März–April 2017.pdf','', ['printedIssue'=>'No. 064','publicationDate'=>'2017-03','coverDateLabel'=>'März–April 2017','coverDateEnd'=>'2017-04']],
    ['Weekly/11/2006.pdf','issue',['printedIssue'=>'11','publicationDate'=>'2006','coverDateLabel'=>'2006']],
    ['Monthly/11/2006.pdf','month',['publicationDate'=>'2006-11','coverDateLabel'=>'11/2006']],
    ['Monthly/2006-11/Issue 7.pdf','',['printedIssue'=>'Issue 7','publicationDate'=>'2006-11','coverDateLabel'=>'2006-11']],
    ['Monthly/Nr. 7–8 2024-02-29.pdf','',['printedIssue'=>'Nr. 7–8','publicationDate'=>'2024-02-29','coverDateLabel'=>'2024-02-29']],
    ['Monthly/2023-02-29.pdf','',[]], ['Monthly/1995-17.pdf','',[]],
] as [$path,$convention,$expected]) {
    $result=MagazineIssue::read($path,$convention);
    if ($result['values']!==$expected) throw new RuntimeException(json_encode([$path,$result,$expected]));
}
if (MagazineIssue::read('Run/11-2006.pdf')['ambiguous']!=='11-2006') throw new RuntimeException('ambiguous');
if (MagazineIssue::searchKey('No. 064')!=='64') throw new RuntimeException('number');
echo "Magazine issue and date fixtures passed\n";
