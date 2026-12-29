<?php
$intervals = [0=>$l->t('Manual only'),3600=>$l->t('Every hour'),21600=>$l->t('Every 6 hours'),86400=>$l->t('Every day')];
$override = $root['scanInterval'] ?? null;
$effective = $override ?? ($_['scanSchedule']['interval'] ?? 0);
$due = ($root['scanDueAt'] ?? 0) ?: ($override === null ? ($_['scanSchedule']['nextRunAt'] ?? 0) : 0);
$modes = ['legacy'=>$l->t('Use personal settings'),'catalogue'=>$l->t('Catalogue only'),'export'=>$l->t('Write catalogue changes to book files'),'import'=>$l->t('Import changes from files'),'two-way'=>$l->t('Sync supported fields both ways')];
$modes['embedded-import']=$modes['import'].' · EPUB, PDF, CBZ, CBR';
$modes['embedded-two-way']=$modes['two-way'].' · EPUB, PDF, CBZ, CBR';
$modes['import'].=' · EPUB, PDF, OPF';
$modes['two-way'].=' · EPUB, PDF, OPF';
?>
<form method="post" action="<?php p($_['scanScheduleUrl'] ?? ''); ?>">
    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
    <input type="hidden" name="rootId" value="<?php p($root['id']); ?>">
    <label><?php p($l->t('Scan frequency for %s',[$root['label'] ?: $root['path']])); ?>
        <select name="interval"><option value="inherit" <?php if ($override === null) print 'selected'; ?>><?php p($l->t('Use personal schedule')); ?></option>
        <?php foreach ($intervals as $seconds=>$label): ?><option value="<?php p($seconds); ?>" <?php if ($override === $seconds) print 'selected'; ?>><?php p($label); ?></option><?php endforeach; ?>
        </select>
    </label>
    <button type="submit"><?php p($l->t('Save shelf schedule')); ?></button>
    <p><?php p($l->t('Effective scan frequency')); ?> · <?php p($root['enabled'] ? $intervals[$effective] : $l->t('Shelf disabled')); ?>
    <?php if ($root['enabled'] && $effective && $due): ?> · <?php p($l->t('Eligible from %s',[gmdate('Y-m-d H:i',$due).' UTC'])); ?><?php endif; ?>
    <a href="#library-scan-interval"><?php p($l->t('Personal scan schedule')); ?></a></p>
    <p><?php p($l->t('Changing this schedule replaces queued scheduled work for this shelf. Running scans finish. The worker starts eligible scans when available.')); ?>
    <a href="#library-scan-history"><?php p($l->t('Scan history')); ?></a></p>
</form>
<p><strong><?php p($l->t('Metadata')); ?></strong> · <?php p($modes[$root['syncMode'] ?? 'legacy']); ?>
<?php if (($root['syncMode'] ?? 'legacy') === 'legacy'): ?> · <a href="#library-settings-metadata-heading"><?php p(!empty($_['syncManualEdits']) ? $l->t('Personal preference: write eligible edits') : $l->t('Personal preference: catalogue only')); ?></a><?php endif; ?></p>
<p><?php p($l->t('File writes require supported, writable storage. Read-only files can still be catalogued.')); ?></p>
<?php foreach ($root['namingRules'] ?? [] as $rule): ?>
<p><a href="<?php p($_['catalogueUrl'].'?namingRun='.rawurlencode($rule['id'])); ?>"><?php p($l->t('Magazine naming rule')); ?></a> · <?php p($l->t('Applies catalogue changes to future imports matching this search.')); ?>
<bdi><?php p(implode(' · ',array_filter([$rule['spec']['filename'],$rule['spec']['groupLabel'] ?? '',...array_map(static fn($k,$v)=>$k.' = '.(is_array($v)?implode(', ',$v):$v),array_keys($rule['spec']['filters']),$rule['spec']['filters'])]))); ?></bdi></p>
<?php endforeach; ?>
<?php if (!empty($root['genrePrefills'])): ?><p><?php p($l->t('Remembered in Incoming books. These genres suggest this destination at the next move preview. Confirm each move separately.')); ?> <bdi><?php p(implode(', ',$root['genrePrefills'])); ?></bdi> <a href="<?php p($_['catalogueUrl'].'?curation=1&curationTab=inbox&inboxFilter=done'); ?>"><?php p($l->t('File reviewed books shown')); ?></a></p><?php endif; ?>
