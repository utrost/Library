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
    <?php if (in_array($_['providerResult'], ['test-ok','test-failed','rate-limited'],true)): ?>
        <p role="status"><?php p(match($_['providerResult']) {'test-ok'=>$l->t('Connection succeeded.'),'rate-limited'=>$l->t('Provider request limit reached.'), default=>$l->t('Connection failed. Check the provider settings.')}); ?></p>
    <?php endif; ?>
    <?php if ($_['providerResult'] === 'saved'): ?>
        <p class="library-settings-success" role="status"><?php p($l->t('Metadata provider settings saved.')); ?></p>
    <?php elseif ($_['providerResult'] === 'invalid-key'): ?>
        <p class="library-warning" role="alert"><?php p($l->t('Enter a valid Google Books API key (letters, numbers, hyphens and underscores; up to 256 characters). No settings were changed.')); ?></p>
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
            <legend><?php p($l->t('Comic Vine reference')); ?></legend>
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
            <p class="library-provider-note" role="status"><?php p($_['googleBooksKeyConfigured'] ? $l->t('API key configured') : $l->t('API key not configured')); ?></p>
            <label for="library-googlebooks-key"><?php p($l->t('Google Books API key')); ?></label>
            <input id="library-googlebooks-key" type="password" name="googleBooksApiKey" maxlength="256" autocomplete="new-password" spellcheck="false" aria-describedby="library-googlebooks-key-help">
            <p id="library-googlebooks-key-help" class="library-provider-note"><?php p($l->t('Leave blank to keep the stored key. The key is never shown here again.')); ?></p>
            <label class="library-provider-checkbox" for="library-googlebooks-remove-key">
                <input id="library-googlebooks-remove-key" type="checkbox" name="removeGoogleBooksKey" value="1">
                <?php p($l->t('Remove stored Google Books API key')); ?>
            </label>
            <p><a href="https://console.cloud.google.com/apis/api/books.googleapis.com/quotas" target="_blank" rel="noopener noreferrer"><?php p($l->t('View project quota in Google Cloud')); ?></a></p>
            <div class="library-provider-instructions">
                <h3><?php p($l->t('Set up Google Books')); ?></h3>
                <ol>
                    <li><?php p($l->t('In your Google Cloud project, enable the Books API and create an API key.')); ?> <a href="https://developers.google.com/books/docs/v1/using" target="_blank" rel="noopener noreferrer"><?php p($l->t('Google Books API guide')); ?></a></li>
                    <li><?php p($l->t('Restrict the key to the Books API. If your server has a fixed outbound IP address, restrict it to that IP as well. This is a server-side key, so do not use website referrer restrictions.')); ?> <a href="https://docs.cloud.google.com/docs/authentication/api-keys" target="_blank" rel="noopener noreferrer"><?php p($l->t('Google API key restrictions')); ?></a></li>
                    <li><?php p($l->t('Paste the key above, leave Google Books enabled, then save. Each Nextcloud server uses its own key.')); ?></li>
                </ol>
                <p class="library-provider-note"><?php p($l->t('Keep the key out of screenshots, support requests and source control. Lookup runs on the server; the key is not sent to the browser.')); ?></p>
            </div>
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
        <h3><?php p($l->t('Provider usage on this instance')); ?></h3>
        <p><?php p($l->t('Library spaces requests to each provider at least one second apart. Set a daily budget, or enter zero for no local ceiling.')); ?></p>
        <?php foreach ($_['usage'] as $provider=>$usage): ?>
            <p><label><?php p($usage['name'].' · '.$l->t('Daily budget')); ?> <input type="number" min="0" max="99999999" required name="<?php p($provider.'Budget'); ?>" value="<?php p($usage['budget']); ?>"></label>
            <?php p($l->t('%1$s today, %2$s in the last 30 days',[$usage['today'],$usage['month']])); ?> · <?php p($l->t('Resets at %s',[gmdate('Y-m-d H:i T',$usage['reset'])])); ?>
            <?php if ($usage['lastError']) p(' · '.$l->t('Last failed request at %s',[gmdate('Y-m-d H:i T',$usage['lastError'])])); ?></p>
        <?php endforeach; ?>
        <button type="submit" class="primary"><?php p($l->t('Save provider settings')); ?></button>
    </form>
    <form method="post" action="<?php p($_['testUrl']); ?>">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
        <label><?php p($l->t('Test provider')); ?><select name="provider"><?php foreach ($_['usage'] as $provider=>$usage): ?><option value="<?php p($provider); ?>"><?php p($usage['name']); ?></option><?php endforeach; ?></select></label>
        <button type="submit"><?php p($l->t('Test connection (uses one request)')); ?></button>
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
