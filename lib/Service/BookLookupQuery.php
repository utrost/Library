<?php
declare(strict_types=1);

namespace OCA\Library\Service;

final class BookLookupQuery {
    /** @return array{string,string,string} Normalized ISBN, title and author. */
    public static function normalize(string $isbn, string $title, string $author): array {
        if (!mb_check_encoding($isbn, 'UTF-8') || mb_strlen($isbn) > 50 || preg_match('/\p{Cc}/u', $isbn)) {
            throw new \InvalidArgumentException('invalid_isbn');
        }
        if (!mb_check_encoding($title . $author, 'UTF-8') || preg_match('/\p{Cc}/u', $title . $author)) {
            throw new \InvalidArgumentException('invalid_query');
        }
        $isbn = trim($isbn);
        $title = trim($title);
        $author = trim($author);
        if ($isbn !== '') {
            $number = preg_replace('/^ISBN(?:-1[03])?\s*:?\s*/i', '', $isbn);
            $row = IdentifierService::normalizeIdentifier('isbn', $number);
            if (!$row || !$row['valid']) throw new \InvalidArgumentException('invalid_isbn');
            $isbn = $row['normalizedValue'];
        } elseif (mb_strlen($title) < 3 || mb_strlen($title) > 200 || mb_strlen($author) > 200) {
            throw new \InvalidArgumentException('invalid_query');
        }
        return [$isbn, $title, $author];
    }
}
