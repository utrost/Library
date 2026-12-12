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

    require_once __DIR__ . '/../../lib/Metadata/CbzComicInfoMetadataExtractor.php';

    final class Comic implements \OCP\Files\File {
        public int $opens = 0;
        public function __construct(private string $path, private ?int $size = null, private string $name = 'fixture.cbr') {}
        public function getName(): string { return $this->name; }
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
        $limitedExpansion = new ArchiveCoverService(limits: ['maxUncompressedBytes' => 1]);
        if (($limitedExpansion->readCbr($comic, true)['content'] ?? null) !== $cover['content']) {
            throw new \RuntimeException('An independently compressed cover must ignore unrelated declared expansion');
        }
        if ($limitedExpansion->readCbr($comic, false)['status'] !== 'blocked-resource-limit') {
            throw new \RuntimeException('Metadata retains its aggregate expansion budget');
        }
        $limitedOutput = new ArchiveCoverService(limits: ['maxExtractedBytes' => 1]);
        if ($limitedOutput->readCbr($comic, true)['status'] !== 'blocked-resource-limit') {
            throw new \RuntimeException('Selected cover must fit the output budget');
        }
        $large = new Comic($path, ArchiveCoverService::MAX_SOURCE_BYTES + 1);
        if ($reader->readCbr($large, false)['status'] !== 'blocked-resource-limit' || $large->opens !== 0) throw new \RuntimeException('Oversized source opened');
    }
    $extractor = new \OCA\Library\Metadata\CbzComicInfoMetadataExtractor();
    $disguisedRar = new Comic($path, null, 'fixture.cbz');
    if (($extractor->extract($disguisedRar)['metadataSource'] ?? null) !== 'cbr-comicinfo') throw new \RuntimeException('RAR with CBZ suffix');
    $temporary = tempnam(sys_get_temp_dir(), 'comic-fixture-');
    try {
        $zip = new \ZipArchive();
        if ($zip->open($temporary, \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('ZIP fixture creation');
        $zip->addFromString('ComicInfo.xml', '<ComicInfo><Title>ZIP with CBR suffix</Title></ComicInfo>');
        $zip->close();
        if (($extractor->extract(new Comic($temporary))['title'] ?? null) !== 'ZIP with CBR suffix') throw new \RuntimeException('ZIP with CBR suffix');
        $large = new Comic($temporary, ArchiveCoverService::MAX_SOURCE_BYTES + 1);
        if ($extractor->extract($large) !== [] || $large->opens !== 0 || !$extractor->getLastError()) throw new \RuntimeException('Mislabeled oversized archive opened');
    } finally {
        unlink($temporary);
    }
    echo "RAR4 and RAR5 metadata, cover and source limit passed\n";
}
