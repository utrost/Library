<?php
declare(strict_types=1);

namespace OCP { interface IDBConnection {} }
namespace OCP\Files { interface IRootFolder {} interface File {} }
namespace OCA\Library\Service { class RootShareService {} }

namespace {
    use OCA\Library\Reader\{LargeEpubDirectory, ReaderSource};
    use OCA\Library\Service\{ArchiveCoverService, RootShareService};
    foreach (['ManualCoverValidationException', 'ManualCoverValidator', 'ArchiveCoverService', 'EpubResources', 'EpubBook'] as $name) {
        require_once __DIR__ . '/../../lib/Service/' . $name . '.php';
    }
    require_once __DIR__ . '/../../lib/Reader/LargeEpubDirectory.php';
    require_once __DIR__ . '/../../lib/Reader/ReaderSource.php';

    function check(bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
    }
    function rejects(callable $fn, string $exception): void {
        try { $fn(); } catch (Throwable $e) {
            if ($e instanceof $exception) return;
            throw $e;
        }
        throw new RuntimeException('Expected ' . $exception);
    }
    function checkDirectory(string $data): void {
        $fp = fopen('php://temp', 'w+b');
        try {
            fwrite($fp, $data);
            LargeEpubDirectory::check($fp, strlen($data));
        } finally { fclose($fp); }
    }

    $path = tempnam(sys_get_temp_dir(), 'library-fixture-');
    try {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('chapter.xhtml', '<html/>');
        $zip->close();
        $data = file_get_contents($path);
        checkDirectory($data);
        $end = strlen($data)-22;
        $comment = "Book with a PK\x05\x06 signature in the comment";
        checkDirectory(substr($data, 0, -2) . pack('v', strlen($comment)) . $comment);
        $index = unpack('vcount/Vbytes/Voffset', substr($data, $end + 10, 10));
        $end64 = "PK\x06\x06" . pack('PvvVVPPPP', 44, 45, 45, 0, 0, $index['count'], $index['count'], $index['bytes'], $index['offset']);
        $locator = "PK\x06\x07" . pack('VPV', 0, $end, 1);
        checkDirectory(substr($data, 0, $end) . $end64 . $locator . substr($data, $end));
        $sentinels = "PK\x05\x06" . pack('vvvvVVv',0,0,65535,65535,0xffffffff,0xffffffff,0);
        checkDirectory(substr($data, 0, $end) . $end64 . $locator . $sentinels);
        rejects(fn()=>checkDirectory(substr_replace($data, pack('v',10001), $end+10, 2)), LengthException::class);
        rejects(fn()=>checkDirectory(substr_replace($data, pack('V',9*1024*1024), $end+12, 4)), LengthException::class);
        rejects(fn()=>checkDirectory(substr($data,0,-1)), UnexpectedValueException::class);

        $pageImage = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYGAAAAAEAAH2FzhVAAAAAElFTkSuQmCC');
        $decoder = static fn(string $bytes): ?array => $bytes === $pageImage ? ['width'=>1, 'height'=>1, 'mimeType'=>'image/png'] : null;
        $archives = new ArchiveCoverService(new \OCA\Library\Service\ManualCoverValidator($decoder));
        $reader = new ReaderSource(new class implements \OCP\IDBConnection {}, new class implements \OCP\Files\IRootFolder {},
            $archives, new RootShareService());
        $file = new class($path) implements \OCP\Files\File {
            public bool $local = true, $encrypted = false, $wrapped = false;
            public int $opens = 0;
            public int|float $bytes = 0;
            public mixed $last = null;
            public function __construct(private string $path) {}
            public function isEncrypted(): bool { return $this->encrypted; }
            public function getSize(): int|float { return $this->bytes; }
            public function getStorage(): self { return $this; }
            public function isLocal(): bool { return $this->local; }
            public function fopen(string $mode): mixed {
                ++$this->opens;
                if (!$this->wrapped) return $this->last = fopen($this->path,$mode);
                $this->last = fopen('php://memory','w+b');
                fwrite($this->last, file_get_contents($this->path));
                rewind($this->last);
                return $this->last;
            }
        };
        $read = fn() => $reader->withBook($file, fn() => 'opened');
        $file->bytes = ReaderSource::MAX_LOCAL_BYTES + 1;
        rejects($read, LengthException::class);
        $file->bytes = ArchiveCoverService::MAX_SOURCE_BYTES + 1;
        $file->local = false;
        rejects($read, LengthException::class);
        $file->local = true;
        $file->encrypted = true;
        rejects($read, LengthException::class);
        check($file->opens===0, 'Known oversized or non-local source must be rejected before opening');
        $file->encrypted = false;
        rejects($read, LengthException::class); // Local descriptor size disagrees with catalogue.
        $file->wrapped = true;
        rejects($read, LengthException::class); // No native equivalent and too large to copy.
        check(!is_resource($file->last), 'Rejected source must close');
        $file->bytes = strlen($data);
        check($read()==='opened','Small wrapped books can use a bounded temporary copy');
        $before = glob(sys_get_temp_dir().'/library-read-*');
        rejects(fn()=>$reader->withBook($file, static function(){ throw new LogicException('Cancel'); }), LogicException::class);
        check(!is_resource($file->last) && $before===glob(sys_get_temp_dir().'/library-read-*'), 'Cancellation must release source and temporary copy');
        $readCoverEntry = fn () => $archives->withZip($file, fn (ZipArchive $zip): string =>
            $archives->readZipEntryBounded($zip, 'chapter.xhtml', 32), checkDirectory: true);
        check($readCoverEntry() === '<html/>', 'Small wrapped ZIPs can stage the source for cover reads');
        check($archives->cbzFirstImage($file)['status'] === 'blocked-no-image-entry', 'No cover candidate');
        $zip->open($path);
        $zip->addFromString('page1.jpg', '');
        $zip->addFromString('page10.png', $pageImage);
        $zip->close();
        check($archives->cbzFirstImage($file)['status'] === 'blocked-invalid-cover', 'First page must be usable');
        $zip->open($path);
        $zip->deleteName('page1.jpg');
        $zip->close();
        check($archives->cbzFirstImage($file)['status'] === 'cbz-first-image-fallback', 'Usable first page');
        $filler = tmpfile();
        try {
            check(ftruncate($filler, ArchiveCoverService::MAX_SOURCE_BYTES + 1), 'Create sparse appendix');
            $zip->open($path);
            $zip->addFile(stream_get_meta_data($filler)['uri'], 'appendix.bin');
            $zip->setCompressionName('appendix.bin', ZipArchive::CM_STORE);
            check($zip->close(), 'Write ZIP with a large unrelated entry');
        } finally {
            fclose($filler);
        }
        clearstatcache(true, $path);
        $file->bytes = filesize($path);
        check($file->bytes > ArchiveCoverService::MAX_SOURCE_BYTES, 'ZIP exceeds the staging limit');
        $file->wrapped = false;
        check($readCoverEntry() === '<html/>', 'Local ZIP cover reads can seek past the staging limit');
        $file->local = false;
        $opens = $file->opens;
        rejects($readCoverEntry, LengthException::class);
        check($file->opens === $opens, 'Over-limit remote ZIP must not be opened or staged');
        $file->local = true;
        $file->bytes = strlen($data);
        // A stale small file-cache entry cannot grant a larger budget to the real descriptor.
        $sparse = fopen($path, 'r+');
        try { check(ftruncate($sparse, ReaderSource::MAX_LOCAL_BYTES+1), 'Create sparse over-limit fixture'); }
        finally { fclose($sparse); }
        $file->wrapped = false;
        rejects($read, LengthException::class);
        check(!is_resource($file->last), 'Oversized descriptor rejected and closed');
        echo "Large EPUB directory, source limits and cancellation checks passed\n";
    } finally { unlink($path); }
}
