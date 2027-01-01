<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Reader\FixedPageSource;
use OCA\Library\Reader\ReadingActivity;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;

final class SharedCatalogue {
    private const PERMISSION_BUDGET = 640;

    public function __construct(
        private RootShareService $sharing,
        private CatalogueQueryService $catalogue,
        private SharedBookPreferences $preferences,
        private ReadingActivity $reading,
        private IURLGenerator $urls,
        private ICrypto $crypto,
    ) {}

    public function grants(string $recipient): array {
        return $this->sharing->activeGrants($recipient);
    }

    public function shelves(array $grants): array {
        $shelves = [];
        foreach ($grants as $id => $grant) {
            $label = trim((string)$grant['label']) ?: basename((string)$grant['path']);
            $shelves[] = ['id' => 'share-' . $id, 'grant' => $id, 'label' => $label, 'shelf' => $label,
                'owner' => (string)$grant['owner_user_id'], 'path' => '', 'itemCount' => null,
                'hasChildren' => ($grant['access_mode'] ?? '') === 'files',
                'url' => $this->shelfUrl($id)];
        }
        return $shelves;
    }

    public static function relativeFolder(string $value): ?string {
        if (strlen($value) > 1024 || str_contains($value, chr(92)) || preg_match('/[\x00-\x1f\x7f]/', $value)) return null;
        if ($value === '') return '';
        foreach (explode('/', $value) as $part) if (in_array($part, ['', '.', '..'], true)) return null;
        return $value;
    }

    public function folders(string $uid, int $grant, string $parent, int $limit, int $offset): array {
        $relative = self::relativeFolder($parent);
        if ($relative === null) return ['items' => [], 'hasMore' => false];
        $names = $this->sharing->readableFolders($uid, $grant, $relative);
        $items = [];
        foreach (array_slice($names, $offset, $limit) as $label) {
            $path = $relative === '' ? $label : $relative . '/' . $label;
            $items[] = ['id' => 'share-' . $grant . '-' . hash('sha256', $path), 'grant' => $grant, 'label' => $label,
                'path' => $path, 'itemCount' => null, 'hasChildren' => null, 'url' => $this->shelfUrl($grant, $path)];
        }
        return ['items' => $items, 'hasMore' => count($names) > $offset + $limit];
    }

    public function shelfUrl(int $grant, string $folder = ''): string {
        $params = ['share' => $grant];
        if ($folder !== '') $params['sharedFolder'] = $folder;
        return $this->urls->linkToRoute('library.page.index', $params);
    }

    public function folderTrail(array $shelf, string $folder): array {
        $trail = [['label' => $shelf['label'], 'url' => $shelf['url']]];
        $partPath = '';
        foreach ($folder === '' ? [] : explode('/', $folder) as $part) {
            $partPath = $partPath === '' ? $part : $partPath . '/' . $part;
            $trail[] = ['label' => $part, 'url' => $this->shelfUrl($shelf['grant'], $partPath)];
        }
        return $trail;
    }

    public static function canIncludeShared(array $filters): bool {
        $presence = ValuePresence::decode($filters['presence'] ?? '');
        foreach (['statistic', 'manuallyEdited', 'scannerConflicts', 'markedForDeletion', 'unreviewedImports', 'needsMetadata', 'coverReview', 'weakMetadata'] as $key) {
            if (!empty($filters[$key]) || isset($presence[$key])) return false;
        }
        return true;
    }

    public function query(string $uid, array $grants, array $filters, array $pagination, bool $includeOwned = true, bool $publishersOnly = false): array {
        return $this->readWindow($uid, $grants, $filters, $pagination, $includeOwned, $publishersOnly ? 'publishers' : 'books');
    }

    public function classificationWindow(string $uid, array $grants, array $filters, array $pagination): array {
        return $this->readWindow($uid, $grants, $filters, $pagination, true, 'classifications');
    }

    private function readWindow(string $uid, array $grants, array $filters, array $pagination, bool $includeOwned, string $projection): array {
        $selected = (string)($filters['share'] ?? '');
        $scopes = $includeOwned && $selected === '' ? [0 => ['owner' => $uid]] : [];
        $relative = self::relativeFolder((string)($filters['sharedFolder'] ?? ''));
        if ($relative !== null && ($relative === '' || $selected !== '') && self::canIncludeShared($filters)) {
            foreach ($grants as $id => $grant) {
                if ($selected !== '' && $selected !== (string)$id) continue;
                if ($relative !== '' && ($grant['access_mode'] ?? '') !== 'files') continue;
                $scopes[$id] = ['owner' => (string)$grant['owner_user_id'], 'root' => (int)$grant['root_id'],
                    'mode' => $grant['access_mode'] ?? 'files', 'path' => rtrim((string)$grant['path'], '/')];
            }
        }
        $size = max(1, min(500, (int)($pagination['limit'] ?? 100)));
        ksort($filters);
        $context = hash('sha256', json_encode([$uid, array_keys($scopes), $filters, $size], JSON_THROW_ON_ERROR));
        $cursor = $this->decode((string)($pagination['cursor'] ?? ''), $context);
        $backward = ($cursor['backward'] ?? false) === true;
        $seek = $cursor['row'] ?? [];
        // Legacy numbered links still work within the bounded request budget.
        $skip = $cursor === null ? min(self::PERMISSION_BUDGET - 1, (max(1, (int)($pagination['page'] ?? 1)) - 1) * $size) : 0;
        $checked = 0;
        $rows = $roots = $seen = [];
        $hasMore = $readableLookAhead = false;
        while ($checked < self::PERMISSION_BUDGET) {
            $batch = min(160, self::PERMISSION_BUDGET - $checked);
            $candidates = $this->catalogue->accessibleCandidates($uid, $scopes, $filters, $seek, $backward, $batch);
            $hasMore = count($candidates) === $batch;
            foreach ($candidates as $row) {
                $checked++;
                $id = (int)$row['grant_id'];
                $itemId = (int)$row['id'];
                if (!isset($seen[$itemId]) && ($id === 0 || $this->sharing->readableCandidate($uid, $grants[$id], $row, $roots))) {
                    $seen[$itemId] = true;
                    if (count($rows) === $size) {
                        $hasMore = $readableLookAhead = true;
                        break 2;
                    }
                    if ($skip === 0) $rows[] = $row;
                    else $skip--;
                }
                $seek = $this->anchor($row);
            }
            if (!$hasMore) break;
        }
        if ($backward) $rows = array_reverse($rows);
        $first = $rows === [] ? $seek : $this->anchor($rows[0]);
        $last = $rows === [] ? $seek : $this->anchor($rows[array_key_last($rows)]);
        // When permission checks exhaust the budget, resume after the last
        // checked candidate. A look-ahead match is left for the next request.
        if ($checked >= self::PERMISSION_BUDGET && $hasMore) {
            if ($backward) $first = $seek;
            else $last = $seek;
        }
        $hasPrevious = $backward ? $hasMore : ($cursor !== null || (int)($pagination['page'] ?? 1) > 1);
        $hasNext = $backward ? $cursor !== null : $hasMore;
        if ($projection === 'classifications') {
            return [
                'items' => array_map(static fn(array $row): array => ItemMetadata::decodeJsonList($row['classifications_json']), $rows),
                'nextCursor' => $hasNext ? $this->encode($context, false, $last) : '',
            ];
        }
        if ($projection === 'publishers') {
            // Access was verified above. Counting publishers needs no book details, links or facets.
            return [
                'items' => array_map(static fn(array $row): array => [
                    'publisher' => $row['publisher'], 'publication' => $row['publication'], 'periodicalLabel' => $row['periodical_label'] ?? '', 'shareOwner' => $scopes[(int)$row['grant_id']]['owner'],
                ], $rows),
                'nextCursor' => $hasNext ? $this->encode($context, false, $last) : '',
            ];
        }
        $items = $this->project($uid, $scopes, $grants, $rows);
        return [
            'items' => $items, 'total' => $cursor === null && !$hasMore && (int)($pagination['page'] ?? 1) === 1 ? count($items) : null,
            'hasNext' => $hasNext, 'readableLookAhead' => $readableLookAhead, 'permissionWindow' => $checked >= self::PERMISSION_BUDGET && $hasMore && count($items) < $size,
            'nextCursor' => $hasNext ? $this->encode($context, false, $last) : '',
            'previousCursor' => $hasPrevious ? $this->encode($context, true, $first) : '',
            'facets' => $this->facets($items),
        ];
    }

    public function genreSuggestions(string $uid, array $grants, array $filters, string $term, int $selectedId): array {
        if ($selectedId > 0) $filters['genreId'] = (string)$selectedId;
        elseif (mb_strlen($term) >= 3 && mb_strlen($term) <= 160) {
            $filters['_suggestionField'] = 'genre';
            $filters['_suggestionTerm'] = $term;
            unset($filters['genreId']);
        } else {
            return ['genres' => [], 'selectedGenre' => null];
        }
        $items = $this->query($uid, $grants, $filters, ['limit' => 80])['items'];
        $genres = [];
        foreach ($items as $item) {
            foreach ($item['canonicalGenres'] ?? [] as $genre) {
                if ($selectedId > 0 ? $genre['id'] === $selectedId : mb_stripos($genre['name'], $term) !== false) {
                    $genres[$genre['id']] = ['id' => $genre['id'], 'display_name' => $genre['name']];
                }
            }
        }
        uasort($genres, static fn (array $a, array $b): int => strnatcasecmp($a['display_name'], $b['display_name']));
        return ['genres' => array_slice(array_values($genres), 0, 20), 'selectedGenre' => $genres[$selectedId] ?? null];
    }

    public function suggestions(string $uid, array $grants, array $filters, string $field, string $term, bool $includeBranches = false, ?array &$identities = null): array {
        if (mb_strlen($term) < ($field === 'year' ? 2 : 3) || mb_strlen($term) > 160) return [];
        $filters['_suggestionField'] = $field;
        $filters['_suggestionTerm'] = $term;
        $topics = $field === 'subject' ? \OCP\Server::get(SubjectTopics::class) : null;
        $branches = [];
        if ($topics && $includeBranches) {
            $selected = (string)($filters['share'] ?? '');
            $owners = $selected === '' ? [$uid] : [];
            foreach ($grants as $id => $grant) {
                if ($selected === '' || $selected === (string)$id) $owners[] = $grant['owner_user_id'];
            }
            foreach (array_unique($owners) as $owner) {
                $branches[$owner] = $topics->matchingBranches($owner,$term);
                $filters['_branchSources'][$owner] = array_values(array_unique(array_merge([], ...array_values($branches[$owner]))));
            }
        }
        $page = $this->query($uid, $grants, $filters, ['limit' => 80]);
        $values = [];
        foreach ($page['items'] as $item) {
            if ($field === 'creator' && $identities !== null) {
                foreach ($item['canonicalAuthors'] ?? [] as $author) {
                    if (mb_stripos($author['name'], $term) !== false && count($identities) < 20) {
                        $identities[(int)$author['id']] = ['id' => (int)$author['id'], 'name' => $author['name']];
                    }
                }
            }
            $candidates = match ($field) {
                'creator' => array_column($item['canonicalAuthors'] ?? [], 'name') ?: [$item['creators'] ?? ''],
                'year' => [substr((string)($item['publicationDate'] ?? ''), 0, 4)],
                'subject' => $item['subjects'] ?? [],
                'classification' => $item['classifications'] ?? [],
                default => [$item[$field] ?? ''],
            };
            if ($includeBranches && $topics) {
                $recorded = array_map('mb_strtolower',$candidates);
                foreach ($branches[$item['shareOwner'] ?? $uid] ?? [] as $parent => $sources) {
                    if (array_intersect($recorded,$sources)) $values[$parent] = (string)$parent;
                }
            }
            foreach ($candidates as $value) {
                $label = $topics?->canonical($item['shareOwner'] ?? $uid, $value) ?? $value;
                if ($label !== '' && (mb_stripos($label, $term) !== false || mb_stripos($value, $term) !== false)) $values[$label] = $label;
            }
        }
        natcasesort($values);
        return array_slice(array_values($values), 0, 20);
    }

    public function subjectWindow(string $uid, array $grants, array $filters, SubjectTopics $topics, string $cursor, string $focus = '', int $offset = 0): array {
        $page = $this->query($uid, $grants, $filters, ['limit' => 120, 'cursor' => $cursor], false);
        $matches = $relations = $ownerLabels = [];
        $focusKey = mb_strtolower($focus);
        foreach ($page['items'] as $item) {
            $owner = $item['shareOwner'];
            $labels = $aliases = [];
            foreach ($item['subjects'] ?? [] as $subject) {
                if (!isset($ownerLabels[$owner][$subject])) {
                    $branch = $topics->walk($owner, $subject, true);
                    $ownerLabels[$owner][$subject] = $branch['labels'];
                    $roots = $branch['labels'];
                    foreach ($branch['edges'] as $edge) {
                        $child = mb_strtolower($edge['child']);
                        $parent = mb_strtolower($edge['parent']);
                        unset($roots[$child]);
                        if ($parent === $focusKey) $relations['child:'.$child] = ['kind'=>'child','label'=>$edge['child']];
                        if ($child === $focusKey) $relations['parent:'.$parent] = ['kind'=>'parent','label'=>$edge['parent']];
                    }
                    if ($focus === '') {
                        foreach ($roots as $key=>$label) $relations['root:'.$key] = ['kind'=>'root','label'=>$label];
                    }
                }
                $labels += $ownerLabels[$owner][$subject];
                $aliases[$topics->canonical($owner, $subject)][] = $subject;
            }
            if ($offset === 0) $matches[] = ['id'=>$item['id'],'labels'=>array_values($labels),'aliases'=>(object)$aliases];
        }
        ksort($relations,SORT_STRING);
        return ['matches'=>$matches,'nextCursor'=>$page['nextCursor'],
            'relations'=>array_values(array_slice($relations,$offset,40)),
            'nextRelations'=>count($relations)>$offset+40 ? $offset+40 : null,
            'grantScope'=>hash('sha256',json_encode(array_keys($grants),JSON_THROW_ON_ERROR))];
    }

    private function anchor(array $row): array {
        return ['sort_primary' => $row['sort_primary'], 'sort_secondary' => $row['sort_secondary'], 'id' => (int)$row['id']];
    }

    private function encode(string $context, bool $backward, array $row): string {
        return $row === [] ? '' : $this->crypto->encrypt(json_encode(compact('context', 'backward', 'row'), JSON_THROW_ON_ERROR));
    }

    private function decode(string $token, string $context): ?array {
        if ($token === '' || strlen($token) > 4096) return null;
        try {
            $cursor = json_decode($this->crypto->decrypt($token), true, 6, JSON_THROW_ON_ERROR);
            return is_array($cursor) && ($cursor['context'] ?? '') === $context && isset($cursor['row']['id']) ? $cursor : null;
        } catch (\Exception) {
            return null;
        }
    }

    private function project(string $recipient, array $scopes, array $grants, array $rows): array {
        $groups = $items = [];
        foreach ($rows as $row) $groups[(int)$row['grant_id']][] = $row;
        $ids = array_map('intval', array_column(array_filter($rows, static fn (array $row): bool => (int)$row['grant_id'] !== 0), 'id'));
        $preferences = $this->preferences->forItems($recipient, $ids);
        foreach ($groups as $grantId => $group) {
            foreach ($this->catalogue->projectAccessibleRows($scopes[$grantId]['owner'], $group) as $item) {
                $id = (int)$item['id'];
                $items[$id] = $grantId === 0 ? $item : $this->sharedItem($item, $grants[$grantId], $preferences[$id] ?? []);
            }
        }
        return array_map(static fn (array $row): array => $items[(int)$row['id']], $rows);
    }

    private function facets(array $items): array {
        $facets = [];
        foreach (['publicationTypes' => 'publicationType', 'formats' => 'extension', 'publications' => 'publication',
            'publishers' => 'publisher', 'creators' => 'creators', 'shelves' => 'shelf', 'scanStatuses' => 'scanStatus',
            'workflowStatuses' => 'workflowStatus'] as $facet => $field) {
            $facets[$facet] = array_values(array_filter(array_unique(array_column($items, $field)), 'strlen'));
        }
        return $facets + ['subjects' => [], 'classifications' => [], 'publicationYears' => [], 'publicationSummaries' => []];
    }

    private function sharedItem(array $item, array $grant, array $preference): array {
        $id = (int)$item['id'];
        $grantId = (int)$grant['id'];
        $format = strtolower((string)($item['extension'] ?? $item['format'] ?? ''));
        $prefix = ['grantId' => $grantId, 'itemId' => $id];
        $libraryOnly = ($grant['access_mode'] ?? '') === 'library_only';
        $bookLinks = $item;
        $item = array_intersect_key($item, array_fill_keys([
            'id', 'title', 'subtitle', 'creators', 'displayCreators', 'canonicalAuthors', 'canonicalSeries', 'canonicalGenres',
            'publicationType', 'publication', 'publicationDate', 'printedIssue', 'coverDateEnd', 'coverDateLabel',
            'series', 'seriesNumber', 'genre', 'language', 'publisher', 'description', 'subjects', 'classifications', 'identifiers',
        ], true));
        foreach (['canonicalAuthors' => 'authors', 'canonicalSeries' => 'series', 'canonicalGenres' => 'genres'] as $field => $legacy) {
            $entries = $item[$field] ?? (is_array($bookLinks[$legacy] ?? null) ? $bookLinks[$legacy] : []);
            $item[$field] = array_values(array_map(static fn (array $link): array =>
                array_intersect_key($link, array_flip(['id', 'name', 'part'])),
                array_filter($entries, static fn (mixed $link): bool => is_array($link) && isset($link['id'], $link['name']))));
        }
        if (is_array($item['series'] ?? null)) $item['series'] = (string)($bookLinks['seriesName'] ?? '');
        $item['identifiers'] = array_map(static fn (array $entry): array =>
            array_intersect_key($entry, array_flip(['scheme', 'displayValue'])), $item['identifiers'] ?? []);
        $item['extension'] = $format;
        $item['shared'] = true;
        $item['shareGrant'] = $grantId;
        $item['shareOwner'] = (string)$grant['owner_user_id'];
        $item['shelf'] = trim((string)$grant['label']) ?: basename((string)$grant['path']);
        $item['shelfUrl'] = $this->shelfUrl($grantId);
        $item['starred'] = (bool)($preference['starred'] ?? false);
        $item['workflowStatus'] = (string)($preference['workflow_status'] ?? '');
        $item['lastOpenedAt'] = (int)($preference['last_opened_at'] ?? 0);
        $item['detailsUrl'] = $this->detailsUrl($grantId, $id);
        $item['coverUrl'] = $this->urls->linkToRoute('library.root_share.cover', $prefix);
        $item['downloadUrl'] = $this->urls->linkToRoute('library.root_share.content', $prefix);
        $item['openUrl'] = $this->urls->linkToRoute('library.root_share.open', $prefix);
        $item['recordOpenUrl'] = $this->urls->linkToRoute('library.root_share.recordOpen', $prefix);
        $item['preferenceUrl'] = $item['starUrl'] = $this->urls->linkToRoute('library.root_share.preference', $prefix);
        $item['filesUrl'] = $libraryOnly ? '' : $this->urls->linkToRoute('library.root_share.files', $prefix + ['folder' => 1]);
        $item['nextcloudUrl'] = $libraryOnly ? '' : $this->urls->linkToRoute('library.root_share.files', $prefix);
        $item['readingSupported'] = $format === 'epub' || in_array($format, FixedPageSource::FORMATS, true);
        $item['pairingUrl'] = isset(\OCA\Library\Reader\ReadingFileAccess::FORMATS[$format])
            ? $this->urls->linkToRoute('library.reader_connection.pairing', ['itemId' => $id, 'grant' => $grantId]) : '';
        return $item;
    }

    /** Resolve only requested list entries and authorize each against its current grant and file identity. */
    public function listBooks(string $recipient, array $ids): array {
        if ($ids === []) return [];
        $grants = $this->grants($recipient);
        if ($grants === []) return [];
        $books = $roots = [];
        foreach ($this->catalogue->listedShareCandidates($grants, $ids) as $row) {
            $id = (int)$row['id'];
            $grantId = (int)$row['grant_id'];
            if (isset($books[$id])) continue;
            $grant = $grants[$grantId];
            if (!$this->sharing->readableCandidate($recipient, $grant, $row, $roots)) continue;
            $item = $this->sharedItem(['id' => $id, 'title' => (string)$row['title'],
                'creators' => (string)$row['creators'], 'extension' => $row['extension']], $grant, []);
            $books[$id] = array_intersect_key($item, array_flip(['id', 'title', 'creators', 'detailsUrl',
                'openUrl', 'coverUrl', 'shareGrant'])) + ['fileId' => (int)$row['file_id'], 'markedForDeletion' => false];
        }
        return $books;
    }

    public function detailsUrl(int $grant, int $item): string {
        return $this->urls->linkToRoute('library.page.index', ['details' => $item, 'grant' => $grant]);
    }

    public function canReadBook(string $recipient, int $grantId, int $itemId): bool {
        return $this->sharing->bookFile($recipient, $grantId, $itemId) !== null;
    }

    public function detail(string $uid, int $grantId, int $itemId, bool $includePaths = false): ?array {
        $grant = $this->sharing->visibleGrant($uid, $grantId);
        $book = $grant === null ? null : $this->sharing->book($uid, $grantId, $itemId, includeLocation: true);
        if ($book === null) return null;
        $item = $this->sharedItem($book, $grant, $this->preferences->forItems($uid, [$itemId])[$itemId] ?? []);
        if ($includePaths) {
            $item['subjectPaths'] = \OCP\Server::get(SubjectTopics::class)->bookPaths($item['shareOwner'],$item['subjects'] ?? []);
        }
        if ($item['filesUrl'] !== '' && !empty($book['fileLocation'])) $item['fileLocation'] = $book['fileLocation'];
        $item['readingActivities'] = $this->reading->readersForItem($uid, $itemId, $grantId, $item['extension']);
        $item['readingActivity'] = $item['readingActivities'][0] ?? null;
        return $item;
    }
}
