<?php
declare(strict_types=1);
/** @var array $_ */
$field = $_['field'];
$base = $_['baseUrl'];
$preview = $_['preview'];
$publisherMerge = $_['publisherMerge'];
$pageParams = ['field'=>$field, 'search'=>$_['search'], 'sort'=>$_['sort']];
if ($_['directoryQuery'] !== '') $pageParams['directoryQuery'] = $_['directoryQuery'];
if ($publisherMerge) $pageParams['merge'] = '1';
$pageLink = static fn(int $page): string => $base . '?' . http_build_query($pageParams + ['page'=>$page]) . '#library-value-search';
$_['maintenanceActive'] = 'mappings';
?>
<div id="app-content" class="library-maintenance-shell">
    <?php include __DIR__ . '/maintenance-navigation.php'; ?>
    <main class="library-maintenance-main">
        <p class="library-maintenance-back"><a href="<?php p($_['catalogueUrl'] . $_['directoryQuery']); ?>">← <?php p($_['directoryQuery'] !== '' ? $l->t('Subjects') : $l->t('Library')); ?></a></p>
        <header class="library-maintenance-header directory-heading">
            <h1><?php p($publisherMerge ? $l->t('Merge publishers') : $l->t('Group publisher and subject variants')); ?></h1>
            <p class="library-muted"><?php p($publisherMerge ? $l->t('Update the recorded publisher across your catalogue. Source files and spelling mappings are preserved.') : $l->t('Mappings group values for browsing and search. Each book keeps its original metadata. Removing a mapping immediately restores separate results.')); ?></p>
        </header>
        <?php if ($_['message'] !== ''): ?><p class="library-maintenance-notice" role="status"><?php p(match ($_['message']) { 'saved'=>$l->t('Mapping saved.'), 'removed'=>$l->t('Mapping removed.'), default=>$l->t('Choose two different values used by your library.') }); ?></p><?php endif; ?>
        <nav class="library-maintenance-tabs" aria-label="<?php p($l->t('Metadata values')); ?>">
            <a class="button <?php p($field === 'publisher' ? 'primary' : 'secondary'); ?>" href="<?php p($base . '?field=publisher'); ?>"<?php if ($field === 'publisher') print_unescaped(' aria-current="page"'); ?>><?php p($l->t('Publishers')); ?></a>
            <a class="button <?php p($field === 'subject' ? 'primary' : 'secondary'); ?>" href="<?php p($base . '?field=subject'); ?>"<?php if ($field === 'subject') print_unescaped(' aria-current="page"'); ?>><?php p($l->t('Subjects')); ?></a>
        </nav>
        <?php if ($field === 'publisher'): ?>
            <p><?php if ($publisherMerge): ?>
                <a class="button secondary" href="<?php p($base . '?' . http_build_query(array_diff_key($pageParams, ['merge'=>1]) + ['page'=>$_['page']])); ?>"><?php p($l->t('Group spellings and translations')); ?></a>
            <?php else: ?>
                <a class="button secondary" href="<?php p($base . '?' . http_build_query($pageParams + ['page'=>$_['page'], 'merge'=>'1'])); ?>"><?php p($l->t('Merge publishers')); ?></a>
            <?php endif; ?></p>
        <?php endif; ?>
        <p><a href="<?php p($publisherMerge ? $_['catalogueUrl'] . '?curation=1&curationTab=jobs' : '#library-mapping-saved-heading'); ?>"><?php p($publisherMerge ? $l->t('Recent changes') : $l->t('Saved mappings')); ?></a></p>
        <?php if ($publisherMerge): ?>
            <?php $merge = $_['merge']; ?>
            <section id="library-publisher-merge" class="library-maintenance-card" aria-labelledby="library-publisher-merge-heading">
                <h2 id="library-publisher-merge-heading"><?php p($l->t('Preview a publisher merge')); ?></h2>
                <?php if ($merge['error'] !== ''): ?>
                    <p role="alert"><?php p(match ($merge['error']) {
                        'batch_limit' => $l->t('This merge affects more than 5,000 publications. Select fewer publisher names.'),
                        'publisher_merge_target_mapped' => $l->t('The publisher to keep is mapped to another name. Choose a different publisher or update the mapping first.'),
                        'metadata_merge_selection_changed' => $l->t('One or more publisher names are no longer recorded. Choose existing publisher names.'),
                        'job_limit' => $l->t('Finish or cancel an existing job before starting another.'),
                        default => $l->t('Enter one to seven different source names and a different publisher to keep.'),
                    }); ?></p>
                <?php endif; ?>
                <form class="library-maintenance-mapping-form" action="<?php p($base . '/publisher-merge'); ?>" method="post">
                    <?php if ($_['directoryQuery'] !== ''): ?><input type="hidden" name="directoryQuery" value="<?php p($_['directoryQuery']); ?>"><?php endif; ?>
                    <input type="hidden" name="search" value="<?php p($_['search']); ?>">
                    <input type="hidden" name="sort" value="<?php p($_['sort']); ?>">
                    <input type="hidden" name="page" value="<?php p($_['page']); ?>">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
                    <input type="hidden" name="field" value="publisher">
                    <input type="hidden" name="merge" value="1">
                    <input type="hidden" name="mergeRequestId" value="<?php p($merge['requestId']); ?>">
                    <div data-library-publisher-picker data-url="<?php p($base . '/publisher-values'); ?>" hidden></div>
                    <div data-library-publisher-fallback>
                        <label><?php p($l->t('Publishers to merge (one exact name per line)')); ?><textarea name="sources" rows="4" maxlength="3590" required dir="auto"><?php p($merge['sources']); ?></textarea></label>
                        <label><?php p($l->t('Publisher to keep')); ?><input name="target" type="text" maxlength="512" required list="library-merge-publishers" value="<?php p($merge['target']); ?>" dir="auto"></label>
                        <datalist id="library-merge-publishers"><?php foreach ($_['values'] as $entry): ?><option value="<?php p($entry['facet_value']); ?>"></option><?php endforeach; ?></datalist>
                    </div>
                    <button class="button primary" type="submit"><?php p($l->t('Review change')); ?></button>
                </form>
            </section>
        <?php endif; ?>
        <section class="library-maintenance-card" aria-labelledby="library-mapping-find-heading">
            <h2 id="library-mapping-find-heading"><?php p($l->t('1. Find an existing value')); ?></h2>
            <form class="directory-toolbar" data-library-directory-search action="<?php p($base); ?>" method="get">
                <input type="hidden" name="field" value="<?php p($field); ?>">
                <?php if ($_['directoryQuery'] !== ''): ?><input type="hidden" name="directoryQuery" value="<?php p($_['directoryQuery']); ?>"><?php endif; ?>
                <?php if ($publisherMerge): ?><input type="hidden" name="merge" value="1"><?php endif; ?>
                <label class="directory-search-field"><?php p($field === 'publisher' ? $l->t('Search publishers') : $l->t('Find a subject')); ?><input id="library-value-search" name="search" type="search" maxlength="<?php p($field === 'publisher' ? 512 : 255); ?>" value="<?php p($_['search']); ?>"></label>
                <label class="directory-sort-field"><?php p($l->t('Sort')); ?><select name="sort">
                    <option value="name"><?php p($l->t('Name A–Z')); ?></option>
                    <option value="name_desc"<?php if ($_['sort'] === 'name_desc') print_unescaped(' selected'); ?>><?php p($l->t('Name Z–A')); ?></option>
                </select></label>
                <button class="button secondary" type="submit"><?php p($l->t('Search')); ?></button>
            </form>
            <?php if ($_['search'] !== ''): ?><p role="status"><?php p(strtr($l->t('Showing results for “{query}”.'), ['{query}'=>$_['search']])); ?></p><?php endif; ?>
            <?php if ($_['valuesError']): ?>
                <p role="alert"><?php p($l->t('Could not load directory entries.')); ?> <a href="<?php p($pageLink($_['page'])); ?>"><?php p($l->t('Retry')); ?></a></p>
            <?php elseif ($_['values'] !== []): ?>
                <ul class="directory-rows">
                    <?php foreach ($_['values'] as $entry):
                        $name = $entry['facet_value'];
                        $resultsUrl = $_['catalogueUrl'] . '?' . http_build_query([$field=>$name]);
                        $sourceUrl = $base . '?' . http_build_query($pageParams + ['page'=>$_['page'], 'source'=>$name])
                            . ($publisherMerge ? '#library-publisher-merge' : '#library-mapping-preview-heading');
                    ?>
                        <li class="directory-row">
                            <div class="directory-identity">
                                <a class="directory-name" href="<?php p($resultsUrl); ?>"><bdi dir="auto"><?php p($name); ?></bdi></a>
                                <a class="directory-count" href="<?php p($resultsUrl); ?>"><?php p($l->n('%n book', '%n books', (int)$entry['book_count'])); ?></a>
                            </div>
                            <?php if ($publisherMerge || mb_strlen($name) <= 255): ?>
                            <details class="directory-actions">
                                <summary aria-label="<?php p(strtr($l->t('Actions for {name}'), ['{name}'=>$name])); ?>"><?php p($l->t('Actions')); ?></summary>
                                <a class="button secondary" href="<?php p($sourceUrl); ?>" <?php if ($publisherMerge): ?>data-library-publisher-source="<?php p($name); ?>"<?php endif; ?>><?php p($l->t('Use as source')); ?></a>
                            </details>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="library-muted"><?php p($l->t('No matching values found.')); ?></p>
            <?php endif; ?>
            <?php if (!$_['valuesError']): ?>
                <nav class="directory-pagination" aria-label="<?php p($l->t('Pagination')); ?>">
                    <?php if ($_['page'] > 1): ?><a class="button" href="<?php p($pageLink($_['page'] - 1)); ?>"><?php p($l->t('Previous')); ?></a>
                    <?php else: ?><button disabled><?php p($l->t('Previous')); ?></button><?php endif; ?>
                    <span><?php p(strtr($l->t('Page {page}'), ['{page}'=>(string)$_['page']])); ?></span>
                    <?php if ($_['hasNext']): ?><a class="button" href="<?php p($pageLink($_['page'] + 1)); ?>"><?php p($l->t('Next')); ?></a>
                    <?php else: ?><button disabled><?php p($l->t('Next')); ?></button><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
        <?php if (!$publisherMerge): ?>
        <section class="library-maintenance-card" aria-labelledby="library-mapping-preview-heading">
            <h2 id="library-mapping-preview-heading"><?php p($l->t('2. Preview a mapping')); ?></h2>
            <form class="library-maintenance-mapping-form" action="<?php p($base . '/preview'); ?>" method="post">
                    <?php if ($_['directoryQuery'] !== ''): ?><input type="hidden" name="directoryQuery" value="<?php p($_['directoryQuery']); ?>"><?php endif; ?>
                    <input type="hidden" name="search" value="<?php p($_['search']); ?>">
                    <input type="hidden" name="sort" value="<?php p($_['sort']); ?>">
                    <input type="hidden" name="page" value="<?php p($_['page']); ?>">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
                <input type="hidden" name="field" value="<?php p($field); ?>">
                <label title="<?php p($l->t('Enter a value already used by at least one book.')); ?>"><?php p($l->t('Source value')); ?><input name="source" type="text" maxlength="255" required list="library-source-values" value="<?php p($preview['source'] ?? $_['selectedSource']); ?>" placeholder="<?php p($l->t('Existing spelling')); ?>"></label>
                <label title="<?php p($l->t('Books keep their source value; this label groups them for browsing.')); ?>"><?php p($l->t('Preferred label')); ?><input name="target" type="text" maxlength="255" required list="library-source-values" value="<?php p($preview['target'] ?? ''); ?>" placeholder="<?php p($l->t('Name to browse under')); ?>"></label>
                <datalist id="library-source-values"><?php foreach ($_['values'] as $entry): ?><option value="<?php p($entry['facet_value']); ?>"></option><?php endforeach; ?></datalist>
                <button class="button secondary" type="submit"><?php p($l->t('Preview affected books')); ?></button>
            </form>
            <?php if ($preview !== null): ?>
                <div class="library-maintenance-preview" role="status">
                    <dl class="library-review-values"><div><dt><?php p($l->t('Current value')); ?></dt><dd><bdi dir="auto"><?php p($preview['source']); ?></bdi></dd></div><div><dt><?php p($l->t('Proposed value')); ?></dt><dd><bdi dir="auto"><?php p($preview['target']); ?></bdi></dd></div></dl>
                    <strong><?php p($l->n('%n book uses this source value.', '%n books use this source value.', $preview['count'])); ?></strong>
                    <?php if ($preview['books'] !== []): ?><ul><?php foreach ($preview['books'] as $book): ?><li><?php p($book['title']); ?></li><?php endforeach; ?></ul><?php endif; ?>
                    <?php if ($preview['count'] > 0): ?><form action="<?php p($base . '/save'); ?>" method="post">
                    <?php if ($_['directoryQuery'] !== ''): ?><input type="hidden" name="directoryQuery" value="<?php p($_['directoryQuery']); ?>"><?php endif; ?>
                    <input type="hidden" name="search" value="<?php p($_['search']); ?>">
                    <input type="hidden" name="sort" value="<?php p($_['sort']); ?>">
                    <input type="hidden" name="page" value="<?php p($_['page']); ?>">
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
                        <input type="hidden" name="field" value="<?php p($field); ?>">
                        <input type="hidden" name="source" value="<?php p($preview['source']); ?>">
                        <input type="hidden" name="target" value="<?php p($preview['target']); ?>">
                        <button class="button primary" type="submit"><?php p($l->t('Save mapping')); ?></button>
                    </form><?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
        <section class="library-maintenance-card" aria-labelledby="library-mapping-saved-heading">
            <h2 id="library-mapping-saved-heading"><?php p($l->t('Saved mappings')); ?></h2>
            <?php if ($_['mappings'] === []): ?><p class="library-muted"><?php p($l->t('No mappings yet.')); ?></p><?php endif; ?>
            <?php foreach (array_slice($_['mappings'], 0, 200) as $mapping): ?>
                <div class="library-maintenance-mapping-row">
                    <span><bdi dir="auto"><?php p($mapping['source_value']); ?></bdi> → <bdi dir="auto"><?php p($mapping['target_value']); ?></bdi></span>
                    <form action="<?php p($base . '/' . $mapping['source_key'] . '/remove'); ?>" method="post">
                    <?php if ($_['directoryQuery'] !== ''): ?><input type="hidden" name="directoryQuery" value="<?php p($_['directoryQuery']); ?>"><?php endif; ?>
                    <input type="hidden" name="search" value="<?php p($_['search']); ?>">
                    <input type="hidden" name="sort" value="<?php p($_['sort']); ?>">
                    <input type="hidden" name="page" value="<?php p($_['page']); ?>">
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
                        <input type="hidden" name="field" value="<?php p($field); ?>">
                        <button class="button secondary" type="submit"><?php p($l->t('Remove mapping')); ?></button>
                    </form>
                </div>
            <?php endforeach; ?>
            <?php if (count($_['mappings']) > 200): ?><p class="library-muted"><?php p($l->t('Showing the first 200 mappings.')); ?></p><?php endif; ?>
        </section>
        <?php endif; ?>
    </main>
</div>
