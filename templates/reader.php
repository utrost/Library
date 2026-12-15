<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<main class="lr-shell" id="library-reader" data-item="<?php p($_['itemId']); ?>">
    <header class="lr-header">
        <a class="lr-back" href="<?php p($_['catalogue']); ?>"><?php p($l->t('Back to results')); ?></a>
        <a class="lr-details" href="<?php p($_['details']); ?>"><?php p($l->t('Book details')); ?></a>
        <h1 dir="auto"><?php p($_['title'] ?? $l->t('Library reader')); ?></h1>
        <?php if (isset($_['files'])): ?><a href="<?php p($_['files']); ?>"><?php p($l->t('Open in Files')); ?></a><?php endif; ?>
        <?php if (isset($_['download'])): ?><a href="<?php p($_['download']); ?>"><?php p(isset($_['files']) ? $l->t('Download source') : $l->t('Download shared file')); ?></a><?php endif; ?>
    </header>
    <?php if (isset($_['error'])): ?>
        <section class="lr-error"><h2><?php p($l->t('Unable to open this section')); ?></h2>
            <p><?php p($_['error']); ?></p>
            <?php if (isset($_['title'])): ?><a href="<?php p($_['chapterUrl'] . '0'); ?>"><?php p($l->t('Go to the beginning')); ?></a><?php endif; ?>
        </section>
    <?php else: ?>
        <nav class="lr-controls" aria-label="<?php p($l->t('Reading controls')); ?>">
            <details class="lr-contents">
                <summary><?php p($l->t('Contents')); ?></summary>
                <ol>
                    <?php $entries = $_['contents'] ?: array_map(static fn ($n) => [$n, '', $l->t('Section %s', [$n + 1])], range(0, $_['total'] - 1));
                    foreach ($entries as [$section, $fragment, $label]): ?>
                        <li><a href="<?php p($_['chapterUrl'] . $section . $fragment); ?>" <?php if ($section === $_['chapter']) print 'aria-current="location"'; ?>><?php p($label); ?></a></li>
                    <?php endforeach; ?>
                </ol>
            </details>
            <?php if (!empty($_['printPages'])): ?>
            <details class="lr-contents lr-print-pages">
                <summary><?php p($l->t('Print pages')); ?></summary>
                <ol>
                    <?php foreach ($_['printPages'] as [$section, $fragment, $label]): ?>
                        <li><a href="<?php p($_['chapterUrl'] . $section . $fragment); ?>"><?php p($label); ?></a></li>
                    <?php endforeach; ?>
                </ol>
            </details>
            <?php endif; ?>
            <span class="lr-number"><?php p($l->t('Section %1$s of %2$s', [$_['chapter'] + 1, $_['total']])); ?></span>
            <div class="lr-step">
                <?php if ($_['chapter'] > 0): ?><a href="<?php p($_['chapterUrl'] . ($_['chapter'] - 1)); ?>" aria-label="<?php p($l->t('Previous section')); ?>">←</a><?php endif; ?>
                <?php if ($_['chapter'] + 1 < $_['total']): ?><a href="<?php p($_['chapterUrl'] . ($_['chapter'] + 1)); ?>" aria-label="<?php p($l->t('Next section')); ?>">→</a><?php endif; ?>
            </div>
            <button type="button" id="reader-find" hidden><?php p($l->t('Find')); ?></button>
            <button type="button" id="reader-more" hidden aria-expanded="false"><?php p($l->t('More')); ?></button>
            <button type="button" id="reading-tools" hidden><?php p($l->t('Reading tools')); ?></button>
            <?php if (!empty($_['fixedPage'])): ?>
                <label class="lr-fixed-zoom" hidden><?php p($l->t('Page zoom')); ?>
                    <select>
                        <option value="1"><?php p($l->t('Fit page')); ?></option>
                        <option value="1.5">150%</option>
                        <option value="2">200%</option>
                        <option value="3">300%</option>
                    </select>
                </label>
            <?php endif; ?>
            <details class="lr-appearance" hidden>
                <summary><?php p($l->t('Reading appearance')); ?></summary>
                <div class="lr-settings">
                    <div class="lr-size" role="group" aria-labelledby="lr-size-label">
                        <span id="lr-size-label"><?php p($l->t('Text size')); ?></span>
                        <button type="button" data-size="-1" aria-label="<?php p($l->t('Smaller text')); ?>">−</button>
                        <output aria-live="polite"></output>
                        <button type="button" data-size="1" aria-label="<?php p($l->t('Larger text')); ?>">+</button>
                    </div>
                    <label><?php p($l->t('Line spacing')); ?>
                        <select name="spacing">
                            <option value="compact"><?php p($l->t('Compact')); ?></option>
                            <option value="standard" selected><?php p($l->t('Standard')); ?></option>
                            <option value="relaxed"><?php p($l->t('Relaxed')); ?></option>
                        </select>
                    </label>
                    <label><?php p($l->t('Theme')); ?>
                        <select name="theme">
                            <option value="auto"><?php p($l->t('Follow Nextcloud')); ?></option>
                            <option value="sepia"><?php p($l->t('Sepia')); ?></option>
                            <option value="contrast"><?php p($l->t('High contrast')); ?></option>
                            <option value="light"><?php p($l->t('Light')); ?></option>
                            <option value="dark"><?php p($l->t('Dark')); ?></option>
                        </select>
                    </label>
                    <label><?php p($l->t('Typeface')); ?>
                        <select name="font"><option value="serif"><?php p($l->t('Serif')); ?></option><option value="sans"><?php p($l->t('Sans serif')); ?></option><option value="mono"><?php p($l->t('Monospace')); ?></option></select>
                    </label>
                    <label><?php p($l->t('Installed font name')); ?>
                        <input type="text" name="customFont" maxlength="80" autocomplete="off">
                    </label>
                    <label><?php p($l->t('Line width')); ?>
                        <select name="measure"><option value="narrow"><?php p($l->t('Narrow')); ?></option><option value="standard" selected><?php p($l->t('Standard')); ?></option><option value="wide"><?php p($l->t('Wide')); ?></option></select>
                    </label>
                    <label><?php p($l->t('Page navigation')); ?>
                        <select name="turns"><option value="scroll"><?php p($l->t('Scrolling')); ?></option><option value="screen"><?php p($l->t('Screen by screen')); ?></option><option value="columns"><?php p($l->t('Two-column pages')); ?></option></select>
                    </label>
                </div>
            </details>
            <span class="lr-screen-turns"><button type="button" data-turn="-1" aria-label="<?php p($l->t('Previous screen')); ?>">‹</button><button type="button" data-turn="1" aria-label="<?php p($l->t('Next screen')); ?>">›</button></span>
        </nav>
        <section class="lr-scroll" tabindex="0" aria-label="<?php p($l->t('Reading area')); ?>"
            data-tools-module="<?php p($_['toolsModule']); ?>" data-tools="<?php p($_['tools']); ?>" data-workspace="<?php p($_['workspace']); ?>" data-read="<?php p($_['read']); ?>"
            data-size="<?php p($_['size']); ?>" data-download="<?php p($_['download']); ?>" data-text-url="<?php p($_['textUrl']); ?>" data-grant="<?php p($_['grant']); ?>" data-user-key="<?php p($_['userKey']); ?>"
            data-position="<?php p($_['position']); ?>" data-revision="<?php p($_['revision']); ?>" data-version="<?php p($_['version']); ?>"
            data-chapter="<?php p($_['chapter']); ?>" data-block="<?php p($_['block']); ?>" data-fraction="<?php p($_['fraction']); ?>"
            data-resource="<?php p($_['resource']); ?>" data-total="<?php p($_['total']); ?>" data-page-token="<?php p($_['pageToken']); ?>"
            data-text-block="<?php p($_['textBlock']); ?>" data-character="<?php p($_['character']); ?>" data-inset="<?php p($_['inset']); ?>"
            data-explicit="<?php p((int)$_['explicit']); ?>"
            data-conflict="<?php p($l->t('Your saved place changed. Reopen this book to continue from it.')); ?>"
            data-unsaved="<?php p($l->t('Your place could not be saved.')); ?>">
            <?php if ($_['changed']): ?><p class="lr-note"><?php p($l->t('The file has changed since your last visit. Reading starts with this edition’s first section.')); ?></p><?php endif; ?>
            <?php if ($_['markup'] === null): ?>
                <p class="lr-error" role="status"><?php p($_['sectionMessage'] ?? $l->t('This section could not be displayed. Choose another section or open the original in Files.')); ?></p>
            <?php else: ?>
            <?php /* EpubBook::chapter reconstructs this article from text and allowlisted elements and attributes. */
            print_unescaped($_['markup']); ?>
            <?php endif; ?>
            <nav class="lr-turn" aria-label="<?php p($l->t('Section navigation')); ?>">
                <?php if ($_['chapter'] > 0): ?><a rel="prev" href="<?php p($_['chapterUrl'] . ($_['chapter'] - 1)); ?>">← <?php p($l->t('Previous section')); ?></a><?php endif; ?>
                <?php if ($_['chapter'] + 1 < $_['total']): ?><a rel="next" href="<?php p($_['chapterUrl'] . ($_['chapter'] + 1)); ?>"><?php p($l->t('Next section')); ?> →</a><?php endif; ?>
            </nav>
        </section>
        <p class="lr-status" role="status" hidden></p>
    <?php endif; ?>
</main>
