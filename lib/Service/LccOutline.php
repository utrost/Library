<?php
declare(strict_types=1);
namespace OCA\Library\Service;

/** Immutable, attributed reference data. Only explicitly qualified recorded values enter the outline. */
final class LccOutline {
    // Newest first. Keep prior editions here so existing links and rollback keep working.
    private const EDITIONS = [
        '2026-12-25' => '142d436bf6a28452fabdb1393c55c0a51123e4418c7c766a361f7c7c9799c44b',
    ];
    public const COVERAGE = ['exact', 'broader', 'unmatched'];
    private array $ranges = [];
    public readonly array $nodes;
    public readonly string $facet;

    private function __construct(public readonly string $edition, public readonly string $source, array $rows, string $digest) {
        $nodes = [];
        foreach ($rows as $node) {
            $code = $node['notation'] ?? '';
            $parent = $node['parent'] ?? null;
            if (!is_string($code) || isset($nodes[$code]) || !is_string($parent) || ($parent !== '' && !isset($nodes[$parent]))
                || !is_string($node['caption'] ?? null) || trim($node['caption']) === '' || !is_int($node['page'] ?? null) || $node['page'] < 1) {
                throw new \UnexpectedValueException('Invalid LCC outline node');
            }
            if (preg_match('/^[A-Z]$/D', $code)) {
                $valid = $parent === '';
            } elseif (preg_match('/^[A-Z]{2,3}$/D', $code)) {
                $valid = $parent === $code[0];
            } elseif (preg_match('/^([A-Z]{1,3})([1-9]\d{0,3}(?:\.\d{1,8})?)-([1-9]\d{0,3}(?:\.\d{1,8})?)$/D', $code, $m)) {
                [$prefix,$low,$high] = [$m[1],(float)$m[2],(float)$m[3]];
                $outer = $this->ranges[$parent] ?? null;
                $valid = $low <= $high && ($parent === $prefix || ($outer && $outer[0] === $prefix && $low >= $outer[1] && $high <= $outer[2]));
                foreach ($this->ranges as $sibling => [$letters,$start,$end]) {
                    if ($nodes[$sibling]['parent'] === $parent && $letters === $prefix && $start <= $high && $low <= $end) $valid = false;
                }
                $this->ranges[$code] = [$prefix,$low,$high];
            } else {
                $valid = false;
            }
            if (!$valid) throw new \UnexpectedValueException('Invalid or ambiguous LCC outline relationship');
            $nodes[$code] = $node;
        }
        if (!$nodes) throw new \UnexpectedValueException('Empty LCC edition');
        $this->nodes = $nodes;
        $this->facet = 'lcc_' . substr($digest, 0, 24);
    }

    public static function read(string $edition, string $json, string $digest): self {
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!hash_equals($digest, hash('sha256', $json)) || ($data['scheme'] ?? '') !== 'LCC' || ($data['edition'] ?? '') !== $edition
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $edition) || ($data['language'] ?? '') !== 'en'
            || ($data['source'] ?? '') !== 'https://www.loc.gov/aba/cataloging/classification/lcco/lcco_q.pdf'
            || !preg_match('/^[a-f0-9]{64}$/D', $data['sourceSha256'] ?? '') || !is_array($data['nodes'] ?? null)) {
            throw new \UnexpectedValueException('Invalid LCC source or edition');
        }
        return new self($edition, $data['source'], $data['nodes'], $digest);
    }

    /** Reject a damaged/new invalid file independently of other installed editions. */
    public static function installed(): array {
        static $installed;
        if ($installed !== null) return $installed;
        $installed = [];
        foreach (self::EDITIONS as $edition => $digest) {
            $path = __DIR__ . '/../Classification/lcc-q-' . $edition . '.json';
            $json = is_readable($path) ? file_get_contents($path) : false;
            if ($json === false) continue;
            try { $installed[$edition] = self::read($edition, $json, $digest); }
            catch (\UnexpectedValueException|\JsonException) { continue; }
        }
        return $installed;
    }

    public function has(string $key): bool {
        return isset($this->nodes[$key]) || in_array($key, self::COVERAGE, true);
    }

    /** One facet per distinct branch or coverage category, even for multiple recorded codes. */
    public function memberships(array $values): array {
        $found = [];
        foreach ($values as $value) {
            $raw = trim((string)$value);
            if ($raw === '') continue;
            $notation = explode(' — ', $raw, 2)[0];
            if (!preg_match('/^LCC\s*:\s*([A-Z]{1,3})\s*(\d{1,4}(?:\.\d{1,8})?(?:[-–]\d{1,4}(?:\.\d{1,8})?)?)?$/iuD', $notation, $m)) {
                $found['unmatched'] = true;
                continue;
            }
            $prefix = strtoupper($m[1]);
            $number = str_replace('–', '-', $m[2] ?? '');
            $code = $prefix . $number;
            if (isset($this->nodes[$code])) {
                $found['exact'] = true;
            } elseif (!isset($this->nodes[$prefix[0]]) || str_contains($number, '-')) {
                $found['unmatched'] = true;
                continue;
            } else {
                $code = isset($this->nodes[$prefix]) ? $prefix : $prefix[0];
                if ($number !== '') {
                    foreach ($this->ranges as $range => [$letters,$low,$high]) {
                        if ($prefix === $letters && (float)$number >= $low && (float)$number <= $high) $code = $range;
                    }
                }
                $found['broader'] = true;
            }
            while ($code !== '') {
                $found[$code] = true;
                $code = $this->nodes[$code]['parent'];
            }
        }
        return array_keys($found);
    }

    public static function facets(array $recorded): array {
        $facets = [];
        if ($recorded) foreach (self::installed() as $outline) $facets[$outline->facet] = $outline->memberships($recorded);
        return $facets;
    }
}
