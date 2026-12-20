<?php
declare(strict_types=1);
style('library','shelf-sync');
script('library','filing-conventions-v1');
$selected=$_['selected'];
$rule=$selected['definition'] ?? [];
$d=$_['draft']; $form=$d['form'] ?? $rule;
$hidden=static function(string $name,mixed $v):void { ?><input type="hidden" name="<?php p($name); ?>" value="<?php p($v); ?>"><?php };
$post=static function(string $action) use ($_,$hidden):void {
    $hidden('fromShelf',$_['fromShelf']);$hidden('requesttoken',$_['token']);$hidden('action',$action);$hidden('owner',$_['owner']);$hidden('after',$_['after']);
};
$link=static fn(array $params):string=>$_['index'].'?'.http_build_query($params+['fromShelf'=>$_['fromShelf'],'owner'=>$_['owner'],'after'=>$_['after']]);
?>
<div id="app-content"><main class="library-sync-page"><h1><?php p($l->t('Filing and naming')); ?></h1>
<?php if ($_['error']): ?><p role="alert"><?php p($_['error']); ?></p><?php endif; ?>
<?php if ($_['fromShelf'] > 0): ?><a href="<?php p($_['settingsUrl']); ?>"><?php p($l->t('Shelf settings')); ?></a><?php endif; ?>
<nav aria-label="<?php p($l->t('Conventions')); ?>"><a href="<?php p($link(['edit'=>0])); ?>"><?php p($l->t('New convention')); ?></a>
<?php foreach ($_['rules'] as $r): ?> · <a href="<?php p($link(['edit'=>$r['id']])); ?>"><?php p($r['name']); ?></a><?php endforeach; ?></nav>
<section><h2><?php p($selected ? $selected['name'] : $l->t('New convention')); ?></h2>
<form id="library-convention-editor" data-preview="<?php p($_['preview']); ?>" method="post" action="<?php p($_['action']); ?>">
<?php $post('save');$hidden('id',$selected['id'] ?? 0);$hidden('revision',$d['revision'] ?? $selected['revision'] ?? 0); ?>
<label><?php p($l->t('Convention name')); ?> <input required maxlength="120" name="name" value="<?php p($d['name'] ?? $selected['name'] ?? ''); ?>"></label>
<p><?php p($l->t('Leave a template empty to keep the current folder or filename. Enclose optional text in brackets.')); ?> <code><?php p('[%series_number% - ]'); ?></code></p>
<?php foreach (['folder'=>$l->t('Folder structure'),'filename'=>$l->t('Filename')] as $key=>$label): ?><div>
<label><?php p($label); ?> <input type="text" maxlength="1024" name="form[<?php p($key); ?>]" value="<?php p($form[$key] ?? ''); ?>"></label>
<label><?php p($l->t('Insert tag')); ?> <select data-tag-for="<?php p($key); ?>"><option value="">—</option><?php foreach ($_['tags'] as $tag=>$meaning):
if ($tag==='extension' && $key==='folder') continue; ?><option value="<?php p('%'.$tag.'%'); ?>"><?php p('%'.$tag.'% · '.$meaning); ?></option><?php endforeach; ?></select></label>
<button type="button" data-keep="<?php p($key); ?>"><?php p($key==='folder' ? $l->t('Keep current folder') : $l->t('Keep current filename')); ?></button></div><?php endforeach; ?>
<label><?php p($l->t('Missing value')); ?> <select name="form[missing]"><?php foreach (['hold'=>$l->t('Leave book in place'),'skip'=>$l->t('Skip folder level or keep filename'),'fallback'=>$l->t('Use fallback text')] as $k=>$label): ?><option value="<?php p($k); ?>" <?php if (($form['missing'] ?? 'hold')===$k) print_unescaped('selected'); ?>><?php p($label); ?></option><?php endforeach; ?></select></label>
<label><?php p($l->t('Fallback text')); ?> <input name="form[fallback]" value="<?php p($form['fallback'] ?? ''); ?>"></label>
<details><summary><?php p($l->t('Preferred values')); ?></summary><p><?php p($l->t('Separate preferred values with semicolons. Without a match, the first value in sorted order is used.')); ?></p>
<?php foreach (['subject','language','genre','dewey','lcc'] as $key): ?><label><?php p($_['tags'][$key]); ?> <input name="form[prefer][<?php p($key); ?>]" value="<?php p($form['prefer'][$key] ?? implode('; ',$rule['preferences'][$key] ?? [])); ?>"></label><?php endforeach; ?></details>
<label><?php p($l->t('Example book')); ?> <select name="sample"><option value="fiction"><?php p($l->t('Fiction in a series')); ?></option><option value="standalone"><?php p($l->t('Standalone without year')); ?></option><option value="nonfiction"><?php p($l->t('Nonfiction with classifications')); ?></option></select></label>
<p><strong><?php p($l->t('Example path')); ?></strong> <output aria-live="polite"></output></p>
<button type="submit"><?php p($l->t('Save convention')); ?></button></form>
<?php if ($selected): ?><a href="<?php p($link(['copy'=>$selected['id']])); ?>"><?php p($l->t('Use as new convention')); ?></a>
<form method="post" action="<?php p($_['action']); ?>"><?php $post('remove');$hidden('id',$selected['id']);$hidden('revision',$selected['revision']); ?>
<button <?php if ((int)$selected['assignments']) print_unescaped('disabled'); ?>><?php p($l->t('Delete convention')); ?></button>
<?php p($l->t('Assigned shelves').' · '.$selected['assignments']); ?></form><?php endif; ?></section>
<?php if ($_['fromShelf'] === 0): ?><section><h2><?php p($l->t('Shelf assignments')); ?></h2><form method="get" action="<?php p($_['index']); ?>"><label><?php p($l->t('Account ID')); ?> <input name="owner" value="<?php p($_['owner']); ?>"></label><button><?php p($l->t('Filter')); ?></button></form>
<?php foreach ($_['shelves'] as $s): ?><form method="post" action="<?php p($_['action']); ?>"><?php $post('assign');$hidden('root',$s['id']);$hidden('generation',$s['filing_generation']); ?>
<label><bdi><?php p($s['user_id'].' · '.($s['label'] ?: $l->t('Shelf')).' #'.$s['id']); ?></bdi>
<select name="assignment"><option value="0:0"><?php p($l->t('Use existing filing settings')); ?></option>
<?php foreach ($_['rules'] as $r): ?><option value="<?php p($r['id'].':'.$r['revision']); ?>" <?php if ((int)$s['filing_rule']===(int)$r['id']) print_unescaped('selected'); ?>><?php p($r['name']); ?></option><?php endforeach; ?></select></label>
<button><?php p($l->t('Assign convention')); ?></button></form><?php endforeach; ?>
<?php if ($_['more']): ?><a href="<?php p($link(['after'=>end($_['shelves'])['id']])); ?>"><?php p($l->t('Next')); ?></a><?php endif; ?></section><?php endif; ?></main></div>
