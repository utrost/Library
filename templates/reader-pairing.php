<?php /** @var array $_ */ /** @var \OCP\IL10N $l */ ?>
<main id="app-content"><div class="section">
    <h1><?php p($l->t('KOReader progress sync')); ?></h1>
    <?php if ($_['book'] === null): ?>
        <p role="alert"><?php p($l->t('This book is unavailable.')); ?></p>
    <?php else: ?>
        <h2><bdi dir="auto"><?php p($_['book']['filename']); ?></bdi></h2>
        <?php if ($_['status'] !== 200): ?>
            <p role="alert"><?php p($_['status'] === 409
                ? $l->t('This file matches another binding. Review your synced books before changing it.')
                : $l->t('This book could not be paired.')); ?></p>
        <?php endif; ?>
        <?php if ($_['book']['paired']): ?>
            <p role="status"><?php p($_['book']['observed'] ? $l->t('KOReader has synced this edition.')
                : $l->t('Paired. Push or pull progress in KOReader, then reload this page to verify.')); ?></p>
        <?php else: ?>
            <form method="post" action="<?php p($_['action']); ?>">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
                <input type="hidden" name="grant" value="<?php p($_['grant']); ?>">
                <button type="submit"><?php p($l->t('Enable progress sync for this book')); ?></button>
            </form>
        <?php endif; ?>
        <p><a href="<?php p($_['details']); ?>"><?php p($l->t('Book details')); ?></a></p>
    <?php endif; ?>
    <p><a href="<?php p($_['settings']); ?>"><?php p($l->t('Reading apps')); ?></a></p>
</div></main>
