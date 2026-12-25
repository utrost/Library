<dl class="library-scan-metrics" data-library-scan-result data-unknown="<?php p($l->t('Not recorded')); ?>" <?php if ($scanResult['status'] !== 'completed') print_unescaped('hidden'); ?>>
    <div><dt><?php p($l->t('New books')); ?></dt><dd data-outcome="filesAdded"><?php p($scanResult['filesAdded'] ?? $l->t('Not recorded')); ?></dd></div>
    <div><dt><?php p($l->t('Moved, renamed or reconnected')); ?></dt><dd data-outcome="pathsUpdated"><?php p($scanResult['pathsUpdated'] ?? $l->t('Not recorded')); ?></dd></div>
    <div><dt><?php p($l->t('Missing')); ?></dt><dd data-outcome="filesMissing"><?php p($scanResult['filesMissing'] ?? $l->t('Not recorded')); ?></dd></div>
    <div><dt><?php p($l->t('Books with metadata errors')); ?></dt><dd data-outcome="metadataErrors"><?php p($scanResult['metadataErrors'] ?? $l->t('Not recorded')); ?></dd></div>
    <div><dt><?php p($l->t('Unsupported archives')); ?></dt><dd data-outcome="unsupportedArchives"><?php p($scanResult['unsupportedArchives'] ?? $l->t('Not recorded')); ?></dd></div>
</dl>
<details data-library-scan-error-files data-file-base="<?php p($_['scanFileBaseUrl']); ?>" <?php if (empty($scanResult['errorSamples'])) print_unescaped('hidden'); ?>>
    <summary><?php p($l->t('Example files with metadata errors')); ?></summary>
    <ul>
        <?php foreach ($scanResult['errorSamples'] ?? [] as $sample): ?>
            <li><a href="<?php p($_['scanFileBaseUrl'] . (int)$sample['fileId']); ?>"><?php p($sample['name']); ?></a></li>
        <?php endforeach; ?>
    </ul>
</details>
