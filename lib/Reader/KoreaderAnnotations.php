<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCA\Library\Service\EpubBook;
use OCP\Files\File;

/** Exchange a complete view of a paired EPUB and apply versioned per-annotation changes. */
final class KoreaderAnnotations {
    private const ADAPTER = 'koreader-marks-v1';

    public function __construct(private KoreaderSync $pairing, private ReadingStateStore $states,
        private ReaderSource $source, private PassageExchange $editions) {}

    public function exchange(array $device, string $digest, string $sha256, string $binding, int $sequence, array $changes): array {
        if (!self::token($sha256, 64) || ($binding !== '' && !self::token($binding, 32))
            || !array_is_list($changes) || count($changes) > 24 || strlen(json_encode($changes, JSON_THROW_ON_ERROR)) > 160000
            || ($changes && ($sequence < 1 || $sequence > 2147483647 || $binding === ''))
            || (!$changes && $sequence !== 0)) throw new \InvalidArgumentException();
        $changes = array_map(function (mixed $change): array {
            if (!is_array($change)) throw new \InvalidArgumentException();
            return $this->change($change);
        }, $changes);
        if (count(array_unique(array_column($changes, 'id'))) !== count($changes)) throw new \InvalidArgumentException();
        return $this->pairing->withDocument($device, $digest, function (array $bound, File $file) use ($device, $sha256, $binding, $sequence, $changes) {
            if (strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) !== 'epub') throw new \OutOfBoundsException();
            if (($binding !== '' && !hash_equals($bound['binding_id'], $binding))
                || !hash_equals($this->editions->editionHash($file, $device['user_id'], $bound['revision']), $sha256)) throw new \DomainException();

            // Even a pure deletion returns the other current annotations. An unreadable EPUB
            // aborts the transaction so the device never interprets a partial snapshot as deletion.
            return $this->source->withBook($file, function (EpubBook $book) use ($bound, $device, $sequence, $changes) {
                $book->load();
                return $this->apply($bound, $device, new KoreaderAnnotationAnchors($book), $sequence, $changes);
            });
        });
    }

    private function apply(array $bound, array $device, KoreaderAnnotationAnchors $anchors, int $sequence, array $changes): array {
        $uid = $device['user_id'];
        $deviceKey = substr(hash('sha256', $device['login']), 0, 32);
        $item = (int)$bound['item_id'];
        $file = (int)$bound['file_id'];
        $revision = $bound['revision'];
        $binding = $bound['binding_id'];
        $grant = (int)$bound['grant_id'];
        $state = ReaderAnnotations::read($this->states, $uid, $item, $revision, false);
        $entries = array_column($state['entries'], null, 'id');
        $ledger = $this->states->read($uid, $item, self::ADAPTER);
        $prior = $ledger['events'][0]['locator'] ?? [];
        $samePair = ($prior['binding'] ?? '') === $binding;
        $sync = $samePair ? $prior : ['binding'=>$binding,'ids'=>$prior['ids'] ?? [],'devices'=>[]];
        // An opaque identity for re-pairing this account's collection without treating
        // a different account's default empty collection as permission to upload.
        $sync['collection'] ??= $prior['collection'] ?? bin2hex(random_bytes(16));

        // Remember each published identity even when a later Library edit removes it.
        // Never evict identities while this pairing is active.
        foreach ($entries as $id => $entry) {
            if ($this->eligible($entry, $revision)) $sync['ids'][$id] = true;
        }

        $results = [];
        if ($changes) {
            $last = $sync['devices'][$deviceKey] ?? ['sequence'=>0];
            $hash = hash('sha256', json_encode($changes, JSON_THROW_ON_ERROR));
            if ($sequence === $last['sequence']) {
                if ($last['hash'] !== $hash) throw new \DomainException();
                $results = $last['results'];
            } elseif ($sequence > $last['sequence']) {
                if ($sequence !== $last['sequence'] + 1) throw new \DomainException();
                foreach ($changes as $change) {
                    $results[] = $this->applyChange($entries, $sync['ids'], $revision, $anchors, $deviceKey, $sequence, $change);
                }
                $sync['devices'][$deviceKey] = ['sequence'=>$sequence,'hash'=>$hash,'results'=>$results];
            }
        }

        $visible = $held = [];
        foreach ($entries as $id => $entry) {
            if (!$this->eligible($entry, $revision)) continue;
            $anchor = $anchors->export($entry);
            if ($anchor === null) {
                $held[] = $id;
                continue;
            }
            $visible[] = ['id'=>$id,'version'=>$this->version($entry),'kind'=>$entry['kind'],'note'=>$entry['note'],'anchor'=>$anchor];
        }
        if ($state['entries'] !== array_values($entries)) {
            $locator = ['entries'=>ReaderAnnotations::validate(array_values($entries))];
            if ($grant) $locator['grant'] = $grant;
            if ($this->states->record($uid, $item, ReaderAnnotations::ADAPTER, $state['version'], $file, $revision,
                $locator, $deviceKey, bin2hex(random_bytes(16)), null, 0) === null) throw new \DomainException();
        }
        if ($sync !== $prior) {
            if (strlen(json_encode($sync, JSON_THROW_ON_ERROR)) > 58000) throw new \LengthException();
            if ($this->states->record($uid, $item, self::ADAPTER, $ledger['version'], $file, $revision,
                $sync, $deviceKey, bin2hex(random_bytes(16)), null, 0) === null) throw new \DomainException();
        }
        return ['version'=>1,'binding'=>$binding,'collection'=>$sync['collection'],'sequence'=>$sync['devices'][$deviceKey]['sequence'] ?? 0,
            'entries'=>$visible,'held'=>$held,'results'=>$results];
    }

    private function eligible(array $entry, string $revision): bool {
        return $entry['revision'] === $revision && $entry['kind'] !== 'bookmark'
            && !isset($entry['external']) && !isset($entry['rects']);
    }

    private function applyChange(array &$entries, array &$known, string $revision, KoreaderAnnotationAnchors $anchors,
        string $device, int $sequence, array $change): array {
        $id = $change['id'];
        $base = $change['base'];
        $current = $entries[$id] ?? null;
        $matches = $current !== null && $this->eligible($current, $revision) && $this->version($current) === $base;
        $result = ['id'=>$id,'status'=>'applied'];
        if ($change['delete']) {
            if ($matches) unset($entries[$id]);
            elseif ($current !== null) $result['status'] = 'kept';
            return $result;
        }
        if ($current !== null && !$this->eligible($current, $revision)) return ['id'=>$id,'status'=>'unmatched'];
        $anchor = $change['anchor'];
        $sameAnchor = $current && $anchors->export($current) === $anchor;
        $point = $sameAnchor ? array_intersect_key($current, array_flip(['section','start','end','quote'])) : $anchors->import($anchor);
        if ($point === null) return ['id'=>$id,'status'=>'unmatched'];

        $entry = ['id'=>$id,'revision'=>$revision,'kind'=>$change['kind'],'note'=>$change['note']] + $point;
        if ($current && $this->version($current) === $this->version($entry)) return $result;
        if (!$matches && ($current !== null || isset($known[$id]) || $base !== '')) {
            // Give the offline version its own address. The original, including a deletion,
            // retains its identity and the device can open or edit either surviving version.
            $copyId = substr(hash('sha256', $device . ':' . $sequence . ':' . $id), 0, 32);
            if (isset($known[$copyId]) || isset($entries[$copyId])) throw new \DomainException();
            $entry['id'] = $copyId;
            $result += ['copy'=>$copyId];
            $result['status'] = 'conflict';
        }
        $entries[$entry['id']] = $entry;
        $known[$entry['id']] = true;
        return $result;
    }

    private function version(array $entry): string {
        return hash('sha256', json_encode([$entry['section'],$entry['start'],$entry['end'],$entry['kind'],$entry['quote'],$entry['note']], JSON_THROW_ON_ERROR));
    }

    private static function token(mixed $value, int $length): bool {
        return is_string($value) && strlen($value) === $length && ctype_xdigit($value) && strtolower($value) === $value;
    }

    private function change(array $change): array {
        if (!self::token($change['id'] ?? null, 32) || (($change['base'] ?? null) !== '' && !self::token($change['base'] ?? null, 64))
            || !is_bool($change['delete'] ?? null)) throw new \InvalidArgumentException();
        if ($change['delete'] && $change['base'] === '') throw new \InvalidArgumentException();
        $clean = ['id'=>$change['id'],'base'=>$change['base'],'delete'=>$change['delete']];
        if ($change['delete']) return $clean;
        $anchor = $change['anchor'] ?? null;
        if (!is_array($anchor) || !self::token($anchor['resource'] ?? null, 64)
            || !is_string($anchor['quote'] ?? null) || trim($anchor['quote']) === '' || mb_strlen($anchor['quote']) > 4000
            || !is_int($anchor['occurrence'] ?? null) || !is_int($anchor['total'] ?? null)
            || $anchor['occurrence'] < 0 || $anchor['occurrence'] >= $anchor['total'] || $anchor['total'] > KoreaderAnnotationAnchors::MAX_MATCHES
            || !in_array($change['kind'] ?? '', ['highlight','note'], true) || !is_string($change['note'] ?? null)
            || mb_strlen($change['note']) > 2000) throw new \InvalidArgumentException();
        return $clean + ['kind'=>$change['kind'],'note'=>$change['note'],'anchor'=>[
            'resource'=>$anchor['resource'],'quote'=>$anchor['quote'],'occurrence'=>$anchor['occurrence'],'total'=>$anchor['total']]];
    }
}
