<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IConfig;
use Psr\Log\LoggerInterface;

/** A private snapshot of the totals and child indicators for enabled shelves. */
final class ShelfCountSnapshot {
    private const KEY = 'shelf_counts_v1';
    private const FRESH_FOR_SECONDS = 86400;

    public function __construct(
        private IConfig $config,
        private ItemService $items,
        private LoggerInterface $logger,
    ) {}

    /** @return array{counts:array<int,array{itemCount:int,hasChildren:?bool}>,pending:bool} */
    public function read(string $userId, array $roots): array {
        if ($roots === []) return ['counts' => [], 'pending' => false];

        $snapshot = json_decode($this->config->getUserValue($userId, 'library', self::KEY, '{}'), true);
        $at = (int)($snapshot['at'] ?? 0);
        $expired = $at <= time() - self::FRESH_FOR_SECONDS;
        $pending = $expired;
        $counts = [];
        foreach ($roots as $root) {
            $row = $snapshot['roots'][$root['id']] ?? null;
            if (($row['path'] ?? null) !== $root['path'] || !is_int($row['itemCount'] ?? null) || !is_bool($row['hasChildren'] ?? null)) {
                $pending = true;
                continue;
            }
            $stale = $expired || $at < (int)($root['lastScanAt'] ?? 0);
            $counts[$root['id']] = ['itemCount' => $row['itemCount'], 'hasChildren' => $stale ? null : $row['hasChildren']];
            $pending = $pending || $stale;
        }
        return ['counts' => $counts, 'pending' => $pending];
    }

    public function refresh(string $userId): array {
        $at = time();
        $tree = $this->items->shelfTree($userId, 200);
        $roots = [];
        foreach ($tree as $node) {
            $roots[$node['rootId']] = ['path' => $node['path'], 'itemCount' => $node['itemCount'], 'hasChildren' => $node['hasChildren']];
        }
        try {
            $this->config->setUserValue($userId, 'library', self::KEY, json_encode(['at' => $at, 'roots' => $roots], JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            $this->logger->warning('Library shelf totals could not be cached', ['exception_class' => get_class($error)]);
        }
        return $tree;
    }

    public static function invalidate(?IConfig $config, string $userId): void {
        try {
            $config?->deleteUserValue($userId, 'library', self::KEY);
        } catch (\Throwable) {
            // A cache write failure must not undo a catalogue change.
        }
    }
}
