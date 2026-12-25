<?php
declare(strict_types=1);

// Run after the tree-ui mode of the disposable subject fixture; it creates three books
// and shares only Orbit and Crossover. Never run this metadata edit on an existing account.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
});

use OCA\Library\Exception\InvalidFilterRule;
use OCA\Library\Service\{CatalogueQueryService, CatalogueRules, ItemService, RootShareService, SavedCollectionService, SharedCatalogue};
use OCP\{IUserManager, IUserSession, Server};

$fixture = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$owner = $fixture['owner'];
$reader = $fixture['reader'];
if (!preg_match('/^topic-owner-([0-9a-f]{10})$/D', $owner, $suffix) || $reader !== 'topic-reader-'.$suffix[1]) exit(2);

function check(bool $valid, string $reason): void {
    if (!$valid) throw new RuntimeException($reason);
}
function rule(string $field, string $op, string ...$values): array {
    return compact('field','op','values');
}
function filters(string $match, array ...$rows): array {
    return ['rules' => CatalogueRules::normalize(json_encode(compact('match','rows'), JSON_THROW_ON_ERROR))];
}
function loginAs(string $uid): void {
    Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
}
function sortedIds(array $items): array {
    $ids = array_map('intval',array_column($items,'id'));
    sort($ids);
    return $ids;
}

loginAs($owner);
$catalogue = Server::get(CatalogueQueryService::class);
$items = Server::get(ItemService::class);
$collections = Server::get(SavedCollectionService::class);
$all = $catalogue->queryCatalogue($owner, [], ['limit'=>10], false)['items'];
$ids = array_column($all, 'id', 'title');
check(count($ids) === 3 && isset($ids['Orbit'],$ids['Crossover'],$ids['Private']), 'Expected three distinct fixture books');
foreach ([
    'Orbit' => ['creators'=>'Li', 'publisher'=>'Fixture Press', 'publicationDate'=>'2000-01-01', 'subjects'=>['History','Biography'], 'language'=>'en'],
    'Crossover' => ['creators'=>'', 'publicationDate'=>'', 'subjects'=>['(BIC %_!'], 'language'=>'de; en'],
    'Private' => ['creators'=>'Other', 'publicationDate'=>'2008-02-29', 'subjects'=>[]],
] as $title => $data) {
    $items->updateItem($owner,(int)$ids[$title],$data);
}
// An edit receipt and its side effects belong to a single transaction.
$orbit = (int)$ids['Orbit'];
$before = $items->findItem($owner, $orbit);
try {
    $items->updateItem($owner, $orbit, ['title' => 'Stale'], 'outdated');
    throw new RuntimeException('Stale edit accepted');
} catch (\OCA\Library\Exception\MetadataConflictException) {
}
try {
    $items->updateItem($owner, $orbit, ['title' => 'Temporary'], $before['metadataRevision'],
        afterSave: static function (array $old, array $new): void {
            check($old['title'] === 'Orbit' && $new['title'] === 'Temporary', 'Callback projections');
            throw new LogicException('cancel fixture edit');
        });
    throw new RuntimeException('Failing callback did not abort');
} catch (LogicException $error) {
    check($error->getMessage() === 'cancel fixture edit', 'Unexpected callback failure');
}
$after = $items->findItem($owner, $orbit);
check($before['title'] === $after['title'] && $before['metadataRevision'] === $after['metadataRevision'], 'Failed edit altered book');

$mappings = Server::get(\OCA\Library\Service\MetadataValueMappingService::class);
$mappings->save($owner, 'publisher', 'Fixture Press', 'Preferred Press');
foreach (['Fixture Press', 'Preferred Press', 'fixture press'] as $label) {
    $direct = ['publisher' => $label];
    $rules = filters('all', rule('publisher', 'exact', $label));
    $pageIds = static fn (array $criteria): array => sortedIds($catalogue->queryCatalogue($owner, $criteria, ['limit' => 10], false)['items']);
    check($pageIds($direct) === $pageIds($rules), 'Publisher filter and rule disagree on '.$label);
    check($catalogue->countCatalogue($owner, $direct) === $catalogue->countCatalogue($owner, $rules), 'Publisher count mismatch');
    if ($label !== 'fixture press') check($pageIds($direct) === [$orbit], 'Mapped publisher missing');
}
$mappings->remove($owner, 'publisher', hash('sha256', 'metadata-value-v1:publisher:Fixture Press'));

// Imported metadata can contain script-qualified tags beyond the manual editor's code list.
$db = Server::get(\OCP\IDBConnection::class);
$db->executeStatement('UPDATE *PREFIX*library_items SET language=? WHERE user_id=? AND id=?', ['de-AT; zh-Hant', $owner, $ids['Orbit']]);
// The real book's label sorts after the first 500 aliases for this preferred subject.
$preferred = 'Fixture Topic';
for ($i = 1; $i <= 500; ++$i) {
    $label = sprintf('Alias %03d', $i);
    $db->executeStatement('INSERT INTO *PREFIX*library_value_mappings (user_id,field_type,source_key,source_value,target_value,created_at) VALUES (?,?,?,?,?,?)',
        [$owner, 'subject', hash('sha256', 'metadata-value-v1:subject:'.$label), $label, $preferred, time()]);
}
$mappings->save($owner, 'subject', 'History', $preferred);
$topics = Server::get(\OCA\Library\Service\SubjectTopics::class);
$topics->invalidate($owner);
foreach ([['subject' => $preferred], filters('all', rule('subject', 'exact', $preferred))] as $criteria) {
    $members = sortedIds($catalogue->queryCatalogue($owner, $criteria, ['limit' => 10], false)['items']);
    check(in_array($orbit, $members, true), 'Browse and saved rules must include the last subject alias');
}
$jobs = Server::get(\OCA\Library\Service\CurationJobService::class);
$job = $jobs->create($owner, [$orbit], ['field'=>'subjects', 'mode'=>'add', 'value'=>[$preferred]], bin2hex(random_bytes(16)));
for ($i = 0; $i < 20 && $job['status'] === 'preparing'; ++$i) {
    $jobs->advance();
    $job = $jobs->show($owner, $job['id']);
}
check(($job['rows'][0]['status'] ?? '') === 'unchanged', 'Bulk add proposed a duplicate canonical subject');
$db->executeStatement('DELETE FROM *PREFIX*library_value_mappings WHERE user_id=? AND field_type=? AND target_value=?', [$owner, 'subject', $preferred]);
$topics->invalidate($owner);
foreach (['de'=>['Crossover'], 'en'=>['Crossover'], 'de-AT'=>['Orbit'], 'zh-Hant'=>['Orbit'], 'zh'=>[]] as $code=>$expected) {
    $direct = ['language'=>$code, 'sort'=>'title'];
    $group = filters('all', rule('language','exact',$code)) + ['sort'=>'title'];
    foreach ([$direct, $group] as $criteria) {
        $page = $catalogue->queryCatalogue($owner, $criteria, ['page'=>1,'limit'=>1], false);
        check(array_column($page['items'], 'title') === $expected && $catalogue->countCatalogue($owner, $criteria) === count($expected), 'Language membership differs for '.$code);
    }
}
$db->executeStatement('UPDATE *PREFIX*library_items SET language=? WHERE user_id=? AND id=?', ['en', $owner, $ids['Orbit']]);
foreach ([
    [['presence'=>json_encode(['language'=>'missing'])], filters('all', rule('language','missing'))],
    [['language'=>'en'], filters('all', rule('language','exact','en'))],
] as [$direct, $rules]) {
    foreach ([[], ['publisher'=>'Fixture Press']] as $scope) {
        $expected = $direct + $scope + ['sort'=>'title'];
        $actual = $rules + $scope + ['sort'=>'title'];
        check($catalogue->countCatalogue($owner,$expected) === $catalogue->countCatalogue($owner,$actual), 'Scoped language count differs');
        for ($page=1; $page<=2; $page++) {
            $paging = ['page'=>$page, 'limit'=>1];
            check(sortedIds($catalogue->queryCatalogue($owner,$expected,$paging,false)['items']) === sortedIds($catalogue->queryCatalogue($owner,$actual,$paging,false)['items']), 'Scoped language page differs');
        }
    }
}
$missing = filters('any',rule('creator','missing'),rule('year','missing'),rule('subject','missing'));
$needsDetails = ['match'=>'any','rows'=>[rule('creator','missing'),rule('subject','missing')]];
$german = filters('all',rule('language','exact','de'),$needsDetails);
$nestedShare = filters('any',
    ['match'=>'all','rows'=>[rule('language','exact','de'),rule('subject','starts','(BIC')]],
    ['match'=>'all','rows'=>[rule('subject','missing'),rule('title','exact','Private')]]);
$cases = [
    [$german, ['Crossover']],
    [filters('all',rule('language','exact','de'),['match'=>'any','rows'=>[rule('creator','missing')]]), ['Crossover']],
    [filters('all',rule('title','starts','cRo')), ['Crossover']],
    [filters('all',rule('title','starts','%_!')), []],
    [filters('any',['match'=>'all','rows'=>[rule('title','contains','SS'),rule('title','notContains','Orbit')]],rule('title','starts','PR')), ['Crossover','Private']],
    [filters('all',rule('title','contains','R'),rule('subject','missing')), ['Private']],
    [filters('all',rule('title','notContains','Orbit'),rule('language','exact','de')), ['Crossover']],
    [filters('all',rule('title','starts','Pr'))+['taggedFileIds'=>[]], []],
    [filters('any',rule('title','starts','Or'),rule('subject','missing')), ['Orbit','Private']],
    [filters('all',rule('subject','starts','hi'),rule('subject','contains','iOgRa')), ['Orbit']],
    [filters('any',rule('subject','contains','i')), ['Orbit','Crossover']],
    [filters('all',rule('subject','starts','his'))+['taggedFileIds'=>[]], []],
    [filters('all',rule('publisher','starts','fixT')), ['Orbit']],
    [filters('any',rule('publisher','contains','TURE')), ['Orbit']],
    [$nestedShare, ['Crossover','Private']],
    [filters('any',['match'=>'all','rows'=>[]],rule('title','exact','Private')), ['Private']],
    [$missing, ['Crossover','Private']],
    [filters('all',rule('subject','starts','(bic %_!'),rule('language','exact','en')), ['Crossover']],
    [filters('all',rule('subject','exact','(BIC %_!')), ['Crossover']],
    [filters('all',rule('subject','notContains','iOgRa')), ['Crossover','Private']],
    [filters('all',rule('subject','notContains','%_!')), ['Orbit','Private']],
    [filters('all',rule('subject','notContains','%_!'),rule('subject','present')), ['Orbit']],
    [filters('all',rule('creator','notContains','LI')), ['Crossover','Private']],
    [filters('any',rule('title','notContains','r'),rule('subject','missing')), ['Private']],
    [filters('all',rule('subject','none','History','Biography')), ['Crossover','Private']],
    [filters('all',rule('subject','all','Biography','History')), ['Orbit']],
    [filters('all',rule('subject','any','Biography','(BIC %_!')), ['Orbit','Crossover']],
    [filters('all',rule('creator','exact','li'),rule('year','between','2000','2000')), ['Orbit']],
    [filters('all',rule('publicationDate','between','2000-01-01','2008-02-29')), ['Orbit','Private']],
    [filters('all',rule('fileSize','gt','0'),rule('starred','no'),rule('starred','present')), array_keys($ids)],
];
foreach ($cases as [$criteria,$titles]) {
    $expected = array_map(fn($title) => (int)$ids[$title], $titles);
    sort($expected);
    $actual = $catalogue->queryCatalogue($owner,$criteria,['limit'=>10],false);
    check(sortedIds($actual['items']) === $expected, 'List differs for '.$criteria['rules']);
    check($actual['total'] === count($expected) && $catalogue->countCatalogue($owner,$criteria) === count($expected), 'Incorrect exact total');
    $bulk = $catalogue->filingSelection($owner,$criteria);
    sort($bulk);
    check($bulk === $expected, 'Matching-book preview differs');
    $paged = [];
    for ($page=1;$page<=count($expected);$page++) {
        $paged[] = (int)$catalogue->queryCatalogue($owner,$criteria,['limit'=>1,'page'=>$page],false)['items'][0]['id'];
    }
    sort($paged);
    check($paged === $expected,'Page membership differs');
}
// Deferred totals and alphabetical keyset navigation use the same visible title membership.
$titleFilter = filters('all',rule('title','contains','R'));
$nextPage = ['limit'=>1,'deferTotal'=>true];
$first = $catalogue->queryCatalogue($owner,$titleFilter,$nextPage,false);
$second = $catalogue->queryCatalogue($owner,$titleFilter,$nextPage+['cursor'=>$first['nextCursor']],false);
$third = $catalogue->queryCatalogue($owner,$titleFilter,$nextPage+['cursor'=>$second['nextCursor']],false);
$back = $catalogue->queryCatalogue($owner,$titleFilter,$nextPage+['cursor'=>$third['previousCursor']],false);
check(array_column([$first['items'][0],$second['items'][0],$third['items'][0]],'title') === ['Crossover','Orbit','Private'], 'Title cursor skipped or duplicated a book');
check($first['hasNext'] && !$third['hasNext'] && $back['items'][0]['title']==='Orbit','Title navigation lookahead or previous page changed');
// Exercise states that the normal metadata editor trims or derives from a file scan.
$db = Server::get(\OCP\IDBConnection::class);
$db->beginTransaction();
try {
    foreach (['Orbit'=>'/Shelf/RPG and Tabletop/Rules/one.pdf','Crossover'=>'/Shelf/Games/100%_!/RPG and Tabletop.pdf','Private'=>'/private.pdf'] as $title=>$path) {
        $db->executeStatement('UPDATE *PREFIX*library_files SET cached_path=? WHERE user_id=? AND id=(SELECT library_file_id FROM *PREFIX*library_items WHERE user_id=? AND id=?)', [$path,$owner,$owner,$ids[$title]]);
    }
    foreach ([
        ['contains','rpg and tabletop',['Orbit']], ['notContains','RpG And TableTop',['Crossover','Private']],
        ['starts','/sHeLf/rPg',['Orbit']], ['starts','rpg',[]], ['contains','100%_!',['Crossover']],
        ['contains','tabletop/rules',['Orbit']], ['starts','/',['Orbit','Crossover','Private']],
    ] as [$operator,$value,$titles]) {
        $filter = filters('all',rule('folder',$operator,$value));
        $expected = array_map(fn($title)=>(int)$ids[$title],$titles);
        sort($expected);
        check(sortedIds($catalogue->queryCatalogue($owner,$filter,['limit'=>10],false)['items']) === $expected, 'Folder path text matched unexpected files');
        check($catalogue->countCatalogue($owner,$filter) === count($expected), 'Folder path text count differs from the page');
    }
    $db->executeStatement('UPDATE *PREFIX*library_items SET title=? WHERE user_id=? AND id=?', ['oRbIt',$owner,$ids['Crossover']]);
    $sameTitle = filters('all',rule('title','exact','ORBIT'),rule('title','present'));
    $expectedTitleIds = [(int)$ids['Orbit'], (int)$ids['Crossover']];
    sort($expectedTitleIds);
    check(sortedIds($catalogue->queryCatalogue($owner,$sameTitle,['limit'=>10],false)['items']) === $expectedTitleIds, 'Exact title lost a stored case variant');
    check($catalogue->countCatalogue($owner,$sameTitle) === 2, 'Exact title count omitted a case variant');
    $absentTitle = filters('any',rule('title','exact','unrecorded title'),rule('title','exact','PRIVATE'));
    check(sortedIds($catalogue->queryCatalogue($owner,$absentTitle,['limit'=>10],false)['items']) === [(int)$ids['Private']], 'An absent exact title changed a Match any group');
    $db->executeStatement("UPDATE *PREFIX*library_items SET publisher=? WHERE user_id=? AND id=?",[" \t \n ",$owner,$ids['Orbit']]);
    $db->executeStatement("UPDATE *PREFIX*library_files SET size=0 WHERE user_id=? AND id=(SELECT library_file_id FROM *PREFIX*library_items WHERE user_id=? AND id=?)",[$owner,$owner,$ids['Orbit']]);
    $blankGerman = filters('all',rule('language','exact','de'),rule('creator','missing'));
    foreach ([null, '', " ", "\t \n", "\r\t"] as $blankCredit) {
        $db->executeStatement('UPDATE *PREFIX*library_items SET creators=? WHERE user_id=? AND id=?', [$blankCredit,$owner,$ids['Crossover']]);
        check(sortedIds($catalogue->queryCatalogue($owner,$blankGerman,['limit'=>1],false)['items']) === [(int)$ids['Crossover']], 'Whitespace credit disappeared from combined filter');
    }
    $db->executeStatement('UPDATE *PREFIX*library_items SET creators=? WHERE user_id=? AND id=?', ["\tNamed",$owner,$ids['Crossover']]);
    check($catalogue->countCatalogue($owner,$blankGerman) === 0, 'Nonblank credit was accepted after the prefix check');
    $zero = filters('all',rule('publisher','missing'),rule('fileSize','present'),rule('fileSize','exact','0'));
    check(sortedIds($catalogue->queryCatalogue($owner,$zero,['limit'=>10],false)['items']) === [(int)$ids['Orbit']], 'Whitespace, zero or numeric presence changed');
    $db->executeStatement("UPDATE *PREFIX*library_files SET size=NULL WHERE user_id=? AND id=(SELECT library_file_id FROM *PREFIX*library_items WHERE user_id=? AND id=?)",[$owner,$owner,$ids['Orbit']]);
    check($catalogue->countCatalogue($owner,$zero) === 0, 'Unknown size matched exact zero');
    check($catalogue->countCatalogue($owner,filters('all',rule('fileSize','missing'))) === 1,'Unknown size was not missing');
} finally {
    $db->rollBack();
}
$collections->saveCollection($owner, 'German missing details', $german);
$reopened = array_column($collections->listCollections($owner),'filters','name')['German missing details'];
check($reopened['rules'] === $german['rules'], 'Saved search lost its group boundaries');
// Use the same publication to cover each branch, including missing both fields in another language.
foreach ([
    ['de','', ['History'],true], ['de','Author',[],true], ['de','',[],true],
    ['de','Author',['History'],false], ['en','',[],false],
] as [$language,$creator,$subjects,$expected]) {
    $items->updateItem($owner,(int)$ids['Private'],['language'=>$language,'creators'=>$creator,'subjects'=>$subjects]);
    $page = $catalogue->queryCatalogue($owner,$reopened,['limit'=>10],false);
    check(in_array((int)$ids['Private'],sortedIds($page['items']),true) === $expected, 'German missing-details truth table failed');
    check($catalogue->countCatalogue($owner,$reopened) === 1+(int)$expected, 'Grouped saved search count diverged');
}
$items->updateItem($owner,(int)$ids['Private'],['creators'=>'Other','subjects'=>[],'language'=>'en']);
$saved = $collections->saveCollection($owner, 'Missing metadata', $missing);
check($saved['filters']['rules'] === $missing['rules'], 'Stored collection lost rule definitions');
$items->updateItem($owner,(int)$ids['Crossover'],['publicationDate'=>'2015','creators'=>'Mo']);
$restored = array_column($collections->listCollections($owner),'filters','name')['Missing metadata'];
check(sortedIds($catalogue->queryCatalogue($owner,$restored,['limit'=>10],false)['items']) === [(int)$ids['Private']], 'Saved search did not reflect metadata correction');

loginAs($reader);
$grant = Server::get(RootShareService::class)->visibleGrant($reader,(int)$fixture['grant']);
check($grant !== null, 'Expected one readable grant');
$shared = Server::get(SharedCatalogue::class);
foreach ([
    [$nestedShare,['Crossover']],
    [filters('any',rule('title','exact','Private'),rule('subject','exact','History')),['Orbit']],
    [filters('any',rule('manuallyEdited','yes'),rule('subject','starts','(BIC')),['Crossover']],
    [filters('all',rule('starred','yes')),[]],
    [filters('all',rule('subject','none','Biography')),['Crossover']],
    [filters('all',rule('subject','notContains','iOgRa')),['Crossover']],
] as [$criteria,$expected]) {
    $page = $shared->query($reader,[(int)$fixture['grant']=>$grant],$criteria+['share'=>(string)$fixture['grant']],['limit'=>10]);
    check(array_column($page['items'],'title') === $expected, 'Shared catalogue diverged for '.$criteria['rules']);
}
foreach ([
    rule('year','notContains','20'), rule('subject','notContains'), rule('title','notContains','a','b'),
    rule('bad','exact','x'), rule('year','gt','19'), rule('subject','none'), rule('creator','blankCredit','x'),
    rule('publicationDate','exact','2001-02-29'), rule('fileSize','lt','-1'), rule('year','between','2010','2009'),
    rule('language','exact','english'), rule('workflowStatus','exact','unknown'),
] as $invalid) {
    try { filters('all',$invalid); } catch (InvalidFilterRule $error) { continue; }
    throw new RuntimeException('Invalid filter accepted');
}
$deep = rule('subject','present');
for ($i=0; $i<5; $i++) $deep = ['match'=>'all','rows'=>[$deep]];
foreach ([
    $deep, ['match'=>'invalid','rows'=>[]], ['match'=>'any','rows'=>[rule('bad','exact','x')]],
    ['match'=>'all','rows'=>[], 'field'=>'subject'], ['match'=>'all','rows'=>array_fill(0,32,rule('year','present'))],
] as $invalidGroup) {
    try { filters('all',$invalidGroup); } catch (InvalidFilterRule $error) { continue; }
    throw new RuntimeException('Invalid nested group accepted');
}
check(filters('any',['match'=>'all','rows'=>[['match'=>'any','rows'=>[]]]])['rules'] === '', 'Nested empty groups must have no effect');
check(CatalogueRules::includesExceptional(CatalogueRules::decode(filters('all',['match'=>'any','rows'=>[rule('status','exact','missing')]])['rules']), 'status'), 'Grouped explicit status filter was lost');
foreach (['{}','[]','{"match":"all","rows":{}}','{"match":"all","rows":[{"field":"subject","op":"missing","values":{}}]}'] as $malformed) {
    try { CatalogueRules::decode($malformed); } catch (InvalidFilterRule $error) { continue; }
    throw new RuntimeException('Malformed rule JSON accepted');
}
loginAs($owner);
$directory = '/var/www/html/custom_apps/library/lib/Service';
$fields = json_decode(file_get_contents($directory.'/catalogue-filter-fields.json'),true,flags: JSON_THROW_ON_ERROR);
$operators = json_decode(file_get_contents($directory.'/catalogue-filter-operators.json'),true,flags: JSON_THROW_ON_ERROR);
$combinations = 0;
foreach ($fields as $field => [, $kind]) {
    $value = match ($field) {
        'year'=>'2000', 'fileSize'=>'1000', 'publicationDate'=>'2000-01-01', 'language'=>'en',
        'ocrQuality'=>'needs_ocr', 'ocrDispatch'=>'sent', 'type'=>'book', 'workflowStatus'=>'reading',
        default=>'History',
    };
    $matches = [];
    foreach ($operators[$kind] as $operator) {
        $values = match ($operator) {
            'between'=>[$value,$value], 'missing','present','yes','no'=>[], default=>[$value],
        };
        $group = filters('all',rule($field,$operator,...$values));
        $count = $catalogue->countCatalogue($owner,$group);
        check($count >= 0 && $count <= 3,"Unexpected $field $operator count");
        $matches[$operator] = sortedIds($catalogue->queryCatalogue($owner,$group,['limit'=>10],false)['items']);
        check(count($matches[$operator]) === $count, "Page and exact count differ for $field $operator");
        $combinations++;
    }
    $universe = array_map('intval',array_values($ids));
    sort($universe);
    foreach ([['missing','present'],['no','yes'],['none','exact'],['notContains','contains']] as [$negative,$positive]) {
        if (!isset($matches[$negative],$matches[$positive])) continue;
        $expected = array_values(array_diff($universe,$matches[$positive]));
        check($matches[$negative] === $expected, "$field $negative must complement $positive");
    }
    foreach (['any','all','between'] as $operator) {
        if (isset($matches[$operator],$matches['exact'])) {
            check($matches[$operator] === $matches['exact'], "$field $operator must match exact for one distinct value");
        }
    }
    foreach ([['exact','starts'],['starts','contains']] as [$narrow,$wide]) {
        if (isset($matches[$narrow],$matches[$wide])) {
            check(!array_diff($matches[$narrow],$matches[$wide]), "$field $wide lost a $narrow result");
        }
    }
}
echo "Executed $combinations field/operator combinations.\n";
echo "Filter pages, exact counts, bulk previews, saved membership, validation and shared access passed.\n";
