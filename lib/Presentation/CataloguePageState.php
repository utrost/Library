<?php
declare(strict_types=1);

namespace OCA\Library\Presentation;

use OCA\Library\Service\CatalogueQueryService;

final class CataloguePageState {
    public static function normalizeDisplay(array $activeFilters): array {
        $defaultSort = $activeFilters['q'] === '' ? 'title' : 'relevance';
        if (!in_array($activeFilters['sort'], ['title', 'relevance', 'recent', 'publicationDate', 'publication', 'publicationIssue', 'lastOpened', 'format', 'workflowStatus'], true)
            || ($activeFilters['sort'] === 'relevance' && $activeFilters['q'] === '')) {
            $activeFilters['sort'] = $defaultSort;
        }
        if (!in_array($activeFilters['view'], ['compact', 'gallery', 'list', 'shelf'], true)) {
            $activeFilters['view'] = 'compact';
        }
        return $activeFilters;
    }

    public static function request(int $page, int $limit, string $cursor): array {
        return ['page' => max(1, $page), 'limit' => max(1, min(500, $limit)), 'cursor' => $cursor, 'deferTotal' => true];
    }

    public static function result(array $publicFilters, array $pagination, array $catalogue, bool $sharedCatalogue): array {
        unset($pagination['deferTotal']);
        $pagination['total'] = $catalogue['total'];
        $pagination['totalPending'] = !$sharedCatalogue && $pagination['total'] === null;
        $pagination['visible'] = count($catalogue['items']);
        $pagination['from'] = $catalogue['items'] === [] ? 0 : (($pagination['page'] - 1) * $pagination['limit']) + 1;
        $pagination['to'] = $pagination['from'] === 0 ? 0 : $pagination['from'] + $pagination['visible'] - 1;
        $hasPrevious = $sharedCatalogue ? !empty($catalogue['previousCursor']) : $pagination['page'] > 1;
        $pagination['previousUrl'] = $hasPrevious
            ? self::url($publicFilters, $pagination, $pagination['page'] - 1, $catalogue['previousCursor'] ?? '') : '';
        $hasNext = $pagination['total'] === null ? ($catalogue['hasNext'] ?? false) : $pagination['to'] < $pagination['total'];
        $pagination['nextUrl'] = $hasNext
            ? self::url($publicFilters, $pagination, $pagination['page'] + 1, $catalogue['nextCursor'] ?? '') : '';
        if (($publicFilters['q'] ?? '') !== '') {
            $extra = $catalogue['readableLookAhead'] ?? (!$sharedCatalogue && ($catalogue['hasNext'] ?? false));
            $verified = max($pagination['total'] ?? 0, $pagination['visible'] + (int)$extra);
            if ($verified >= CatalogueQueryService::SEARCH_COUNT_LIMIT) {
                $pagination['total'] = null;
                $pagination['totalLowerBound'] = CatalogueQueryService::SEARCH_COUNT_LIMIT;
                $pagination['totalPending'] = false;
            }
        }
        return $pagination;
    }

    private static function url(array $query, array $pagination, int $page, string $cursor): string {
        if (($query['sort'] ?? '') === (($query['q'] ?? '') === '' ? 'title' : 'relevance')) {
            unset($query['sort']);
        }
        if (($query['view'] ?? '') === 'compact') {
            unset($query['view']);
        }
        $query['limit'] = $pagination['limit'];
        $query['page'] = max(1, $page);
        if ($cursor !== '') {
            $query['cursor'] = $cursor;
        }
        return '?' . http_build_query($query);
    }
}
