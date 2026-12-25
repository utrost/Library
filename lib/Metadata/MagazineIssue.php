<?php
declare(strict_types=1);
namespace OCA\Library\Metadata;

/** Bibliographic evidence from a selected run. Never consults the book or the clock. */
final class MagazineIssue {
    private const MONTHS = [
        'jan(?:uary|uar)?', 'feb(?:ruary|ruar)?', 'mar(?:ch)?|märz|maerz', 'apr(?:il)?',
        'may|mai', 'jun(?:e|i)?', 'jul(?:y|i)?', 'aug(?:ust)?', 'sep(?:t(?:ember)?)?',
        'oct(?:ober)?|okt(?:ober)?', 'nov(?:ember)?', 'dec(?:ember)?|dez(?:ember)?',
    ];
    private static function month(string $word): int {
        foreach (self::MONTHS as $n => $pattern) {
            if (preg_match("~^(?:$pattern)$~iu", $word)) return $n + 1;
        }
        throw new \LogicException('Unrecognized month');
    }
    public static function searchKey(string $label): ?string {
        if (preg_match('~^(?:(?:No\.?|Nr\.?|Heft|Issue|Number|#)\s*)?0*(\d{1,5})([/–-]\d{1,3}|[a-z])?$~iuD', trim($label), $m)) {
            return (int)$m[1] . mb_strtolower($m[2] ?? '');
        }
        return null;
    }

    public static function validateCoverRange(array $metadata): void {
        $start = (string)($metadata['publicationDate'] ?? '');
        $end = (string)($metadata['coverDateEnd'] ?? '');
        if ($end !== '' && (!self::validDate($end) || $start === '' || $end < $start)) {
            throw new \InvalidArgumentException('Invalid cover date range');
        }
    }

    public static function validDate(string $value): bool {
        if (!preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/D', $value, $m)) return false;
        return (int)$m[1] > 0 && checkdate((int)($m[2] ?? 1), (int)($m[3] ?? 1), (int)$m[1]);
    }

    public static function pathSuggestions(string $path, ?array $literal = null): array {
        $comic = ComicIssuePath::values($path);
        if ($comic) return $comic;
        if (!preg_match('~\.(?:pdf|cbr|cbz)$~iD', $path)) return [];
        $literal ??= self::read($path);
        return $literal['ambiguous'] === '' ? $literal['values'] : [];
    }

    /** More than one distinct date within a component requires individual review. */
    public static function read(string $path, string $convention = ''): array {
        $parts = explode('/', trim($path, '/'));
        $last = array_key_last($parts);
        $parts[$last] = pathinfo($parts[$last], PATHINFO_FILENAME);
        $issue = []; $date = []; $ambiguous = '';
        $month = '(?:' . implode('|', self::MONTHS) . ')';
        foreach (array_reverse($parts) as $part) {
            if (!$issue && preg_match_all('~(?<![\pL\d])(?:No\.?|Nr\.?|Heft|Issue|Number|\#)\s*\d{1,5}(?:[/–-]\d{1,3})?[a-z]?(?![\pL\d])~iu', $part, $match)) {
                $values = array_unique($match[0]);
                if (count($values) > 1) return ['values'=>[], 'ambiguous'=>$part];
                $issue = ['printedIssue'=>$values[0]];
            }
            if ($date || $ambiguous !== '') continue;
            $dates = [];
            if (preg_match_all("~(?<![\\pL\\d])($month)\\.?(?:\\s*[-–—/]\\s*($month)\\.?)?[\\s_.-]+(\\d{4})(?!\\d)~iu", $part, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $first = self::month($m[1]); $year = (int)$m[3];
                    $v = ['publicationDate'=>sprintf('%04d-%02d',$year,$first),'coverDateLabel'=>$m[0]];
                    if ($m[2] !== '') {
                        $end = self::month($m[2]);
                        $v['coverDateEnd'] = sprintf('%04d-%02d',$year + (int)($end < $first),$end);
                    }
                    $dates[] = $v;
                }
            }
            if (preg_match_all('~(?<!\d)(\d{4})[-_.](\d{1,2})(?:[-_.](\d{1,2}))?(?!\d)~u', $part, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $iso = sprintf('%04d-%02d',(int)$m[1],(int)$m[2]) . (isset($m[3]) ? sprintf('-%02d',(int)$m[3]) : '');
                    if (self::validDate($iso)) $dates[] = ['publicationDate'=>$iso,'coverDateLabel'=>$m[0]];
                }
            }
            if (count($dates) > 1) return ['values'=>$issue,'ambiguous'=>$part];
            if ($dates) $date = $dates[0];
        }
        $relative = implode('/', $parts);
        if (!$date && preg_match('~(?<!\d)(\d{1,2})[/_.-](\d{4})(?!\d)~', $relative, $m)) {
            if ($convention === 'month' && (int)$m[1]>=1 && (int)$m[1]<=12) {
                $date = ['publicationDate'=>sprintf('%04d-%02d',(int)$m[2],(int)$m[1]),'coverDateLabel'=>$m[0]];
            } elseif ($convention === 'issue') {
                $issue += ['printedIssue'=>$m[1]];
                $date = ['publicationDate'=>$m[2],'coverDateLabel'=>$m[2]];
            } else $ambiguous = $m[0];
        }
        if (!$date && !$ambiguous) {
            foreach (array_reverse($parts) as $part) {
                if (preg_match('/^\d{4}$/D',$part) && self::validDate($part)) {
                    $date = ['publicationDate'=>$part,'coverDateLabel'=>$part]; break;
                }
            }
        }
        return ['values'=>$issue + $date,'ambiguous'=>$ambiguous];
    }
}
