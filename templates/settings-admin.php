<?php
/** @var array $_ */
$settings = $_['thumbnailSettings'];
?>
<div id="library-settings" class="section library-admin-settings">
    <h1><?php p($l->t('Library administration')); ?></h1>
    <p><?php p($l->t('Manage cover caching, metadata providers and background workers for all Library users.')); ?></p>
    <nav class="library-settings-navigation" aria-label="<?php p($l->t('Library administration')); ?>">
        <a href="#library-cover-cache-heading"><?php p($l->t('Cover thumbnail cache')); ?></a>
        <a href="#library-provider-settings"><?php p($l->t('Book metadata lookup')); ?></a>
        <a href="#library-background-jobs"><?php p($l->t('Background work')); ?></a>
        <a href="<?php p($_['personalSettingsUrl']); ?>"><?php p($l->t('Personal settings')); ?></a>
    </nav>
    <h2 id="library-cover-cache-heading"><?php p($l->t('Cover thumbnail cache')); ?></h2>
    <form method="post" action="<?php p($_['saveUrl']); ?>">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
        <p><label for="library-thumbnail-budget"><?php p($l->t('Cache budget per account (MiB)')); ?></label><span data-library-help><?php p($l->t('Maximum thumbnail data per account, divided across 256 shards. Set 0 to disable disk caching. Existing entries are trimmed gradually by maintenance.')); ?></span>
        <input id="library-thumbnail-budget" type="number" name="budgetMiB" min="0" max="1024" required value="<?php p($settings['budgetMiB']); ?>"></p>
        <p><label for="library-thumbnail-retention"><?php p($l->t('Retention (hours)')); ?></label><span data-library-help><?php p($l->t('Expired thumbnails are regenerated on demand and removed gradually by maintenance. Originals remain intact.')); ?></span>
        <input id="library-thumbnail-retention" type="number" name="retentionHours" min="1" max="720" required value="<?php p($settings['retentionHours']); ?>"></p>
        <p><label><input type="checkbox" name="browserPdf" value="1" <?php if ($_['browserPdf']) echo 'checked'; ?>> <?php p($l->t('Generate missing PDF covers in the browser')); ?></label></p>
        <p><label><?php p($l->t('Simultaneous server PDF renders')); ?> <select name="pdfSlots"><option value="1" <?php if ($_['pdfSlots']==='1') echo 'selected'; ?>>1</option><option value="2" <?php if ($_['pdfSlots']!=='1') echo 'selected'; ?>>2</option></select></label></p>
        <button type="submit"><?php p($l->t('Save')); ?></button>
    </form>
    <form data-browser-enabled="<?php p($_['browserPdf'] ? '1' : '0'); ?>" data-library-pdf-test="<?php p($_['coverTestUrl']); ?>">
        <label><?php p($l->t('PDF book ID from the details link')); ?> <input name="book" type="number" min="1" required></label>
        <button type="submit"><?php p($l->t('Test PDF covers')); ?></button>
        <output role="status"></output><img alt="" hidden width="100">
    </form>
</div>
<div id="library-provider-settings" class="section library-admin-settings library-provider-settings">
    <h2><?php p($l->t('Book metadata lookup')); ?></h2>
    <p><?php p($l->t('In Book Details, people choose a provider and Search. Only then is the ISBN or title and author sent to that provider. Suggestions must be reviewed and saved manually.')); ?></p>
    <?php if ($_['providerResult'] === 'saved'): ?>
        <p class="library-settings-success" role="status"><?php p($l->t('Metadata provider settings saved.')); ?></p>
    <?php elseif ($_['providerResult'] === 'invalid-request'): ?>
        <p class="library-warning" role="alert"><?php p($l->t('The provider settings were not saved. Check the fields and try again.')); ?></p>
    <?php endif; ?>
    <form method="post" action="<?php p($_['providerSaveUrl']); ?>">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
        <fieldset class="library-provider-fieldset">
            <legend><?php p($l->t('Open Library')); ?></legend>
            <label class="library-provider-checkbox" for="library-openlibrary-enabled">
                <input id="library-openlibrary-enabled" type="checkbox" name="openLibraryEnabled" value="1" <?php if ($_['openLibraryEnabled']): ?>checked<?php endif; ?>>
                <?php p($l->t('Enable Open Library lookup')); ?>
            </label>
            <p class="library-provider-note"><?php p($l->t('No API key is needed.')); ?></p>
        </fieldset>
        <fieldset class="library-provider-fieldset">
            <legend><?php p($l->t('Comic Vine')); ?></legend>
            <label class="library-provider-checkbox">
                <input type="checkbox" name="comicVineEnabled" value="1" <?php if (!empty($_['comicVineEnabled'])): ?>checked<?php endif; ?>>
                <?php p($l->t('Enable personal Comic Vine lookup for non-commercial use')); ?>
            </label>
        </fieldset>
        <fieldset class="library-provider-fieldset">
            <legend><?php p($l->t('Google Books')); ?></legend>
            <label class="library-provider-checkbox" for="library-googlebooks-enabled">
                <input id="library-googlebooks-enabled" type="checkbox" name="googleBooksEnabled" value="1" <?php if ($_['googleBooksEnabled']): ?>checked<?php endif; ?>>
                <?php p($l->t('Enable Google Books lookup')); ?>
            </label>
            <p><a href="<?php p($_['personalGoogleUrl']); ?>"><?php p($l->t('Add your Google Books API key in Personal settings → Library.')); ?></a></p>
            <?php if ($_['legacyGoogleBooksKey']): ?>
                <label class="library-provider-checkbox">
                    <input type="checkbox" name="removeGoogleBooksKey" value="1">
                    <?php p($l->t('Delete the retired shared Google Books key')); ?>
                </label>
            <?php endif; ?>
        </fieldset>
        <fieldset class="library-provider-fieldset">
            <legend><?php p($l->t('DNB (German National Library)')); ?></legend>
            <label class="library-provider-checkbox" for="library-dnb-enabled">
                <input id="library-dnb-enabled" type="checkbox" name="dnbEnabled" value="1" <?php if ($_['dnbEnabled']): ?>checked<?php endif; ?>>
                <?php p($l->t('Enable DNB lookup')); ?>
            </label>
            <p class="library-provider-note"><?php p($l->t('No API key is needed.')); ?> <?php p($l->t('Search the German National Library catalogue by ISBN or title and author. Covers are not included.')); ?></p>
        </fieldset>
        <fieldset class="library-provider-fieldset">
            <legend><?php p($l->t('Library of Congress')); ?></legend>
            <label class="library-provider-checkbox" for="library-loc-enabled">
                <input id="library-loc-enabled" type="checkbox" name="locEnabled" value="1" <?php if ($_['locEnabled']): ?>checked<?php endif; ?>>
                <?php p($l->t('Enable Library of Congress lookup')); ?>
            </label>
            <p class="library-provider-note"><?php p($l->t('No API key is needed.')); ?> <?php p($l->t('Search the Library of Congress catalogue by ISBN or title and author. Covers are not included.')); ?></p>
        </fieldset>
        <section class="library-usage" aria-labelledby="library-usage-title"
                 data-test-url="<?php p($_['testUrl']); ?>"
                 data-testing="<?php p($l->t('Testing…')); ?>"
                 data-failed="<?php p($l->t('Could not complete the test. Try again.')); ?>">
            <h3 id="library-usage-title"><?php p($l->t('Provider usage on this instance')); ?></h3>
            <p><?php p($l->t('Limits apply across all accounts. Enter 0 for unlimited. Each connection test sends one request using your saved settings.')); ?></p>
            <table class="library-usage-table" aria-labelledby="library-usage-title">
                <thead><tr>
                    <th scope="col"><?php p($l->t('Provider')); ?></th>
                    <th scope="col"><?php p($l->t('Instance limit')); ?></th>
                    <th scope="col"><?php p($l->t('Used')); ?></th>
                    <th scope="col"><?php p($l->t('Last 30 days')); ?></th>
                    <th scope="col"><?php p($l->t('Connection')); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($_['usage'] as $provider => $usage):
                    $hourly = $provider === 'comicvine';
                    $period = $hourly ? $l->t('Per rolling hour') : $l->t('Per day');
                    $used = $hourly ? $usage['hour'] : $usage['today']; ?>
                    <tr data-provider="<?php p($provider); ?>">
                        <th scope="row"><?php p($usage['name']); ?>
                            <?php if ($usage['lastError']): ?><small><?php p($l->t('Last failed request at %s', [gmdate('Y-m-d H:i T', (int)$usage['lastError'])])); ?></small><?php endif; ?>
                        </th>
                        <td class="library-usage-limit">
                            <label><input type="number" min="0" max="99999999" required name="<?php p($provider.'Budget'); ?>"
                                aria-label="<?php p($usage['name'].' · '.$period); ?>" value="<?php p($usage['budget']); ?>">
                                <span><?php p($period); ?></span></label>
                        </td>
                        <td><strong data-used><?php p($used); ?></strong>
                            <span class="library-usage-unit"><?php p($hourly ? $l->t('Last hour') : $l->t('Today')); ?></span></td>
                        <td><strong data-month><?php p($usage['month']); ?></strong>
                            <span class="library-usage-mobile"><?php p($l->t('Last 30 days')); ?></span></td>
                        <td class="library-usage-connection">
                            <button type="button" data-test aria-label="<?php p($l->t('Test connection to %s', [$usage['name']])); ?>"><?php p($l->t('Test connection')); ?></button>
                            <output role="status" aria-live="polite"></output>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="library-provider-note"><?php p($l->t('Google Books resets at midnight Pacific time. Other daily limits reset at midnight UTC. Google Books and Comic Vine tests use your personal key.')); ?></p>
        </section>
        <button type="submit" class="primary"><?php p($l->t('Save provider settings')); ?></button>
    </form>
</div>

<section class="section library-admin-workers" id="library-background-jobs" data-jobs-url="<?php p($_['backgroundJobsUrl']); ?>"
    data-never="<?php p($l->t('No run recorded yet')); ?>"
    data-disconnected="<?php p($l->t('Could not refresh job status.')); ?>"
    data-updated="<?php p($l->t('Last successful refresh')); ?>">
    <?php include __DIR__ . '/job-schedules.php'; ?>
    <button type="button" data-refresh><?php p($l->t('Refresh')); ?></button>
    <span data-connection role="status"></span>
</section>
<div class="section" id="library-filing-conventions"><h2><?php p($l->t('Filing and naming')); ?></h2><a href="<?php p($_['filingConventionsUrl']); ?>"><?php p($l->t('Manage shelf conventions')); ?></a></div>
