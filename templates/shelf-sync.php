<?php
declare(strict_types=1);
style('library','shelf-sync');
$states=['pending'=>$l->t('Syncing'),'attention'=>$l->t('Needs attention'),'synced'=>$l->t('In sync')];
$reasons=[
    'initial'=>$l->t('Values differed when sync was enabled'),
    'conflict'=>$l->t('Choose which value to use'),
    'sidecar_disagrees'=>$l->t('The companion OPF and embedded metadata disagree'),
    'source_values_disagree'=>$l->t('Correct the conflicting source values and retry, or keep both values.'),
    'pdf_sources_disagree'=>$l->t('The two PDF metadata sources disagree'),
    'read_only'=>$l->t('The source is read-only'),
    'not_found'=>$l->t('Check that the source is available and writable'),
    'source_unavailable'=>$l->t('The source is unavailable'),
    'storage_unavailable'=>$l->t('Storage is unavailable. Library will retry.'),
    'possible_relink'=>$l->t('A missing book matches this file. Relink it from the original shelf or choose Use shelf layout.'),
    'filing_blocked'=>$l->t('The file could not be moved'),
];
$fields=['subtitle'=>$l->t('Subtitle'),'series'=>$l->t('Series'),'seriesNumber'=>$l->t('Part in series'),'genres'=>$l->t('Genres'),'title'=>$l->t('Title'),'authors'=>$l->t('Authors'),'language'=>$l->t('Language'),'publicationDate'=>$l->t('Publication date'),'subjects'=>$l->t('Subjects'),'publisher'=>$l->t('Publisher'),'description'=>$l->t('Description'),'identifiers'=>$l->t('Identifiers'),'classifications'=>$l->t('Classifications')];
?>
<div id="app-content"><main class="library-sync-page">
<h1><?php p($l->t('Shelf sync')); ?></h1>
<?php if (isset($_['error'])): ?>
<p role="alert"><?php p($_['error']===404 ? $l->t('Shelf unavailable') : $l->t('This choice is no longer available. Return to the shelf and refresh.')); ?></p>
<?php else:
$p=$_['policy'];
$hidden=static function(string $action,int $id=0,string $field='',string $token='') use ($_): void {
    foreach (['requesttoken'=>$_['requestToken'], 'action'=>$action,'item'=>$id,'field'=>$field,'token'=>$token,'filter'=>$_['filter'],'after'=>$_['after']] as $name=>$value) { ?>
<input type="hidden" name="<?php p($name); ?>" value="<?php p($value); ?>"><?php }
};
?>
<a href="<?php p($_['catalogue'].'?shelves=1'); ?>"><?php p($l->t('Shelves')); ?></a>
<h2><bdi><?php p($p['path']); ?></bdi></h2>
<p><?php p($_['writable'] ? $l->t('Writable shelf') : $l->t('Read-only or unavailable shelf')); ?></p>
<form action="<?php p($_['action']); ?>" method="post"><?php $hidden('configure'); ?>
<div><label for="sync-mode"><?php p($l->t('Metadata')); ?></label>
<select id="sync-mode" name="mode"><?php foreach (['legacy'=>$l->t('Use personal settings'),'import'=>$l->t('Import changes from files'),'two-way'=>$l->t('Sync supported fields both ways')] as $value=>$text): ?>
<option value="<?php p($value); ?>" <?php if ($p['sync_mode']===$value) print_unescaped('selected'); if ($value==='two-way' && !$_['writable']) print_unescaped(' disabled'); ?>><?php p($text); ?></option>
<?php endforeach; ?></select></div>
<?php if ($rule=$p['convention']): ?><input type="hidden" name="layout" value="<?php p($p['sync_layout']); ?>">
<p><strong><?php p($l->t('Filing convention')); ?></strong> <bdi><?php p($rule['name']); ?></bdi></p>
<p><bdi><?php p($rule['definition']['folder'] ?: $l->t('Keep current folder')); ?></bdi> / <bdi><?php p($rule['definition']['filename'] ?: $l->t('Keep current filename')); ?></bdi></p>
<?php else: ?><div><label for="sync-layout"><?php p($l->t('Filing')); ?></label>
<select id="sync-layout" name="layout"><?php foreach (['keep'=>$l->t('Keep my layout'),'current-shelf'=>$l->t('Use the shelf filename rule'),'author-title-year'=>$l->t('Use author, title and year')] as $value=>$text): ?>
<option value="<?php p($value); ?>" <?php if ($p['sync_layout']===$value) print_unescaped('selected'); if ($value!=='keep' && !$_['writable']) print_unescaped(' disabled'); ?>><?php p($text); ?></option>
<?php endforeach; ?></select></div>
<?php endif; ?><button type="submit"><?php p($l->t('Save')); ?></button></form>
<?php if ($_['diskAvailable']): ?><section><h3><?php p($l->t('Direct disk changes')); ?></h3>
<?php if ($_['diskAdmin']): ?><form method="post" action="<?php p($_['action']); ?>"><?php $hidden('disk-configure'); ?>
<label><input name="choice" value="enabled" type="checkbox" <?php if ($_['diskEnabled']) print_unescaped('checked'); ?>><?php p($l->t('Detect changes made directly on disk')); ?></label>
<button><?php p($l->t('Save')); ?></button></form><?php endif; ?>
<?php if ($job=$_['diskJob']):
    $labels=['queued'=>$l->t('Queued'),'running'=>$l->t('Running'),'completed'=>$l->t('Completed'),'failed'=>$l->t('Failed'),'cancelled'=>$l->t('Cancelled')]; ?>
<p role="status"><?php p($l->t('Scan now').' · '.(int)$job['id'].' · '.($labels[$job['status']] ?? $job['status'])); ?></p><?php endif; ?>
<p><?php p($l->t('Last disk refresh').' · '.($_['diskRefresh'] ? gmdate('Y-m-d H:i T',$_['diskRefresh']) : $l->t('Never'))); ?></p>
<form method="post" action="<?php p($_['action']); ?>"><?php $hidden('disk-scan'); ?><button><?php p($l->t('Scan now')); ?></button></form></section><?php endif; ?>
<?php if ($rule): ?>
<form method="post" action="<?php p($_['action']); ?>"><?php $hidden('apply-convention',0,'',bin2hex(random_bytes(16))); ?>
<input type="hidden" name="generation" value="<?php p($p['filing_generation']); ?>">
<button <?php if (!$_['writable'] || ($_['filingBatch'] && (!$_['filingBatch']['discovered'] || !empty($_['filingCounts']['pending'])))) print_unescaped('disabled'); ?>><?php p($l->t('Apply convention to existing books')); ?></button></form>
<?php if ($_['filingBatch']): ?><dl><?php foreach (['pending'=>$l->t('Pending'),'moved'=>$l->t('Completed moves'),'already'=>$l->t('Already filed'),'custom'=>$l->t('Custom location'),'skipped'=>$l->t('Skipped'),'attention'=>$l->t('Needs attention')] as $key=>$label): ?><dt><?php p($label); ?></dt><dd><?php p((int)($_['filingCounts'][$key] ?? 0)); ?></dd><?php endforeach; ?></dl><?php endif; endif; ?>
<?php if ($p['sync_mode']!=='legacy'): ?>
<p><?php p($l->t('The first scan records existing differences. New edits are processed in the background.')); ?></p>
<details><summary><?php p($l->t('Initial shelf differences')); ?></summary>
<?php if ($p['sync_plan']!==null): ?><p role="status"><?php p($l->t('Syncing')); ?></p>
<?php else: ?><form method="post" action="<?php p($_['action']); ?>"><?php $hidden('initial'); ?>
<button name="choice" value="file"><?php p($l->t('Import initial differences')); ?></button>
<?php if ($p['sync_mode']==='two-way'): ?><button name="choice" value="catalogue"><?php p($l->t('Write initial catalogue values')); ?></button><?php endif; ?>
<button name="choice" value="keep"><?php p($l->t('Keep initial differences')); ?></button>
<?php if (!$rule && $p['sync_layout']!=='keep'): ?><button name="choice" value="layout"><?php p($l->t('Apply layout to existing books')); ?></button><?php endif; ?>
</form><?php endif; ?></details><?php endif; ?>
<?php if ($rule || $p['sync_mode']!=='legacy'): ?><dl><?php foreach ($_['counts'] as $c): ?><dt><?php p($states[$c['status']]); ?></dt><dd><?php p($c['books']); ?></dd><?php endforeach;
foreach (['indexing'=>$l->t('Awaiting catalogue indexing'),'imports'=>$l->t('Catalogue updates'),'writes'=>$l->t('Verified file writes'),'moves'=>$l->t('Completed moves')] as $key=>$name): ?><dt><?php p($name); ?></dt><dd><?php p(array_sum(array_column($_['counts'],$key))); ?></dd><?php endforeach; ?></dl>
<form method="get" action="<?php p($_['url']); ?>"><div><label for="sync-filter"><?php p($l->t('Show books')); ?></label>
<select id="sync-filter" name="filter"><?php foreach (['all'=>$l->t('All')]+$states as $value=>$text): ?><option value="<?php p($value); ?>" <?php if ($value===$_['filter']) print_unescaped('selected'); ?>><?php p($text); ?></option><?php endforeach; ?></select></div>
<button><?php p($l->t('Refresh')); ?></button></form>
<?php $missing=array_filter($_['books'],static fn($book)=>$book['scan_status']==='missing'); if ($missing): ?>
<form method="post" action="<?php p($_['action']); ?>"><?php $hidden('find-moves'); foreach ($missing as $book): ?>
<input type="hidden" name="rows[<?php p((int)$book['item_id']); ?>]" value="1"><?php endforeach; ?>
<button><?php p($l->t('Find moved books on this page')); ?></button></form><?php endif; ?>
<?php foreach ($_['books'] as $b): ?>
<section><h3><a href="<?php p($_['catalogue'].'?details='.(int)$b['item_id']); ?>"><bdi><?php p($b['title']); ?></bdi></a></h3>
<p><?php p($states[$b['status']]); ?> <?php if ($b['last_ok']) p($l->t('Last synced').' '.gmdate('Y-m-d H:i \U\T\C',(int)$b['last_ok'])); ?></p>
<?php if ($b['error']) { ?><p><?php p($reasons[$b['error']] ?? str_replace('_',' ',$b['error'])); if ($b['filingReason']) p(' · '.$b['filingReason']); ?></p><?php }
foreach ($b['fields'] as $f=>$i): ?>
<form method="post" action="<?php p($_['action']); ?>"><?php $hidden('resolve',(int)$b['item_id'],$f,$i['token']); ?>
<fieldset><legend><?php p($fields[$f] ?? $f); ?> · <?php p($reasons[$i['state']] ?? str_replace('_',' ',$i['state'])); ?></legend>
<p><?php p($l->t('File').' · '.(implode(' · ',$i['file']) ?: '—')); ?></p><p><?php p($l->t('Catalogue').' · '.(implode(' · ',$i['catalogue']) ?: '—')); ?></p>
<?php foreach (['embedded'=>$l->t('Embedded metadata'),'sidecar'=>$l->t('Companion OPF'),'info'=>'PDF Info','xmp'=>'XMP'] as $source=>$label) { if (isset($i[$source])) { ?><p><?php p($label.' · '.implode(' · ',(array)$i[$source])); ?></p><?php } } ?>
<?php if (!isset($i['embedded']) && !isset($i['xmp']) && !isset($i['sidecar'])): ?><button name="choice" value="file"><?php p($l->t('Use file value')); ?></button>
<?php if ($p['sync_mode']==='two-way'): ?><button name="choice" value="catalogue"><?php p($l->t('Use catalogue value')); ?></button><?php endif; else: ?><p><?php p($l->t('Correct the conflicting source values and retry, or keep both values.')); ?></p><?php endif; ?>
<button name="choice" value="keep"><?php p($l->t('Keep both values')); ?></button></fieldset></form>
<?php endforeach; if ($b['scan_status']==='missing'): ?>
<form method="post" action="<?php p($_['action']); ?>"><?php $hidden('inspect-source',(int)$b['item_id']); ?>
<label><?php p($l->t('New file path in Files')); ?><input required type="text" name="path"></label>
<button><?php p($l->t('Check replacement source')); ?></button></form>
<?php endif; ?>
<form method="post" action="<?php p($_['action']); ?>"><?php $hidden('resolve',(int)$b['item_id']); ?>
<?php if ($b['status']==='attention'): ?><button name="choice" value="retry"><?php p($l->t('Retry')); ?></button><?php endif; ?>
<?php if ($b['custom']): ?><span><?php p($l->t('Custom location')); ?></span><?php endif; ?>
<?php if ($rule || $p['sync_layout']!=='keep'): ?><button name="choice" value="layout"><?php p($l->t('Use shelf layout')); ?></button><?php endif; ?></form></section>
<?php endforeach; if (!$_['books']): ?><p><?php p($l->t('No books in this view.')); ?></p><?php endif;
if ($_['more']): ?><a href="<?php p($_['url'].'?'.http_build_query(['filter'=>$_['filter'],'after'=>end($_['books'])['item_id']])); ?>"><?php p($l->t('Next')); ?></a><?php endif; endif; endif; ?>
</main></div>
