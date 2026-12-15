<?php
declare(strict_types=1);
// Seed a fresh disposable shelf. Prints the unique title for the companion browser journey.
if (getenv('LIBRARY_DISPOSABLE_FIXTURE') !== '1') exit(2);
require '/var/www/html/lib/base.php';

use OCA\Library\Reader\{AnnotationNotebook,FixedPageSource,ReaderAnnotations,ReadingStateStore};
use OCA\Library\Service\{LibraryScanner,PersonalListService,RootService,RootShareService};
use OCP\{IDBConnection,IUserManager,IUserSession,Server};
use OCP\Files\IRootFolder;

function check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); }
$uid = 'library-smoke';
$guest = 'notebook-reader';
$users = Server::get(IUserManager::class);
if (!$users->userExists($guest)) $users->createUser($guest, 'Disposable-notebook-fixture');
Server::get(IUserSession::class)->setUser($users->get($uid));
$title = 'Notebook fixture '.bin2hex(random_bytes(5));
$folder = Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder($title);
$path = tempnam(sys_get_temp_dir(),'notebook-');
$zip = new ZipArchive();
$zip->open($path, ZipArchive::OVERWRITE);
$zip->addFromString('mimetype','application/epub+zip');
$zip->setCompressionName('mimetype',ZipArchive::CM_STORE);
$zip->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
$zip->addFromString('package.opf','<package version="2.0" xmlns="http://www.idpf.org/2007/opf" unique-identifier="book"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>'.$title.'</dc:title><dc:language>en</dc:language><dc:identifier id="book">notebook</dc:identifier></metadata><manifest><item id="a" href="a.xhtml" media-type="application/xhtml+xml"/><item id="b" href="b.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="a"/><itemref idref="b"/></spine></package>');
foreach (['a'=>'First section','b'=>'Second passage'] as $name=>$text) $zip->addFromString($name.'.xhtml','<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Fixture</title></head><body><p>'.$text.'</p></body></html>');
$zip->close();
$file = $folder->newFile('notebook.epub',file_get_contents($path));
unlink($path);
$root = Server::get(RootService::class)->saveRoot($uid,'/'.$title);
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$db = Server::get(IDBConnection::class);
$id = (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE f.root_id=? AND i.user_id=?',[$root['id'],$uid])->fetchOne();
$revision = FixedPageSource::revision($file);
$entry = ['id'=>bin2hex(random_bytes(16)),'kind'=>'highlight','section'=>1,'start'=>0,'end'=>14,'quote'=>'Second passage','note'=>'','revision'=>$revision];
$note = array_replace($entry,['id'=>bin2hex(random_bytes(16)),'kind'=>'note','note'=>'Private owner note']);
$old = array_replace($note,['id'=>bin2hex(random_bytes(16)),'revision'=>str_repeat('f',64)]);
$states = Server::get(ReadingStateStore::class);
$save = function($user,$entries,$grant) use($states,$file,$id,$revision) {
    $adapter = ReaderAnnotations::ADAPTER;
    $version = $states->read($user,$id,$adapter)['version'];
    check($states->record($user,$id,$adapter,$version,$file->getId(),$revision,
        ['entries'=>ReaderAnnotations::validate($entries),'grant'=>$grant],'fixture',bin2hex(random_bytes(16)),null,0) !== null,'save marks');
};
$save($uid,[$entry,$note,$old],0);
$notebook = Server::get(AnnotationNotebook::class);
$search = function($user,$text,$book,$kind) use($notebook) {
    $rows = []; $after = 0;
    do {
        $page = $notebook->page($user,$text,$book,$kind,$after);
        array_push($rows,...$page['rows']);
        $after = $page['next'];
    } while ($after !== null);
    return $rows;
};
$rows = $search($uid,'pAssAge',$title,'highlight');
check(count($rows)===1 && str_ends_with($rows[0]['url'],'#annotation-'.$entry['id']),'matching quote and passage link');
$rows = $search($uid,'private OWNER',$title,'note');
check(count($rows)===2 && $rows[0]['url'] && $rows[1]['url']===null,'filter note, earlier edition');
check(!$search($uid,'',$title.' unavailable',''),'book filter');
$lists = Server::get(PersonalListService::class);
$list = $lists->create($uid,$title,'');
$lists->add($uid,$list['id'],$list['revision'],[$id]);
$shares = Server::get(RootShareService::class);
$preview = $shares->previewGrant($uid,$root['id'],$guest,'library_only',$list['id']);
$grant = $shares->grant($uid,$root['id'],$guest,(int)$preview['rootFileId'],'library_only',$list['id'],$preview['selectionHash']);
check(!$search($guest,'',$title,''),'private owner marks invisible under active grant');
$save($guest,[array_replace($note,['note'=>'Private guest note'])],(int)$grant['id']);
check(count($search($guest,'guest',$title,'note'))===1 && !$search($uid,'guest',$title,''),'isolated recipient note');
$shares->revoke($uid,(int)$grant['id']);
check(!$search($guest,'',$title,''),'revoked marks excluded from result and export source');
echo $title.PHP_EOL;
