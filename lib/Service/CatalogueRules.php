<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCA\Library\Exception\InvalidFilterRule;

final class CatalogueRules {
    private static array $catalogue = [];

    private static function schema(string $name): array {
        return self::$catalogue[$name] ??= json_decode(file_get_contents(__DIR__ . '/catalogue-filter-' . $name . '.json'), true, 8, JSON_THROW_ON_ERROR);
    }

    /** Validate on every entry point, including matching-book jobs. Never drop an invalid row. */
    public static function decode(mixed $raw): array {
        if ($raw === '' || $raw === null) return ['match' => 'all', 'rows' => []];
        $data = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, false, 16) : null;
        $remaining = 32;
        return self::group($data, 0, $remaining);
    }

    private static function group(mixed $data, int $depth, int &$remaining): array {
        if (!$data instanceof \stdClass || !in_array($data->match ?? null, ['all','any'], true)
            || !is_array($data->rows ?? null) || $depth > 4
            || property_exists($data, 'field') || property_exists($data, 'op') || property_exists($data, 'values')) {
            throw new InvalidFilterRule('Use Match all or Match any and up to four nested group levels.');
        }
        $rows = [];
        foreach ($data->rows as $index => $row) {
            if (--$remaining < 0) throw new InvalidFilterRule('Use up to 32 filter rows and groups in total.');
            if ($row instanceof \stdClass && (property_exists($row,'rows') || property_exists($row,'match'))) {
                $child = self::group($row, $depth + 1, $remaining);
                if ($child['rows']) $rows[] = $child;
            } else {
                $rows[] = self::rule($row, $index);
            }
        }
        return ['match' => $data->match, 'rows' => $rows];
    }

    private static function rule(mixed $row, int $index): array {
        $fields = self::schema('fields');
        $operators = self::schema('operators');
        $choices = self::schema('choices');
        $field = $row->field ?? null;
        $op = $row->op ?? null;
        $values = $row->values ?? [];
        $error = new InvalidFilterRule('Check the field, operator and values in filter row ' . ($index + 1) . '.');
        if (!$row instanceof \stdClass || !is_string($field) || !isset($fields[$field]) || !is_string($op)
            || !is_array($values) || !array_is_list($values) || count($values) > 32) throw $error;
        $kind = $fields[$field][1];
        $identity = $op === 'identity' && in_array($field, ['creator','genreId','seriesId'], true);
        $topic = $field === 'subject' && $op === 'topic';
        $legacy = $op === 'legacy' && in_array($field, ['creator','publisher','year','publication','description'], true);
        if (!($field === 'creator' && $op === 'blankCredit') && !$identity && !$topic && !$legacy && !in_array($op, $operators[$kind], true)) throw $error;
        $count = count($values);
        $validCount = match ($op) {
            'missing','present','yes','no','blankCredit' => $count === 0,
            'between' => $count === 2,
            'any','all','none' => $count > 0,
            default => $count === 1,
        };
        if (!$validCount) throw $error;
        foreach ($values as &$value) {
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 512 || str_contains($value, "\0")) throw $error;
            $value = trim($value);
            if ($legacy && in_array($field, ['publication','description','year'], true) && $value !== '1') throw $error;
            if ($identity && !preg_match('/^[1-9][0-9]{0,8}$/D', $value)) throw $error;
            if ($kind === 'year' && $op !== 'legacy' && !preg_match('/^[0-9]{4}$/D', $value)) throw $error;
            if ($kind === 'date' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $d) || !checkdate((int)$d[2], (int)$d[3], (int)$d[1]))) throw $error;
            if ($kind === 'size' && !preg_match('/^(0|[1-9][0-9]{0,14})$/D', $value)) throw $error;
            if (isset($choices[$field]) && !isset($choices[$field][$value])) throw $error;
            if ($field === 'language' && !preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/iD', $value)) throw $error;
        }
        unset($value);
        if ($op === 'between' && $values[0] > $values[1]) throw $error;
        $normalized = compact('field','op','values');
        if ($identity && isset($row->label)) {
            if (!is_string($row->label) || mb_strlen($row->label) > 512) throw $error;
            $normalized['label'] = trim($row->label);
        }
        return $normalized;
    }

    public static function includesExceptional(array $group, string $field): bool {
        foreach ($group['rows'] as $row) {
            if (isset($row['rows'])) {
                if (self::includesExceptional($row, $field)) return true;
                continue;
            }
            if ($row['field'] !== $field) continue;
            if ($field === 'markedForDeletion' && in_array($row['op'], ['yes','present'], true)) return true;
            if ($field === 'status' && in_array($row['op'], ['exact','any','all'], true) && in_array('missing',$row['values'], true)) return true;
        }
        return false;
    }

    public static function normalize(mixed $raw): string {
        $filter = self::decode($raw);
        return $filter['rows'] ? json_encode($filter, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    }
}
