<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Presentation\PublicationDate;
use OCA\Library\Metadata\OpfEpubMetadataExtractor;

/** Catalogue and source have independent baselines, including when a reader keeps a local correction. */
final class ShelfFieldMerge {
    public const FIELDS = ['title', 'publisher', 'publicationDate', 'language', 'description', 'subjects', 'authors','identifiers','classifications','subtitle','series','seriesNumber','genres'];

    public static function catalogue(array $item): array {
        $series=$item['canonicalSeries'][0] ?? null;
        if ($series) {
            $item['series']=$series['name'];
            $item['seriesNumber']=$series['part'];
        }
        $item['genres']=array_column($item['canonicalGenres'] ?? [],'name');
        return $item;
    }

    /** Normalized before/after pairs for actual changes to reconciled metadata. */
    public static function changes(array $before,array $after): array {
        $before=self::catalogue($before);
        $after=self::catalogue($after);
        $changes=[];
        foreach (self::FIELDS as $field) {
            $old=self::values($field,$before[$field] ?? null);
            $new=self::values($field,$after[$field] ?? null);
            if (!self::sameValues($field,$old,$new)) $changes[$field]=[$old,$new];
        }
        return $changes;
    }

    public static function values(string $field, mixed $raw): array {
        $values = is_array($raw) ? $raw : [$raw];
        $result = [];
        foreach ($values as $v) {
            if ($field === 'identifiers' && is_array($v)) {
                $scheme = strtolower((string)($v['scheme'] ?? ''));
                $id = $v['normalizedValue'] ?? $v['displayValue'] ?? $v['value'] ?? '';
                if ($id === '' || !in_array($scheme, ['isbn','issn','asin','ggkey'], true)) continue;
                $v = strtoupper($scheme).':'.$id;
            }
            if (!is_string($v) || trim($v) === '') continue;
            if ($field==='language' && ($normalized=LanguageNormalizer::normalize($v))!==null) {
                array_push($result,...explode('; ',$normalized));
                continue;
            }
            $result[] = trim(str_replace(["\r\n","\r"], "\n", $v));
        }
        if (in_array($field, ['subjects','identifiers','classifications','genres'], true)) {
            $result = array_values(array_unique($result));
            sort($result, SORT_STRING);
        }
        return $result;
    }

    public static function sameValues(string $field, array $left, array $right): bool {
        if ($left === $right) return true;
        if ($field === 'genres') {
            return self::genreKeys($left) === self::genreKeys($right);
        }
        if ($field === 'identifiers') {
            return self::identifierKeys($left) === self::identifierKeys($right);
        }
        if ($field === 'description') {
            $text = static fn(array $values): string => trim(preg_replace('/\s+/u', ' ',
                OpfEpubMetadataExtractor::normalizeDescription(implode("\n", $values)) ?? '') ?? '');
            return $text($left) === $text($right);
        }
        if ($field === 'publicationDate') {
            return array_map(PublicationDate::forEditor(...), $left) === array_map(PublicationDate::forEditor(...), $right);
        }

        return false;
    }

    /** Compare genre sets without changing the labels stored in the catalogue or file. */
    private static function genreKeys(array $genres): array {
        $keys = [];
        foreach ($genres as $genre) {
            $normalized = \Normalizer::normalize($genre, \Normalizer::FORM_C);
            $keys[] = $normalized === false ? $genre : $normalized;
        }
        $keys = array_unique($keys);
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** Also accepts the display strings saved in review evidence by earlier releases. */
    private static function identifierKeys(array $values): array {
        $keys = [];
        foreach ($values as $value) {
            if (preg_match('/^(isbn|issn|asin):(.*)$/isD', $value, $parts)) {
                $id = IdentifierService::normalizeIdentifier($parts[1], $parts[2]);
                if ($id !== null) $value = $id['scheme'].':'.$id['normalizedValue'];
            }
            $keys[$value] = true;
        }
        ksort($keys, SORT_STRING);
        return array_keys($keys);
    }

    public static function decide(string $field, ?array $base, array $catalogue, array $file, string $mode, ?string $decision): string {
        if (self::sameValues($field, $catalogue, $file)) return 'agree';
        if ($mode==='catalogue') return 'keep';
        if ($mode==='export') {
            if ($decision==='file') return 'import';
            if ($decision==='catalogue') return 'write';
            if ($decision==='keep') return 'keep';
            if (!$base) return 'initial';
            $local=!self::sameValues($field,$base['catalogue'],$catalogue);
            $external=!self::sameValues($field,$base['file'],$file);
            if ($base['state']==='conflict') return 'conflict';
            if (!$local) return $external ? 'external' : $base['state'];
            return $external || $base['state']==='external' ? 'conflict' : 'write';
        }
        if ($decision === 'file') return 'import';
        if ($decision === 'catalogue' && $mode === 'two-way') return 'write';
        if ($decision === 'keep') return 'keep';
        // An observed blank can be filled. Preserve a clear or a decision to keep different values.
        if ($base === null || in_array($base['state'], ['agree', 'initial'], true)) {
            if ($catalogue === [] && ($base['catalogue'] ?? []) === []) return 'import';
            if ($file === [] && ($base['file'] ?? []) === []) return $mode === 'two-way' ? 'write' : 'keep';
        }
        if ($base === null) return 'initial';
        $local = !self::sameValues($field, $base['catalogue'], $catalogue);
        $external = !self::sameValues($field, $base['file'], $file);
        if (!$local && !$external) return $base['state'];
        if ($local && $external) return 'conflict';
        if ($base['state']==='keep' && $external && !self::sameValues($field, $base['catalogue'], $base['file'])) return 'conflict';
        // Missing metadata is ambiguous. Clearing a value needs field-specific approval.
        if ($external) return $file === [] ? 'conflict' : 'import';
        if ($mode === 'import') return 'keep';
        return $catalogue === [] ? 'conflict' : 'write';
    }
}
