<?php
declare(strict_types=1);

use OCA\Library\Presentation\PublicationDate;

style('library', 'shelf-sync');
style('library', 'shelf-progress-v1');
script('library', 'shelf-sync-review-v2');
$states = ['pending' => $l->t('Queued or syncing'), 'attention' => $l->t('Needs attention'), 'synced' => $l->t('In sync'), 'missing' => $l->t('File missing')];
$groups = ['decision'=>$l->t('Needs a decision'), 'retry'=>$l->t('Waiting to retry'), 'blocked'=>$l->t('Blocked'),'mount'=>$l->t('Books on read-only storage')];
$reasons = [
    'mount_read_only'=>$l->t('Restore write access to this mount.'),
    'backup_budget' => $l->t('Waiting for space for a verified file write. Library will retry automatically.'),
    'insufficient_space' => $l->t('Waiting for space for a verified file write. Library will retry automatically.'),
    'protected_epub' => $l->t('This EPUB is protected against metadata changes. Use its value in the catalogue, or keep the two values separate.'),
    'busy' => $l->t('Another operation is using this file. Library will retry automatically.'),
    'unrepresentable_field' => $l->t('The file format cannot store this catalogue value exactly. Use the file value in the catalogue, or keep the two values separate.'),
    'complex_metadata' => $l->t('Writing this field could discard structured metadata. Use the file value in the catalogue, or keep the two values separate.'),
    'metadata_unreadable' => $l->t('Library could not read the file metadata. Check that the file opens and repair its metadata, then retry.'),
    'metadata_roundtrip_failed' => $l->t('Library could not verify the metadata write. Check the source metadata before retrying.'),
    'source_or_operation_unavailable' => $l->t('Library could not complete this operation. Check access to the source file, then retry.'),
    'protected_pdf' => $l->t('This PDF is protected against metadata changes. Use its value in the catalogue, or keep the two values separate.'),
    'initial' => $l->t('Values differed when sync was enabled'),
    'conflict' => $l->t('Choose which value to use'),
    'sidecar_disagrees' => $l->t('The companion OPF and embedded metadata disagree'),
    'source_values_disagree' => $l->t('Correct the conflicting source values and retry, or keep both values.'),
    'pdf_sources_disagree' => $l->t('The two PDF metadata sources disagree'),
    'read_only' => $l->t('The source is read-only'),
    'not_found' => $l->t('Check that the source is available and writable'),
    'locate_source' => $l->t('Locate the book to finish its pending file update.'),
    'source_unavailable' => $l->t('The source is unavailable'),
    'storage_unavailable' => $l->t('Storage is unavailable. Library will retry.'),
    'possible_relink' => $l->t('A missing book matches this file. Relink it from the original shelf or choose Use shelf layout.'),
    'filing_blocked' => $l->t('The file could not be moved'),
];
$fields = ['subtitle' => $l->t('Subtitle'), 'series' => $l->t('Series'), 'seriesNumber' => $l->t('Part in series'),
    'genres' => $l->t('Genres'), 'title' => $l->t('Title'), 'authors' => $l->t('Authors'), 'language' => $l->t('Language'),
    'publicationDate' => $l->t('Publication date'), 'subjects' => $l->t('Subjects'), 'publisher' => $l->t('Publisher'),
    'description' => $l->t('Description'), 'identifiers' => $l->t('Identifiers'), 'classifications' => $l->t('Classifications')];
$displayValues = static function (string $field, array $values): string {
    if ($field === 'publicationDate') $values = array_map(PublicationDate::forEditor(...), $values);
    return implode(' · ', $values) ?: '—';
};
$metric = static function (string $area, string $key, string $label, string $help, int $count): void { ?>
    <details class="library-progress-card" data-state="<?php p($key); ?>">
        <summary title="<?php p($help); ?>"><span><?php p($label); ?></span>
            <strong data-progress-count="<?php p($area.'.'.$key); ?>"><?php p($count); ?></strong>
        </summary>
        <p><?php p($help); ?></p>
    </details>
<?php };
$hidden = static function (string $action, int $id = 0, string $field = '', string $token = '') use ($_): void {
    foreach (['requesttoken' => $_['requestToken'], 'action' => $action, 'item' => $id,
        'field' => $field, 'token' => $token, 'filter' => $_['filter'], 'after' => $_['after']] as $name => $value) { ?>
        <input type="hidden" name="<?php p($name); ?>" value="<?php p($value); ?>">
    <?php }
};
?>
<div id="app-content">
<main class="library-sync-page library-shelf-sync">
    <header class="library-shelf-sync-header">
        <a class="button" href="<?php p($_['settingsUrl']); ?>">
            <?php p($_['hasShelf'] ? $l->t('Back to shelf settings') : $l->t('Back to Library settings')); ?>
        </a>
        <h1><?php p($l->t('Shelf sync')); ?></h1>
    </header>
    <?php if (isset($_['error'])): ?>
        <p role="alert"><?php p($_['error'] === 404 ? $l->t('Shelf unavailable') : $l->t('This choice is no longer available. Return to the shelf and refresh.')); ?></p>
    <?php else:
        $policy = $_['policy'];
        $rule = $policy['convention'];
        $shelfName = $policy['label'] ?: $policy['path'];
        $writable = $_['writable'];
        $progress = $_['progress'];
    ?>
    <div class="library-shelf-sync-identity">
        <div>
            <h2><bdi><?php p($shelfName); ?></bdi></h2>
            <?php if ($shelfName !== $policy['path']): ?><p><bdi><?php p($policy['path']); ?></bdi></p><?php endif; ?>
        </div>
        <p><?php p($writable ? $l->t('Writable shelf') : $l->t('Read-only or unavailable shelf')); ?></p>
    </div>

    <div class="library-shelf-sync-columns">
        <section class="library-shelf-sync-panel" aria-labelledby="library-shelf-sync-policy">
            <h2 id="library-shelf-sync-policy"><?php p($l->t('Sync settings')); ?></h2>
            <form class="library-shelf-sync-policy" action="<?php p($_['action']); ?>" method="post">
                <?php $hidden('configure'); ?>
                <label><?php p($l->t('Metadata')); ?>
                    <select name="mode">
                        <?php
                        $modes=['catalogue'=>$l->t('Catalogue only'),
                            'embedded-import'=>$l->t('Import changes from files').' · EPUB, PDF, CBZ, CBR',
                            'export'=>$l->t('Write catalogue changes to book files'),
                            'embedded-two-way'=>$l->t('Sync supported fields both ways').' · EPUB, PDF, CBZ, CBR'];
                        if (in_array($policy['sync_mode'],['legacy','books-legacy'],true)) {
                            $label=!empty($policy['shelf_edit_write']) ? $l->t('Write eligible edits (existing workflows)') : $l->t('Catalogue only (existing workflows)');
                            $modes=[$policy['sync_mode']=>$label]+$modes;
                        }
                        if ($policy['sync_mode']==='books-import') $modes['books-import']=$l->t('Import changes from files').' · EPUB, PDF';
                        if ($policy['sync_mode']==='books-two-way') $modes['books-two-way']=$l->t('Sync supported fields both ways').' · EPUB, PDF';
                        if ($policy['sync_mode']==='import') $modes['import']=$l->t('Import changes from files').' · EPUB, PDF, OPF';
                        if ($policy['sync_mode']==='two-way') $modes['two-way']=$l->t('Sync supported fields both ways').' · EPUB, PDF, OPF';
                        foreach ($modes as $value=>$text): ?>
                            <option value="<?php p($value); ?>"
                                <?php if ($policy['sync_mode'] === $value) print_unescaped('selected'); ?>
                                <?php if (\OCA\Library\Service\ShelfDirection::publishes($value) && !$writable) print_unescaped('disabled'); ?>><?php p($text); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if ($rule): ?>
                    <input type="hidden" name="layout" value="<?php p($policy['sync_layout']); ?>">
                <?php else: ?>
                    <label><?php p($l->t('Filing')); ?>
                        <select name="layout">
                            <?php foreach (['keep' => $l->t('Keep my layout'), 'current-shelf' => $l->t('Use the shelf filename rule'),
                                'author-title-year' => $l->t('Use author, title and year')] as $value => $text): ?>
                                <option value="<?php p($value); ?>"
                                    <?php if ($policy['sync_layout'] === $value) print_unescaped('selected'); ?>
                                    <?php if ($value !== 'keep' && !$writable) print_unescaped('disabled'); ?>><?php p($text); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <button class="primary" type="submit"><?php p($l->t('Save sync settings')); ?></button>
            </form>
            <?php if (\OCA\Library\Service\ShelfDirection::publishes($policy['sync_mode'])): ?>
                <form method="post" class="library-shelf-sync-policy" action="<?php p($_['action']); ?>">
                    <?php $hidden('conflict-policy'); ?>
                    <label><?php p($l->t('When metadata edits conflict')); ?>
                        <select name="choice">
                            <option value="review" <?php if ($policy['conflict_policy']==='review') print_unescaped('selected'); ?>><?php p($l->t('Ask me to choose')); ?></option>
                            <option value="catalogue" <?php if ($policy['conflict_policy']==='catalogue') print_unescaped('selected'); ?>><?php p($l->t('Catalogue wins')); ?></option>
                        </select>
                    </label>
                    <p><?php p($l->t('Catalogue wins also clears a conflicting file field when the catalogue value is empty.')); ?></p>
                    <button type="submit" <?php if (!$writable) print_unescaped('disabled'); ?>><?php p($l->t('Save conflict rule')); ?></button>
                </form>
            <?php endif; ?>
        </section>

        <?php if ($_['diskAvailable']): ?>
        <section class="library-shelf-sync-panel" aria-labelledby="library-shelf-sync-disk">
            <h2 id="library-shelf-sync-disk"><?php p($l->t('Direct disk changes')); ?></h2>
            <p><?php p($l->t('Last disk refresh')); ?> · <?php p($_['diskRefresh'] ? gmdate('Y-m-d H:i T', $_['diskRefresh']) : $l->t('Never')); ?></p>
            <?php if ($_['diskAdmin']): ?>
                <form method="post" action="<?php p($_['action']); ?>">
                    <?php $hidden('disk-configure'); ?>
                    <label class="library-shelf-sync-toggle"><input name="choice" value="enabled" type="checkbox" <?php if ($_['diskEnabled']) print_unescaped('checked'); ?>>
                        <?php p($l->t('Detect changes made directly on disk')); ?>
                    </label>
                    <button><?php p($l->t('Save disk settings')); ?></button>
                </form>
            <?php endif; ?>
            <?php if ($job = $_['diskJob']):
                $labels = ['queued' => $l->t('Queued'), 'running' => $l->t('Running'), 'completed' => $l->t('Completed'),
                    'failed' => $l->t('Failed'), 'cancelled' => $l->t('Cancelled')]; ?>
                <p role="status"><?php p($l->t('Scan now') . ' · ' . (int)$job['id'] . ' · ' . ($labels[$job['status']] ?? $job['status'])); ?></p>
            <?php endif; ?>
            <form method="post" action="<?php p($_['action']); ?>">
                <?php $hidden('disk-scan'); ?>
                <button><?php p($l->t('Scan now')); ?></button>
            </form>
        </section>
        <?php endif; ?>
    </div>

    <?php if ($rule): ?>
    <section class="library-shelf-sync-panel" aria-labelledby="library-shelf-sync-filing">
        <h2 id="library-shelf-sync-filing"><?php p($l->t('Filing convention')); ?></h2>
        <p><strong><bdi><?php p($rule['name']); ?></bdi></strong></p>
        <dl class="library-shelf-sync-values">
            <div>
                <dt><?php p($l->t('Folder structure')); ?></dt>
                <dd><bdi><?php p($rule['definition']['folder'] ?: $l->t('Keep current folder')); ?></bdi></dd>
            </div>
            <div>
                <dt><?php p($l->t('Filename')); ?></dt>
                <dd><bdi><?php p($rule['definition']['filename'] ?: $l->t('Keep current filename')); ?></bdi></dd>
            </div>
        </dl>
        <form method="post" action="<?php p($_['action']); ?>">
            <?php $hidden('apply-convention', 0, '', bin2hex(random_bytes(16))); ?>
            <input type="hidden" name="generation" value="<?php p($policy['filing_generation']); ?>">
            <button data-progress-apply aria-describedby="library-filing-note" <?php if ($progress['filingState'] !== 'ready') print_unescaped('disabled'); ?>>
                <?php p($l->t('Apply convention to existing books')); ?>
            </button>
        </form>
        <div id="library-filing-note">
            <p data-filing-note="running" <?php if ($progress['filingState'] !== 'running') p('hidden'); ?>><?php p($l->t('A filing batch is already running. You can apply the convention again when it finishes.')); ?></p>
            <p data-filing-note="readonly" <?php if ($progress['filingState'] !== 'readonly') p('hidden'); ?>><?php p($l->t('Filing requires a writable shelf.')); ?></p>
        </div>
        <?php if ($_['filingBatch']): ?>
            <h3><?php p($l->t('Current filing batch')); ?></h3>
            <div class="library-progress-grid">
                <?php foreach ([
                    'pending'=>[$l->t('Pending'),$l->t('Books still waiting for a filing outcome in this batch.')],
                    'moved'=>[$l->t('Completed moves'),$l->t('Books moved to their target folder or filename in this filing batch.')],
                    'already'=>[$l->t('Already filed'),$l->t('Books already at the location specified by the convention.')],
                    'custom'=>[$l->t('Custom location'),$l->t('Books keeping a manually chosen location.')],
                    'skipped'=>[$l->t('Skipped'),$l->t('Books skipped during this filing batch.')],
                    'attention'=>[$l->t('Needs attention'),$l->t('A filing or sync issue needs attention for these books.')],
                ] as $key=>[$label,$help]) $metric('filing',$key,$label,$help,(int)($_['filingCounts'][$key] ?? 0)); ?>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($rule || \OCA\Library\Service\ShelfDirection::flow($policy['sync_mode']) !== 'legacy'): ?>
    <section class="library-shelf-sync-panel" aria-labelledby="library-shelf-sync-activity" data-shelf-review
        data-progress-url="<?php p($_['url'].'?progress=1'); ?>" data-progress-context="<?php p($progress['context']); ?>">
        <h2 id="library-shelf-sync-activity"><?php p($l->t('Sync activity')); ?></h2>
        <p class="hidden-visually" data-shelf-review-status role="status"></p>
        <?php if (!in_array(\OCA\Library\Service\ShelfDirection::flow($policy['sync_mode']),['legacy','catalogue'],true)): ?>
            <p><?php p($l->t('The first scan records existing differences. New edits are processed in the background.')); ?></p>
            <details>
                <summary><?php p($l->t('Initial shelf differences')); ?></summary>
                <?php if ($policy['sync_plan'] !== null): ?>
                    <p role="status"><?php p($l->t('Syncing')); ?></p>
                <?php else: ?>
                    <form method="post" action="<?php p($_['action']); ?>">
                        <?php $hidden('initial'); ?>
                        <button name="choice" value="file"><?php p($l->t('Import initial differences')); ?></button>
                        <?php if (\OCA\Library\Service\ShelfDirection::publishes($policy['sync_mode'])): ?>
                            <button name="choice" value="catalogue"><?php p($l->t('Write initial catalogue values')); ?></button>
                        <?php endif; ?>
                        <button name="choice" value="keep"><?php p($l->t('Keep initial differences')); ?></button>
                        <?php if (!$rule && $policy['sync_layout'] !== 'keep'): ?>
                            <button name="choice" value="layout"><?php p($l->t('Apply layout to existing books')); ?></button>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            </details>
        <?php endif; ?>
        <label class="library-progress-live" data-live-control hidden>
            <input type="checkbox" checked data-live-toggle>
            <?php p($l->t('Update counters every 30 seconds')); ?>
        </label>
        <p data-progress-message role="status"></p>
        <div data-shelf-review-counts>
        <h3><?php p($l->t('Book status')); ?></h3>
        <div class="library-progress-grid">
            <?php foreach ([
                'pending'=>[$states['pending'],$l->t('Books waiting for a check or being processed by the worker.')],
                'decision'=>[$groups['decision'],$l->t('Books with one or more metadata differences that need your choice.')],
                'retry'=>[$groups['retry'],$l->t('Books the worker will try again after a temporary problem.')],
                'blocked'=>[$groups['blocked'],$l->t('Open the book in the review list to see what needs fixing before sync can continue.')],
                'mount'=>[$groups['mount'],$l->t('Books waiting for write access to their storage.')],
                'synced'=>[$states['synced'],$l->t('The check finished with no outstanding work under this shelf’s settings. Matching values and differences you chose to keep can both reach this state.')],
                'indexing'=>[$l->t('Awaiting catalogue indexing'),$l->t('Books awaiting author or series indexing. This count can overlap other book states.')],
            ] as $key=>[$label,$help]) $metric('books',$key,$label,$help,(int)($progress['books']->$key ?? 0)); ?>
        </div>
        <h3><?php p($l->t('Completed operations')); ?></h3>
        <p><?php p($l->t('A book can reach In sync without a file write or move.')); ?></p>
        <div class="library-progress-grid">
            <?php foreach ([
                'imports'=>[$l->t('Catalogue updates'),$l->t('Metadata updates imported into the catalogue during this sync period.')],
                'writes'=>[$l->t('Verified file writes'),$l->t('Metadata writes to book files acknowledged after verification during this sync period.')],
                'moves'=>[$l->t('Moves confirmed by sync'),$l->t('Moves acknowledged by the sync worker during this sync period. Filing batch totals use the current batch instead.')],
            ] as $key=>[$label,$help]) $metric('books',$key,$label,$help,(int)$progress['books']->$key); ?>
        </div>
        <?php foreach (['oldest'=>$l->t('Oldest waiting book'),'latest'=>$l->t('Last worker activity')] as $key=>$label): ?>
            <p <?php if (!$progress[$key]) p('hidden'); ?>><?php p($label); ?> · <span data-progress-time="<?php p($key); ?>"><?php p($progress[$key]); ?></span></p>
        <?php endforeach; ?>
            <div id="library-shelf-mount-access" <?php if (empty($_['attentionCounts']['mount'])) p('hidden'); ?>>
                <strong><?php p($l->t('Restore write access to this mount.')); ?></strong>
                <a href="<?php p($_['url'].'?filter=mount'); ?>"><?php p($l->t('Books on read-only storage')); ?></a>
                <form method="post" action="<?php p($_['action']); ?>"><?php $hidden('probe-mount'); ?>
                    <button><?php p($l->t('Recheck storage')); ?></button>
                </form>
            </div>
        </div>
        <div class="library-shelf-sync-toolbar">
            <form method="get" action="<?php p($_['url']); ?>">
                <label><?php p($l->t('Show books')); ?>
                    <select name="filter">
                        <?php foreach (['all' => $l->t('All')] + $groups + $states as $value => $text): ?>
                            <option value="<?php p($value); ?>" <?php if ($value === $_['filter']) print_unescaped('selected'); ?>><?php p($text); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button><?php p($l->t('Refresh book list')); ?></button>
            </form>
            <div data-shelf-review-missing>
            <?php $missing = array_filter($_['books'], static fn($book) => $book['locate']);
            if ($missing): ?>
                <form method="post" action="<?php p($_['action']); ?>">
                    <?php $hidden('find-moves');
                    foreach ($missing as $book): ?>
                        <input type="hidden" name="rows[<?php p((int)$book['item_id']); ?>]" value="1">
                    <?php endforeach; ?>
                    <button><?php p($l->t('Find moved books on this page')); ?></button>
                </form>
            <?php endif; ?>
            </div>
        </div>
        <div data-shelf-review-results>
        <?php foreach ($_['books'] as $book): ?>
            <article class="library-shelf-sync-book" id="library-shelf-book-<?php p((int)$book['item_id']); ?>">
                <header>
                    <h3><a href="<?php p($_['catalogue'] . '?details=' . (int)$book['item_id']); ?>"><bdi><?php p($book['title']); ?></bdi></a></h3>
                    <p><?php p($book['status']==='attention' ? $groups[$book['attention_group']] : $states[$book['status']]); ?>
                        <?php if ($book['attention_group']==='retry' && $book['due_at']>1): ?>
                            · <?php p($l->t('Retry after %s', [gmdate('Y-m-d H:i \\U\\T\\C',(int)$book['due_at'])])); ?>
                        <?php endif; ?>
                        <?php if ($book['last_ok']) p(' · ' . $l->t('Last synced') . ' ' . gmdate('Y-m-d H:i \\U\\T\\C', (int)$book['last_ok'])); ?>
                        <?php if ($book['custom']): ?> · <span><?php p($l->t('Custom location')); ?></span><?php endif; ?>
                    </p>
                </header>
                <?php foreach ($book['differences'] ?? [] as $field=>$pair): ?>
                    <details><summary><?php p($fields[$field] ?? $field); ?></summary>
                        <dl class="library-shelf-sync-values">
                            <div><dt><?php p($l->t('File')); ?></dt><dd><bdi><?php p($displayValues($field,$pair['file'])); ?></bdi></dd></div>
                            <div><dt><?php p($l->t('Catalogue')); ?></dt><dd><bdi><?php p($displayValues($field,$pair['catalogue'])); ?></bdi></dd></div>
                        </dl>
                    </details>
                <?php endforeach; ?>
                <?php if (!empty($book['retryExhausted'])): ?>
                    <p><?php p($l->t('Automatic retries stopped. Check storage and file access, then retry.')); ?></p>
                <?php endif; ?>
                <?php if ($book['error']): ?>
                    <p><?php p(!empty($book['retryExhausted']) ? str_replace('_', ' ', $book['error']) : ($reasons[$book['error']] ?? str_replace('_', ' ', $book['error'])));
                        if ($book['filingReason']) p(' · ' . $book['filingReason']); ?></p>
                <?php endif; ?>
                <?php foreach ($book['fields'] as $field => $issue): ?>
                    <form class="library-shelf-sync-conflict" method="post" action="<?php p($_['action']); ?>"
                        id="library-shelf-choice-<?php p((int)$book['item_id']); ?>-<?php p($field); ?>" data-shelf-review-choice>
                        <?php $hidden('resolve', (int)$book['item_id'], $field, $issue['token']);
                            $split = $issue['state'] === 'sidecar_disagrees';
                            $ambiguous = isset($issue['embedded']) || isset($issue['xmp']) || isset($issue['sidecar']); ?>
                        <fieldset tabindex="-1">
                            <legend><?php p($fields[$field] ?? $field); ?> · <?php p($reasons[$issue['state']] ?? str_replace('_', ' ', $issue['state'])); ?></legend>
                            <dl class="library-shelf-sync-values">
                                <div><dt><?php p($split ? $l->t('Companion OPF') : $l->t('File')); ?></dt><dd><bdi><?php p($displayValues($field, $issue['file'])); ?></bdi></dd></div>
                                <div><dt><?php p($l->t('Catalogue')); ?></dt><dd><bdi><?php p($displayValues($field, $issue['catalogue'])); ?></bdi></dd></div>
                                <?php foreach (['embedded' => $l->t('Embedded metadata'), 'sidecar' => $l->t('Companion OPF'),
                                    'info' => 'PDF Info', 'xmp' => 'XMP'] as $source => $text):
                                    if (isset($issue[$source])): ?>
                                        <div><dt><?php p($text); ?></dt><dd><bdi><?php p($displayValues($field, (array)$issue[$source])); ?></bdi></dd></div>
                                    <?php endif;
                                endforeach; ?>
                            </dl>
                            <?php if (!$split && $ambiguous): ?>
                                <p><?php p($l->t('Correct the conflicting source values and retry, or keep both values.')); ?></p>
                            <?php endif; ?>
                            <?php if ($book['status']!=='attention' || $book['attention_group']!=='retry'): ?>
                            <?php $canUseCatalogue = ($issue['writable'] ?? true) && ($split || !$ambiguous) && \OCA\Library\Service\ShelfDirection::publishes($policy['sync_mode']) && $writable && !in_array($issue['state'], ['unrepresentable_field','complex_metadata','protected_pdf','protected_epub','read_only','metadata_roundtrip_failed'], true); ?>
                            <div class="library-shelf-sync-toolbar">
                                <?php if (!$ambiguous): ?>
                                    <button name="choice" value="file"><?php p($l->t('Use file value')); ?></button>
                                <?php endif; ?>
                                <?php if ($canUseCatalogue): ?>
                                        <button name="choice" value="catalogue"><?php p($l->t('Use catalogue value')); ?></button>
                                <?php endif; ?>
                                <button name="choice" value="keep"><?php p($l->t('Keep both values')); ?></button>
                            </div>
                            <details>
                                <summary><?php p($l->t('What happens to this field?')); ?></summary>
                                <?php if (!$ambiguous): ?>
                                    <p><?php p($l->t('Use file value copies the displayed file value into the catalogue.')); ?></p>
                                <?php endif; ?>
                                <?php if ($canUseCatalogue): ?>
                                    <p><?php p($l->t('Use catalogue value queues the displayed catalogue value for writing and verification.')); ?></p>
                                <?php endif; ?>
                                <p><?php p($l->t('Keep both values preserves the difference on unchanged scans. Later edits follow the shelf conflict policy.')); ?></p>
                            </details>
                            <?php endif; ?>
                        </fieldset>
                    </form>
                <?php endforeach; ?>
                <?php if ($book['locate']): ?>
                    <form method="post" action="<?php p($_['action']); ?>">
                        <?php $hidden('inspect-source', (int)$book['item_id']); ?>
                        <label><?php p($l->t('New file path in Files')); ?><input required type="text" name="path"></label>
                        <button><?php p($l->t('Check replacement source')); ?></button>
                    </form>
                <?php endif; ?>
                <?php
                $layoutAvailable = ($rule || $policy['sync_layout'] !== 'keep') && $writable
                    && ($book['status'] !== 'attention' || $book['custom'] || in_array($book['error'], ['filing_blocked','possible_relink'], true));
                $canRetry = !empty($book['retryExhausted']) || $book['error'] || array_intersect(array_column($book['fields'], 'state'),
                    ['sidecar_disagrees','source_values_disagree','pdf_sources_disagree','read_only','complex_metadata','unrepresentable_field','protected_pdf','protected_epub','metadata_roundtrip_failed']);
                if ($canRetry || $layoutAvailable): ?>
                    <form method="post" action="<?php p($_['action']); ?>">
                        <?php $hidden('resolve', (int)$book['item_id']); ?>
                        <?php if ($canRetry): ?><button name="choice" value="retry"><?php p($l->t('Retry')); ?></button><?php endif; ?>
                        <?php if ($layoutAvailable): ?><button name="choice" value="layout"><?php p($l->t('Use shelf layout')); ?></button><?php endif; ?>
                    </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <?php if (!$_['books']): ?><p><?php p($l->t('No books in this view.')); ?></p><?php endif; ?>
        <?php if ($_['more']): ?>
            <a class="button" href="<?php p($_['url'] . '?' . http_build_query(['filter' => $_['filter'], 'after' => end($_['books'])['item_id']])); ?>">
                <?php p($l->t('Next')); ?>
            </a>
        <?php endif; ?>
        </div>
    </section>
    <?php endif; endif; ?>
</main>
</div>
