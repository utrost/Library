<?php
style('library', 'fixed-page-v2');
style('library', 'reader-parity-v2');
script('library', 'fixed-page-v2');
?>
<main id="fixed-reader" data-config="<?php p(json_encode($_['config'], JSON_THROW_ON_ERROR)); ?>">
    <nav aria-label="<?php p($l->t('Reading controls')); ?>">
        <button id="prev" disabled aria-label="<?php p($l->t('Previous page')); ?>">‹</button>
        <label><?php p($l->t('Page')); ?> <input id="page" disabled type="number" min="1" value="1"></label>
        <span id="total"></span>
        <button id="next" disabled aria-label="<?php p($l->t('Next page')); ?>">›</button>
        <?php if ($_['config']['pdf']): ?>
            <button type="button" id="bookmark-page" disabled><?php p($l->t('Bookmark page')); ?></button>
            <button id="contents" disabled aria-expanded="false"><?php p($l->t('Contents')); ?></button>
            <button id="find" disabled aria-expanded="false"><?php p($l->t('Find')); ?></button>
            <button id="notes" disabled><?php p($l->t('Bookmarks and notes')); ?></button>
            <button id="return-link" hidden><?php p($l->t('Return to passage')); ?></button>
        <?php endif; ?>
        <button type="button" id="reader-more" hidden aria-expanded="false"><?php p($l->t('More')); ?></button>
        <select id="layout" disabled aria-label="<?php p($l->t('Page layout')); ?>">
            <option value="single"><?php p($l->t('Single page')); ?></option>
            <option value="facing"><?php p($l->t('Facing pages')); ?></option>
            <option value="continuous"><?php p($l->t('Continuous scroll')); ?></option>
        </select>
        <select id="direction" disabled aria-label="<?php p($l->t('Reading direction')); ?>"><option value="ltr"><?php p($l->t('Left to right')); ?></option><option value="rtl"><?php p($l->t('Right to left')); ?></option></select>
        <select id="fit" disabled aria-label="<?php p($l->t('Zoom')); ?>">
            <option value="page"><?php p($l->t('Fit page')); ?></option><option value="width"><?php p($l->t('Fit width')); ?></option>
            <?php foreach ([0.5, 0.75, 1, 1.25, 1.5, 2, 3, 4] as $zoom): ?>
                <option value="<?php p($zoom); ?>"><?php p((int)($zoom * 100)); ?>%</option>
            <?php endforeach; ?>
        </select>
        <button id="reading-tools" hidden><?php p($l->t('Reading tools')); ?></button>
        <?php if ($_['config']['pdf']): ?>
            <label class="fixed-display-option"><input id="pdf-crop" disabled type="checkbox"><?php p($l->t('Trim margins')); ?></label>
            <label class="fixed-display-option"><input id="pdf-reflow" disabled type="checkbox"><?php p($l->t('Reflow text')); ?></label>
        <?php else: ?>
            <label class="fixed-display-option"><input id="comic-crop" disabled type="checkbox"><?php p($l->t('Split wide pages')); ?></label>
            <label class="fixed-display-option"><input id="comic-cover" disabled type="checkbox" checked><?php p($l->t('Standalone cover')); ?></label>
        <?php endif; ?>
        <?php if (!empty($_['config']['nextIssue'])): ?>
            <a id="next-issue" hidden href="<?php p($_['config']['nextIssue']['url']); ?>"><?php p($l->t('Next issue')); ?></a>
        <?php endif; ?>
        <button id="rotate" disabled><?php p($l->t('Rotate')); ?></button>
    </nav>
    <?php if ($_['config']['pdf']): ?>
    <section class="fixed-panel" id="contents-panel" hidden>
        <div id="outline"></div>
        <div id="thumbnail-browser" role="group" aria-label="<?php p($l->t('Page thumbnails')); ?>">
            <div class="thumbnail-navigation">
                <button id="thumbnail-back" type="button"><?php p($l->t('Previous thumbnails')); ?></button>
                <label><?php p($l->t('Thumbnails from page')); ?> <input id="thumbnail-start" type="number" min="1"></label>
                <button id="thumbnail-next" type="button"><?php p($l->t('Next thumbnails')); ?></button>
            </div>
            <div id="thumbs"></div>
        </div>
    </section>
    <form class="fixed-panel" id="find-panel" hidden>
        <label><?php p($l->t('Find in PDF')); ?> <input id="query" type="search" maxlength="160" required></label>
        <button type="submit"><?php p($l->t('Search')); ?></button>
        <label><input id="find-local" type="checkbox"><?php p($l->t('Current page only')); ?></label>
        <label><input id="find-case" type="checkbox"><?php p($l->t('Match case')); ?></label>
        <label><input id="find-word" type="checkbox"><?php p($l->t('Whole words')); ?></label>
        <button id="cancel-find" type="button"><?php p($l->t('Cancel')); ?></button>
        <button id="return-find" type="button" disabled><?php p($l->t('Return to passage')); ?></button>
        <button id="prior-hit" type="button" disabled><?php p($l->t('Previous match')); ?></button>
        <button id="next-hit" type="button" disabled><?php p($l->t('Next match')); ?></button>
        <output id="find-status" aria-live="polite"></output>
    </form>
    <form class="fixed-panel" id="unlock-panel" hidden>
        <label><?php p($l->t('PDF password')); ?> <input type="password" id="pdf-password" autocomplete="off"></label>
        <button><?php p($l->t('Unlock')); ?></button>
    </form>
    <?php endif; ?>
    <div id="feedback" aria-live="polite"></div>
    <div id="viewport" tabindex="0" aria-label="<?php p($l->t('Reading area')); ?>"><div id="sheets"></div></div>
</main>
