<?php

declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;

/** Shared bucket definitions keep Statistics and its catalogue links in agreement. */
final class LibraryStatisticsFilter {
    public const FORMAT = "CASE WHEN LOWER(f.extension) IN ('cbz','cbr','cb7') THEN 'comics'
        WHEN LOWER(f.extension) IN ('epub','pdf') THEN LOWER(f.extension) ELSE 'other' END";
    public const LANGUAGE = "CASE WHEN COALESCE(TRIM(LOWER(i.language)), '') IN ('','und') THEN '@unknown'
        WHEN i.language LIKE '%;%' OR TRIM(LOWER(i.language))='mul' THEN '@multiple' ELSE TRIM(LOWER(i.language)) END";
    public const OPENED = 'i.last_opened_at > 0';
    public const FINISHED = "i.workflow_status = 'finished'";
    public const SHELF_LIMIT = 5;

    public static function month(string $key): ?\DateTimeImmutable {
        if (!preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D', $key)) return null;
        return new \DateTimeImmutable($key . '-01', new \DateTimeZone('UTC'));
    }

    public static function fictionOnly(IQueryBuilder $qb, int $genre): string {
        $root = $qb->createNamedParameter($genre, IQueryBuilder::PARAM_INT);
        $ancestor = $qb->createNamedParameter($genre, IQueryBuilder::PARAM_INT);
        return "EXISTS (SELECT 1 FROM *PREFIX*library_item_genres p
            WHERE p.user_id=i.user_id AND p.item_id=i.id AND p.active=1 AND p.genre_id=$root)
            AND NOT EXISTS (SELECT 1 FROM *PREFIX*library_item_genres c
                JOIN *PREFIX*library_genre_tree tree ON tree.user_id=c.user_id AND tree.descendant_id=c.genre_id
                WHERE c.user_id=i.user_id AND c.item_id=i.id AND c.active=1 AND tree.ancestor_id=$ancestor)";
    }

    public static function requestValue(mixed $value): string {
        return is_string($value) && strlen($value) <= 1500 ? trim($value) : 'invalid';
    }

    public static function apply(IQueryBuilder $qb, string $filter): void {
        $data = strlen($filter) <= 1500 ? json_decode($filter, true, 3) : null;
        if (!is_array($data) || !array_is_list($data) || count($data) !== 2) {
            $qb->andWhere('1=0');
            return;
        }
        [$kind, $value] = $data;
        $condition = match ($kind) {
            'all' => '1=1',
            'opened' => self::OPENED,
            'finished' => self::FINISHED,
            'format' => is_string($value) && in_array($value, ['comics','epub','pdf','other'], true)
                ? self::FORMAT . ' = ' . $qb->createNamedParameter($value) : null,
            'language' => self::stringValue($value) ? self::LANGUAGE . ' = ' . $qb->createNamedParameter($value) : null,
            'shelf' => self::id($value) ? 'r.id = ' . $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT) : null,
            'otherLanguages' => self::other($qb, self::LANGUAGE, $value, false),
            'otherShelves' => self::other($qb, 'r.id', $value, true),
            'month' => is_string($value) && ($month = self::month($value))
                ? self::indexRange($qb, $month) : null,
            'fictionOnly' => self::id($value) ? self::fictionOnly($qb, $value) : null,
            default => null,
        };
        $qb->andWhere($condition ?? '1=0');
    }

    public static function indexRange(IQueryBuilder $qb, \DateTimeImmutable $month): string {
        $start = $qb->createNamedParameter($month->getTimestamp(), IQueryBuilder::PARAM_INT);
        $end = $qb->createNamedParameter($month->modify('+1 month')->getTimestamp(), IQueryBuilder::PARAM_INT);
        return "f.created_at >= $start AND f.created_at < $end";
    }

    private static function stringValue(mixed $value): bool {
        return is_string($value) && $value !== '' && strlen($value) <= 255;
    }

    private static function id(mixed $value): bool {
        return is_int($value) && $value > 0;
    }

    private static function other(IQueryBuilder $qb, string $expression, mixed $values, bool $ids): ?string {
        if (!is_array($values) || !array_is_list($values) || !$values || count($values) > self::SHELF_LIMIT + 1) return null;
        foreach ($values as $value) {
            if ($ids ? !self::id($value) : !self::stringValue($value)) return null;
        }
        $type = $ids ? IQueryBuilder::PARAM_INT_ARRAY : IQueryBuilder::PARAM_STR_ARRAY;
        return $expression . ' NOT IN (' . $qb->createNamedParameter($values, $type) . ')';
    }
}
