<?php
declare(strict_types=1);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

use OCA\Library\Service\{AuthorDirectoryService, CatalogueQueryService, SeriesDirectoryService};
use OCP\{IDBConnection, Server};

// Reuse the two owned publications from the disposable directory browser fixture.
$fixture = json_decode(file_get_contents('/tmp/library-author-directory-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$uid = $fixture['uid'];
$db = Server::get(IDBConnection::class);
$db->beginTransaction();
try {
    $id = (int)$db->executeQuery('SELECT MIN(id) FROM *PREFIX*library_items WHERE user_id=?', [$uid])->fetchOne();
    $author = (int)$db->executeQuery('SELECT MIN(author_id) FROM *PREFIX*library_item_authors WHERE user_id=? AND item_id=?', [$uid,$id])->fetchOne();
    $series = (int)$db->executeQuery('SELECT MIN(series_id) FROM *PREFIX*library_item_series WHERE user_id=? AND item_id=?', [$uid,$id])->fetchOne();
    if (!$id || !$author || !$series) throw new RuntimeException('Directory fixture is missing linked records');
    $name = '王 Li 7 !_ %';
    // Even an old author with a given-name-first sort name is reachable by surname.
    $db->executeStatement('UPDATE *PREFIX*library_authors SET display_name=?,sort_name=? WHERE user_id=? AND id=?', [$name,$name,$uid,$author]);
    $db->executeStatement('UPDATE *PREFIX*library_series SET display_name=? WHERE user_id=? AND id=?', [$name,$uid,$series]);
    $db->executeStatement('UPDATE *PREFIX*library_items SET publisher=? WHERE user_id=? AND id=?', [$name,$uid,$id]);
    $db->executeStatement('INSERT INTO *PREFIX*library_item_facets (user_id,item_id,facet_type,facet_value,normalized_value) VALUES (?,?,?,?,?)', [$uid,$id,'subject',$name,mb_strtolower($name)]);
    $catalogue = Server::get(CatalogueQueryService::class);
    foreach (['Li','王','7','!','_','%','NO-SUCH-VALUE'] as $term) {
        $expected = $term === 'NO-SUCH-VALUE' ? [] : [$name];
        $results = [
            'author' => array_column(Server::get(AuthorDirectoryService::class)->directory($uid,$term,contains:true)['authors'],'display_name'),
            'series' => array_column(Server::get(SeriesDirectoryService::class)->directory($uid,$term,contains:true)['series'],'display_name'),
            'subject' => array_column($catalogue->subjectDirectory($uid,[],$term,0,sort:'name_desc')['subjects'],'label'),
            'publisher' => array_column($catalogue->publisherMergeValues($uid,$term,sort:'name_desc'),'facet_value'),
        ];
        foreach ($results as $kind => $rows) {
            if ($term === 'Li' && in_array($name, $rows, true)) continue;
            if ($rows !== $expected) throw new RuntimeException("Unexpected literal matches for $kind and $term");
        }
    }
} finally {
    $db->rollBack();
}
echo "directory_literal_search_ok=true\n";
