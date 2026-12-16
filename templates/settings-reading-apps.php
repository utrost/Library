<?php /** @var array $_ */ /** @var \OCP\IL10N $l */ ?>
<section id="library-reading-apps" class="library-panel library-reader-settings" aria-labelledby="library-reading-apps-title">
    <h2 id="library-reading-apps-title"><?php p($l->t('Reading apps')); ?></h2>
    <section class="library-reader-setup" aria-labelledby="library-opds-setup-title">
    <h3 id="library-opds-setup-title"><?php p($l->t('OPDS')); ?></h3>
    <p><?php p($l->t('Use an OPDS reader to browse your catalogue and download books. Library saves reading positions when you use its built-in EPUB reader.')); ?></p>
    <div class="library-settings-copy">
        <label for="library-opds-url"><?php p($l->t('OPDS catalogue URL')); ?></label>
        <input type="url" id="library-opds-url" readonly value="<?php p($_['catalogue']); ?>">
        <button type="button" class="button secondary" data-library-copy="library-opds-url" data-copied="<?php p($l->t('Copied')); ?>"
            data-copy-manual="<?php p($l->t('Select and copy the URL.')); ?>"><?php p($l->t('Copy URL')); ?></button>
        <span role="status"></span>
    </div>
    <p><?php p($l->t('Create an app password for this device in Nextcloud Security settings. Use HTTPS when connecting over the internet.')); ?></p>
    <form method="post" action="<?php p($_['create']); ?>">
        <label><?php p($l->t('Device name')); ?>
            <input name="label" required maxlength="80" autocomplete="off">
        </label>
        <label><?php p($l->t('Device access')); ?>
            <select name="adapter"><option value="opds"><?php p('OPDS'); ?></option><option value="rustreader"><?php p($l->t('RustReader passage exchange')); ?></option><option value="rustreader-notes"><?php p($l->t('RustReader linked notes')); ?></option></select>
        </label>
        <label><?php p($l->t('Nextcloud app password')); ?><input type="password" name="appPassword" required autocomplete="off"></label>
        <button type="submit"><?php p($l->t('Connect reader')); ?></button>
    </form>
    <p><?php p($l->t('Disconnecting a device removes its Library access. Revoke its app password in Security settings to disconnect it from Nextcloud.')); ?></p>
    </section>
    <section class="library-reader-setup" aria-labelledby="library-koreader-setup-title">
    <h3 id="library-koreader-setup-title"><?php p($l->t('KOReader progress sync')); ?></h3>
    <p><?php p($l->t('Use a separate login for each device. In KOReader choose Progress sync, set the custom sync server, then log in. Use binary document matching.')); ?></p>
    <p><?php p($l->t('Install the Library plugin on each KOReader device to sync highlights and notes in paired EPUBs.')); ?>
        <a href="<?php p($_['koAnnotationPlugin']); ?>"><?php p($l->t('Download KOReader annotation plugin')); ?></a>
    </p>
    <div class="library-settings-copy">
        <label for="library-sync-url"><?php p($l->t('Custom sync server')); ?></label>
        <input type="url" id="library-sync-url" readonly value="<?php p($_['syncServer']); ?>">
        <button type="button" class="button secondary" data-library-copy="library-sync-url" data-copied="<?php p($l->t('Copied')); ?>"
            data-copy-manual="<?php p($l->t('Select and copy the URL.')); ?>"><?php p($l->t('Copy URL')); ?></button>
        <span role="status"></span>
    </div>
    <form method="post" action="<?php p($_['create']); ?>" data-ko-create>
        <input type="hidden" name="adapter" value="koreader">
        <label><?php p($l->t('KOReader device name')); ?><input name="label" required maxlength="80" autocomplete="off"></label>
        <button type="submit"><?php p($l->t('Create sync login')); ?></button>
    </form>
    <div hidden data-ko-secret>
        <p><?php p($l->t('Copy these credentials into this device now. The password is shown once.')); ?></p>
        <label><?php p($l->t('Sync username')); ?><input readonly name="login" spellcheck="false"></label>
        <label><?php p($l->t('Sync password')); ?><input readonly name="password" spellcheck="false" autocomplete="off"></label>
        <button type="button" data-done><?php p($l->t('Done')); ?></button>
    </div>
    <details>
        <summary><?php p($l->t('Books to sync with KOReader')); ?></summary>
        <p><?php p($l->t('In book details, choose KOReader progress sync to pair that edition.')); ?></p>
        <p><?php p($l->t('Enter the publication number from the book details URL. For a shared book also enter the grant number from its OPDS download URL. Library checks access on every sync.')); ?></p>
        <form method="post" action="<?php p($_['bind']); ?>" data-bind>
            <label><?php p($l->t('Library publication number')); ?><input type="number" min="1" name="itemId" required></label>
            <label><?php p($l->t('Shared grant number (optional)')); ?><input type="number" min="0" name="grant" value="0"></label>
            <button type="submit"><?php p($l->t('Enable progress sync for this book')); ?></button>
        </form>
        <ul data-documents data-restored-url="<?php p($_['restored']); ?>" data-forget-url="<?php p($_['forget']); ?>">
            <?php foreach ($_['bindings'] as $binding): ?>
                <li><?php p($l->t('Library publication number') . ' ' . $binding['item_id']); ?>
                    <button type="button" data-restored="<?php p($binding['digest']); ?>"><?php p($l->t('Review archived place')); ?></button>
                    <button type="button" data-forget="<?php p($binding['digest']); ?>"><?php p($l->t('Stop syncing this book')); ?></button>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($_['next']): ?><a href="<?php p($_['next']); ?>"><?php p($l->t('More books')); ?></a><?php endif; ?>
    </details>
    </section>
    <details>
        <summary><?php p($l->t('What each reader can sync')); ?></summary>
        <dl>
            <dt><?php p($l->t('Library reader')); ?></dt>
            <dd><?php p($l->t('Read EPUBs and resume the same passage on another signed-in device.')); ?></dd>
            <dt><?php p('OPDS'); ?></dt><dd><?php p($l->t('Browse, search and download. Your reading app keeps its own position and annotations.')); ?></dd>
            <dt><?php p('KOReader'); ?></dt><dd><?php p($l->t('Sync exact positions between KOReader devices for paired books. Get the file through OPDS or transfer it yourself.')); ?></dd>
            <dt><?php p('EPUB Viewer'); ?></dt><dd><?php p($_['viewerVersion']===null ? $l->t('Disabled on this account. The built-in reader is available.')
                : $l->t('Version %s is available through Files. EPUB Viewer manages its own positions.', [$_['viewerVersion']])); ?></dd>
            <dt><?php p('Moon+ Reader · BOOX NeoReader'); ?></dt><dd><?php p($l->t('Keep positions and annotations in the device app. Library has no verified importer for these readers.')); ?></dd>
        </dl>
    </details>
    <?php if ($_['devices']): ?>
        <ul>
        <?php foreach ($_['devices'] as $device): ?>
            <li><bdi><?php p($device['label']); ?></bdi> · <?php p(strtoupper($device['adapter'])); ?> ·
                <?php p($device['last_used'] ? $l->t('Last successful request') . ' ' . $l->l('datetime', (int)$device['last_used']) : $l->t('Awaiting first request')); ?>
                <button type="button" data-check="<?php p($device['login']); ?>"><?php p($l->t('Check device activity')); ?></button>
                <button type="button" data-revoke="<?php p($device['login']); ?>"><?php p($l->t('Disconnect device')); ?></button>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <details>
        <summary><?php p($l->t('Manage personal reading history')); ?></summary>
        <p><?php p($l->t('Curation archives include eligible saved places. Clearing removes your current positions, earlier checkpoints and book sync pairings. You can delete prepared archives separately.')); ?></p>
        <button type="button" data-clear-url="<?php p($_['clear']); ?>"><?php p($l->t('Clear my reading history')); ?></button>
    </details>
    <div role="status" data-feedback data-check-url="<?php p($_['check']); ?>" data-revoke-url="<?php p($_['revoke']); ?>"></div>
</section>
