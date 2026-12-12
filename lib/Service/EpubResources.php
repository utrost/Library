<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use DOMDocument;
use DOMXPath;
use ZipArchive;

/** Read metadata and referenced resources from an already budget-checked archive. */
abstract class EpubResources {
    private int $metadataLeft = ArchiveCoverService::MAX_METADATA_BYTES;

    public function __construct(
        protected ArchiveCoverService $archives,
        private ZipArchive $zip,
        private int $sourceBytes,
        protected ?int $deadline = null,
    ) {}

    protected function encryptedMember(string $path): bool {
        $stat=$this->zip->statName($path);
        return is_array($stat) && ($stat['encryption_method'] ?? 0)!==0;
    }

    protected function checkTime(): void {
        if ($this->deadline!==null && hrtime(true)>=$this->deadline) throw new \LengthException();
    }

    protected function read(string $path, int $limit): ?string {
        $this->checkTime();
        if (!$this->archives->isSafeZipMemberName($path)) {
            return null;
        }
        $stat = $this->zip->statName($path);
        if (!$stat || $stat['size'] > $limit || !$this->archives->entryWithinBudget($stat['size'], $stat['comp_size'], $this->sourceBytes)) {
            return null;
        }
        return $this->archives->readZipEntryBounded($this->zip, $path, $limit,$this->deadline);
    }

    protected function xml(string $path): ?DOMXPath {
        $bytes = $this->read($path, $this->metadataLeft);
        if ($bytes === null || $bytes === '') {
            return null;
        }
        $this->metadataLeft -= strlen($bytes);
        $document = new DOMDocument();
        // Keep external resolution, DTD loading and entity substitution disabled.
        if (!@$document->loadXML($bytes, LIBXML_NONET) || $document->doctype?->entities->length > 0) {
            return null;
        }
        return new DOMXPath($document);
    }

    protected function resolve(string $from, string $href): ?string {
        $path = rawurldecode(explode('#', trim($href), 2)[0]);
        if ($path === '' || $path[0] === '/' || str_contains($path, '\\') || str_contains($path, ':')) {
            return null;
        }
        $parts = explode('/', $from);
        array_pop($parts);
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if (!$parts) {
                    return null;
                }
                array_pop($parts);
            } elseif ($segment !== '.' && $segment !== '') {
                $parts[] = $segment;
            }
        }
        $resolved = implode('/', $parts);
        return $this->archives->isSafeZipMemberName($resolved) ? $resolved : null;
    }

}
