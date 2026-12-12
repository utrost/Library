<?php
declare(strict_types=1);
// Disposable Nextcloud with the ImaginaryPDF provider enabled and its default 50 MiB limit.
use OCP\Server;
use OCA\Library\Controller\CoverController;
use OCA\Library\Service\{LibraryScanner, RootService, ItemService};

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function(Throwable $error) { fwrite(STDERR,$error->getMessage().PHP_EOL); exit(1); });
$uid = getenv('LIBRARY_FIXTURE_USER') ?: throw new RuntimeException('fixture user required');
function check(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

// Below the provider's 50 MiB limit, so only a page-first implementation returns pdf-first-page.
// A large unreferenced stream makes whole-document copies visible. Page one is red, page two blue.
$source = tmpfile();
fwrite($source,"%PDF-1.4\n");
$offsets = [0];
function object($stream, int $id, string $value): void {
    global $offsets;
    $offsets[] = ftell($stream);
    fwrite($stream,"$id 0 obj\n$value\nendobj\n");
}
object($source,1,'<< /Type /Catalog /Pages 2 0 R >>');
object($source,2,'<< /Type /Pages /Count 2 /Kids [3 0 R 5 0 R] /MediaBox [0 0 200 300] /Resources << >> >>');
foreach (['1 0 0','0 0 1'] as $i=>$color) {
    $id=3+2*$i;
    object($source,$id,'<< /Type /Page /Parent 2 0 R /Contents '.($id+1).' 0 R >>');
    $content="$color rg 0 0 200 300 re f\n";
    object($source,$id+1,'<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream');
}
$offsets[] = ftell($source);
fwrite($source,"7 0 obj\n<< /Length 41943040 >>\nstream\n"); fseek($source,41943040,SEEK_CUR);
fwrite($source,"\nendstream\nendobj\n"); $xref=ftell($source);
fwrite($source,"xref\n0 8\n0000000000 65535 f \n");
foreach (array_slice($offsets,1) as $offset) fwrite($source,sprintf("%010d 00000 n \n",$offset));
fwrite($source,"trailer\n<< /Size 8 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n"); rewind($source);
$folder=Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->newFolder('PDF cover fixture '.bin2hex(random_bytes(5)));
$file=$folder->newFile('two-pages.pdf',$source); if (is_resource($source)) fclose($source);
$root=Server::get(RootService::class)->saveRoot($uid,'/'.$folder->getName());
Server::get(LibraryScanner::class)->scan($uid,$root['id']);
$db=Server::get(\OCP\IDBConnection::class);
$id=(int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.root_id=?',[$uid,$root['id']])->fetchOne();
$cover=Server::get(CoverController::class);
function fetchCover(): array {
    global $uid,$id,$cover;
    $r=$cover->coverForAccount($uid,$id);
    return [array_change_key_case($r->getHeaders()),$r->render()];
}
[$h,$body]=fetchCover();
check($h['x-library-cover-reason']==='pdf-first-page','large local PDF uses page one before the normal preview '.$h['x-library-cover-reason']);
$img=imagecreatefromstring($body); $rgb=imagecolorat($img,intdiv(imagesx($img),2),intdiv(imagesy($img),2));
check((($rgb>>16)&255)>220 && ($rgb&255)<20,'red first page with inherited media box');
[$h,$again]=fetchCover();
check($h['x-library-thumbnail-cache']==='hit' && $body===$again,'warm thumbnail reused');
$manual=imagecreatetruecolor(12,12); imagefill($manual,0,0,imagecolorallocate($manual,0,255,0)); ob_start();imagepng($manual);$png=ob_get_clean();
Server::get(ItemService::class)->setManualCoverOverride($uid,$id,base64_encode($png),'image/png');
[$h,$manualCover]=fetchCover();
check($h['x-library-cover-status']==='manual-cover' && $manualCover!==$body,'manual image wins');

$unreadable=$folder->newFile('malformed.pdf',"%PDF-1.6\ninvalid\n");
$renderer=Server::get(\OCA\Library\Service\PdfFirstPageCover::class);
check($renderer->render($unreadable)===null,'malformed PDF has no derived cover');
