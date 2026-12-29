<?php
declare(strict_types=1);
namespace OCA\Library\Service;

final class ShelfAttention {
    public const GROUPS = ['decision','retry','blocked'];

    public static function group(array $evidence): string {
        $retry = ['backup_budget','insufficient_space','storage_unavailable','busy','metadata_changed','source_changed','review_changed','content_changed','authors_not_ready'];
        $error = $evidence['error'] ?? null;
        if ($error) return in_array($error,$retry,true) ? 'retry' : 'blocked';
        $decision = false;
        foreach ($evidence['issues'] ?? [] as $field=>$issue) {
            if (in_array($issue['state'],['initial','conflict','sidecar_disagrees'],true)) {
                if (!isset($issue['token'], $evidence['decisions'][$field][1]) || $evidence['decisions'][$field][1] !== $issue['token']) $decision = true;
            } elseif (!in_array($issue['state'],$retry,true)) {
                return 'blocked';
            }
        }
        return $decision ? 'decision' : 'retry';
    }
}
