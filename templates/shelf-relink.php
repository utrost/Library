<?php declare(strict_types=1); style('library','shelf-sync'); $p=$_['preview']; ?>
<div id="app-content"><main class="library-sync-page"><h1><?php p($l->t('Relink source')); ?></h1>
<dl><dt><?php p($l->t('Previous file')); ?></dt><dd><bdi><?php p($p['old']); ?></bdi></dd>
<dt><?php p($l->t('New file')); ?></dt><dd><bdi><?php p($p['path']); ?></bdi></dd></dl>
<p><?php p($l->t('The existing book keeps its lists and reading state. Library will establish a new metadata baseline.')); ?></p>
<form action="<?php p($_['action']); ?>" method="post">
<?php foreach (['requesttoken'=>$_['requestToken'],'action'=>'relink','item'=>$p['item'],'token'=>$p['token'],'path'=>$p['path'],'filter'=>$_['filter'],'after'=>$_['after']] as $name=>$value): ?>
<input type="hidden" name="<?php p($name); ?>" value="<?php p($value); ?>"><?php endforeach; ?>
<button type="submit"><?php p($l->t('Relink source')); ?></button>
<a href="<?php p($_['action']); ?>"><?php p($l->t('Cancel')); ?></a></form></main></div>
