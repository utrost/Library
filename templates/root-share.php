<?php
/** @var array $_ */
$view = (string)($_['view'] ?? 'index');
$catalogue = (string)($_['catalogueUrl'] ?? '');
$language = (string)($_['languageUrl'] ?? '');
$mappings = (string)($_['valueMappingsUrl'] ?? '');
$_['maintenanceActive'] = 'shares';
$indexUrl = (string)($_['indexUrl'] ?? '');
$grantId = (int)($_['grantId'] ?? 0);
$notice = (string)($_['notice'] ?? '');
$displayShelf = static fn (string $name): string => $name === 'Shared shelf' ? $l->t('Shared shelf') : $name;
$messages = [
    'ready' => $l->t('Ready to share'),
    'invalid_selection_many' => $l->t('Choose shelves and people, up to 100 combinations.'),
    'selected_only' => $l->t('Only selected books are already shared. Review that grant before sharing the entire shelf.'),
    'shared' => $l->t('Library access was shared. The recipient can browse the selected books.'),
    'revoked' => $l->t('Library access was removed.'),
    'invalid_recipient' => $l->t('Choose an existing, enabled Nextcloud user.'),
    'invalid_root' => $l->t('This shelf cannot be shared. Choose an enabled folder you own.'),
    'invalid_selection' => $l->t('Choose a list with 1–100 available, shareable books from this shelf.'),
    'sharing_not_allowed' => $l->t('Nextcloud sharing policy or source permissions do not allow sharing these books.'),
    'mount_sharing_disabled' => $l->t('Enable sharing for this mount in Nextcloud External storage or ask an administrator to enable it.'),
    'files_acceptance_pending' => $l->t('Ask the recipient to accept the pending folder invitation in Nextcloud Files, then review Library sharing again.'),
    'files_access_required' => $l->t('Share this folder with the user in Nextcloud Files using Can view, then ask them to accept it.'),
    'recipient_has_writable_access' => $l->t('Change this user’s existing Files access to Can view before sharing in Library.'),
    'share_limit_reached' => $l->t('This library has reached the current 100-share limit.'),
    'already_shared' => $l->t('This shelf is already shared with that user.'),
    'existing_share_changed' => $l->t('This share no longer has the expected access. Remove access below, then review and share again.'),
    'revocation_pending' => $l->t('This share is awaiting Files cleanup. Remove access again before creating it.'),
    'share_changed' => $l->t('The shelf, Files access, or selected books changed. Review sharing again before confirming.'),
    'share_failed' => $l->t('Could not share this shelf. Try again.'),
    'files_share_cleanup_pending' => $l->t('Sharing needs cleanup. Use Remove access below to retry. Check Nextcloud Files if cleanup remains pending.'),
    'share_not_found' => $l->t('This share is no longer available.'),
    'cleanup_pending' => $l->t('Library access is hidden, but Files share cleanup is pending. Retry Remove access.'),
];
?>
<div id="app-content" class="library-maintenance-shell">
    <?php include __DIR__ . '/maintenance-navigation.php'; ?>
    <main class="library-maintenance-main">
        <div class="library-app library-shared-page">
    <a class="library-shared-back" href="<?php p($view === 'index' ? (string)$_['catalogueUrl'] : ($view === 'book' ? (string)($_['backUrl'] ?? $indexUrl . '/' . $grantId) : $indexUrl)); ?>">← <?php p($view === 'index' ? $l->t('Library') : ($view === 'book' ? $l->t('Shared books') : $l->t('Shared libraries'))); ?></a>

    <?php if ($view === 'index'): ?>
        <h1><?php p($l->t('Shared libraries')); ?></h1>
        <?php if (isset($messages[$notice])): ?><p class="library-shared-notice" role="status"><?php p($messages[$notice]); ?></p><?php endif; ?>
        <section class="library-panel" aria-labelledby="library-received-heading">
            <h2 id="library-received-heading"><?php p($l->t('Shared with me')); ?></h2>
            <p class="library-muted"><?php p($l->t('Browse books that another Nextcloud user has shared with you. Your own reading lists and book details are separate.')); ?></p>
            <?php if (in_array('access-changed', $_['unavailable'] ?? [], true)): ?><p><?php p($l->t('Access to a shared shelf has changed. Ask the owner to check the Files share and Library access.')); ?></p><?php endif; ?>
            <?php if (in_array('cleanup-pending', $_['unavailable'] ?? [], true)): ?><p><?php p($l->t('A shelf owner is finishing share cleanup. Access through that Library share has ended.')); ?></p><?php endif; ?>
            <?php if (empty($_['received'])): ?><p><?php p($l->t('No shared libraries yet.')); ?></p><?php endif; ?>
            <ul class="library-shared-list">
                <?php foreach (($_['received'] ?? []) as $grant): ?>
                    <li>
                        <?php if ($grant['status'] === 'ready'): ?><a href="<?php p($catalogue . '?' . http_build_query(['share' => (int)$grant['id']])); ?>"><strong><bdi dir="auto"><?php p($displayShelf((string)$grant['rootLabel'])); ?></bdi></strong></a><?php else: ?><strong><bdi dir="auto"><?php p($displayShelf((string)$grant['rootLabel'])); ?></bdi></strong><?php endif; ?>
                        <span class="library-muted"><?php p($l->t('Shared by')); ?> <bdi dir="auto"><?php p((string)$grant['ownerId']); ?></bdi><?php if ($grant['accessMode'] === 'library_only'): ?> · <?php p($l->t('Selected books')); ?><?php endif; ?></span>
                        <?php if ($grant['status'] === 'awaiting-acceptance'): ?><span class="library-muted"><?php p($l->t('Accept the Files share to browse this shelf.')); ?></span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (isset($_['receivedNext'])): ?><a href="<?php p($indexUrl . '?before=' . (int)$_['receivedNext']); ?>"><?php p($l->t('Next shared shelves')); ?></a><?php endif; ?>
        </section>
        <section class="library-panel" aria-labelledby="library-sharing-heading">
            <h2 id="library-sharing-heading"><?php p($l->t('Share one of my shelves')); ?></h2>
            <p class="library-muted"><?php p($l->t('Share selected books directly through Library, or reuse an existing read-only Nextcloud Files share.')); ?></p>
            <?php if (empty($_['roots'])): ?><p><?php p($l->t('Add and enable a shelf in Library settings before sharing.')); ?></p><?php else: ?>
                <form method="post" action="<?php p((string)$_['previewUrl']); ?>" class="library-shared-form">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                    <label><?php p($l->t('Access')); ?><select name="filesMode" data-library-share-mode>
                        <option value="reuse"><?php p($l->t('Existing read-only Files share')); ?></option>
                        <option value="library_only"<?php if ($_['selectedBooksMode'] ?? false) print_unescaped(' selected'); ?>><?php p($l->t('Selected books only — no Files share')); ?></option>
                    </select></label>
                    <label data-library-share-list-label><?php p($l->t('Books to share')); ?><select name="listId" data-library-share-list>
                        <option value=""><?php p($l->t('Choose a list')); ?></option>
                        <?php foreach (($_['shareableLists'] ?? []) as $list): ?><option value="<?php p((string)$list['id']); ?>"<?php if ($list['id'] === ($_['selectedListId'] ?? 0)) print_unescaped(' selected'); ?>><?php p((string)$list['name'] . ' (' . (int)$list['count'] . ')'); ?></option><?php endforeach; ?>
                    </select></label>
                    <p class="library-muted" data-library-share-list-help><?php p($l->t('The list must contain 1–100 available books from this shelf. Only those books will be shared. Later list changes do not change this share. Recipients can download these books; opening them in Nextcloud requires a separate Files share.')); ?></p>
                    <label><?php p($l->t('Nextcloud username')); ?><input name="recipient" maxlength="64" required autocomplete="off"></label>
                    <div data-library-share-recipient-picker data-url="<?php p((string)$_['recipientSuggestionsUrl']); ?>"
                        data-eligibility-url="<?php p((string)$_['eligibilityUrl']); ?>"
                        data-messages="<?php p(json_encode($messages, JSON_THROW_ON_ERROR)); ?>" hidden></div>
                    <label><?php p($l->t('Shelf')); ?><select name="rootId" required>
                        <?php foreach ($_['roots'] as $root): ?><option value="<?php p((string)$root['id']); ?>"<?php if ((int)$root['id'] === (int)($_['selectedRootId'] ?? 0)) print_unescaped(' selected'); ?>><?php p((string)($root['label'] ?: $root['path'])); ?></option><?php endforeach; ?>
                    </select></label>
                    <div class="library-share-eligibility-help" data-library-share-eligibility hidden>
                        <p role="status" data-library-share-eligibility-status></p>
                        <ul data-library-share-eligibility-reasons></ul>
                        <button class="button secondary" type="button" data-library-share-recheck><?php p($l->t('Recheck Files access')); ?></button>
                    </div>
                    <button class="button primary" type="submit"><?php p($l->t('Review sharing')); ?></button>
                </form>
            <?php endif; ?>
            <?php if (!empty($_['roots'])): ?>
                <details><summary><?php p($l->t('Share multiple shelves and people')); ?></summary>
                    <form method="post" action="<?php p($_['manyUrl']); ?>">
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
                        <fieldset><legend><?php p($l->t('Shelves')); ?></legend>
                            <?php foreach ($_['roots'] as $root): ?><label><input type="checkbox" name="roots[]" value="<?php p($root['id']); ?>"> <?php p($root['label'] ?: $root['path']); ?></label><?php endforeach; ?>
                        </fieldset>
                        <label><?php p($l->t('Nextcloud usernames, one per line')); ?><textarea name="people" required></textarea></label>
                        <div hidden data-library-multi-picker data-url="<?php p($_['recipientSuggestionsUrl']); ?>"></div>
                        <button type="submit"><?php p($l->t('Review sharing')); ?></button>
                    </form>
                </details>
            <?php endif; ?>
            <?php if (!empty($_['owned'])): ?>
                <h3><?php p($l->t('People with access')); ?></h3>
                <?php if (array_filter($_['owned'], static fn (array $grant): bool => !empty($grant['managedFilesShare']) || $grant['status'] === 'cleanup-pending')): ?><p class="library-muted"><?php p($l->t('Library-managed Files shares can remain active after disabling Library. Remove access here first, or remove them in Nextcloud Files.')); ?></p><?php endif; ?>
                <ul class="library-shared-list">
                    <?php foreach ($_['owned'] as $grant): ?>
                        <li>
                            <div><strong><bdi dir="auto"><?php p($displayShelf((string)$grant['rootLabel'])); ?></bdi></strong><span><bdi dir="auto"><?php p((string)$grant['recipientName']); ?></bdi> (<bdi dir="auto"><?php p((string)$grant['recipientId']); ?></bdi>) · <?php if ($grant['accessMode'] === 'library_only'): ?><?php p($l->t('Selected books')); ?><?php if ($grant['scopeName'] !== ''): ?>: <bdi dir="auto"><?php p((string)$grant['scopeName']); ?></bdi><?php endif; ?> · <?php endif; ?><?php p(match ($grant['status']) {
                                'ready' => $l->t('Ready'),
                                'cleanup-pending' => $l->t('Cleanup pending'),
                                'awaiting-acceptance' => $l->t('Waiting for the recipient to accept the Files share'),
                                default => $l->t('Access changed. Review sharing settings and source permissions.'),
                            }); ?></span><?php if ($grant['status'] === 'cleanup-pending'): ?><p class="library-muted"><?php p($l->t('Automatic cleanup preserves Files shares that were changed or cannot be identified. Review the share in Files. If you remove it there, retry Remove access to finish Library cleanup.')); ?></p><?php endif; ?></div>
                            <form method="post" action="<?php p($indexUrl . '/' . (int)$grant['id'] . '/revoke'); ?>"><input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>"><button class="button secondary" type="submit" aria-label="<?php p($l->t('Remove access for %s to %s', [(string)$grant['recipientName'] . ' (' . (string)$grant['recipientId'] . ')', (string)$grant['rootLabel']])); ?>"><?php p($l->t('Remove access')); ?></button></form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php elseif ($view === 'many'): ?>
        <h1><?php p($l->t('Review read-only sharing')); ?></h1>
        <p><?php p($l->t('Newly indexed books in this shelf become available to browse and download while the recipient has read access.')); ?></p>
        <p><?php p($l->t('Library shows only indexed books and their publication details. Existing Files access may also expose every file and subfolder in this shelf, including unindexed files. Personal reading details and lists remain private.')); ?></p>
        <form method="post" action="<?php p($_['manyUrl']); ?>">
            <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
            <textarea name="people" hidden><?php p($_['people']); ?></textarea>
            <?php foreach ($_['roots'] as $id): ?><input type="hidden" name="roots[]" value="<?php p($id); ?>"><?php endforeach; ?>
            <ul><?php foreach ($_['matrix'] as $i => $pair): ?>
                <li><bdi><?php p($pair['root']); ?></bdi> · <bdi><?php p($pair['person']); ?></bdi> · <?php p($messages[$pair['status']]); ?>
                    <?php if ($pair['status'] === 'ready'): ?><input type="hidden" name="approved[<?php p($i); ?>]" value="<?php p($pair['file']); ?>"><?php endif; ?>
                </li>
            <?php endforeach; ?></ul>
            <?php if (in_array('ready', array_column($_['matrix'], 'status'), true)): ?><button type="submit"><?php p($l->t('Share read-only')); ?></button><?php endif; ?>
            <button type="submit" formaction="<?php p($_['manyUrl']); ?>" name="recheck" value="1"><?php p($l->t('Recheck Files access')); ?></button>
        </form>
        <a href="<?php p($indexUrl); ?>"><?php p($l->t('People with access')); ?></a>
    <?php elseif ($view === 'confirm'): $grant = $_['grantPreview']; ?>
        <h1><?php p($l->t('Review read-only sharing')); ?></h1>
        <section class="library-panel" aria-labelledby="library-shared-confirm-heading">
            <h2 id="library-shared-confirm-heading"><?php p($l->t('Confirm access')); ?></h2>
            <dl class="library-shared-facts">
                <dt><?php p($l->t('Shelf')); ?></dt><dd><bdi dir="auto"><?php p((string)$grant['rootLabel']); ?></bdi></dd>
                <dt><?php p($l->t('Nextcloud user')); ?></dt><dd><bdi dir="auto"><?php p((string)$grant['recipientName']); ?></bdi> (<bdi dir="auto"><?php p((string)$grant['recipientId']); ?></bdi>)</dd>
                <dt><?php p($l->t('Access')); ?></dt><dd><?php if ($grant['filesMode'] === 'library_only'): ?><?php p($l->t('Selected books only, without a Nextcloud Files share')); ?><?php else: ?><?php p($l->t('Use the recipient’s existing read-only Files access. Library will not remove that Files share later.')); ?><?php endif; ?></dd>
                <?php if ($grant['filesMode'] === 'library_only'): ?><dt><?php p($l->t('Books')); ?></dt><dd><bdi dir="auto"><?php p((string)$grant['scopeName']); ?></bdi> · <?php p((string)$grant['bookCount']); ?></dd><?php endif; ?>
            </dl>
            <?php if ($grant['filesMode'] === 'library_only'): ?>
                <details><summary><?php p($l->t('Review selected books')); ?></summary>
                    <ul class="library-shared-list">
                        <?php foreach ($grant['reviewBooks'] as $book): ?>
                            <li><div><strong><bdi dir="auto"><?php p($book['title']); ?></bdi></strong><span class="library-muted"><bdi dir="auto"><?php p($book['path']); ?></bdi></span></div></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
            <p class="library-muted"><?php p($grant['filesMode'] === 'library_only'
                ? $l->t('Only the selected books and their publication details will be available through Library. The recipient can download their files. Personal reading details and lists remain private.')
                : $l->t('Library shows only indexed books and their publication details. Existing Files access may also expose every file and subfolder in this shelf, including unindexed files. Personal reading details and lists remain private.')); ?></p>
            <p><?php p($grant['filesMode'] === 'library_only'
                ? $l->t('Adding books to the list or shelf later does not add them to this share.')
                : $l->t('Newly indexed books in this shelf become available to browse and download while the recipient has read access.')); ?></p>
            <p><?php p($l->t('Revoking this grant ends access through this Library share. Separate Files shares and copies already downloaded remain available.')); ?></p>
            <form method="post" action="<?php p((string)$_['grantUrl']); ?>" class="library-shared-form">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                <input type="hidden" name="rootId" value="<?php p((string)$grant['rootId']); ?>">
                <input type="hidden" name="recipient" value="<?php p((string)$grant['recipientId']); ?>">
                <input type="hidden" name="rootFileId" value="<?php p((string)$grant['rootFileId']); ?>">
                <input type="hidden" name="filesMode" value="<?php p((string)$grant['filesMode']); ?>">
                <?php if ($grant['filesMode'] === 'library_only'): ?><input type="hidden" name="listId" value="<?php p((string)$grant['listId']); ?>"><input type="hidden" name="selectionHash" value="<?php p((string)$grant['selectionHash']); ?>"><?php endif; ?>
                <input type="hidden" name="confirmed" value="1">
                <button class="button primary" type="submit"><?php p($l->t('Share read-only')); ?></button>
                <a class="button secondary" href="<?php p($indexUrl); ?>"><?php p($l->t('Cancel')); ?></a>
            </form>
        </section>
    <?php elseif ($view === 'shelf'): ?>
        <h1><bdi dir="auto"><?php p($displayShelf((string)$_['rootLabel'])); ?></bdi></h1>
        <p class="library-muted"><?php p($l->t('Shared read-only by')); ?> <bdi dir="auto"><?php p((string)$_['ownerName']); ?></bdi></p>
        <section class="library-panel" aria-label="<?php p($l->t('Shared books')); ?>">
            <?php $filters = $_['filters']; $pageQuery = $filters + ['search' => $_['search']]; ?>
            <form method="get" action="<?php p($indexUrl . '/' . $grantId); ?>" class="library-shared-form">
                <?php foreach (['author', 'series', 'genre'] as $name): ?>
                    <?php if (isset($filters[$name])): ?><input type="hidden" name="<?php p($name); ?>" value="<?php p((string)$filters[$name]); ?>"><?php endif; ?>
                <?php endforeach; ?>
                <label><?php p($l->t('Search titles and authors')); ?><input type="search" name="search" value="<?php p($_['search']); ?>" minlength="3" maxlength="100" placeholder="<?php p($l->t('Enter at least three characters')); ?>"></label>
                <label><?php p($l->t('Sort')); ?><select name="sort">
                    <option value="oldest"><?php p($l->t('First added')); ?></option>
                    <option value="newest"<?php if (isset($filters['sort'])): ?> selected<?php endif; ?>><?php p($l->t('Recently added')); ?></option>
                </select></label>
                <button class="button secondary" type="submit"><?php p($l->t('Search')); ?></button>
                <?php if ($filters || $_['search'] !== ''): ?><a class="button secondary" href="<?php p($indexUrl . '/' . $grantId); ?>"><?php p($l->t('Clear filters')); ?></a><?php endif; ?>
            </form>
            <?php if (!empty($_['books'])): ?><p><?php p($l->t('Readable books on this page: %s', [(string)count($_['books'])])); ?></p><?php endif; ?>
            <?php if (!empty($_['searchError'])): ?><p role="alert"><?php p($l->t('Enter at least three characters to search shared books.')); ?></p><?php elseif (empty($_['books'])): ?><p><?php p($l->t('No readable indexed books on this page.')); ?></p><?php endif; ?>
            <ul class="library-shared-list">
                <?php foreach (($_['books'] ?? []) as $book): $bookQuery = http_build_query($pageQuery + ['after' => $_['after']], '', '&', PHP_QUERY_RFC3986); ?>
                    <li class="library-shared-book-row"><a id="library-result-<?php p((int)$book['id']); ?>" href="<?php p($indexUrl . '/' . $grantId . '/books/' . (int)$book['id'] . '?' . $bookQuery); ?>"><img src="<?php p((string)$book['coverUrl']); ?>" alt="" loading="lazy" width="60" height="90"><span><strong><bdi dir="auto"><?php p((string)$book['title']); ?></bdi></strong><small class="library-muted"><bdi dir="auto"><?php p((string)$book['creators']); ?></bdi><?php if (!empty($book['format'])): ?> · <?php p((string)$book['format']); ?><?php endif; ?></small></span></a></li>
                <?php endforeach; ?>
            </ul>
            <?php if (!empty($_['nextCursor'])): ?><p><a class="button secondary" href="<?php p($indexUrl . '/' . $grantId . '?' . http_build_query($pageQuery + ['after' => $_['nextCursor']], '', '&', PHP_QUERY_RFC3986)); ?>"><?php p($l->t('Next books')); ?></a></p><?php endif; ?>
        </section>
    <?php elseif ($view === 'book'): $book = $_['book']; ?>
        <h1><bdi dir="auto"><?php p((string)$book['title']); ?></bdi></h1>
        <?php if (!empty($book['subtitle'])): ?><p class="library-shared-subtitle"><bdi dir="auto"><?php p((string)$book['subtitle']); ?></bdi></p><?php endif; ?>
        <section class="library-panel library-shared-detail" aria-label="<?php p($l->t('Book details')); ?>">
            <img class="library-shared-detail-cover" src="<?php p((string)$_['coverUrl']); ?>" alt="" width="120" height="180">
            <div>
            <dl class="library-shared-facts">
                <?php foreach (['creators' => $l->t('Author'), 'publisher' => $l->t('Publisher'), 'publicationDate' => $l->t('Publication date'), 'language' => $l->t('Language'), 'format' => $l->t('Format')] as $field => $label): ?>
                    <?php if (!empty($book[$field]) && ($field !== 'creators' || !$book['authors'])): ?><dt><?php p($label); ?></dt><dd><bdi dir="auto"><?php p((string)$book[$field]); ?></bdi></dd><?php endif; ?>
                <?php endforeach; ?>
                <?php foreach (['author' => [$l->t('Author'), $book['authors']], 'series' => [$l->t('Series'), $book['series']]] as $facet => [$label, $entries]): ?>
                    <?php if ($entries): ?><dt><?php p($label); ?></dt>
                        <?php foreach ($entries as $entry): ?>
                            <dd><a href="<?php p($indexUrl . '/' . $grantId . '?' . $facet . '=' . (int)$entry['id']); ?>"><bdi dir="auto"><?php p($entry['name']); ?></bdi></a></dd>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if (!empty($book['subjects'])): ?>
                    <dt><?php p($l->t('Subjects')); ?></dt>
                    <?php foreach ($book['subjects'] as $subject): ?>
                        <dd><a href="<?php p($catalogue . '?' . http_build_query(['share' => $grantId, 'subject' => $subject])); ?>"><bdi dir="auto"><?php p($subject); ?></bdi></a></dd>
                    <?php endforeach; ?>
                <?php endif; ?>
            </dl>
            <?php if (!empty($book['description'])): ?><p class="library-shared-description"><bdi dir="auto"><?php p((string)$book['description']); ?></bdi></p><?php endif; ?>
            <?php foreach (($_['readingActivities'] ?? []) as $activity): ?>
                <div data-library-reading-activity="<?php p(json_encode($activity, JSON_THROW_ON_ERROR)); ?>"
                     data-item-base="<?php p($_['itemBase']); ?>" data-request-token="<?php p($_['requesttoken']); ?>">
                    <p><bdi><?php p($activity['reader']); ?></bdi> · <?php p($activity['summary']); ?></p>
                </div>
            <?php endforeach; ?>
            <div class="library-shared-detail-actions">
            <?php if (!empty($_['readUrl'])): ?><a class="button primary" href="<?php p($_['readUrl']); ?>"><?php p($l->t('Read in Library')); ?></a><?php endif; ?>
            <?php if (!empty($_['downloadUrl'])): ?><a class="button secondary" download href="<?php p($_['downloadUrl']); ?>"><?php p($l->t('Download source')); ?></a><?php endif; ?>
            <?php if (!empty($_['pairingUrl'])): ?><a class="button secondary" href="<?php p($_['pairingUrl']); ?>"><?php p($l->t('KOReader progress sync')); ?></a><?php endif; ?>
            <?php if (!empty($_['showInFilesUrl'])): ?><a class="button secondary" href="<?php p($_['showInFilesUrl']); ?>"><?php p($l->t('Show in Files')); ?></a><?php endif; ?>
            <a class="button <?php p(empty($_['readUrl']) ? 'primary' : 'secondary'); ?>" href="<?php p((string)$_['openUrl']); ?>"<?php if (empty($_['libraryOnly'])): ?> target="_blank" rel="noopener"<?php endif; ?>><?php p(!empty($_['libraryOnly']) ? $l->t('Download shared file') : $l->t('Open in Nextcloud')); ?></a>
            </div>
            </div>
        </section>
    <?php endif; ?>
        </div>
    </main>
</div>
