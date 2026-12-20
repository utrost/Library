<?php
use OCA\Library\Service\JobSchedules;

$titles = [
    'FileSyncJob' => $l->t('Write metadata to files'),
    'MetadataLookupJob' => $l->t('Metadata lookup and provider file writes'),
    'singleWrite' => $l->t('Single-book write-back'),
    'ScheduledScanJob' => $l->t('Check automatic scan schedules'),
    'ManagedShelfJob' => $l->t('Shelf sync'),
    'ScanJob' => $l->t('Shelf scans'),
    'AuthorBackfillJob' => $l->t('Author linking'),
    'SeriesBackfillJob' => $l->t('Series linking'),
    'AuthorOperationJob' => $l->t('Author merges and reassignments'),
    'OcrJob' => $l->t('OCR processing'),
    'FilingJob' => $l->t('Move books into folders'),
    'NamingRunJob' => $l->t('Rename book files'),
    'CurationJob' => $l->t('Library organisation and archives'),
    'LanguageReviewJob' => $l->t('Language discovery and mapping'),
    'SearchIndexBackfillJob' => $l->t('Build the catalogue search index'),
    'ScanRecoveryJob' => $l->t('Recover interrupted shelf scans'),
    'WorkerSweepJob' => $l->t('Recover missed worker wake-ups'),
    'MaintenanceJob' => $l->t('Library maintenance'),
    'DuplicateJob' => $l->t('Find duplicate books'),
    'DuplicateIndexJob' => $l->t('Index duplicate suggestions'),
    'InferenceAnalysisJob' => $l->t('Analyse filename metadata'),
];
$states = [
    'preparing' => $l->t('Preparing'),
    'moving' => $l->t('Moving files'),
    'undoing' => $l->t('Undoing'),
    'exporting' => $l->t('Exporting'),
    'validating' => $l->t('Validating'),
    'uploading' => $l->t('Uploading'),
    'undone' => $l->t('Undone'),
    'finished' => $l->t('Finished'),
    'attention' => $l->t('Needs attention'),
    'blocked' => $l->t('Blocked'),
    'sent' => $l->t('Sent'),
    'waiting' => $l->t('Waiting'),
    'conflict' => $l->t('Conflict'),
    'unregistered' => $l->t('Missing worker registration'),
    'reserved' => $l->t('Claimed by Nextcloud'),
    'scheduled' => $l->t('Scheduled'),
    'stalled' => $l->t('Stalled'),
    'onDemand' => $l->t('On demand'),
    'manual' => $l->t('Manual'),
    'idle' => $l->t('Idle'),
    'ready' => $l->t('Ready'),
    'running' => $l->t('In progress'),
    'queued' => $l->t('Queued'),
    'pending' => $l->t('Pending'),
    'failed' => $l->t('Failed'),
    'cancelled' => $l->t('Cancelled'),
    'completed' => $l->t('Completed'),
    'complete' => $l->t('Completed'),
    'disabled' => $l->t('Disabled'),
    'building' => $l->t('Building index'),
    'manual_compare' => $l->t('Comparing edited fields'),
    'edit_queued' => $l->t('Queued edits'),
    'paused' => $l->t('Paused'),
    'previewing' => $l->t('Preparing preview'),
    'review' => $l->t('Awaiting review'),
    'applying' => $l->t('Applying'),
    'restoring' => $l->t('Restoring'),
    'restored' => $l->t('Restored'),
    'preview' => $l->t('Preview'),
    'applied' => $l->t('Applied'),
    'writing' => $l->t('Writing'),
    'verified' => $l->t('Verified'),
    'recovery_required' => $l->t('Recovery needed'),
];
$intervals = [
    '30' => $l->t('30 seconds'),
    '60' => $l->t('1 minute'),
    '300' => $l->t('5 minutes'),
    '900' => $l->t('15 minutes'),
    '3600' => $l->t('1 hour'),
    '21600' => $l->t('6 hours'),
    '86400' => $l->t('1 day'),
];
$countLabels = [
    'FileSyncJob' => $l->t('Your file sync runs'),
    'MetadataLookupJob' => $l->t('Your lookup runs'),
    'FilingJob' => $l->t('Your recent runs'),
    'NamingRunJob' => $l->t('Your recent runs'),
    'AuthorOperationJob' => $l->t('Your recent runs'),
    'OcrJob' => $l->t('Your OCR tasks'),
    'CurationJob' => $l->t('Your organisation runs'),
    'singleWrite' => $l->t('Your retained writes'),
    'DuplicateJob' => $l->t('Your recent runs'),
    'InferenceAnalysisJob' => $l->t('Your recent runs'),
];
?>
<section class="library-work-schedules" aria-labelledby="library-work-heading"
    data-states="<?php p(json_encode($states, JSON_THROW_ON_ERROR)); ?>"
    data-intervals="<?php p(json_encode($intervals, JSON_THROW_ON_ERROR)); ?>"
    data-empty="<?php p($l->t('No records')); ?>"
    data-saved="<?php p($l->t('Schedule saved.')); ?>"
    data-error="<?php p($l->t('Could not save this schedule.')); ?>">
    <h2 id="library-work-heading"><?php p($l->t('Background work')); ?></h2>
    <p><?php p($l->t('Library queues work as soon as it is requested. Nextcloud starts it on a background scheduler pass.')); ?></p>
    <dl class="library-queue-health">
        <div><dt><?php p($l->t('Nextcloud scheduler')); ?></dt><dd><?php p(match ($_['schedulerMode'] ?? '') {
            'cron' => $l->t('Cron'), 'webcron' => $l->t('Webcron'), 'ajax' => $l->t('AJAX'), default => '—',
        }); ?></dd></div>
        <div><dt><?php p($l->t('Ready work')); ?></dt><dd data-queue-value="ready">—</dd></div>
        <div><dt><?php p($l->t('Running workers')); ?></dt><dd data-queue-value="running">—</dd></div>
        <div><dt><?php p($l->t('Workers with no completion in 15 minutes')); ?></dt><dd data-queue-value="stalled">—</dd></div>
        <div><dt><?php p($l->t('Oldest ready since')); ?></dt><dd data-queue-time="oldest">—</dd></div>
        <div><dt><?php p($l->t('Last scan recovery check')); ?></dt><dd data-worker-time="ScanRecoveryJob">—</dd></div>
        <div><dt><?php p($l->t('Last maintenance run')); ?></dt><dd data-worker-time="MaintenanceJob">—</dd></div>
        <div><dt><?php p($l->t('Maintenance window starts')); ?></dt><dd><?php
            $window = (int)($_['maintenanceWindow'] ?? 100);
            p(($_['schedulerMode'] ?? '') === 'cron' && $window >= 0 && $window < 24
                ? sprintf('%02d:00 UTC', $window) : $l->t('No maintenance window active'));
        ?></dd></div>
    </dl>
    <p><?php p($l->t('The server checks whether shelves are due. Each user sets their own automatic scan frequency.')); ?>
        <a href="<?php p($_['personalSettingsUrl']); ?>"><?php p($l->t('Automatic shelf scan frequency')); ?></a>
    </p>
    <details>
        <summary><?php p($l->t('Advanced worker status and intervals')); ?></summary>
    <?php foreach ($titles as $job => $title):
        $default = JobSchedules::DEFAULTS[$job] ?? null;
        $heading = 'library-worker-' . $job;
        $timed = $job === 'ScanRecoveryJob' || $default !== null;
    ?>
    <section class="library-worker" data-worker="<?php p($job); ?>" aria-labelledby="<?php p($heading); ?>">
        <h5 id="<?php p($heading); ?>"><?php p($title); ?></h5>
        <div>
            <span class="library-worker-label"><?php p($l->t('Status')); ?></span> <span data-state>—</span>
            <?php if ($timed || in_array($job, \OCA\Library\Service\WorkerQueue::NAMES, true)): ?>
                <div><span class="library-worker-label"><?php p($l->t('Last worker run')); ?></span> <span data-last-run>—</span></div>
                <?php if (in_array($job, \OCA\Library\Service\WorkerQueue::NAMES, true)): ?>
                    <div><span class="library-worker-label"><?php p($l->t('Ready entries')); ?></span> <span data-ready>—</span></div>
                    <div><span class="library-worker-label"><?php p($l->t('Items processed in last batch')); ?></span> <span data-processed>—</span></div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (isset($countLabels[$job])): ?>
                <div><span class="library-worker-label"><?php p($countLabels[$job]); ?></span> <span data-counts="counts">—</span></div>
            <?php endif; ?>
            <?php if ($job === 'MetadataLookupJob'): ?>
                <div><span class="library-worker-label"><?php p($l->t('Your provider file writes')); ?></span> <span data-counts="providerFiles">—</span></div>
            <?php elseif ($job === 'CurationJob'): ?>
                <div><span class="library-worker-label"><?php p($l->t('Your archive runs')); ?></span> <span data-counts="archives">—</span></div>
            <?php endif; ?>
            <?php if ($job === 'FileSyncJob'): ?>
                <div><span class="library-worker-label"><?php p($l->t('Failed book entries')); ?></span> <span data-failed-books>—</span></div>
            <?php endif; ?>
        </div>
        <div>
            <?php if ($job === 'ManagedShelfJob'): ?>
                <div><span class="library-worker-label"><?php p($l->t('Minimum interval')); ?></span> <span data-seconds>—</span></div>
            <?php elseif ($default === null): ?>
                <?php p(match ($job) {
                    'singleWrite' => $l->t('Runs when requested from a book.'),
                    'ScanRecoveryJob' => $l->t('Checks scans during Nextcloud background passes.'),
                    default => $l->t('Runs when work is queued.'),
                }); ?>
            <?php else: ?>
                <div><span class="library-worker-label"><?php p($l->t('Minimum interval')); ?></span> <span data-seconds>—</span></div>
                <?php if ($_['canScheduleJobs'] ?? false): ?>
                <form method="post" action="<?php p($_['jobIntervalUrl']); ?>" data-interval-form>
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                    <input type="hidden" name="job" value="<?php p($job); ?>">
                    <select name="seconds" disabled aria-labelledby="<?php p($heading); ?> <?php p($heading . '-interval'); ?>">
                        <?php foreach ($intervals as $seconds => $label):
                            if ($seconds < 900 && $job !== 'ScheduledScanJob') continue; ?>
                        <option value="<?php p($seconds); ?>"><?php p($label . ($seconds === $default ? ' (' . $l->t('Default') . ')' : '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hidden-visually" id="<?php p($heading . '-interval'); ?>"><?php p($l->t('Minimum interval')); ?></span>
                    <button type="submit" disabled aria-describedby="<?php p($heading); ?>"><?php p($l->t('Save')); ?></button>
                    <span role="status" data-save-result></span>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php endforeach; ?>
    </details>
</section>
