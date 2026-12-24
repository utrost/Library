<?php
declare(strict_types=1);
namespace OCA\Library\Metadata;

final class ComicIssuePath {
    public static function values(string $path): array {
        $parts = explode('/', $path);
        $name = array_pop($parts);
        if (!preg_match('~^(.+?)\s+#?(\d{1,5}[a-z]?)\s+\(((?:18|19|20)\d{2}(?:-(?:0[1-9]|1[0-2]))?)\)(?:\s+\([^()\d][^()]*\))*\.(?:cbz|cbr)$~iuD', $name, $match)) return [];
        $series = trim($match[1]);
        $values = ['series' => $series, 'printedIssue' => $match[2], 'publicationDate' => $match[3]];
        if (count($parts) === 2) {
            $run = preg_replace('~^(?:18|19|20)\d{2}\s+~u', '', $parts[1]);
            if (mb_strtolower($run) === mb_strtolower($series)) $values['publisher'] = $parts[0];
        }
        return $values;
    }
}
