<?php
declare(strict_types=1);
namespace OCA\Library\Service;

final class ShelfAttention {
    public const GROUPS = ['decision','retry','blocked','mount'];

    private const RETRYABLE = ['backup_budget','insufficient_space','storage_unavailable','source_unavailable','busy','metadata_changed','source_changed','review_changed','content_changed','authors_not_ready'];
    private const DELAYS = [60, 300, 1800, 7200, 21600];

    public static function retryReason(array $evidence): ?string {
        if (!empty($evidence['blockedMount'])) return null;
        $error = $evidence['error'] ?? null;
        if ($error !== null) return in_array($error,self::RETRYABLE,true) ? $error : null;
        foreach ($evidence['issues'] ?? [] as $issue) {
            if (in_array($issue['state'],self::RETRYABLE,true)) return $issue['state'];
        }
        return null;
    }

    /** Return a persisted next attempt, or park until the source, policy or owner's decision changes. */
    public static function nextAttempt(int $attempt, int $now): int {
        $delay = self::DELAYS[$attempt - 1] ?? null;
        if ($delay === null) return -1;
        $jitter = intdiv($delay,10);
        return $now + $delay + random_int(-$jitter,$jitter);
    }

    public static function group(array $evidence): string {
        if (!empty($evidence['blockedMount'])) return 'mount';
        if (!empty($evidence['retryExhausted'])) return 'blocked';
        $error = $evidence['error'] ?? null;
        if ($error) return in_array($error,self::RETRYABLE,true) ? 'retry' : 'blocked';
        $decision = false;
        foreach ($evidence['issues'] ?? [] as $field=>$issue) {
            if (in_array($issue['state'],['initial','conflict','sidecar_disagrees'],true)) {
                if (!isset($issue['token'], $evidence['decisions'][$field][1]) || $evidence['decisions'][$field][1] !== $issue['token']) $decision = true;
            } elseif (!in_array($issue['state'],self::RETRYABLE,true)) {
                return 'blocked';
            }
        }
        return $decision ? 'decision' : 'retry';
    }
}
