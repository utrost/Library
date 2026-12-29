<?php
declare(strict_types=1);

namespace OCA\Library\Service;

final class ShelfDirection {
    public static function flow(string $mode): string {
        return match($mode) {
            'books-legacy'=>'legacy',
            'embedded-import','books-import'=>'import',
            'embedded-two-way','books-two-way'=>'two-way',
            default=>$mode,
        };
    }

    public static function publishes(string $mode): bool {
        return in_array(self::flow($mode),['two-way','export'],true);
    }

    public static function embedded(string $mode): bool {
        return in_array($mode,['catalogue','export','embedded-import','embedded-two-way','books-legacy','books-import','books-two-way'],true);
    }

    public static function supports(string $mode,string $extension): bool {
        if (self::flow($mode)==='legacy') return false;
        if (in_array($mode,['books-import','books-two-way'],true)) return in_array(strtolower($extension),['epub','pdf'],true);
        return in_array(strtolower($extension),
            self::embedded($mode) ? ['epub','pdf','cbz','cbr','rar'] : ['epub','pdf','opf'],true);
    }

    /** The caller joins shelf r to file f. */
    public const MANAGED_SQL="((r.sync_mode IN ('import','two-way') AND f.extension IN ('epub','pdf','opf'))
        OR (r.sync_mode IN ('books-import','books-two-way') AND f.extension IN ('epub','pdf'))
        OR (r.sync_mode IN ('catalogue','export','embedded-import','embedded-two-way') AND f.extension IN ('epub','pdf','cbz','cbr','rar')))";
}
