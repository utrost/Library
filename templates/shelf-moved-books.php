<?php declare(strict_types=1); style('library','shelf-sync'); ?>
<div id="app-content"><main class="library-sync-page"><h1><?php p($l->t('Moved books')); ?></h1>
<p role="status"><?php p($l->t('Unresolved').' · '.(int)$_['skipped']); if ($_['done']) p(' · '.$l->t('Relinked').' · '.(int)$_['applied']); ?></p>
<?php if ($_['matches']): ?><form action="<?php p($_['action']); ?>" method="post">
<?php foreach (['requesttoken'=>$_['requestToken'],'action'=>'relink-moves','filter'=>$_['filter'],'after'=>$_['after']] as $name=>$value): ?>
<input type="hidden" name="<?php p($name); ?>" value="<?php p($value); ?>"><?php endforeach; ?>
<?php foreach ($_['matches'] as $book): ?><p><label><input type="checkbox" checked name="rows[<?php p($book['item']); ?>]" value="<?php p($book['token']); ?>">
<bdi><?php p($book['old']); ?></bdi> → <bdi><?php p($book['path']); ?></bdi></label></p><?php endforeach; ?>
<button><?php p($l->t('Relink selected books')); ?></button></form><?php endif; ?>
<a href="<?php p($_['url']); ?>"><?php p($l->t('Shelf sync')); ?></a></main></div>
