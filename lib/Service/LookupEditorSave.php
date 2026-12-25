<?php
declare(strict_types=1);
namespace OCA\Library\Service;

final class LookupEditorSave {
    public function __construct(
        public readonly string $uid,
        public readonly int $itemId,
        public readonly array $approval,
        public readonly array $draft,
        public readonly string $revision,
        public readonly ?array $links,
        public readonly ?string $reviewRevision,
        public readonly bool $writeEligible,
        public readonly bool $catalogueOnly,
        public readonly ?string $destination = null,
        public readonly ?string $outcomeStamp = null,
    ) {}
}
