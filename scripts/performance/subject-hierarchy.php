<?php
declare(strict_types=1);

use OCA\Library\Service\{CatalogueQueryService, MetadataValueMappingService, RootService, SubjectHierarchy, SubjectTopics};
use OCP\{Files\IRootFolder, IDBConnection, IUserManager, Server};

if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); });

$db = Server::get(IDBConnection::class);
if ($db->getDatabaseProvider() !== 'mysql') throw new RuntimeException('Run on disposable MariaDB');
$uid = 'fixture-topic-performance';
$topics = Server::get(SubjectTopics::class);
$hierarchy = Server::get(SubjectHierarchy::class);
$catalogue = Server::get(CatalogueQueryService::class);
if (($argv[1] ?? '') === 'seed') {
    $users = Server::get(IUserManager::class);
    if ($users->userExists($uid)) throw new RuntimeException('A fresh performance fixture is required');
    $users->createUser($uid,bin2hex(random_bytes(24)));
    Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder('Synthetic subjects');
    $root = Server::get(RootService::class)->saveRoot($uid,'/Synthetic subjects','Synthetic subjects',true);
    for ($base = 0; $base < 250000; $base += 2500) {
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO *PREFIX*library_files (user_id,root_id,file_id,cached_path,mime_type,extension,scan_status,last_scanned_at,created_at,updated_at)
                SELECT ?,?,900000000+?+seq,CONCAT('/Synthetic subjects/',seq+?,'.epub'),'application/epub+zip','epub','indexed',1,1,1 FROM seq_1_to_2500",[$uid,$root['id'],$base,$base]);
            $db->executeStatement("INSERT INTO *PREFIX*library_items (user_id,library_file_id,publication_type,title,creators,metadata_source,created_at,updated_at)
                SELECT user_id,id,'book',concat('Synthetic catalogue ',file_id-900000000),'Synthetic Author','fixture',1,1 FROM *PREFIX*library_files
                WHERE user_id=? AND file_id BETWEEN ? AND ?",[$uid,900000001+$base,900002500+$base]);
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
    }
    $label = "CASE MOD(f.file_id,4) WHEN 0 THEN 'Hard science fiction' WHEN 1 THEN 'Science fiction romance' WHEN 2 THEN 'Sci-Fi' ELSE 'Photography' END";
    $db->executeStatement("INSERT INTO *PREFIX*library_item_facets (user_id,item_id,facet_type,facet_value,normalized_value)
        SELECT i.user_id,i.id,'subject',$label,LOWER($label) FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON f.id=i.library_file_id WHERE i.user_id=?",[$uid]);
    $db->executeStatement("INSERT INTO *PREFIX*library_item_facets (user_id,item_id,facet_type,facet_value,normalized_value)
        SELECT user_id,id,'subject','Sparse','sparse' FROM *PREFIX*library_items WHERE user_id=? ORDER BY id LIMIT 2",[$uid]);
    Server::get(MetadataValueMappingService::class)->save($uid,'subject','Sci-Fi','Science fiction');
    foreach ([['Science fiction','Fiction'],['Romance','Fiction'],['Science fiction romance','Romance'],['Science fiction romance','Science fiction'],['Hard science fiction','Science fiction'],['Photography','Art'],['Sparse','Art']] as [$child,$parent]) {
        $topics->edit($uid,$child,$parent,false);
    }
    echo "seeded 250000 publications\n";
    exit;
}
if ($db->executeQuery('SELECT COUNT(*) FROM *PREFIX*library_items WHERE user_id=?',[$uid])->fetchOne() != 250000) throw new RuntimeException('Incomplete fixture');
require __DIR__.'/sql-profiler.php';
$conn = libraryBenchmarkConnection();
$profile = new LibraryBenchmarkSql();
$conn->getConfiguration()->setSQLLogger($profile);
foreach ([null,'Fiction','Science fiction','Fiction'] as $label) {
    $start = hrtime(true);
    $id = $label === null ? null : $hierarchy->id($uid,$label);
    $page = $hierarchy->page($uid,$id,false,0);
    $directory = $label === null ? $catalogue->subjectDirectory($uid,[],'',0) : ['subjects'=>[]];
    $counts = $catalogue->subjectCounts($uid,[],array_column($page,'label'));
    $expected = match ($label) {
        null => ['Art'=>62502,'Fiction'=>187500],
        'Fiction' => ['Romance'=>62500,'Science fiction'=>187500],
        'Science fiction' => ['Hard science fiction'=>62500,'Science fiction romance'=>62500],
    };
    if ($counts !== $expected || !$page || count($directory['subjects']) > 40) throw new RuntimeException('Unexpected branch counts');
    echo json_encode(['topic'=>$label,'ms'=>round((hrtime(true)-$start)/1000000,1),'counts'=>$counts]),"\n";
}
$conn->getConfiguration()->setSQLLogger(null);
echo json_encode($profile->summary($conn,true),JSON_THROW_ON_ERROR),"\n";
