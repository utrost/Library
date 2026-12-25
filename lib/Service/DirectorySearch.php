<?php
declare(strict_types=1);
namespace OCA\Library\Service;

final class DirectorySearch {
    /** Use with LIKE ... ESCAPE '!'. Pickers may request prefix matching. */
    public static function pattern(string $term, bool $contains = true): string {
        $literal = strtr(mb_strtolower(trim($term)), ['!' => '!!', '%' => '!%', '_' => '!_']);
        return ($contains ? '%' : '') . $literal . '%';
    }
}
