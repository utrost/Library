<?php
declare(strict_types=1);
style('library','shelf-sync');
$hidden = static function (string $key, string $value): void { ?>
    <input type="hidden" name="<?php p($key); ?>" value="<?php p($value); ?>">
<?php };
$form = static function (string $action) use ($hidden, $_): void {
    $hidden('requesttoken', $_['requestToken']);
    $hidden('version', $_['version']);
    $hidden('action', $action);
};
?>
<div id="app-content"><main class="library-sync-page">
<h1><?php p($l->t('Edition formats')); ?></h1>
<?php if ($_['status'] === 404): ?><p><?php p($l->t('Book unavailable')); ?></p>
<?php else: ?>
<a href="<?php p($_['catalogue'].'?details='.$_['item']); ?>"><?php p($l->t('Book details')); ?></a>
<?php if ($_['status'] === 409): ?><p role="alert"><?php p($l->t('A format changed or is unavailable. Review the current selection.')); ?></p><?php endif; ?>
<?php if ($_['status'] === 422): ?><p role="alert"><?php p($l->t('Check the selected field and value.')); ?></p><?php endif; ?>
<ul><?php foreach ($_['members'] as $id=>$book): ?><li>
<?php if ($book !== null): ?><a href="<?php p($_['catalogue'].'?details='.$id); ?>"><bdi><?php p($book['title']); ?></bdi></a>
<bdi><?php p($book['cachedPath']); ?></bdi>
<?php else: p($l->t('Book unavailable')); endif; ?>
<?php if ($_['edition'] !== null): ?><form action="<?php p($_['url']); ?>" method="post">
<?php $form('unlink'); $hidden('other', (string)$id); ?><button type="submit"><?php p($l->t('Unlink format')); ?></button></form><?php endif; ?>
</li><?php endforeach; ?></ul>
<h2><?php p($l->t('Link another format')); ?></h2>
<form action="<?php p($_['url']); ?>" method="get">
<label><?php p($l->t('Title or file path')); ?> <input name="q" maxlength="255" required value="<?php p($_['query']); ?>"></label>
<button type="submit"><?php p($l->t('Search')); ?></button></form>
<?php if ($_['query'] !== '' && !$_['candidates']): ?><p><?php p($l->t('No matching formats')); ?></p><?php endif; ?>
<?php foreach ($_['candidates'] as $candidate): ?><form action="<?php p($_['url']); ?>" method="post">
<?php $form('link'); $hidden('other', (string)$candidate['id']); $hidden('candidateRevision', $candidate['metadataRevision']); ?>
<bdi><?php p($candidate['title']); ?></bdi> · <bdi><?php p($candidate['cachedPath']); ?></bdi>
<button type="submit"><?php p($l->t('Link format')); ?></button></form><?php endforeach; ?>
<?php if ($_['edition'] !== null): ?>
<h2><?php p($l->t('Shared bibliographic corrections')); ?></h2>
<p><?php p($l->t('Apply a catalogue correction to every linked format. Unlinking keeps the current values.')); ?></p>
<?php foreach (['title'=>$l->t('Title'), 'publisher'=>$l->t('Publisher')] as $field=>$label): ?>
<form action="<?php p($_['url']); ?>" method="post"><?php $form('correct'); $hidden('field', $field); ?>
<label><?php p($label); ?> <input name="value" maxlength="255" <?php if ($field==='title') print 'required'; ?> value="<?php p($_['last'][$field] ?? $_['members'][$_['item']][$field] ?? ''); ?>"></label>
<button type="submit"><?php p($l->t('Apply to linked formats')); ?></button></form>
<?php endforeach; endif; endif; ?>
</main></div>
