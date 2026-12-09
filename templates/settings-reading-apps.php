<?php /** @var array $_ */ /** @var \OCP\IL10N $l */ ?>
<section id="library-reading-apps" class="section" aria-labelledby="library-reading-apps-title">
    <h2 id="library-reading-apps-title"><?php p($l->t('Reading apps')); ?></h2>
    <p><?php p($l->t('Use an OPDS reader to browse your catalogue and download books. Library saves reading positions when you use its built-in EPUB reader.')); ?></p>
    <label><?php p($l->t('OPDS catalogue URL')); ?>
        <input type="url" readonly size="48" value="<?php p($_['catalogue']); ?>">
    </label>
    <p><?php p($l->t('Create an app password for this device in Nextcloud Security settings. Use HTTPS when connecting over the internet.')); ?></p>
    <form method="post" action="<?php p($_['create']); ?>">
        <label><?php p($l->t('Device name')); ?>
            <input name="label" required maxlength="80" autocomplete="off">
        </label>
        <label><?php p($l->t('Nextcloud app password')); ?><input type="password" name="appPassword" required autocomplete="off"></label>
        <button type="submit"><?php p($l->t('Connect reader')); ?></button>
    </form>
    <p><?php p($l->t('Disconnecting a device here removes its Library catalogue access. Revoke the app password in Security settings to disconnect it from Nextcloud.')); ?></p>
    <?php if ($_['devices']): ?>
        <ul>
        <?php foreach ($_['devices'] as $device): ?>
            <li><bdi><?php p($device['label']); ?></bdi> · <?php p(strtoupper($device['adapter'])); ?> ·
                <?php p($device['last_used'] ? $l->t('Last successful request') . ' ' . $l->l('datetime', (int)$device['last_used']) : $l->t('Awaiting first request')); ?>
                <button type="button" data-revoke="<?php p($device['login']); ?>"><?php p($l->t('Disconnect device')); ?></button>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <div role="status" data-feedback data-revoke-url="<?php p($_['revoke']); ?>"></div>
</section>
