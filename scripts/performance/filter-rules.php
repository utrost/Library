<?php
declare(strict_types=1);

// Run as www-data inside a disposable MariaDB Nextcloud with Library enabled.
// LIBRARY_DISPOSABLE_FIXTURE=1 php /tmp/filter-rules.php
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
});

use OCA\Library\Service\{CatalogueQueryService, CatalogueRules};
use OCP\{IDBConnection, Server};

$db = Server::get(IDBConnection::class);
if ($db->getDatabaseProvider() !== 'mysql') exit(2);
$uid = 'rule-perf-'.bin2hex(random_bytes(6));
$query = Server::get(CatalogueQueryService::class);

function row(string $field, string $op, string ...$values): array {
    return compact('field','op','values');
}

$db->beginTransaction();
try {
    $db->executeStatement("INSERT INTO *PREFIX*library_roots(user_id,path,path_hash,label,created_at,updated_at)
        VALUES(?, '/Fixture', SHA2('/Fixture',256),'Fixture',1,1)",[$uid]);
    $root = (int)$db->lastInsertId('*PREFIX*library_roots');
    $db->executeStatement("INSERT INTO *PREFIX*library_files(user_id,root_id,file_id,cached_path,mime_type,extension,scan_status,size,created_at,updated_at,last_scanned_at)
        SELECT ?,?,seq,CONCAT('/Fixture/',seq,'.pdf'),'application/pdf',IF(seq%4=0,'epub','pdf'),'indexed',seq*100,1,1,1 FROM seq_1_to_100000",[$uid,$root]);
    $db->executeStatement("INSERT INTO *PREFIX*library_items(user_id,library_file_id,title,creators,publication_date,language,subjects_json,created_at,updated_at)
        SELECT user_id,id,CONCAT('Book ',LPAD(file_id,6,'0')),IF(file_id%13=0,NULL,'Li'),IF(file_id%11=0,'',CONCAT(1950+file_id%75,'-01-15')),
        IF(file_id%3=0,'de;en','en'),CASE WHEN file_id%7=0 THEN '[]' WHEN file_id%5=0 THEN '[\"History\",\"Biography\"]' WHEN file_id%503=0 THEN '[\"(BIC %_!\"]' ELSE '[\"History\"]' END,1,1
        FROM *PREFIX*library_files WHERE user_id=?",[$uid]);
    $db->executeStatement("INSERT INTO *PREFIX*library_item_facets(user_id,item_id,facet_type,facet_value,normalized_value)
        SELECT user_id,id,'subject',a.label,LOWER(a.label) FROM *PREFIX*library_items i
        JOIN JSON_TABLE(i.subjects_json,'$[*]' COLUMNS(label varchar(100) PATH '$')) a WHERE i.user_id=?",[$uid]);

    // Five thousand edited rows carry scanner candidates. Half already agree with the publication.
    $db->executeStatement("UPDATE *PREFIX*library_items SET user_edited=TRUE,
        field_values=JSON_OBJECT('title',IF(MOD(CAST(RIGHT(title,6) AS UNSIGNED),40)=0,'Scanner title',title))
        WHERE user_id=? AND MOD(CAST(RIGHT(title,6) AS UNSIGNED),20)=0",[$uid]);

    $cases = [
        ['baseline','all',[],100000],
        ['exact title and presence','all',[row('title','exact','bOoK 000005'),row('title','present')],1],
        ['title prefix near the end','all',[row('title','starts','bOoK 099')],1000],
        ['title substring','all',[row('title','contains','k 099')],1000],
        ['title exclusion','all',[row('title','notContains','k 099')],99000],
        ['absent exact title','all',[row('title','exact','No such publication')],0],
        ['literal prefix and language','all',[row('subject','starts','(BIC %_!'),row('language','exact','en')],136],
        ['common subject prefix','all',[row('subject','starts','His')],85579],
        ['existing two-subject link','legacy',['subjectFilters'=>'["History","Biography"]'],17143],
        ['two subjects all','all',[row('subject','all','History','Biography')],17143],
        ['two subjects any','all',[row('subject','any','History','Biography')],85579],
        ['subject exclusion','all',[row('subject','none','Biography')],82857],
        ['German with missing author','all',[row('language','exact','de'),['match'=>'any','rows'=>[row('creator','missing')]]],2564],
        ['German with missing author or subject','all',[row('language','exact','de'),
            ['match'=>'any','rows'=>[row('creator','missing'),row('subject','missing')]]],6959],
        ['missing metadata','any',[row('creator','missing'),row('year','missing'),row('subject','missing')],28071],
        ['scanner conflict and size','all',[row('scannerConflicts','yes'),row('fileSize','gt','0')],2500],
        ['range and short author','all',[row('year','between','1990','2000'),row('fileSize','lt','5000000'),row('creator','exact','Li')],6157],
    ];
    foreach ($cases as [$name,$match,$rows,$expected]) {
        $filters = match (true) {
            $match === 'legacy' => $rows,
            $rows === [] => [],
            default => ['rules' => CatalogueRules::normalize(json_encode(compact('match','rows'), JSON_THROW_ON_ERROR))],
        };
        $samples = [];
        for ($i=0; $i<11; $i++) {
            $start = hrtime(true);
            $result = $query->queryCatalogue($uid,$filters,['limit'=>25],false);
            $ms = (hrtime(true)-$start)/1e6;
            if ($result['total'] !== $expected || count($result['items']) !== min(25,$expected)) throw new RuntimeException("Incorrect result for $name");
            if ($i > 0) $samples[] = $ms;
        }
        sort($samples);
        printf("%s: count=%d, median=%.1f ms, p95=%.1f ms (10 warm samples)\n",$name,$expected,($samples[4]+$samples[5])/2,$samples[9]);
    }
} finally {
    $db->rollBack();
}
