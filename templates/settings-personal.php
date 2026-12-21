<?php
/** @var array $_ */
$roots = $_['roots'] ?? [];
$fileStatusCounts = $_['fileStatusCounts'] ?? ['total' => 0];
$latestScanJob = $_['latestScanJob'] ?? null;
$scanJobHistory = $_['scanJobHistory'] ?? [];
$savedRootId = (int)(filter_input(INPUT_GET, 'rootSaved', FILTER_VALIDATE_INT) ?: 0);
$savedRoot = null;
foreach ($roots as $root) {
    if ((int)($root['id'] ?? 0) === $savedRootId) {
        $savedRoot = $root;
        break;
    }
}
$scanScope = static fn (array $job): string => match ($job['scopeType'] ?? 'all') {
    'root' => (string)($job['scopeLabel'] ?? ''),
    'folder' => (string)($job['scopePath'] ?? ''),
    'metadata_errors' => $l->t('Retry metadata errors'),
    'missing_files' => $l->t('Recheck missing files'),
    default => $l->t('Enabled shelves'),
};
$scanStates = [
    'queued' => $l->t('Queued'), 'running' => $l->t('Running'), 'completed' => $l->t('Completed'),
    'failed' => $l->t('Failed'), 'cancelled' => $l->t('Cancelled'),
];
?>
<div id="library-settings" class="library-app library-settings" lang="<?php p($_['language'] ?? 'en'); ?>" dir="<?php p($_['direction'] ?? 'ltr'); ?>">
    <?php if ((string)filter_input(INPUT_GET, 'notice') === 'shareCleanupError'): ?>
        <p class="library-warning" role="alert"><?php p($l->t('The Files share could not be removed. The shelf was left unchanged. Retry removing access from Shared libraries.')); ?></p>
    <?php elseif ((string)filter_input(INPUT_GET, 'notice') === 'rootPathConflict'): ?>
        <p class="library-warning" role="alert"><?php p($l->t('Another Library shelf already uses that folder. No sharing changes were made.')); ?></p>
    <?php endif; ?>
    <?php if ((string)filter_input(INPUT_GET, 'batchLimitError') === '1'): ?>
        <p class="library-warning library-batch-limit-error"><?php p($l->t('This batch matches more than 5,000 items. Narrow the selection and try again.')); ?></p>
    <?php endif; ?>
    <section class="library-panel library-settings-summary" aria-labelledby="library-settings-heading">
        <div class="library-catalogue-header">
            <div>
                <h1 id="library-settings-heading"><?php p($l->t('Library settings')); ?></h1>
                <p class="library-muted"><?php p($l->t('Manage shelves, scans and reading apps for your account.')); ?></p>
            </div>
            <p class="library-settings-quick-actions">
                <a href="<?php p($_['catalogueUrl'] ?? ''); ?>" class="button secondary"><?php p($l->t('Back to catalogue')); ?></a>
                <?php if (!empty($_['adminSettingsUrl'])): ?><a href="<?php p($_['adminSettingsUrl']); ?>" class="button secondary"><?php p($l->t('Administration settings')); ?></a><?php endif; ?>
            </p>
        </div>
    </section>

    <nav class="library-settings-navigation" aria-label="<?php p($l->t('Library settings')); ?>">
        <a href="#library-settings-roots-heading"><?php p($l->t('Shelves and sharing')); ?></a>
        <a href="#library-scan-settings"><?php p($l->t('Scans and jobs')); ?></a>
        <?php if (!empty($_['readingApps'])): ?><a href="#library-reading-apps"><?php p($l->t('Reading apps')); ?></a><?php endif; ?>
        <a href="#library-settings-metadata-heading"><?php p($l->t('Metadata and covers')); ?></a>
        <a href="#library-settings-portability-heading"><?php p($l->t('Import and export')); ?></a>
        <a href="#library-indexed-files-heading"><?php p($l->t('Diagnostics')); ?></a>
    </nav>

    <div class="library-panel library-operation-status" data-library-operation-status data-running-text="<?php p($l->t('Settings operation in progress')); ?>" data-completed-text="<?php p($l->t('Scan completed')); ?>" data-failed-text="<?php p($l->t('Scan failed')); ?>" role="status" aria-live="polite" aria-atomic="true" hidden>
        <span class="icon-loading-small" aria-hidden="true"></span>
        <span data-library-operation-status-text><?php p($l->t('Settings operation in progress')); ?></span>
    </div>

    <?php if ($savedRoot !== null): ?>
        <div class="library-settings-success" role="status">
            <strong><?php p($l->t('Shelf saved')); ?></strong>
            <span><bdi class="library-bidi-human" dir="auto"><?php p((string)($savedRoot['label'] ?: $savedRoot['path'])); ?></bdi> — <?php p($l->t('Scan this shelf to add its books to the catalogue.')); ?></span>
            <a href="#library-root-<?php p((string)$savedRootId); ?>"><?php p($l->t('Go to shelf')); ?></a>
        </div>
    <?php endif; ?>

    <section class="library-panel library-settings-subsection library-settings-section-scan" id="library-scan-settings" aria-labelledby="library-scan-settings-title">
        <header class="library-settings-summary-row">
            <h2 id="library-scan-settings-title"><?php p($l->t('Scans and jobs')); ?></h2>
            <span class="library-settings-count-badge"><?php p($l->n('%n recent job', '%n recent jobs', count($scanJobHistory))); ?></span>
        </header>
        <div class="library-settings-action-strip">
            <form method="post" action="<?php p($_['scanRunUrl']); ?>" data-library-operation="scan-roots">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                <button type="submit"><?php p($l->t('Scan enabled shelves')); ?></button>
            </form>

        </div>
        <details class="library-settings-disclosure" id="library-settings-repair">
            <summary><?php p($l->t('Repair catalogue records')); ?></summary>
            <div class="library-settings-action-strip">
            <form method="post" action="<?php p($_['scanRetryMetadataErrorsUrl']); ?>" class="library-inline-form library-scan-retry-metadata-errors-form">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                <button type="submit"><?php p($l->t('Retry metadata errors')); ?> (<?php p((int)($fileStatusCounts['metadata_error'] ?? 0)); ?>)</button>
                <span data-library-help class="library-muted"><?php p($l->t('Only rows currently marked metadata_error are retried; unrelated indexed files are not marked missing.')); ?></span>
            </form>

            <form method="post" action="<?php p($_['scanRecheckMissingFilesUrl']); ?>" class="library-inline-form library-scan-recheck-missing-files-form">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                <button type="submit"><?php p($l->t('Recheck missing files')); ?> (<?php p((int)($fileStatusCounts['missing'] ?? 0)); ?>)</button>
                <span data-library-help class="library-muted"><?php p($l->t('Only rows currently marked as missing files are rechecked; unrelated indexed files are not marked missing.')); ?></span>
            </form>
        </div>
        </details>

        <section class="library-scan-schedule" aria-labelledby="library-scan-schedule-heading">
            <h3 id="library-scan-schedule-heading"><?php p($l->t('Automatic scans')); ?></h3>
            <form method="post" action="<?php p($_['scanScheduleUrl'] ?? ''); ?>" class="library-form">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                <label for="library-scan-interval"><?php p($l->t('Scan frequency')); ?></label>
                <select id="library-scan-interval" name="interval" aria-describedby="library-scan-schedule-help">
                    <option value="0" <?php if (($_['scanSchedule']['interval'] ?? 0) === 0) print_unescaped('selected'); ?>><?php p($l->t('Off')); ?></option>
                    <option value="3600" <?php if (($_['scanSchedule']['interval'] ?? 0) === 3600) print_unescaped('selected'); ?>><?php p($l->t('Every hour')); ?></option>
                    <option value="21600" <?php if (($_['scanSchedule']['interval'] ?? 0) === 21600) print_unescaped('selected'); ?>><?php p($l->t('Every 6 hours')); ?></option>
                    <option value="86400" <?php if (($_['scanSchedule']['interval'] ?? 0) === 86400) print_unescaped('selected'); ?>><?php p($l->t('Every day')); ?></option>
                </select>
                <p id="library-scan-schedule-help" data-library-help class="library-muted"><?php p($l->t('Scan enabled Library folders for new, changed and missing books, including changed OPF sidecars. Preserve your corrections and skip metadata extraction for unchanged files. The first run is due after the selected interval.')); ?></p>
                <p><?php p($l->t('Turning off the personal schedule cancels queued inherited scans. Explicit shelf schedules continue. Running scans finish unless you cancel them in scan history.')); ?> <a href="#library-scan-history"><?php p($l->t('Scan history')); ?></a></p>
                <button type="submit" class="button primary"><?php p($l->t('Save schedule')); ?></button>
            </form>
            <?php if (($_['scanSchedule']['nextRunAt'] ?? 0) > 0): ?>
                <p class="library-muted" role="status"><?php p($l->t('Next scan due:')); ?> <time datetime="<?php p(gmdate('c', $_['scanSchedule']['nextRunAt'])); ?>"><?php p(gmdate('Y-m-d H:i', $_['scanSchedule']['nextRunAt']) . ' UTC'); ?></time></p>
            <?php endif; ?>
            <?php if (!($_['scanScheduleCron'] ?? false)): ?>
                <p class="library-warning"><?php p($l->t('Reliable automatic scans need Nextcloud Cron. With other background modes, runs may be delayed. Ask your administrator to configure Cron.')); ?></p>
            <?php endif; ?>
        </section>

        <section class="library-scan-progress" aria-labelledby="library-scan-progress-heading" data-library-scan-state="<?php p((string)($latestScanJob['status'] ?? 'idle')); ?>" data-library-scan-progress-url="<?php p($_['scanProgressUrl']); ?>" data-library-scan-queued-text="<?php p($l->t('Queued — waiting for the Nextcloud background worker.')); ?>" data-library-scan-queued-warning-text="<?php p($l->t('This scan is still queued and no background worker has started it yet.')); ?>" data-library-scan-running-text="<?php p($l->t('Running — scan progress is updating.')); ?>" data-library-scan-stale-text="<?php p($l->t('Running, but progress is stale.')); ?>" data-library-scan-completed-text="<?php p($l->t('Scan completed')); ?>" data-library-scan-failed-text="<?php p($l->t('Scan failed')); ?>" data-library-scan-cancel-queued-text="<?php p($l->t('Cancel queued scan')); ?>" data-library-scan-cancel-running-text="<?php p($l->t('Cancel scan')); ?>" data-library-scan-status-queued="<?php p($l->t('Queued')); ?>" data-library-scan-status-running="<?php p($l->t('Running')); ?>" data-library-scan-status-completed="<?php p($l->t('Completed')); ?>" data-library-scan-status-failed="<?php p($l->t('Failed')); ?>">
            <div class="library-scan-progress-heading">
                <h3 id="library-scan-progress-heading"><?php p($l->t('Scan progress')); ?></h3>
                <?php if ($latestScanJob !== null): ?>
                    <span class="library-scan-state-badge" data-library-scan-state-badge><?php p(match ((string)($latestScanJob['status'] ?? '')) { 'queued' => $l->t('Queued'), 'running' => $l->t('Running'), 'completed' => $l->t('Completed'), 'failed' => $l->t('Failed'), default => (string)($latestScanJob['status'] ?? '') }); ?></span>
                <?php endif; ?>
            </div>
            <div class="library-scan-overview">
                <span><?php p($l->t('Publications currently in your catalogue')); ?></span>
                <strong data-library-total-publications><?php p((string)($_['totalPublications'] ?? 0)); ?></strong>
            </div>
            <?php if ($latestScanJob === null): ?>
                <p class="library-muted"><?php p($l->t('No scan job has run yet.')); ?></p>
            <?php else: ?>
                <p data-library-help class="library-muted"><?php p($l->t('Results below refer to the current or most recent scan.')); ?></p>
                <p><strong><?php p($l->t('Scan scope')); ?></strong> <bdi dir="auto" data-library-scan-scope-visible><?php p($scanScope($latestScanJob)); ?></bdi></p>
                <?php
                $formatScanTimestamp = static fn($value): string => $value !== null && $value !== '' ? date('Y-m-d H:i', (int)$value) : '—';
                $scanStatus = (string)($latestScanJob['status'] ?? '');
                $scanStateMessage = match (true) {
                    $scanStatus === 'queued' && ($latestScanJob['isQueuedTooLong'] ?? false) => $l->t('This scan is still queued and no background worker has started it yet.'),
                    $scanStatus === 'queued' => $l->t('Queued — waiting for the Nextcloud background worker.'),
                    $scanStatus === 'running' && ($latestScanJob['isStale'] ?? false) => $l->t('Running, but progress is stale.'),
                    $scanStatus === 'running' => $l->t('Running — scan progress is updating.'),
                    default => '',
                };
                ?>
                <div class="library-scan-activity" aria-hidden="true"><span></span></div>
                <p data-library-scan-state-message aria-live="polite"><?php p($scanStateMessage); ?></p>
                <section class="library-scan-completion-summary <?php if (in_array($scanStatus, ['completed', 'failed'], true)) p('library-scan-completion-summary--' . $scanStatus); ?>" data-library-scan-completion-summary aria-live="polite" <?php if (!in_array($scanStatus, ['completed', 'failed'], true)) print_unescaped('hidden'); ?>>
                        <h4 data-library-scan-completion-title><?php p(($latestScanJob['status'] ?? '') === 'failed' ? $l->t('Scan failed') : $l->t('Scan completed')); ?></h4>
                        <?php $scanResult = $latestScanJob; include __DIR__ . '/scan-result.php'; ?>
                        <p class="library-muted"><?php p($l->t('Finished at')); ?> <time data-library-scan-finished-at <?php if (($latestScanJob['finishedAt'] ?? null) !== null): ?>datetime="<?php p(date('c', (int)$latestScanJob['finishedAt'])); ?>"<?php endif; ?>><?php p($formatScanTimestamp($latestScanJob['finishedAt'] ?? null)); ?></time></p>
                </section>
                <span data-library-field="scanJobStatus" data-library-scan-status hidden><?php p((string)$latestScanJob['status']); ?></span>
                <dl class="library-scan-metrics">
                    <div><dt><?php p($l->t('Files indexed')); ?></dt><dd data-library-scan-files-indexed><?php p((string)$latestScanJob['filesIndexed']); ?></dd></div>
                    <div><dt><?php p($l->t('Error count')); ?></dt><dd data-library-scan-error-count><?php p((string)$latestScanJob['errorCount']); ?></dd></div>
                </dl>
                <details class="library-scan-job-details">
                    <summary><?php p($l->t('Job details')); ?></summary>
                    <dl>
                    <dt data-library-field="scanScope"><?php p($l->t('Scan scope')); ?></dt>
                    <dd data-library-scan-scope><?php p((string)($latestScanJob['scopeLabel'] ?? $latestScanJob['scopeType'] ?? 'all')); ?></dd>
                    <dt data-library-field="rootsTotal"><?php p($l->t('Shelves total')); ?></dt>
                    <dd data-library-scan-roots-total><?php p((string)$latestScanJob['rootsTotal']); ?></dd>
                    <dt data-library-field="durationSeconds"><?php p($l->t('Duration in seconds')); ?></dt>
                    <dd data-library-scan-duration-seconds><?php p((string)$latestScanJob['durationSeconds']); ?></dd>
                    <dt><?php p($l->t('Queued for')); ?></dt>
                    <dd><span data-library-scan-queued-seconds><?php p((string)($latestScanJob['queuedSeconds'] ?? 0)); ?></span> <?php p($l->t('seconds')); ?></dd>
                    <dt><?php p($l->t('Worker started at')); ?></dt>
                    <dd data-library-scan-run-started-at><?php p($formatScanTimestamp($latestScanJob['runStartedAt'] ?? null)); ?></dd>
                    <dt><?php p($l->t('Last progress at')); ?></dt>
                    <dd data-library-scan-last-progress-at><?php p($formatScanTimestamp($latestScanJob['lastProgressAt'] ?? null)); ?></dd>
                    <dt><?php p($l->t('Current path')); ?></dt>
                    <dd data-library-scan-current-path><?php p((string)($latestScanJob['currentPath'] ?? '—')); ?></dd>
                    </dl>
                </details>
                <p class="library-muted" data-library-scan-summary><?php p((string)($latestScanJob['summary'] ?? '')); ?></p>
                <section class="library-scan-changes-panel" data-library-scan-changes-panel aria-label="<?php p($l->t('Changes found')); ?>" <?php if ($scanStatus !== 'completed') print_unescaped('hidden'); ?>>
                        <div class="library-scan-changes-heading">
                            <div>
                                <h4><?php p($l->t('Changes found')); ?></h4>
                                <p data-library-help class="library-muted library-scan-changes-intro"><?php p($l->t('Library compared the scanned files with its catalogue index. Review anything that changed outside Library before forgetting missing rows.')); ?></p>
                            </div>
                            <span class="library-settings-count-badge"><?php p($l->t('safe review')); ?></span>
                        </div>
                        <dl class="library-scan-change-grid">
                            <div class="library-scan-change-card library-scan-change-card--attention">
                                <dt><?php p($l->t('Added')); ?></dt>
                                <dd data-library-scan-files-added><?php p((string)($latestScanJob['filesAdded'] ?? 0)); ?></dd>
                            </div>
                            <div class="library-scan-change-card library-scan-change-card--attention">
                                <dt><?php p($l->t('Moved, renamed or reconnected')); ?></dt>
                                <dd data-library-scan-paths-updated><?php p((string)($latestScanJob['pathsUpdated'] ?? 0)); ?></dd>
                            </div>
                            <div class="library-scan-change-card library-scan-change-card--calm">
                                <dt><?php p($l->t('Unchanged')); ?></dt>
                                <dd data-library-scan-files-unchanged><?php p((string)($latestScanJob['filesUnchanged'] ?? 0)); ?></dd>
                            </div>
                            <div class="library-scan-change-card library-scan-change-card--attention">
                                <dt><?php p($l->t('Missing')); ?></dt>
                                <dd data-library-scan-files-missing><?php p((string)($latestScanJob['filesMissing'] ?? 0)); ?></dd>
                            </div>
                            <div class="library-scan-change-card library-scan-change-card--attention">
                                <dt><?php p($l->t('Metadata errors')); ?></dt>
                                <dd data-library-scan-metadata-errors><?php p((string)($latestScanJob['metadataErrors'] ?? 0)); ?></dd>
                            </div>
                        </dl>
                        <p class="library-detail-actions library-scan-change-actions">
                            <a href="<?php p($_['scanChangedFilesUrl']); ?>" class="button secondary"><?php p($l->t('Review recently changed files')); ?></a>
                            <a href="<?php p($_['scanMissingFilesUrl']); ?>" class="button secondary"><?php p($l->t('Review files missing from disk')); ?></a>
                            <a href="<?php p($_['scanMetadataErrorsUrl']); ?>" class="button secondary"><?php p($l->t('Review metadata errors')); ?></a>
                            <a href="<?php p($_['scanMetadataErrorsExportUrl']); ?>" class="button secondary" data-library-metadata-errors-export <?php if (($latestScanJob['metadataErrors'] ?? 0) <= 0) print_unescaped('hidden'); ?>><?php p($l->t('Export metadata-error TSV')); ?></a>
                        </p>
                </section>
                <?php if (in_array(($latestScanJob['status'] ?? ''), ['queued', 'running'], true)): ?>
                    <form method="post" action="<?php p((string)$latestScanJob['cancelUrl']); ?>" class="library-inline-form library-scan-cancel-form" data-library-active-scan-cancel>
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                        <button type="submit" data-library-scan-cancel-button><?php p(($latestScanJob['status'] ?? '') === 'queued' ? $l->t('Cancel queued scan') : $l->t('Cancel scan')); ?></button>
                        <span data-library-help class="library-muted"><?php p($l->t('Cancel scan is available for queued or running jobs; running scans stop cooperatively at progress checkpoints.')); ?></span>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <details class="library-scan-history" id="library-scan-history" aria-labelledby="library-scan-history-heading" data-library-scan-history>
            <summary id="library-scan-history-heading"><?php p($l->t('Scan history')); ?></summary>
            <?php if (count($scanJobHistory) === 0): ?>
                <p class="library-muted"><?php p($l->t('No recent scan history yet.')); ?></p>
            <?php else: ?>
                <ol class="library-scan-history-list">
                    <?php foreach ($scanJobHistory as $historyJob): ?>
                        <li data-library-scan-history-job-id="<?php p((string)$historyJob['id']); ?>">
                            <details>
                                <summary class="library-scan-history-summary">
                                    <time datetime="<?php p(gmdate('c', (int)($historyJob['finishedAt'] ?? $historyJob['startedAt'] ?? 0))); ?>"><?php p(($historyJob['finishedAt'] ?? $historyJob['startedAt'] ?? 0) ? date('Y-m-d H:i', (int)($historyJob['finishedAt'] ?? $historyJob['startedAt'])) : '—'); ?></time>
                                    <span><?php p($scanScope($historyJob)); ?></span>
                                    <strong data-library-history-status><?php p($scanStates[$historyJob['status']] ?? (string)$historyJob['status']); ?></strong>
                                    <span data-library-history-duration data-template="<?php p($l->t('%s seconds', ['__duration__'])); ?>"><?php p($l->t('%s seconds', [(string)$historyJob['durationSeconds']])); ?></span>
                                </summary>
                            <dl>
                                <dt data-library-field="historyScanJobStatus"><?php p($l->t('Scan job status')); ?></dt>
                                <dd><?php p((string)$historyJob['status']); ?></dd>
                                <dt data-library-field="historyScanScope"><?php p($l->t('Scan scope')); ?></dt>
                                <dd><?php p($scanScope($historyJob)); ?></dd>
                                <dt data-library-field="historyFilesIndexed"><?php p($l->t('Files indexed')); ?></dt>
                                <dd><?php p((string)$historyJob['filesIndexed']); ?></dd>
                                <dt data-library-field="historyErrorCount"><?php p($l->t('Error count')); ?></dt>
                                <dd><?php p((string)$historyJob['errorCount']); ?></dd>
                                <dt data-library-field="historyDurationSeconds"><?php p($l->t('Duration in seconds')); ?></dt>
                                <dd><?php p((string)$historyJob['durationSeconds']); ?></dd>
                            </dl>
                            <?php $scanResult = $historyJob; include __DIR__ . '/scan-result.php'; ?>
                            <?php if (($historyJob['summary'] ?? '') !== ''): ?>
                                <p class="library-muted"><?php p((string)$historyJob['summary']); ?></p>
                            <?php endif; ?>
                            <?php if (in_array(($historyJob['status'] ?? ''), ['queued', 'running'], true)): ?>
                                <form method="post" action="<?php p((string)$historyJob['cancelUrl']); ?>" class="library-inline-form library-scan-cancel-form">
                                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                    <button type="submit"><?php p(($historyJob['status'] ?? '') === 'queued' ? $l->t('Cancel queued scan') : $l->t('Cancel scan')); ?></button>
                                </form>
                            <?php endif; ?>
                            </details>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </details>
            <details class="library-settings-disclosure" id="library-settings-jobs">
            <summary><?php p($l->t('Background jobs')); ?></summary>
            <?php include __DIR__ . '/background-jobs.php'; ?>
        </details>
    </section>

    <details class="library-panel library-settings-section library-settings-section-roots" open aria-labelledby="library-settings-roots-heading">
        <summary id="library-settings-roots-heading" class="library-settings-summary-row">
            <?php p($l->t('Shelves and sharing')); ?>
            <span class="library-settings-count-badge"><?php p($l->n('%n shelf', '%n shelves', count($roots))); ?></span>
        </summary>
        <p><a class="library-text-link" href="<?php p((string)$_['sharedLibrariesUrl']); ?>"><?php p($l->t('Manage shared libraries')); ?></a></p>
        <details class="library-add-shelf-card library-settings-disclosure"<?php if (!$roots) print_unescaped(' open'); ?>>
            <summary><?php p($l->t('Add a shelf')); ?></summary>
            <p data-library-help class="library-muted"><?php p($l->t('Point Library at a Nextcloud folder; it becomes a browsable shelf after scanning.')); ?></p>
            <form method="post" action="<?php p($_['rootSaveUrl']); ?>" class="library-form library-add-shelf-form" data-library-operation="save-root">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                <div class="library-folder-path-field">
                    <label>
                        <?php p($l->t('Folder path')); ?>
                        <input type="text" name="path" value="" placeholder="<?php p($l->t('/Media/Books')); ?>" aria-describedby="library-new-root-path-help" required />
                    </label>
                    <button type="button" class="button secondary library-folder-picker-button" data-library-folder-picker data-picker-title="<?php p($l->t('Choose a folder for this Library shelf')); ?>" data-picker-error="<?php p($l->t('Could not open the folder picker. Enter the path manually.')); ?>" hidden><?php p($l->t('Choose folder')); ?></button>
                    <p data-library-help id="library-new-root-path-help" class="library-muted library-folder-path-help"><?php p($l->t('Choose a folder from Nextcloud Files, or enter its path manually.')); ?></p>
                </div>
                <label>
                    <?php p($l->t('Label')); ?>
                    <input type="text" name="label" value="" placeholder="<?php p($l->t('Books, comics, manuals…')); ?>" />
                </label>
                <button type="submit" class="button primary"><?php p($l->t('Save shelf')); ?></button>
            </form>
        </details>

        <?php if (count($roots) === 0): ?>
            <section class="library-getting-started" aria-label="<?php p($l->t('Getting started')); ?>">
                <h3><?php p($l->t('Getting started')); ?></h3>
                <ol>
                    <li><?php p($l->t('Add one folder path that already exists in Nextcloud Files.')); ?></li>
                    <li><?php p($l->t('Scan the shelf after saving it.')); ?></li>
                    <li><?php p($l->t('Browse covers, open Details, then correct metadata only where needed.')); ?></li>
                    <li><?php p($l->t('Ask your administrator for a full Nextcloud database and data-directory backup before moving or uninstalling.')); ?></li>
                </ol>
            </section>
            <p class="library-muted"><?php p($l->t('No shelves yet. Add a folder to start your library.')); ?></p>
        <?php else: ?>
            <label class="library-settings-shelf-filter" hidden><?php p($l->t('Search shelves')); ?><input type="search" data-library-shelf-filter></label>
            <p data-library-shelf-empty role="status" hidden><?php p($l->t('No shelves match this search.')); ?></p>
            <ul class="library-root-list" role="list" aria-label="<?php p($l->t('Shelves')); ?>">
                <?php foreach ($roots as $root): ?>
                    <li class="library-root-card" data-library-shelf-row id="library-root-<?php p((string)$root['id']); ?>">
                        <details class="library-settings-shelf-actions">
                            <summary class="library-shelf-summary">
                                <span class="library-shelf-identity" data-library-shelf-identity>
                                    <strong><bdi class="library-bidi-human" dir="auto"><?php p((string)($root['label'] ?: $root['path'])); ?></bdi></strong>
                                    <?php if ($root['label'] !== $root['path']): ?><small><bdi class="library-bidi-machine" dir="ltr"><?php p((string)$root['path']); ?></bdi></small><?php endif; ?>
                                </span>
                                <span class="library-shelf-facts">
                                    <span><small><?php p($l->t('Status')); ?></small><?php p($root['enabled'] ? $l->t('Enabled') : $l->t('Disabled')); ?></span>
                                    <span><small><?php p($l->t('Publications')); ?></small><?php p((int)$root['publicationCount']); ?></span>
                                    <span><small><?php p($l->t('Last scan')); ?></small><?php p($root['lastScanAt'] ? date('Y-m-d H:i', $root['lastScanAt']) : '—'); ?></span>
                                </span>
                                <span class="library-shelf-actions-label"><?php p($l->t('Shelf settings')); ?></span>
                            </summary>
                            <div class="library-shelf-action-body">
                                <section class="library-shelf-convention" aria-labelledby="library-convention-<?php p($root['id']); ?>">
                                    <h3 id="library-convention-<?php p($root['id']); ?>"><?php p($l->t('Filing convention')); ?></h3>
                                    <p><strong><bdi><?php p($root['filingConventionName'] ?? $l->t('Use existing filing settings')); ?></bdi></strong></p>
                                    <?php if (!empty($root['filingConventionName'])): ?>
                                        <p><?php p($l->t('Example destination')); ?> ·
                                            <bdi><?php p(isset($root['examplePath']) ? rtrim($root['path'], '/') . '/' . $root['examplePath'] : $l->t('The example book is missing a required filing value.')); ?></bdi>
                                        </p>
                                        <p><?php p($l->t('Administrators assign conventions. Eligible later changes use this layout. To apply it to existing books, review the count in Shelf sync and start a rollout.')); ?></p>
                                    <?php endif; ?>
                                    <?php if (isset($_['conventionOptions'])): ?>
                                        <form method="post" class="library-root-card-actions" action="<?php p($_['conventionAssignUrl']); ?>">
                                            <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                                            <input type="hidden" name="action" value="assign">
                                            <input type="hidden" name="root" value="<?php p($root['id']); ?>">
                                            <input type="hidden" name="fromShelf" value="<?php p($root['id']); ?>">
                                            <input type="hidden" name="generation" value="<?php p($root['filingGeneration']); ?>">
                                            <label><?php p($l->t('Filing convention')); ?>
                                                <select name="assignment">
                                                    <option value="0:0"><?php p($l->t('Use existing filing settings')); ?></option>
                                                    <?php foreach ($_['conventionOptions'] as $rule): ?>
                                                        <option value="<?php p($rule['id'].':'.$rule['revision']); ?>" <?php if ((int)$rule['id'] === $root['filingConventionId']) print_unescaped('selected'); ?>><?php p($rule['name']); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </label>
                                            <button type="submit"><?php p($l->t('Assign convention')); ?></button>
                                            <a class="library-text-link" href="<?php p($root['conventionsUrl']); ?>">
                                                <?php p(!empty($root['filingConventionName']) ? $l->t('Edit convention') : $l->t('Manage shelf conventions')); ?>
                                            </a>
                                        </form>
                                        <?php if ((int)filter_input(INPUT_GET, 'assignedShelf', FILTER_VALIDATE_INT) === (int)$root['id']): ?>
                                            <p role="status"><?php p($l->t('Shelf assignment saved.')); ?></p>
                                        <?php endif; ?>
                                        <?php if ((int)filter_input(INPUT_GET, 'savedConventionShelf', FILTER_VALIDATE_INT) === (int)$root['id']): ?>
                                            <p role="status"><?php p($l->t('Convention saved.')); ?></p>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </section>
                                <?php include __DIR__.'/shelf-automation.php'; ?>
                                <?php if ($root['enabled']): ?><a href="<?php p($root['syncUrl']); ?>"><?php p($l->t('Shelf sync')); ?></a><?php endif; ?>
                                <?php if ($root['enabled']): ?><a href="<?php p($root['rootShareUrl']); ?>"><?php p($l->t('Share shelf')); ?></a><?php endif; ?>
                                <details class="library-root-edit-details">
                                    <summary><?php p($l->t('Edit shelf')); ?></summary>
                                    <form method="post" action="<?php p($root['rootUpdateUrl']); ?>" class="library-form library-root-edit-form">
                                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                        <div class="library-folder-path-field">
                                            <label>
                                                <?php p($l->t('Folder path')); ?>
                                                <input type="text" name="path" value="<?php p((string)$root['path']); ?>" aria-describedby="library-root-path-help-<?php p((string)$root['id']); ?>" />
                                            </label>
                                            <button type="button" class="button secondary library-folder-picker-button" data-library-folder-picker data-picker-title="<?php p($l->t('Choose a folder for this Library shelf')); ?>" data-picker-error="<?php p($l->t('Could not open the folder picker. Enter the path manually.')); ?>" hidden><?php p($l->t('Choose folder')); ?></button>
                                            <p data-library-help id="library-root-path-help-<?php p((string)$root['id']); ?>" class="library-muted library-folder-path-help"><?php p($l->t('Choose a folder from Nextcloud Files, or edit its path manually.')); ?></p>
                                        </div>
                                        <label>
                                            <?php p($l->t('Label')); ?>
                                            <input type="text" name="label" value="<?php p((string)($root['label'] ?? '')); ?>" />
                                        </label>
                                        <button type="submit" class="button secondary"><?php p($l->t('Save shelf')); ?></button>
                                    </form>
                                </details>
                                <div class="library-root-card-actions">
                                    <form method="post" action="<?php p($root['rootScanUrl']); ?>" class="library-inline-form" data-library-operation="scan-root">
                                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                        <button type="submit" class="button secondary"><?php p($l->t('Scan this shelf')); ?></button>
                                    </form>
                                    <form method="post" action="<?php p($root['rootToggleUrl']); ?>" class="library-inline-form">
                                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                        <input type="hidden" name="enabled" value="<?php p($root['enabled'] ? '0' : '1'); ?>" />
                                        <button type="submit" class="button secondary"><?php p($root['enabled'] ? $l->t('Disable shelf') : $l->t('Enable shelf')); ?></button>
                                    </form>
                                </div>
                                <details class="library-root-danger-zone">
                                    <summary><?php p($l->t('Danger zone')); ?></summary>
                                    <section class="library-root-recovery-checklist" aria-label="<?php p($l->t('Shelf removal checklist')); ?>">
                                        <p class="library-muted"><strong><?php p($l->t('Before removing this shelf')); ?></strong></p>
                                        <ul>
                                            <li><?php p($l->t('Export corrected metadata if you want to keep manual corrections outside this app database.')); ?></li>
                                            <li><?php p($l->t('Keep a full Nextcloud database and data-directory backup for exact recovery of lists, author and series edits, and portraits.')); ?></li>
                                            <li><?php p($l->t('Re-add the same folder path and scan it again to rebuild catalogue rows from source files.')); ?></li>
                                            <li><?php p($l->t('The source files from Nextcloud Files are not deleted by this action.')); ?></li>
                                        </ul>
                                    </section>
                                    <form method="post" action="<?php p($root['rootDeleteUrl']); ?>" class="library-inline-form library-root-delete-form">
                                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                        <label>
                                            <?php p($l->t('Type DELETE to confirm')); ?>
                                            <input type="text" name="confirmDeleteText" placeholder="<?php p($l->t('DELETE')); ?>" autocomplete="off" />
                                        </label>
                                        <button type="submit" class="button secondary"><?php p($l->t('Remove shelf')); ?></button>
                                    </form>
                                    <p class="library-muted"><?php p($l->t('Removing a shelf removes its catalogue entries. Source files in Nextcloud Files are kept.')); ?></p>
                                </details>
                            </div>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </details>

    <?php foreach (($_['providerKeys'] ?? []) as $section => $provider): ?>
        <?php if (!$provider['enabled'] && !$provider['configured']) continue;
        $google = $section === 'googlebooks';
        $label = $google ? $l->t('Google Books API key') : $l->t('Personal Comic Vine key'); ?>
        <section id="library-<?php p($section); ?>-key" class="library-panel">
            <h2><?php p($label); ?></h2>
            <?php if ($google): ?>
                <p><?php p($l->t('Google Books receives the ISBN or the title and author you search for. Library allows 1,000 requests per key per Pacific calendar day.')); ?></p>
                <p><?php p($l->t('In your Google Cloud project, enable the Books API and create an API key.')); ?>
                    <a href="https://developers.google.com/books/docs/v1/using" rel="noreferrer"><?php p($l->t('Google Books API guide')); ?></a> ·
                    <a href="https://console.cloud.google.com/apis/api/books.googleapis.com/quotas" rel="noreferrer"><?php p($l->t('View project quota in Google Cloud')); ?></a></p>
            <?php else: ?>
            <p><?php p($l->t('For non-commercial use. A search sends the series name or the selected run and issue number to Comic Vine.')); ?>
                <a href="https://comicvine.gamespot.com/api/" rel="noreferrer"><?php p($l->t('Comic Vine API terms and key')); ?></a></p>
            <?php endif; ?>
            <?php if (filter_input(INPUT_GET, 'providerKey') === 'error' && filter_input(INPUT_GET, 'keySection') === $section): ?><p role="alert"><?php p($l->t('The key could not be updated.')); ?></p><?php endif; ?>
            <?php if ($provider['enabled']): ?>
                <form method="post" action="<?php p($provider['url']); ?>">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                    <input type="hidden" name="action" value="store">
                    <label><?php p($label); ?><input type="password" name="apiKey" maxlength="<?php p($google ? 256 : 128); ?>" autocomplete="new-password" required></label>
                    <button type="submit"><?php p($provider['configured'] ? $l->t('Replace key') : $l->t('Store key')); ?></button>
                </form>
            <?php endif; ?>
            <?php if ($provider['configured']): ?>
                <form method="post" action="<?php p($provider['url']); ?>">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                    <input type="hidden" name="action" value="remove">
                    <button type="submit"><?php p($l->t('Remove key')); ?></button>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

    <?php if (!empty($_['readingApps'])): ?>
        <?php (static function (array $_, $l): void { include __DIR__ . '/settings-reading-apps.php'; })($_['readingApps'], $l); ?>
    <?php endif; ?>

    <details class="library-panel library-settings-section library-settings-section-metadata" aria-labelledby="library-settings-metadata-heading">
        <summary id="library-settings-metadata-heading" class="library-settings-summary-row"><?php p($l->t('Metadata and covers')); ?></summary>
        <form method="post" action="<?php p($_['syncManualEditsUrl'] ?? ''); ?>">
            <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
            <label><input type="checkbox" name="enabled" value="1" <?php if (!empty($_['syncManualEdits'])) print 'checked'; ?>> <?php p($l->t('Also write my edits to supported book files')); ?></label>
            <p><?php p($l->t('This preference starts future saves on shelves using personal settings. A shelf policy or a choice for one save can change the outcome. Queued and running writes continue, and completed writes stay in the files.')); ?> <a href="<?php p(($_['catalogueUrl'] ?? '').'?fileSyncHistory=1'); ?>"><?php p($l->t('Recent file syncs')); ?></a> · <a href="#library-settings-jobs"><?php p($l->t('Background jobs')); ?></a></p>
            <button type="submit"><?php p($l->t('Save preference')); ?></button>
        </form>
        <p data-library-help class="library-muted"><?php p($l->t('Metadata review and cover maintenance are available from publication details and Review.')); ?></p>
    <section class="library-duplicate-settings" aria-labelledby="library-duplicate-settings-heading">
        <h3 id="library-duplicate-settings-heading"><?php p($l->t('Automatic duplicate suggestions')); ?></h3>
        <p data-library-help class="library-muted"><?php p($l->t('Build a private metadata index in the background. Suggestions check the whole library without reading book contents.')); ?></p>
        <form method="post" action="<?php p($_['duplicateSettingsUrl'] ?? ''); ?>" class="library-duplicate-settings-form">
            <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
            <label class="library-duplicate-switch">
                <input type="checkbox" name="enabled" value="1" <?php if ($_['duplicateSuggestions'] ?? false) print_unescaped('checked'); ?>>
                <span class="library-duplicate-switch-track" aria-hidden="true"></span>
                <span><?php p($l->t('Show possible duplicates while browsing')); ?></span>
            </label>
            <button type="submit" class="button primary"><?php p($l->t('Save')); ?></button>
        </form>
    </section>
    </details>

    <details class="library-panel library-settings-section library-settings-section-portability" aria-labelledby="library-settings-portability-heading">
        <summary id="library-settings-portability-heading" class="library-settings-summary-row">
            <?php p($l->t('Import and export')); ?>
        </summary>
        <p class="library-detail-actions">
            <a href="<?php p($_['metadataExportUrl']); ?>" class="button secondary"><?php p($l->t('Export corrected metadata')); ?></a>
            <a href="<?php p($_['metadataSidecarManifestUrl']); ?>" class="button secondary"><?php p($l->t('Export sidecar manifest')); ?></a>
            <a href="<?php p($_['metadataSidecarBundleUrl']); ?>" class="button secondary"><?php p($l->t('Export sidecar ZIP')); ?></a>
        </p>
        <p class="library-warning"><?php p($l->t('These exports contain corrected book metadata only. They do not back up reading lists, author or series identities, biographies, portraits, or operation history. For full recovery, back up Nextcloud’s database and data directory together.')); ?></p>
        <p data-library-help class="library-muted"><?php p($l->t('The sidecar manifest lists suggested .library.json paths for corrected metadata. Export sidecar ZIP downloads those JSON sidecars as a reviewable archive; neither export writes sidecar files into source folders.')); ?></p>

        <form method="post" action="<?php p($_['metadataImportPreviewUrl']); ?>" class="library-form library-metadata-import-preview-form">
            <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
            <label>
                <?php p($l->t('Preview metadata import')); ?>
                <textarea name="metadataJson" rows="6" placeholder="<?php p($l->t('Paste a Library corrected metadata JSON export here.')); ?>"></textarea>
            </label>
            <p class="library-muted"><?php p($l->t('No changes are written during preview. Use Apply metadata import only after reviewing the preview output.')); ?> <strong><?php p($l->t('Apply metadata import')); ?></strong></p>
            <button type="submit" class="button primary library-localization-long-control"><?php p($l->t('Preview metadata import')); ?></button>
        </form>

        <div id="library-curation-archives" data-library-curation-archives data-request-token="<?php p($_['requesttoken'] ?? ''); ?>"></div>
    </details>

    <details class="library-panel library-settings-section library-settings-section-diagnostics" aria-labelledby="library-indexed-files-heading">
        <summary id="library-indexed-files-heading" class="library-settings-summary-row">
            <?php p($l->t('Diagnostics')); ?>
            <span class="library-settings-count-badge"><?php p($l->n('%n file', '%n files', (int)($fileStatusCounts['total'] ?? 0))); ?></span>
        </summary>
        <h3><?php p($l->t('Current catalogue health')); ?></h3>
        <p class="library-muted"><?php p($l->t('Catalogue totals as of %s', [gmdate('Y-m-d H:i T', (int)($_['healthMeasuredAt'] ?? time()))])); ?></p>
        <dl class="library-diagnostics-metrics"><div><dt><?php p($l->t('Indexed')); ?></dt><dd><?php p((string)($fileStatusCounts['indexed'] ?? 0)); ?></dd></div><div><dt><?php p($l->t('Missing')); ?></dt><dd><?php p((string)($fileStatusCounts['missing'] ?? 0)); ?></dd></div><div><dt><?php p($l->t('Metadata errors')); ?></dt><dd><?php p((string)($fileStatusCounts['metadata_error'] ?? 0)); ?></dd></div></dl>
        <p class="library-detail-actions">
            <?php if (($fileStatusCounts['missing'] ?? 0) > 0): ?><a class="button secondary" href="<?php p($_['scanMissingFilesUrl']); ?>"><?php p($l->t('Review files missing from disk')); ?></a><?php endif; ?>
            <?php if (($fileStatusCounts['metadata_error'] ?? 0) > 0): ?><a class="button secondary" href="<?php p($_['scanMetadataErrorsUrl']); ?>"><?php p($l->t('Review metadata errors')); ?></a><?php endif; ?>
            <a class="button secondary" href="<?php p($_['diagnosticsExportUrl']); ?>"><?php p($l->t('Download diagnostics')); ?></a><?php if (($fileStatusCounts['metadata_error'] ?? 0) > 0): ?> <a class="button secondary" href="<?php p($_['scanMetadataErrorsExportUrl']); ?>"><?php p($l->t('Export metadata-error TSV')); ?></a><?php else: ?> <span class="library-muted"><?php p($l->t('No metadata errors to export.')); ?></span><?php endif; ?></p>
    </details>
</div>
