<?php
declare(strict_types=1);
style('library', 'shelf-sync');
script('library', 'filing-conventions-v1');
$selected = $_['selected'];
$rule = $selected['definition'] ?? [];
$draft = $_['draft'];
$form = $draft['form'] ?? $rule;
$hidden = static function (string $name, mixed $value): void {
    ?><input type="hidden" name="<?php p($name); ?>" value="<?php p($value); ?>"><?php
};
$context = static function () use ($_, $hidden): void {
    foreach (['fromShelf', 'owner', 'after'] as $name) $hidden($name, $_[$name]);
};
$post = static function (string $action) use ($_, $hidden, $context): void {
    $context();
    $hidden('requesttoken', $_['token']);
    $hidden('action', $action);
};
$labelByPart = ['folder' => $l->t('Folder structure'), 'filename' => $l->t('Filename')];
$keepByPart = ['folder' => $l->t('Keep current folder'), 'filename' => $l->t('Keep current filename')];
?>
<div id="app-content">
<main class="library-sync-page library-conventions">
    <header class="library-convention-heading">
        <a class="button" href="<?php p($_['settingsUrl']); ?>">
            <?php p($_['fromShelf'] > 0 ? $l->t('Back to shelf settings') : $l->t('Back to Library settings')); ?>
        </a>
        <h1><?php p($l->t('Filing and naming')); ?></h1>
    </header>
    <?php if ($_['error']): ?><p role="alert"><?php p($_['error']); ?></p><?php endif; ?>
    <?php if ($_['saved']): ?><p role="status"><?php p($l->t('Convention saved.')); ?></p><?php endif; ?>
    <div class="library-convention-chooser" role="group" aria-label="<?php p($l->t('Conventions')); ?>">
        <form method="get" action="<?php p($_['index']); ?>">
            <?php $context(); ?>
            <label><?php p($l->t('Open a convention')); ?>
                <select name="edit">
                    <option value="0"><?php p($l->t('New convention')); ?></option>
                    <?php foreach ($_['rules'] as $entry): ?>
                        <option value="<?php p($entry['id']); ?>" <?php if ($selected && (int)$selected['id'] === (int)$entry['id']) print_unescaped('selected'); ?>><?php p($entry['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit"><?php p($l->t('Open')); ?></button>
        </form>
        <?php if ($_['rules']): ?>
        <form method="get" action="<?php p($_['index']); ?>">
            <?php $context(); ?>
            <label><?php p($l->t('Start from a preset')); ?>
                <select name="copy" required>
                    <option value="">—</option>
                    <?php foreach ($_['rules'] as $entry): ?>
                        <option value="<?php p($entry['id']); ?>" <?php if ($_['copy'] === (int)$entry['id']) print_unescaped('selected'); ?>><?php p($entry['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit"><?php p($l->t('Use as new convention')); ?></button>
        </form>
        <?php endif; ?>
    </div>

    <section>
        <h2><?php p($selected ? $selected['name'] : $l->t('New convention')); ?></h2>
        <form id="library-convention-editor" data-preview="<?php p($_['preview']); ?>" method="post" action="<?php p($_['action']); ?>">
            <?php $post('save'); $hidden('id', $selected['id'] ?? 0); $hidden('revision', $draft['revision'] ?? $selected['revision'] ?? 0); ?>
            <label><?php p($l->t('Convention name')); ?>
                <input required maxlength="120" name="name" value="<?php p($draft['name'] ?? $selected['name'] ?? ''); ?>">
            </label>
            <p id="library-convention-template-help"><?php p($l->t('Leave a template empty to keep the current folder or filename. Enclose optional text in brackets.')); ?>
                <code dir="ltr"><?php p('[%series_number% - ]'); ?></code>
            </p>
            <?php foreach ($labelByPart as $key => $label): ?>
                <fieldset class="library-convention-template">
                    <legend><?php p($label); ?></legend>
                    <input type="text" dir="ltr" spellcheck="false" maxlength="1024" aria-label="<?php p($label); ?>"
                        aria-describedby="library-convention-template-help" name="form[<?php p($key); ?>]" value="<?php p($form[$key] ?? ''); ?>">
                    <div class="library-convention-actions">
                        <label><?php p($l->t('Insert tag')); ?>
                            <select data-tag-for="<?php p($key); ?>">
                                <option value="">—</option>
                                <?php foreach ($_['tags'] as $tag => $meaning): ?>
                                    <?php if ($tag === 'extension' && $key === 'folder') continue; ?>
                                    <option value="<?php p('%' . $tag . '%'); ?>"><?php p('%' . $tag . '% · ' . $meaning); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="button" data-keep="<?php p($key); ?>"><?php p($keepByPart[$key]); ?></button>
                    </div>
                </fieldset>
            <?php endforeach; ?>
            <div class="library-convention-example">
                <label><?php p($l->t('Example book')); ?>
                    <select name="sample">
                        <option value="fiction"><?php p($l->t('Fiction in a series')); ?></option>
                        <option value="standalone"><?php p($l->t('Standalone without year')); ?></option>
                        <option value="nonfiction"><?php p($l->t('Nonfiction with classifications')); ?></option>
                    </select>
                </label>
                <div role="status" aria-atomic="true">
                    <p data-preview-error hidden></p>
                    <dl data-preview-values hidden>
                        <dt><?php p($l->t('Example folder')); ?></dt>
                        <dd><bdi data-example-folder data-keep-label="<?php p($keepByPart['folder']); ?>" data-root="<?php p($l->t('Shelf root')); ?>"></bdi></dd>
                        <dt><?php p($l->t('Example filename')); ?></dt>
                        <dd><bdi data-example-filename></bdi></dd>
                    </dl>
                </div>
            </div>
            <div class="library-convention-options">
                <label><?php p($l->t('Missing value')); ?>
                    <select name="form[missing]">
                        <?php foreach (['hold' => $l->t('Leave book in place'), 'skip' => $l->t('Skip folder level or keep filename'), 'fallback' => $l->t('Use fallback text')] as $key => $label): ?>
                            <option value="<?php p($key); ?>" <?php if (($form['missing'] ?? 'hold') === $key) print_unescaped('selected'); ?>><?php p($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label data-convention-fallback><?php p($l->t('Fallback text')); ?>
                    <input name="form[fallback]" value="<?php p($form['fallback'] ?? ''); ?>">
                </label>
            </div>
            <details class="library-convention-preferences">
                <summary><?php p($l->t('Preferred values')); ?></summary>
                <p><?php p($l->t('Separate preferred values with semicolons. Without a match, the first value in sorted order is used.')); ?></p>
                <?php foreach (['subject', 'language', 'genre', 'dewey', 'lcc'] as $key): ?>
                    <label><?php p($_['tags'][$key]); ?>
                        <input name="form[prefer][<?php p($key); ?>]" value="<?php p($form['prefer'][$key] ?? implode('; ', $rule['preferences'][$key] ?? [])); ?>">
                    </label>
                <?php endforeach; ?>
            </details>
            <div class="library-convention-actions">
                <button class="primary" type="submit"><?php p($l->t('Save convention')); ?></button>
                <a class="button" href="<?php p($_['settingsUrl']); ?>"><?php p($l->t('Cancel')); ?></a>
            </div>
        </form>

        <?php if ($selected): ?>
            <form method="post" action="<?php p($_['action']); ?>">
                <?php $post('remove'); $hidden('id', $selected['id']); $hidden('revision', $selected['revision']); ?>
                <button <?php if ((int)$selected['assignments']) print_unescaped('disabled'); ?>><?php p($l->t('Delete convention')); ?></button>
                <span><?php p($l->t('Assigned shelves') . ' · ' . $selected['assignments']); ?></span>
            </form>
        <?php endif; ?>
    </section>

    <?php if ($_['fromShelf'] === 0): ?>
    <section>
        <h2><?php p($l->t('Shelf assignments')); ?></h2>
        <form method="get" action="<?php p($_['index']); ?>">
            <?php $hidden('edit', $selected['id'] ?? 0); ?>
            <label><?php p($l->t('Account ID')); ?> <input name="owner" value="<?php p($_['owner']); ?>"></label>
            <button><?php p($l->t('Filter')); ?></button>
        </form>
        <?php foreach ($_['shelves'] as $shelf): ?>
            <form method="post" action="<?php p($_['action']); ?>">
                <?php $post('assign'); $hidden('root', $shelf['id']); $hidden('generation', $shelf['filing_generation']); ?>
                <label><bdi><?php p($shelf['user_id'] . ' · ' . ($shelf['label'] ?: $l->t('Shelf')) . ' #' . $shelf['id']); ?></bdi>
                    <select name="assignment">
                        <option value="0:0"><?php p($l->t('Use existing filing settings')); ?></option>
                        <?php foreach ($_['rules'] as $entry): ?>
                            <option value="<?php p($entry['id'] . ':' . $entry['revision']); ?>" <?php if ((int)$shelf['filing_rule'] === (int)$entry['id']) print_unescaped('selected'); ?>><?php p($entry['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button><?php p($l->t('Assign convention')); ?></button>
            </form>
        <?php endforeach; ?>
        <?php if ($_['more']): ?>
            <a href="<?php p($_['index'] . '?' . http_build_query(['edit' => $selected['id'] ?? 0, 'owner' => $_['owner'], 'after' => end($_['shelves'])['id']])); ?>"><?php p($l->t('Next')); ?></a>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
</div>
