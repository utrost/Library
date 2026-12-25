<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Service\CatalogueSearch;

final class CataloguePageProjection {
    /** Decorate owned rows while retaining the access-scoped projection for shared rows. */
    public static function rows(array $items, array $ownedItems, array $filters): array {
        $query = $filters['q'];
        return array_map(static function (array $item) use ($ownedItems, $query, $filters): array {
            $projected = !empty($item['shared']) ? $item : $ownedItems[$item['id']];
            if ($query !== '' && !in_array($filters['searchScope'], ['title', 'author'], true)) {
                $projected['searchMatch'] = CatalogueSearch::matchField(
                    $item, $query, $filters['searchScope'] === 'title_description',
                );
                $projected['searchExcerpt'] = CatalogueSearch::matchExcerpt($item, $query, $projected['searchMatch']);
            }
            return $projected;
        }, $items);
    }

    public static function metrics(string $surface, array $durations, int $returned, ?int $total, array $pagination, array $filters, bool $review): array {
        return ['event_schema' => 1, 'surface' => in_array($surface, ['index', 'catalogue_api', 'publication', 'year', 'creator'], true) ? $surface : 'catalogue_api',
            ...$durations, 'items_returned' => $returned, 'total_items' => $total,
            'page' => $pagination['page'], 'limit' => $pagination['limit'],
            'active_filter_count' => count(array_filter($filters, static fn ($value, $key): bool => $key !== 'taggedFileIds' && trim((string)$value) !== '' && !($key === 'sort' && $value === 'title') && !($key === 'view' && $value === 'compact'), ARRAY_FILTER_USE_BOTH)),
            'has_text_search' => $filters['q'] !== '', 'scanner_conflict_projection' => $review];
    }
}
