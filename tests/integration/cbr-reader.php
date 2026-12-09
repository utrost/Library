<?php
declare(strict_types=1);

// Run with PHP CLI inside the comic-archives Nextcloud image, with the checkout mounted at /repo.
namespace OCP\Files {
    interface File { public function getSize(): int; public function fopen(string $mode); }
}

namespace {
    use OCA\Library\Service\ArchiveCoverService;
    require_once __DIR__ . '/../../lib/Service/ManualCoverValidator.php';
    require_once __DIR__ . '/../../lib/Service/ArchiveCoverService.php';

    final class Comic implements \OCP\Files\File {
        public int $opens = 0;
        public function __construct(private string $path, private ?int $size = null) {}
        public function getSize(): int { return $this->size ?? filesize($this->path); }
        public function fopen(string $mode) { $this->opens++; return fopen($this->path, $mode); }
    }

    $reader = new ArchiveCoverService();
    foreach (['Fixture4', 'Fixture5'] as $name) {
        $path = __DIR__ . '/../fixtures/comic-archives/' . $name . '.cbr';
        $comic = new Comic($path);
        $metadata = $reader->readCbr($comic, false);
        if (!str_contains($metadata['content'] ?? '', '<Title>Fixture Adventures</Title>')) throw new \RuntimeException('Missing ComicInfo');
        $cover = $reader->readCbr($comic, true);
        if (!str_starts_with($cover['content'] ?? '', "\x89PNG")) throw new \RuntimeException('Expected PNG cover');
        $large = new Comic($path, ArchiveCoverService::MAX_SOURCE_BYTES + 1);
        if ($reader->readCbr($large, false)['status'] !== 'blocked-resource-limit' || $large->opens !== 0) throw new \RuntimeException('Oversized source opened');
    }
    echo "RAR4 and RAR5 metadata, cover and source limit passed\n";
}
