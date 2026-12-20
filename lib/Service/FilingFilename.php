<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCP\Files\{Folder, IFilenameValidator, IRootFolder, NotFoundException, NotPermittedException};

/** Render the filename part of a reviewed filing destination. */
final class FilingFilename {
    public function __construct(private InferenceFolderRuleStore $rules, private RootService $roots,
        private IRootFolder $files, private IFilenameValidator $names) {}

    public function plan(string $uid, array $destination, string $mode, array $fields, string $sourceName): array {
        $extension = pathinfo($sourceName, PATHINFO_EXTENSION);
        $definition = in_array($mode, ['destination','current-shelf'], true) ? $this->destinationRule($uid, $destination) : null;
        try {
            if ($mode === 'current-shelf' && $definition === null) return ['name'=>$sourceName, 'reason'=>'pattern'];
            if ($definition === null) {
                foreach (['authorSort' => 'author', 'title' => 'title', 'year' => 'year'] as $field => $reason) {
                    if ($fields[$field] === '') return ['name'=>$sourceName, 'reason'=>$reason];
                }
                $stem = $fields['authorSort'] . ' - ' . $fields['title'] . ' (' . $fields['year'] . ')';
            } elseif (($definition['kind'] ?? '') === 'pattern') {
                $pattern = basename($definition['pattern']);
                $pattern = preg_replace('/\.(?:%extension%|pdf|epub|cbz|cbr|cb7|opf)$/iD', '', $pattern);
                if (str_contains(preg_replace('/%[A-Za-z]+%/', '', $pattern), '%')) throw new \DomainException('pattern');
                $stem = preg_replace_callback('/%([A-Za-z]+)%/', fn ($match) => $this->value($fields, $match[1], $definition['replaceUnderscores'] ?? false), $pattern);
                if (!$stem || !preg_match('/%[A-Za-z]+%/', $pattern)) throw new \DomainException('pattern');
            } elseif (($definition['kind'] ?? '') === 'guided' && GuidedRuleValidator::valid($definition['rule'] ?? null)) {
                $parts = $definition['rule']['parts'];
                $stem = $this->guided($fields, $parts[array_key_last($parts)]);
            } else {
                throw new \DomainException('pattern');
            }
        } catch (\DomainException $error) {
            return ['name'=>$sourceName, 'reason'=>$error->getMessage()];
        }
        // A rendered filename stays a single component across Windows, DAV and local storage.
        $stem = trim(preg_replace('~[\p{Cc}<>:"/\\\\|?*]+~u', '-', $stem) ?? '', " .\t\n\r\0\x0B");
        $suffix = $extension === '' ? '' : '.' . $extension;
        $stem = rtrim(mb_strcut($stem, 0, max(0, 255 - strlen($suffix))), ' .');
        $name = $stem . $suffix;
        if ($stem === '' || !$this->names->isFilenameValid($name)) return ['name'=>$sourceName, 'reason'=>'filename'];
        return ['name'=>$name, 'reason'=>null];
    }

    private function value(array $fields, string $field, bool $underscores = false): string {
        if (!array_key_exists($field, $fields) || $field === 'authorSort') throw new \DomainException('pattern');
        if ($fields[$field] === '') throw new \DomainException(in_array($field, ['author','title','year'], true) ? $field : 'metadata');
        return $underscores ? str_replace(' ', '_', $fields[$field]) : $fields[$field];
    }

    private function guided(array $fields, array $part): string {
        if (isset($part['split'])) {
            return implode($part['split']['delimiter'], array_map(fn (array $child) => $this->guided($fields, $child), $part['split']['children']));
        }
        if (($part['mapFrom'] ?? '') !== '') throw new \DomainException('pattern');
        if ($part['field'] === 'author' && ($part['reverseName'] ?? false)) {
            if ($fields['authorSort'] === '') throw new \DomainException('author');
            $value = ($part['underscores'] ?? false) ? str_replace(' ', '_', $fields['authorSort']) : $fields['authorSort'];
        } else {
            $value = $this->value($fields, $part['field'], $part['underscores'] ?? false);
        }
        return ($part['prefix'] ?? '') . $value . ($part['suffix'] ?? '');
    }

    /** Catalogue fields whose unresolved values can change this filename. */
    public function dependencies(string $uid, int $root, string $parent): array {
        $definition=$this->destinationRule($uid,['root'=>$root,'path'=>$parent]);
        $fields=[];
        if (($definition['kind'] ?? '')==='pattern') {
            preg_match_all('/%([A-Za-z]+)%/',basename($definition['pattern']),$matches);
            $fields=$matches[1];
        } elseif (($definition['kind'] ?? '')==='guided') {
            $parts=$definition['rule']['parts'] ?? [];
            $visit=static function(array $part) use (&$visit,&$fields): void {
                if (isset($part['field'])) $fields[]=$part['field'];
                foreach ($part['split']['children'] ?? [] as $child) $visit($child);
            };
            if ($parts) $visit(end($parts));
        }
        $map=['author'=>'authors','year'=>'publicationDate','isbn'=>'identifiers'];
        return array_unique(array_map(static fn(string $f): string=>$map[$f] ?? $f,$fields));
    }

    private function destinationRule(string $uid, array $destination): ?array {
        $root = $this->roots->findRoot($uid, $destination['root']);
        $base = rtrim($root['path'] ?? '', '/');
        $relative = trim(substr($destination['path'], strlen($base)), '/');
        $best = null;
        $depth = -1;
        $home = $this->files->getUserFolder($uid);
        foreach ($this->rules->all($uid) as $entry) {
            $folder = InferenceFolderRuleStore::folder($entry['folder'] ?? null);
            if (($entry['rootId'] ?? null) !== $destination['root'] || $folder === null) continue;
            if ($relative !== $folder && (!(($entry['recursive'] ?? false) === true)
                || ($folder !== '' && !str_starts_with($relative, $folder . '/')))) continue;
            try {
                $rootNode = $base === '' ? $home : $home->get(ltrim($base, '/'));
                if (!$rootNode instanceof Folder || $rootNode->getId() !== ($entry['rootFileId'] ?? null)) continue;
                $node = $folder === '' ? $rootNode : $rootNode->get($folder);
                if (!$node instanceof Folder || !$node->isReadable() || $node->getId() !== ($entry['folderFileId'] ?? null)) continue;
            } catch (NotFoundException|NotPermittedException) {
                continue;
            }
            // Equal-depth assignments can interpret filenames differently. Require an explicit preset in that case.
            if (strlen($folder) > $depth) {
                $best = $entry['definition'];
                $depth = strlen($folder);
            } elseif (strlen($folder) === $depth && $best !== $entry['definition']) {
                $best = [];
            }
        }
        return $best;
    }
}
