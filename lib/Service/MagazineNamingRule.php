<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Metadata\MagazineIssue;

/** Interpret only the named evidence and never replace a meaningful catalogue value. */
final class MagazineNamingRule {
    public static function definition(array $input): array {
        $mode = $input['fields'] ?? 'both';
        $convention = $input['convention'] ?? 'literal';
        $placeholder = $input['placeholder'] ?? '';
        $filename = $input['filename'] ?? '';
        if (!in_array($mode, ['both','date','issue'], true) ||
            !in_array($convention, ['literal','month','issue'], true) ||
            !is_string($placeholder) || ($placeholder !== '' && !MagazineIssue::validDate($placeholder)) ||
            !is_string($filename) || mb_strlen($filename) > 255) {
            throw new \InvalidArgumentException('Invalid naming rule');
        }
        $group = $input['group'] ?? '';
        if (!is_string($group) || ($group !== '' && !preg_match('/^[a-f0-9]{64}$/D',$group))) {
            throw new \InvalidArgumentException('Invalid discovery group');
        }
        return ['group'=>$group,'fields'=>$mode, 'convention'=>$convention, 'placeholder'=>$placeholder, 'filename'=>trim($filename)];
    }

    public static function evaluate(array $spec, array $live): array {
        $path = substr($live['file']['path'], strlen(rtrim($live['file']['rootPath'], '/')));
        $match = MagazineIssue::read($path, $spec['convention']);
        if (!empty($spec['group']) && MagazineRuleDiscovery::pattern($live['file']['path'],$live['file']['rootPath'])['key'] !== $spec['group']) {
            return ['status'=>'left_search','changes'=>[],'values'=>[],'evidence'=>'','revision'=>InferenceChangeSet::fingerprint($live)];
        }
        return self::assess($spec,$live['state'],$match) + ['revision'=>InferenceChangeSet::fingerprint($live)];
    }

    public static function assess(array $spec, array $state, array $match): array {
        $values = $match['values'];
        if ($spec['fields'] === 'date') unset($values['printedIssue']);
        if ($spec['fields'] === 'issue') $values = array_intersect_key($values, ['printedIssue'=>true]);
        $changes = [];
        $status = $match['ambiguous'] !== '' ? 'ambiguous' : ($values ? 'unchanged' : 'unmatched');
        $conflict = false;
        foreach ($values as $field=>$value) {
            $before = $state[InferenceChangeSet::FIELDS[$field][0]];
            if ((string)$before === $value) continue;
            $changes[$field] = ['before'=>$before, 'after'=>$value];
            if ((string)$before !== '' && !($field === 'publicationDate' && $before === $spec['placeholder'])) $conflict = true;
        }
        // A date range is one designation. Never leave an unrelated end date attached to a new start.
        $end = $state['cover_date_end'];
        if (isset($changes['publicationDate']) && $end && $end !== ($values['coverDateEnd'] ?? null)) $conflict = true;
        if ($changes && $status !== 'ambiguous') {
            $status = $state['user_edited'] === '1' ? 'manual' : ($conflict ? 'conflict' : 'ready');
        }
        return ['status'=>$status, 'changes'=>$changes, 'values'=>$values, 'evidence'=>$match['ambiguous']];
    }

    public static function disagree(array $a, array $b): bool {
        foreach (array_intersect_key($a, $b) as $field=>$value) if ($value !== $b[$field]) return true;
        return false;
    }
}
