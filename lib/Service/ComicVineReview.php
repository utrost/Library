<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\MetadataConflictException;
use OCP\ICache;

/** A short-lived comparison can attribute only the selected values from that issue. */
final class ComicVineReview {
    private const LIFETIME = 900;

    public function __construct(private ComicVineReference $reference, private ICache $cache) {}

    public function prepare(string $uid, array $item, int $run, int $issue): array {
        [$record, $volume] = $this->reference->issueDetails($uid, $run, $issue);
        $series = self::text($volume['name'] ?? null, 255);
        $number = self::text($record['issue_number'] ?? null, 64);
        $title = self::text($record['name'] ?? null, 512);
        if ($title === '' && $series !== '' && $number !== '') $title = $series . ' #' . $number;
        $coverDate = self::date($record['cover_date'] ?? null);
        $storeDate = self::date($record['store_date'] ?? null);
        $credits = self::credits($record['person_credits'] ?? null);
        $description = self::text($record['description'] ?? null, 10000, true);
        if ($description === '') $description = self::text($record['deck'] ?? null, 10000, true);
        $fields = array_filter([
            'title' => $title,
            'series' => $series,
            'printedIssue' => $number,
            'publisher' => self::text($volume['publisher']['name'] ?? null, 512),
            'coverDateLabel' => $coverDate,
            'publicationDate' => $storeDate,
            'description' => $description,
            'authors' => array_column($credits, 'name'),
        ], static fn($value) => $value !== '' && $value !== []);
        $url = $record['site_detail_url'];
        $token = bin2hex(random_bytes(16));
        $review = ['revision' => $item['metadataRevision'], 'url' => $url, 'fields' => $fields, 'expires' => time() + self::LIFETIME];
        $this->cache->set($this->cacheKey($uid, (int)$item['id'], $token), json_encode($review, JSON_THROW_ON_ERROR), self::LIFETIME);
        return ['url' => $url, 'fields' => $fields, 'credits' => $credits, 'reviewToken' => $token];
    }

    /** Exact values keep provider attribution. Edits to staged scalar values save as manual changes. */
    public function accept(string $uid, int $id, string $revision, array $approval, array $draft, array $links): array {
        $token = $approval['comicVineToken'] ?? null;
        $fields = $approval['fields'] ?? null;
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token) || !is_array($fields) || !array_is_list($fields)
            || count($fields) > 8 || array_filter($fields, static fn($field) => !is_string($field))) throw new \InvalidArgumentException('lookup_approval');
        $review = json_decode((string)$this->cache->get($this->cacheKey($uid, $id, $token)), true);
        if (!is_array($review) || $review['expires'] <= time()) throw new \DomainException('lookup_changed');
        if (!hash_equals($review['revision'], $revision)) throw new MetadataConflictException('metadata_changed');
        $approved = array_intersect_key($review['fields'], array_fill_keys($fields, true));
        if (count($approved) !== count($fields)) throw new \InvalidArgumentException('lookup_approval');
        $authors = $links['authors'] ?? [];
        if (!is_array($authors)) throw new \InvalidArgumentException('editor_links');
        ReviewedAuthorCredits::validate($authors, $approved['authors'] ?? []);
        foreach ($authors as $author) {
            if (is_string($author) && !in_array($author, $approved['authors'] ?? [], true)) throw new \InvalidArgumentException('lookup_approval');
        }
        if (is_string($links['series'] ?? null) && $links['series'] !== ($approved['series'] ?? null)) throw new \InvalidArgumentException('lookup_approval');
        $sources = [];
        foreach ($draft as $field => $value) {
            $candidate = $approved[$field === 'publication' ? 'series' : $field] ?? null;
            if (is_string($value) && trim($value) !== '' && trim($value) === $candidate) $sources[$field] = 'provider:comicvine';
        }
        return [$sources, ['provider' => 'Comic Vine', 'comicVineUrl' => $review['url']]];
    }

    private function cacheKey(string $uid, int $item, string $token): string {
        return 'library-cv-review-' . hash('sha256', json_encode([$uid, $item, $token], JSON_THROW_ON_ERROR));
    }

    private static function credits(mixed $value): array {
        if (!is_array($value)) return [];
        $credits = [];
        foreach (array_slice($value, 0, 64) as $entry) {
            if (!is_array($entry)) continue;
            $name = self::text($entry['name'] ?? null, 255);
            if ($name === '') continue;
            $role = self::text($entry['role'] ?? null, 150);
            if (isset($credits[$name])) {
                if ($role !== '' && !in_array($role, $credits[$name]['roles'], true)) $credits[$name]['roles'][] = $role;
                continue;
            }
            // Match the catalogue's limits before offering a selectable list.
            if (count($credits) >= 32 || mb_strlen(implode('; ', [...array_column($credits, 'name'), $name])) > 1024) continue;
            $credits[$name] = ['name' => $name, 'roles' => $role === '' ? [] : [$role]];
        }
        return array_values($credits);
    }

    private static function text(mixed $value, int $limit, bool $paragraphs = false): string {
        if (!is_string($value) && !is_int($value)) return '';
        $text = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        $text = preg_replace('~<\s*(script|style)\b[^>]*>.*?</\s*\1\s*>~isu', '', $text) ?? '';
        if ($paragraphs) {
            $text = preg_replace('~<\s*br\b[^>]*>|</\s*(?:p|div|li|blockquote|h[1-6])\s*>~iu', "\n", $text) ?? '';
        }
        $text = strip_tags($text);
        $text = $paragraphs ? (preg_replace('/[^\S\n]+|[\x00-\x09\x0b-\x1f\x7f]+/u', ' ', $text) ?? '')
            : (preg_replace('/[\p{Cc}\s]+/u', ' ', $text) ?? '');
        return trim(mb_substr(trim($text), 0, $limit));
    }

    private static function date(mixed $value): string {
        if (!is_string($value) || !preg_match('/\A(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?\z/', $value, $parts)) return '';
        return checkdate((int)($parts[2] ?? 1), (int)($parts[3] ?? 1), (int)$parts[1]) ? $value : '';
    }
}
