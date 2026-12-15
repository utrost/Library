<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\{IDBConnection,IL10N,IURLGenerator};

/** Search only the signed-in reader's saved annotation collections, in bounded book batches. */
final class AnnotationNotebook {
    private const BOOKS_PER_PAGE = 8;

    public function __construct(private IDBConnection $db, private ReadingFileAccess $access,
        private ReadingStateStore $states, private IURLGenerator $urls, private IL10N $l10n) {}

    public function page(string $uid, string $query, string $book, string $kind, int $after): array {
        if ($after < 0 || mb_strlen($query) > 240 || mb_strlen($book) > 240
            || !in_array($kind, ['', 'bookmark', 'highlight', 'note'], true)) throw new \InvalidArgumentException();

        $result = $this->db->executeQuery('SELECT DISTINCT item_id FROM *PREFIX*library_read_state '
            . "WHERE user_id=? AND item_id>? AND (adapter=? OR adapter LIKE 'pdf-marks-%') "
            . 'ORDER BY item_id LIMIT '.(self::BOOKS_PER_PAGE + 1), [$uid, $after, ReaderAnnotations::ADAPTER]);
        $ids = $result->fetchFirstColumn();
        $result->closeCursor();
        $more = count($ids) > self::BOOKS_PER_PAGE;
        $rows = [];
        foreach (array_slice($ids, 0, self::BOOKS_PER_PAGE) as $item) {
            $after = (int)$item;
            $state = $this->states->read($uid, $after, ReaderAnnotations::ADAPTER);
            $event = $state['events'][0] ?? [];
            if (!$state['stored']) {
                // Older PDF readers kept the grant and marks under a revision-specific adapter.
                $legacy = $this->db->executeQuery("SELECT payload FROM *PREFIX*library_read_state WHERE user_id=? "
                    . "AND item_id=? AND adapter LIKE 'pdf-marks-%' ORDER BY updated_at DESC LIMIT 1", [$uid,$after]);
                $payload = $legacy->fetchOne();
                $legacy->closeCursor();
                if ($payload === false) continue;
                $event = json_decode($payload, true, 16, JSON_THROW_ON_ERROR)[0] ?? [];
            }
            $grant = (int)($event['locator']['grant'] ?? 0);
            $lease = $this->access->lease($uid, $grant, $after);
            if (!$lease) continue;
            try {
                $titleResult = $this->db->executeQuery('SELECT title FROM *PREFIX*library_items WHERE id=?', [$after]);
                $title = $titleResult->fetchOne();
                $titleResult->closeCursor();
                if (!is_string($title) || ($book !== '' && mb_stripos($title, $book) === false)) continue;
                $revision = FixedPageSource::revision($lease->file);
                $epub = strtolower(pathinfo($lease->file->getName(), PATHINFO_EXTENSION)) === 'epub';
                $entries = $state['stored'] ? ($event['locator']['entries'] ?? [])
                    : ReaderAnnotations::read($this->states, $uid, $after, $revision, FixedPageSource::isPdf($lease->file))['entries'];
                foreach ($entries as $entry) {
                    if ($kind !== '' && $entry['kind'] !== $kind) continue;
                    if ($query !== '' && mb_stripos($entry['quote'], $query) === false && mb_stripos($entry['note'], $query) === false) continue;
                    $external = $entry['external'] ?? null;
                    $passage = ($epub ? $this->l10n->t('Section') : $this->l10n->t('Page')).' '.($entry['section'] + 1);
                    if ($external) $passage = 'RustReader · '.($external['location'] ?: ($external['label'] ?: json_encode($external['anchor'], JSON_UNESCAPED_UNICODE)));
                    $url = null;
                    if (!$external && $entry['revision'] === $revision) {
                        $route = $epub ? 'library.reader.show' : 'library.fixed_reader.show';
                        $args = ['itemId'=>$after, 'grant'=>$grant];
                        if ($epub) $args['chapter'] = $entry['section'];
                        $url = $this->urls->linkToRouteAbsolute($route, $args).'#annotation-'.$entry['id'];
                    }
                    $rows[] = array_intersect_key($entry, array_flip(['id','kind','quote','note','revision']))
                        + ['item'=>$after, 'title'=>$title, 'passage'=>$passage, 'external'=>(bool)$external, 'url'=>$url];
                }
            } finally { $lease->close(); }
        }
        return ['rows'=>$rows, 'next'=>$more ? $after : null];
    }
}
