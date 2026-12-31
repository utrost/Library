<?php
$navigationIcon = static function (string $name): void {
    ?><svg class="library-navigation-icon" width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="<?php p(image_path('library', 'navigation.svg') . '#' . $name); ?>" /></svg><?php
};
?>
<nav class="library-maintenance-links" aria-label="<?php p($l->t('Library navigation')); ?>">
    <strong><?php p($l->t('Library')); ?></strong>
    <a href="<?php p($catalogue . '?home=1'); ?>"><?php $navigationIcon('home'); ?><span><?php p($l->t('Home')); ?></span></a>
    <a href="<?php p($catalogue . '?home=1&continue=1'); ?>"><?php $navigationIcon('continue'); ?><span><?php p($l->t('Continue reading')); ?></span></a>
    <a href="<?php p($catalogue); ?>"><?php $navigationIcon('all'); ?><span><?php p($l->t('All publications')); ?></span></a>
    <a href="<?php p($catalogue . '?starred=1'); ?>"><?php $navigationIcon('starred'); ?><span><?php p($l->t('Favorites')); ?></span></a>
    <a href="<?php p($catalogue . '?statistics=1'); ?>"><?php $navigationIcon('statistics'); ?><span><?php p($l->t('Statistics')); ?></span></a>
    <strong><?php p($l->t('Discover')); ?></strong>
    <a href="<?php p($catalogue . '?shelves=1'); ?>"><?php $navigationIcon('shelves'); ?><span><?php p($l->t('Shelves')); ?></span></a>
    <a href="<?php p($catalogue . '?authors=1'); ?>"><?php $navigationIcon('authors'); ?><span><?php p($l->t('Authors')); ?></span></a>
    <a href="<?php p($catalogue . '?series=1'); ?>"><?php $navigationIcon('series'); ?><span><?php p($l->t('Series')); ?></span></a>
    <a href="<?php p($catalogue . '?subjects=1'); ?>"><?php $navigationIcon('genres'); ?><span><?php p($l->t('Subjects')); ?></span></a>
    <a href="<?php p($catalogue . '?publishers=1'); ?>"><?php $navigationIcon('mappings'); ?><span><?php p($l->t('Publishers')); ?></span></a>
    <a href="<?php p($catalogue . '?classifications=1'); ?>"><?php $navigationIcon('mappings'); ?><span><?php p($l->t('Classifications')); ?></span></a>
    <a href="<?php p(rtrim($catalogue, '/') . '/shares'); ?>"<?php if ($active === 'shares') print_unescaped(' aria-current="page"'); ?>><?php $navigationIcon('shelves'); ?><span><?php p($l->t('Shared libraries')); ?></span></a>
    <strong><?php p($l->t('Your collections')); ?></strong>
    <a href="<?php p($catalogue . '?lists=1'); ?>"><?php $navigationIcon('lists'); ?><span><?php p($l->t('Lists')); ?></span></a>
    <a href="<?php p($catalogue . '?lists=1&savedSearches=1'); ?>"><?php $navigationIcon('collections'); ?><span><?php p($l->t('Saved searches')); ?></span></a>
    <a class="library-maintenance-create-list" href="<?php p($catalogue . '?lists=1&new=1'); ?>"><?php $navigationIcon('add'); ?><span><?php p($l->t('Create a new list')); ?></span></a>
    <?php if ($_["canManageCatalogue"] ?? true): ?>
    <details class="library-maintenance-tools" open>
    <summary><svg class="library-navigation-icon library-navigation-disclosure-icon" width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="<?php p(image_path('library', 'navigation.svg') . '#chevron'); ?>" /></svg><span><?php p($l->t('Review and cleanup')); ?></span></summary>
    <a href="<?php p($catalogue . '?moves=1'); ?>"><?php $navigationIcon('review'); ?><span><?php p($l->t('Moves')); ?></span></a>
    <a href="<?php p($catalogue . '?curation=1'); ?>"><?php $navigationIcon('review'); ?><span><?php p($l->t('Organise books')); ?></span></a>
    <a href="<?php p($catalogue . '?scannerConflicts=1'); ?>"><?php $navigationIcon('review'); ?><span><?php p($l->t('Books needing review')); ?></span></a>
    <a href="<?php p($catalogue . '?infer=1'); ?>"><?php $navigationIcon('infer'); ?><span><?php p($l->t('Extract metadata')); ?></span></a>
    <a href="<?php p($catalogue . '?duplicates=1'); ?>"><?php $navigationIcon('duplicates'); ?><span><?php p($l->t('Possible duplicates')); ?></span></a>
    <a href="<?php p($language); ?>"<?php if ($active === 'languages') print_unescaped(' aria-current="page"'); ?>><?php $navigationIcon('languages'); ?><span><?php p($l->t('Review languages')); ?></span></a>
    <a href="<?php p($mappings); ?>"<?php if ($active === 'mappings') print_unescaped(' aria-current="page"'); ?>><?php $navigationIcon('mappings'); ?><span><?php p($l->t('Publisher and subject names')); ?></span></a>
    </details>
    <?php endif; ?>
    <a class="library-maintenance-settings" href="<?php p($_['settingsUrl']); ?>"><?php $navigationIcon('settings'); ?><span><?php p($l->t('Settings')); ?></span></a>
</nav>
