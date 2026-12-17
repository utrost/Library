<?php
style('library', 'fixed-page-v2');
script('library', 'fixed-page-v2');
script('library', 'library-reader-return-v1');
?>
<section id="fixed-reader-shell">
    <header><a class="lr-back" href="<?php p($_['back']); ?>">← <?php p($l->t('Back to results')); ?></a><h1 dir="auto"><?php p($_['name']); ?></h1><a download href="<?php p($_['download']); ?>"><?php p($l->t('Download source')); ?></a></header>
    <dialog id="reader-web-link" aria-labelledby="reader-web-link-title">
        <h2 id="reader-web-link-title"><?php p($l->t('Open web link')); ?></h2>
        <a target="_blank" rel="noopener noreferrer"></a>
        <form method="dialog"><button><?php p($l->t('Close')); ?></button></form>
    </dialog>
    <iframe title="<?php p($l->t('Fixed-page reader')); ?>" sandbox="allow-scripts allow-same-origin allow-forms<?php if ($_['canExport']) p(' allow-downloads'); ?>" src="<?php p($_['frame']); ?>"></iframe>
</section>
