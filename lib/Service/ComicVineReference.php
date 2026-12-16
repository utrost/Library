<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\MetadataProviderRetryException;
use OCA\Library\Metadata\FilenameMetadataExtractor;
use OCP\Http\Client\IClientService;
use OCP\Diagnostics\IEventLogger;
use OCP\ICache;

final class ComicVineReference {
    private const MAX_BYTES = 131072;
    private const LIMIT = 10;

    public const COVER_ORIGINS = [
        'https://comicvine.gamespot.com',
        'https://static.comicvine.com',
        'https://comicvine1.cbsistatic.com',
    ];

    public function __construct(private PersonalProviderKeys $keys,
        private ICache $cache, private ComicVineQuota $quota, private IClientService $clients, private IEventLogger $events) {}

    public function enabled(): bool {
        return $this->keys->enabled('comic-vine');
    }

    public static function eligible(array $item): bool {
        return ($item['publicationType'] ?? '') === 'comic'
            || in_array(strtolower($item['extension'] ?? ''), ['cbr', 'cbz', 'cb7'], true);
    }

    /** @return array{series: string, number: string} */
    public static function lookupDefaults(array $item): array {
        $knownSeries = [$item['canonicalSeries'][0]['name'] ?? '', $item['series'] ?? '', $item['publication'] ?? ''];
        $knownNumbers = [$item['printedIssue'] ?? '', $item['canonicalSeries'][0]['part'] ?? '', $item['seriesNumber'] ?? ''];
        $firstValue = static function (array $values): string {
            foreach ($values as $value) {
                if (trim((string)$value) !== '') return trim((string)$value);
            }
            return '';
        };
        $series = $firstValue($knownSeries);
        $number = $firstValue($knownNumbers);
        if ($series === '' || $number === '') {
            $extractor = new FilenameMetadataExtractor();
            $filename = pathinfo((string)($item['cachedPath'] ?? ''), PATHINFO_FILENAME);
            $clues = $extractor->comicLookupClues($filename) ?? $extractor->comicLookupClues((string)($item['title'] ?? ''));
            $series = $firstValue([$series, $clues['series'] ?? '']);
            $subtitle = trim((string)($item['subtitle'] ?? ''));
            $subtitleNumber = preg_match('/^#\s*(\S+)$/uD', $subtitle, $matches) ? $matches[1] : '';
            $number = $firstValue([$number, $subtitleNumber, $clues['number'] ?? '']);
        }
        return ['series' => mb_substr($series, 0, 200), 'number' => mb_substr($number, 0, 64)];
    }

    public function configured(string $uid): bool {
        return $this->keys->get('comic-vine', $uid) !== null;
    }

    public function changeKey(string $uid, #[\SensitiveParameter] string $key, bool $remove): void {
        $this->keys->change('comic-vine', $uid, $key, $remove);
    }

    public function lookup(string $uid, string $series, int $run, string $number, int $offset): array {
        $key = $this->apiKey($uid);
        $issues = $run > 0;
        $term = trim($issues ? $number : $series);
        if ($run < 0 || $offset < 0 || $offset > 1000000 || $term === '' || !mb_check_encoding($term, 'UTF-8')
            || mb_strlen($term) > ($issues ? 64 : 200) || preg_match('/\p{Cc}/u', $term)) throw new \InvalidArgumentException('invalid');

        $seriesWords = $issues ? [] : self::seriesWords($term);
        if (!$issues && $seriesWords === []) throw new \InvalidArgumentException('invalid');

        $resource = $issues ? 'issues' : 'search';
        $issueNumber = $issues ? self::normalizeIssueNumber($term) : '';
        $query = $issues
            ? ['filter' => 'volume:' . $run . (preg_match('/[,:|]/', $term) ? '' : ',issue_number:' . $issueNumber), 'field_list' => 'id,name,volume,issue_number,cover_date,store_date,site_detail_url,image']
            : ['query' => $term, 'resources' => 'volume', 'field_list' => 'id,name,start_year,publisher,count_of_issues,site_detail_url,image'];
        $query += ['format' => 'json', 'limit' => self::LIMIT];
        // Comic Vine's search page is one-based. Issue listings use a row offset.
        $query += $issues ? ['offset' => $offset] : ['page' => intdiv($offset, self::LIMIT) + 1];
        $cacheKey = 'library-cv2-' . hash_hmac('sha256', json_encode([$uid, $resource, $query], JSON_THROW_ON_ERROR), $key);
        $cached = json_decode((string)$this->cache->get($cacheKey), true);
        if (is_array($cached) && $cached['expires'] > time()) return $cached['page'];

        $data = $this->request($resource, $query, $key, $resource);
        $rows = [];
        $exactSeries = [];
        foreach (array_slice($data['results'], 0, self::LIMIT) as $entry) {
            if (!is_array($entry)) continue;
            $id = (int)($entry['id'] ?? 0);
            $url = $entry['site_detail_url'] ?? '';
            $prefix = $issues ? '4000' : '4050';
            if ($id < 1 || !self::sourceUrl($url, $prefix, $id)) continue;
            $row = ['id' => $id, 'url' => $url, 'name' => self::field($entry, 'name')];
            $exactTitle = false;
            if ($issues) {
                $printedNumber = self::field($entry, 'issue_number');
                if ((int)($entry['volume']['id'] ?? 0) !== $run || self::normalizeIssueNumber($printedNumber) !== $issueNumber) continue;
                $row += ['number' => $printedNumber, 'coverDate' => self::field($entry, 'cover_date'), 'storeDate' => self::field($entry, 'store_date')];
            } else {
                $nameWords = self::seriesWords($row['name']);
                if (array_diff($seriesWords, $nameWords)) continue;
                $exactTitle = $nameWords === $seriesWords;
                $row += ['year' => self::field($entry, 'start_year'), 'publisher' => self::field((array)($entry['publisher'] ?? []), 'name'),
                    'issueCount' => max(0, (int)self::field($entry, 'count_of_issues'))];
            }
            $row['coverUrl'] = self::coverLink($entry['image'] ?? null);
            if ($exactTitle) $exactSeries[] = $row;
            else $rows[] = $row;
        }
        $count = count($data['results']);
        $next = $issues ? $offset + $count : $query['page'] * self::LIMIT;
        $page = ['rows' => [...$exactSeries, ...$rows], 'next' => $count && $next <= 1000000 && $next < (int)$data['number_of_total_results'] ? $next : null];
        $this->cache->set($cacheKey, json_encode(['expires' => time() + 900, 'page' => $page], JSON_THROW_ON_ERROR), 900);
        return $page;
    }

    /** Exact issue data must belong to the run the reader selected. */
    public function issueDetails(string $uid, int $run, int $issue): array {
        if ($run < 1 || $issue < 1) throw new \InvalidArgumentException('invalid');
        $key = $this->apiKey($uid);
        $entry = $this->detail($uid, $key, 'issue', '4000', $issue,
            'id,name,volume,issue_number,site_detail_url,description,deck,person_credits,cover_date,store_date');
        if ((int)($entry['volume']['id'] ?? 0) !== $run) throw new \InvalidArgumentException('invalid');
        $volume = $this->detail($uid, $key, 'volume', '4050', $run, 'id,name,publisher,site_detail_url');
        return [$entry, $volume];
    }

    private function detail(string $uid, #[\SensitiveParameter] string $key, string $resource, string $prefix, int $id, string $fields): array {
        $path = $resource . '/' . $prefix . '-' . $id;
        $cacheKey = 'library-cv-detail-' . hash_hmac('sha256', json_encode([$uid, $path, $fields], JSON_THROW_ON_ERROR), $key);
        $cached = json_decode((string)$this->cache->get($cacheKey), true);
        if (is_array($cached) && $cached['expires'] > time()) return $cached['record'];
        $data = $this->request($resource, ['format' => 'json', 'field_list' => $fields], $key, $resource, $path);
        $record = $data['results'];
        if ((int)($record['id'] ?? 0) !== $id || !self::sourceUrl($record['site_detail_url'] ?? null, $prefix, $id)) {
            throw new \RuntimeException('unavailable');
        }
        $this->cache->set($cacheKey, json_encode(['expires' => time() + 900, 'record' => $record], JSON_THROW_ON_ERROR), 900);
        return $record;
    }

    private static function sourceUrl(mixed $url, string $prefix, int $id): bool {
        return is_string($url) && strlen($url) <= 1024
            && preg_match('~\Ahttps://comicvine\.gamespot\.com/[a-zA-Z0-9_%-]+/' . $prefix . '-' . $id . '/?\z~', $url) === 1;
    }

    public function testConnection(string $uid): void {
        $this->request('search', ['query'=>'Fantastic Four','resources'=>'volume','field_list'=>'id','format'=>'json','limit'=>1], $this->apiKey($uid), 'test');
    }

    private function apiKey(string $uid): string {
        if (!$this->enabled() || $uid === '') throw new \DomainException('disabled');
        $key = $this->keys->get('comic-vine', $uid);
        if (!is_string($key) || $key === '') throw new \DomainException('missing_key');
        return $key;
    }

    private function request(string $resource, array $query, #[\SensitiveParameter] string $key, string $operation, ?string $path = null): array {
        // Nextcloud's HTTP timing profiler records the full query string when active.
        $this->events->start('library:comicvine', 'Comic Vine lookup');
        $this->events->end('library:comicvine');
        foreach ($this->events->getEvents() as $event) {
            if ($event->getId() === 'library:comicvine') throw new \RuntimeException('unavailable');
        }
        $bucket = 'cv' . substr(hash_hmac('sha256', $resource, $key), 0, 20);
        return $this->quota->request($bucket, $operation, function () use ($resource, $query, $key, $bucket, $path): array {
            try {
                return $this->fetch($path ?? $resource, $query + ['api_key' => $key]);
            } catch (MetadataProviderRetryException $retry) {
                $this->quota->backoff($bucket, $retry->retryAfter);
                throw $retry;
            }
        });
    }

    /** @return list<string> */
    private static function seriesWords(string $value): array {
        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KD);
        $folded = mb_convert_case($normalized === false ? $value : $normalized, MB_CASE_FOLD, 'UTF-8');
        $withoutMarks = preg_replace('/\p{Mn}+/u', '', $folded) ?? $folded;
        return preg_split('/[^\p{L}\p{N}]+/u', $withoutMarks, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function normalizeIssueNumber(string $value): string {
        return preg_match('/\A[0-9]+\z/', $value) ? (ltrim($value, '0') ?: '0') : $value;
    }

    private static function coverLink(mixed $image): ?string {
        if (!is_array($image)) return null;
        foreach (['small_url', 'thumb_url'] as $field) {
            $url = $image[$field] ?? null;
            if (is_string($url) && strlen($url) <= 1024
                && preg_match('~\A(https://[a-z0-9.]+)/a/uploads/(?:[A-Za-z0-9_%-]+/)+[A-Za-z0-9_.%-]+\.(?:jpe?g|png|webp)\z~i', $url, $parts)
                && in_array(strtolower($parts[1]), self::COVER_ORIGINS, true)
                && !str_contains(rawurldecode($url), '..')) {
                return $url;
            }
        }
        return null;
    }

    private static function field(array $record, string $name): string {
        $value = $record[$name] ?? null;
        return is_string($value) || is_int($value) ? mb_substr((string)$value, 0, 500) : '';
    }

    private function fetch(string $resource, #[\SensitiveParameter] array $query): array {
        $body = null;
        try {
            $response = $this->clients->newClient()->get('https://comicvine.gamespot.com/api/' . $resource . '/', [
                'query' => $query, 'allow_redirects' => false, 'http_errors' => false, 'stream' => true,
                'progress' => static function ($total, $received): void {
                    if ($total > self::MAX_BYTES || $received > self::MAX_BYTES) throw new \LengthException();
                },
                'timeout' => 6, 'read_timeout' => 6,
                'headers' => ['Accept' => 'application/json', 'User-Agent' => 'Nextcloud-Library (+https://github.com/utrost/Library)'],
            ]);
            $body = $response->getBody();
            $status = $response->getStatusCode();
            if (in_array($status, [420, 429], true) || ($status === 503 && $response->getHeader('Retry-After'))) {
                throw MetadataProviderRetryException::fromHeader($response->getHeader('Retry-After'));
            }
            if ($status === 401) throw new \DomainException('invalid_key');
            $bytes = is_resource($body) ? stream_get_contents($body, self::MAX_BYTES + 1) : $body;
            if (!is_string($bytes) || strlen($bytes) > self::MAX_BYTES) throw new \RuntimeException();
            $data = json_decode($bytes, true, 24);
            $code = (int)($data['status_code'] ?? 0);
            if ($code === 100) throw new \DomainException('invalid_key');
            if ($code === 107) throw MetadataProviderRetryException::fromHeader($response->getHeader('Retry-After') ?: '3600');
            if ($status !== 200 || $code !== 1 || !is_array($data['results'] ?? null)
                || (str_contains($resource, '/') ? array_is_list($data['results'])
                    : !array_is_list($data['results']) || count($data['results']) > self::LIMIT || !isset($data['number_of_total_results']))) {
                throw new \RuntimeException();
            }
            return $data;
        } catch (MetadataProviderRetryException $e) {
            throw $e;
        } catch (\DomainException $e) {
            if ($e->getMessage() === 'invalid_key') throw new \DomainException('invalid_key');
            throw new \RuntimeException('unavailable');
        } catch (\Throwable) {
            throw new \RuntimeException('unavailable');
        } finally {
            if (is_resource($body)) fclose($body);
        }
    }
}
