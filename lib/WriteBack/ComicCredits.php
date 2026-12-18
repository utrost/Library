<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

use DOMElement;

/** ComicInfo stores separate, semicolon-delimited credit lists. A comma can be part of a name. */
final class ComicCredits {
    public const ROLES = ['Writer', 'Penciller', 'Inker', 'Colorist', 'Letterer', 'CoverArtist'];

    public static function read(DOMElement $root): array {
        $credits = array_fill_keys(self::ROLES, []);
        $seen = [];
        foreach ($root->childNodes as $node) {
            if (!$node instanceof DOMElement || $node->namespaceURI !== null || !isset($credits[$node->tagName])) continue;
            $role = $node->tagName;
            if (isset($seen[$role]) || $node->hasAttributes() || $node->childElementCount) throw new ComplexMetadataException($role);
            $seen[$role] = true;
            $credits[$role] = array_values(array_filter(array_map('trim', explode(';', $node->textContent)), static fn($name) => $name !== ''));
        }
        return $credits;
    }

    private static function names(array $names): array {
        $names = array_unique($names, SORT_STRING);
        sort($names, SORT_STRING);
        return $names;
    }

    public static function compare(array $before, array $authors, ?array $baseline, ?array $chosen): array {
        $embedded = self::names(array_merge(...array_values($before)));
        $desired = self::names($authors);
        foreach ($authors as $name) {
            if (!is_string($name) || trim($name) !== $name || $name === '' || str_contains($name, ';')) throw new \DomainException('ambiguous_credit_name');
        }
        if ($chosen !== null) {
            if (array_diff_key($chosen, $before) || array_diff_key($before, $chosen)) throw new \DomainException('invalid_credit_roles');
            $after = [];
            foreach ($before as $role => $existing) {
                $names = $chosen[$role];
                if (!is_array($names) || !array_is_list($names) || array_filter($names, static fn($n) => !is_string($n))
                    || array_diff($names, $authors, $existing)
                    || count($names) !== count(array_unique($names))) throw new \DomainException('invalid_credit_roles');
                $after[$role] = $names;
            }
            if (array_diff($authors, array_merge(...array_values($after)))) throw new \DomainException('invalid_credit_roles');
            return [$after, false];
        }
        if ($embedded === $desired) return [$before, false];
        $roles = array_keys(array_filter($before));
        if (count($roles) === 1 && $baseline !== null && $embedded === self::names($baseline)) {
            return [array_replace($before, [$roles[0] => $authors]), false];
        }
        return [$before, true];
    }

    public static function write(DOMElement $root, array $before, array $after): void {
        foreach ($after as $role => $names) {
            if ($before[$role] === $names) continue;
            $node = null;
            foreach ($root->childNodes as $child) {
                if ($child instanceof DOMElement && $child->namespaceURI === null && $child->tagName === $role) { $node = $child; break; }
            }
            if (!$names) {
                if ($node) $root->removeChild($node);
                continue;
            }
            $node ??= $root->appendChild($root->ownerDocument->createElement($role));
            $node->textContent = implode('; ', $names);
        }
    }
}
