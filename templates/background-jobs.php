<?php
$catalogue = $_['catalogueUrl'] ?? '';
$jobs = [
    'scans' => [$l->t('Shelf scans'), $l->t('Finds new, changed and missing files in your shelves.'), '#library-scan-progress-heading', $l->t('Scan and repair')],
    'authors' => [$l->t('Author linking'), $l->t('Links book credits to author profiles.'), $catalogue . '?authors=1', $l->t('Open Authors')],
    'series' => [$l->t('Series linking'), $l->t('Links books to their series and reading order.'), $catalogue . '?series=1', $l->t('Open Series')],
];
?>
<section class="library-panel" id="library-background-jobs" aria-labelledby="library-jobs-heading"
    data-jobs-url="<?php p($_['backgroundJobsUrl'] ?? ''); ?>"
    data-never="<?php p($l->t('No run recorded yet')); ?>"
    data-no-progress="<?php p($l->t('No progress recorded yet')); ?>"
    data-discovering="<?php p($l->t('Total still being discovered')); ?>"
    data-disconnected="<?php p($l->t('Could not refresh job status.')); ?>"
    data-updated="<?php p($l->t('Last successful refresh')); ?>">
    <h3 id="library-jobs-heading"><?php p($l->t('Background jobs')); ?></h3>
    <p><?php p($l->t('Nextcloud runs these jobs in the background. Counts and progress below are for your library.')); ?></p>
    <div class="library-job-grid">
        <?php foreach ($jobs as $key => [$title, $purpose, $url, $action]): ?>
        <section data-job="<?php p($key); ?>" aria-labelledby="library-job-<?php p($key); ?>">
            <h4 id="library-job-<?php p($key); ?>"><?php p($title); ?></h4>
            <p><?php p($purpose); ?></p>
            <dl>
                <?php foreach ([
                    'remaining' => $key === 'scans' ? $l->t('Files remaining') : $l->t('Books remaining'),
                    'failed' => $l->t('Failures'),
                    'lastWorkerRun' => $l->t('Last worker run'),
                    'processed' => $key === 'scans' ? $l->t('Your files processed this run') : $l->t('Your books processed this run'),
                    'lastProgress' => $l->t('Last progress for your account'),
                ] as $field => $label): ?>
                    <dt><?php p($label); ?></dt><dd data-field="<?php p($field); ?>">—</dd>
                <?php endforeach; ?>
            </dl>
            <p data-job-failure hidden><?php p($key === 'scans' ? $l->t('Inspect the scan details and retry the affected files.') :
                ($key === 'authors' ? $l->t('Ask your administrator to retry with your Nextcloud user ID.') : $l->t('Ask your administrator to check the series linking errors in the server log.'))); ?>
                <?php if ($key === 'authors'): ?><code><?php p('occ library:authors:migrate USER_ID --retry-failed --run'); ?></code><?php endif; ?>
            </p>
            <a href="<?php p($url); ?>"><?php p($action); ?></a>
        </section>
        <?php endforeach; ?>
    </div>
    <?php if (!empty($_['adminSettingsUrl'])): ?>
        <p><a class="library-text-link" href="<?php p($_['adminSettingsUrl']); ?>"><?php p($l->t('Server-wide worker intervals')); ?></a></p>
    <?php endif; ?>
    <button type="button" data-refresh><?php p($l->t('Refresh')); ?></button>
    <span data-connection role="status"></span>
</section>
