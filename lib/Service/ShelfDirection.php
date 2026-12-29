<?php
declare(strict_types=1);

namespace OCA\Library\Service;

final class ShelfDirection {
    public static function flow(string $mode): string {
        return match($mode) {
            'embedded-import'=>'import',
            'embedded-two-way'=>'two-way',
            default=>$mode,
        };
    }

    public static function publishes(string $mode): bool {
        return in_array(self::flow($mode),['two-way','export'],true);
    }

    public static function embedded(string $mode): bool {
        return in_array($mode,['catalogue','export','embedded-import','embedded-two-way'],true);
    }

    public static function supports(string $mode,string $extension): bool {
        return $mode!=='legacy' && in_array(strtolower($extension),
            self::embedded($mode) ? ['epub','pdf','cbz','cbr','rar'] : ['epub','pdf','opf'],true);
    }

    /** The caller joins shelf r to file f. */
    public const MANAGED_SQL="((r.sync_mode IN ('import','two-way') AND f.extension IN ('epub','pdf','opf'))
        OR (r.sync_mode IN ('catalogue','export','embedded-import','embedded-two-way') AND f.extension IN ('epub','pdf','cbz','cbr','rar')))";
}
