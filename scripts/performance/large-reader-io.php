<?php
/** Trace exactly one synthetic resource using the same access lease and render callback as the browser. */
declare(strict_types=1);
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
[$self,$size,$page,$kind] = $argv;
if (!in_array($size,['200','512','1024','2048'],true) || !in_array($page,['1','230','231'],true) || !in_array($kind,['chapter','image'],true)) exit(2);
$uid = 'library-smoke';
$db = \OCP\Server::get(\OCP\IDBConnection::class);
$id = $db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.cached_path=?',
    [$uid,'/LargeAtlas/Atlas-'.$size.'.epub'])->fetchOne();
$reader = \OCP\Server::get(\OCA\Library\Reader\ReaderSource::class);
$source = $reader->find($uid,(int)$id);
$reader->withBook($source['file'],static function($book) use ($page,$kind) {
    $book->load();
    if ($kind === 'image') {
        [$bytes,$mime] = $book->image('art-'.$page.'.png');
        if (!$bytes || $mime !== 'image/png') throw new RuntimeException('Invalid fixture image');
    } else {
        $section = $book->chapter((int)$page-1,'/read','/image');
        if (!str_contains($section['markup'],'Section '.$page)) throw new RuntimeException('Wrong fixture chapter');
    }
});
echo 'PHP peak ',memory_get_peak_usage(true),' bytes',PHP_EOL;
