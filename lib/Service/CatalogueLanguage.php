<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;

final class CatalogueLanguage {
    public static function valid(string $code): bool {
        return preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/iD', $code) === 1;
    }

    /** Test complete semicolon-delimited metadata tokens, including imported script subtags. */
    public static function membership(IQueryBuilder $qb, string $value): string {
        if (!self::valid($value)) return '1=0';
        $code = mb_strtolower($value);
        $tokens = "LOWER(REPLACE(i.language,' ',''))";
        $matches = ["$tokens = " . $qb->createNamedParameter($code)];
        foreach ([$code . ';%', '%;' . $code, '%;' . $code . ';%'] as $pattern) $matches[] = "$tokens LIKE " . $qb->createNamedParameter($pattern);
        return '(' . implode(' OR ', $matches) . ')';
    }
}
