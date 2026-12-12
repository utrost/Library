<?php
/** @var array $_ */
$item = $_['item'] ?? [];
$comments = $item['nextcloudComments'] ?? ['count' => 0, 'recent' => []];
$tags = $item['nextcloudTags'] ?? [];
$tagSuggestions = is_array($item['tagSuggestions'] ?? null) ? $item['tagSuggestions'] : [];
$tagFeedback = is_array($item['tagFeedback'] ?? null) ? $item['tagFeedback'] : null;
$metadataSaved = (bool)($item['metadataSaved'] ?? false);
$publicationTypes = [
    'book' => $l->t('book'), 'comic' => $l->t('comic'), 'magazine' => $l->t('magazine'),
    'journal' => $l->t('journal'), 'manual' => $l->t('manual'),
    'catalogue' => $l->t('catalogue'), 'other' => $l->t('other'),
];
$languageOptions = [
    'de' => $l->t('German (de)'), 'en' => $l->t('English (en)'),
    'fr' => $l->t('French (fr)'), 'es' => $l->t('Spanish (es)'),
    'it' => $l->t('Italian (it)'), 'nl' => $l->t('Dutch (nl)'),
    'en-US' => $l->t('English, US (en-US)'), 'en-GB' => $l->t('English, UK (en-GB)'),
];
$publisherSuggestions = ['Packt', "O'Reilly Media", 'Manning', 'No Starch Press', 'Apress', 'Springer', 'Penguin', 'Taschen'];
$metadataHelp = [
    'creators' => $l->t('One creator per line. Each chip is one person; punctuation within a name is preserved.'),
    'identifiers' => $l->t('ISBN and ISSN preserve your display form, validate punctuation-insensitive checksums, and search by normalized exact value.'),
    'publicationDate' => $l->t('Use YYYY, YYYY-MM, or YYYY-MM-DD.'),
    'language' => $l->t('Choose one or more language codes.'),
    'subjects' => $l->t('Separate multiple subjects with semicolons. Use Nextcloud tags for ad-hoc cross-app labels.'),
    'classifications' => $l->t('Separate multiple classifications with semicolons. Use Nextcloud tags for ad-hoc cross-app labels.'),
];
$selectedLanguages = array_values(array_filter(array_map('trim', preg_split('/[;,\n]+/u', (string)($item['language'] ?? '')) ?: []), static fn ($value) => $value !== ''));
foreach ($selectedLanguages as $code) {
    // The compact picker lists common codes, but must preserve imported codes such as deu.
    if (!array_key_exists($code, $languageOptions)) $languageOptions[$code] = $code;
}
$selectedSubjects = is_array($item['subjects'] ?? null) ? $item['subjects'] : [];
$creatorNames = $item['authors'] ?? [];
$creatorLines = implode("\n", $creatorNames);
$currentPublisher = trim((string)($item['publisher'] ?? ''));
if ($currentPublisher !== '' && !in_array($currentPublisher, $publisherSuggestions, true)) {
    array_unshift($publisherSuggestions, $currentPublisher);
}
$workflowStatuses = [
    '' => $l->t('No workflow status'), 'to-read' => $l->t('To read'),
    'reading' => $l->t('Reading'), 'finished' => $l->t('Finished'),
    'reference' => $l->t('Reference'), 'paused' => $l->t('Paused'),
    'abandoned' => $l->t('Abandoned'), 'needs-action' => $l->t('Needs action'),
];
$fieldSources = is_array($item['fieldSources'] ?? null) ? $item['fieldSources'] : [];
$fieldValues = is_array($item['fieldValues'] ?? null) ? $item['fieldValues'] : [];
$rejectedFields = json_decode((string)($fieldValues['rejectedFields'] ?? '[]'), true);
$rejectedFields = is_array($rejectedFields) ? $rejectedFields : [];
$fieldProvenanceRows = [
    'publicationType' => $l->t('Publication type'), 'title' => $l->t('Title'),
    'subtitle' => $l->t('Subtitle'), 'creators' => $l->t('Creators'),
    'series' => $l->t('Series'), 'seriesNumber' => $l->t('Part in series'), 'genre' => $l->t('Genre'),
    'publication' => $l->t('Publication'), 'publicationDate' => $l->t('Publication date'),
    'language' => $l->t('Language'), 'publisher' => $l->t('Publisher'),
    'description' => $l->t('Description'), 'subjects' => $l->t('Subjects'),
    'classifications' => $l->t('Classifications'),
];
$scannerCandidateCount = count(array_filter($fieldValues, static fn ($value) => trim((string)$value) !== ''));
$scannerConflictCount = 0;
foreach ($fieldProvenanceRows as $field => $_label) {
    $rawCurrentValue = $item[$field] ?? '';
    $currentValue = is_array($rawCurrentValue) ? json_encode(array_values($rawCurrentValue)) : (string)$rawCurrentValue;
    $candidateValue = (string)($fieldValues[$field] ?? '');
    if (trim($candidateValue) !== '' && $candidateValue !== $currentValue) {
        $scannerConflictCount++;
    }
}
require_once __DIR__ . '/../lib/Presentation/MetadataStatus.php';
$statusItem = $item;
$statusItem['scannerConflictCount'] = $scannerConflictCount;
$metadataStatus = \OCA\Library\Presentation\MetadataStatus::forItem($statusItem);
$fieldLabels = array_column(array_map(static fn ($field, $label) => ['field' => $field, 'label' => $label], array_keys($fieldProvenanceRows), $fieldProvenanceRows), 'label', 'field');
$weakFields = [];
foreach ($metadataStatus['completeness']['missing'] as $field) $weakFields[$field] = $fieldLabels[$field] ?? $field;
$metadataHealth = [
    'complete' => $metadataStatus['completeness']['complete'], 'total' => $metadataStatus['completeness']['total'],
    'score' => $metadataStatus['completeness']['total'] > 0 ? (int)round($metadataStatus['completeness']['complete'] / $metadataStatus['completeness']['total'] * 100) : 100,
    'weakFields' => $weakFields,
];
$confidenceLabels = ['user-edited' => $l->t('User edited'), 'mixed' => $l->t('Mixed sources'), 'inferred' => $l->t('Filename/path inferred'), 'extracted' => $l->t('Extracted')];
$confidenceLabel = $confidenceLabels[$metadataStatus['confidence']];
$attentionLabels = ['file-status' => $l->t('File status needs attention'), 'scan-error' => $l->t('Metadata extraction problem'), 'suggestions' => $l->t('Suggested updates available'), 'identifier-problems' => $l->t('Invalid identifier checksum')];
$attentionItems = array_map(static fn ($key) => $attentionLabels[$key], $metadataStatus['attention']);
$identifiers = is_array($item['identifiers'] ?? null) ? array_values($item['identifiers']) : [];
if (count($identifiers) === 0) {
    $identifiers[] = ['scheme' => 'isbn', 'displayValue' => '', 'normalizedValue' => '', 'valid' => true, 'source' => 'user', 'userEdited' => true];
}
$fileRows = [
    'fileId' => $item['fileId'] ?? '',
    'libraryFileId' => $item['libraryFileId'] ?? '',
    'path' => $item['cachedPath'] ?? '',
    'shelf' => $item['shelf'] ?? '',
    'format' => strtoupper((string)($item['extension'] ?? '')),
    'mimeType' => $item['mimeType'] ?? '',
    'scanStatus' => $item['scanStatus'] ?? '',
    'scanError' => $item['scanError'] ?? '',
];
$fileRowLabels = [
    'fileId' => $l->t('File ID'), 'libraryFileId' => $l->t('Library file ID'),
    'path' => $l->t('Path'), 'shelf' => $l->t('Shelf'), 'format' => $l->t('Format'),
    'mimeType' => $l->t('MIME type'), 'scanStatus' => $l->t('Scan status'),
    'scanError' => $l->t('Scan error'),
];
$fileRowMachineFields = ['fileId', 'libraryFileId', 'path', 'format', 'mimeType'];
$fileOpenUrl = trim((string)($item['openUrl'] ?? ''));
$scanStatusLabels = [
    'indexed' => $l->t('indexed'), 'missing' => $l->t('missing'),
    'metadata_error' => $l->t('metadata error'), 'unknown' => $l->t('unknown'),
];
?>
<div id="app-content" class="library-app-content" lang="<?php p($_['language'] ?? 'en'); ?>" dir="<?php p($_['direction'] ?? 'ltr'); ?>">
    <main id="library-app" class="library-app library-item-detail" tabindex="-1">
        <nav class="library-detail-nav" aria-label="<?php p($l->t('Publication navigation')); ?>">
            <a href="<?php p($_['catalogueUrl'] ?? ''); ?>" class="button secondary"><?php p($l->t('Back to catalogue')); ?></a>
        </nav>
        <?php if (!empty($item['openUnavailable'])): ?>
            <p class="library-validation-feedback" role="alert"><?php p($l->t('This file is unavailable in Nextcloud Files. Check its storage connection or rescan the folder.')); ?></p>
        <?php endif; ?>

        <article class="library-panel" aria-labelledby="library-item-detail-heading">
            <div class="library-detail-hero">
                <div class="library-detail-cover-column">
                    <?php if (($item['coverUploadError'] ?? '') !== ''): ?>
                        <p class="library-validation-feedback" role="alert"><?php p((string)$item['coverUploadError']); ?></p>
                    <?php endif; ?>
                    <?php $coverUploadHelp = $l->t('JPEG, PNG, or WebP; up to 10 MiB, 10,000 px per side, and 40 megapixels. Click the cover to choose a file or paste a copied image while the cover is focused.'); ?>
                    <form method="post" enctype="multipart/form-data" action="<?php p($item['coverOverrideActionUrl'] ?? ''); ?>" class="library-cover-override-form library-detail-cover-form">
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                        <input id="library-cover-override-file" class="hidden-visually" type="file" name="coverOverrideFile" accept="image/jpeg,image/png,image/webp" aria-describedby="library-cover-paste-help library-cover-paste-status" />
                        <figure class="library-detail-cover-frame">
                            <label for="library-cover-override-file" class="library-detail-cover-target" data-library-cover-paste-target tabindex="0" role="button" aria-label="<?php p($l->t('Replace cover image. Click to upload or paste a copied cover image.')); ?>" aria-describedby="library-cover-paste-help library-cover-paste-status" title="<?php p($coverUploadHelp); ?>">
                                <img class="library-detail-cover" src="<?php p($item['coverUrl'] ?? ''); ?>" alt="" loading="lazy" />
                                <span class="library-detail-cover-overlay" aria-hidden="true"><?php p($l->t('Click to upload')); ?><br /><?php p($l->t('or paste cover')); ?></span>
                                <span class="library-cover-paste-tooltip" aria-hidden="true"><?php p($coverUploadHelp); ?></span>
                            </label>
                            <figcaption id="library-cover-paste-help" class="hidden-visually"><?php p($coverUploadHelp); ?></figcaption>
                        </figure>
                        <p id="library-cover-paste-status" class="library-cover-paste-status" data-library-cover-paste-status aria-live="polite"></p>
                        <noscript>
                            <div class="library-detail-cover-actions">
                                <button type="submit" class="button secondary" title="<?php p($coverUploadHelp); ?>"><?php p($l->t('Use manual cover')); ?></button>
                            </div>
                        </noscript>
                    </form>
                    <form method="post" action="<?php p($item['coverRevertUrl'] ?? ''); ?>" class="library-cover-revert-form library-detail-cover-revert-form">
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                        <button type="submit" class="button secondary"><?php p($l->t('Revert to extracted/preview cover')); ?></button>
                    </form>
                </div>
                <div>
                    <p class="library-muted"><?php p($l->t('Publication details')); ?></p>
                    <h2 id="library-item-detail-heading"><bdi class="library-bidi-human" dir="auto"><?php p((string)($item['title'] ?? $l->t('Untitled publication'))); ?></bdi></h2>
                    <?php if (($item['creators'] ?? '') !== ''): ?>
                        <p class="library-creator"><bdi class="library-bidi-human" dir="auto"><?php p((string)($item['displayCreators'] ?? $item['creators'])); ?></bdi></p>
                    <?php endif; ?>
                    <p class="library-muted"><bdi class="library-bidi-machine" dir="ltr"><?php p((string)($item['publicationDate'] ?? '')); ?></bdi>
                        <?php p($publicationTypes[(string)($item['publicationType'] ?? 'other')] ?? $publicationTypes['other']); ?>
                        <?php if (($item['extension'] ?? '') !== ''): ?>
                            · <?php p($l->t('Format: %s', [strtoupper((string)$item['extension'])])); ?>
                        <?php endif; ?>
                        <?php if (($item['shelf'] ?? '') !== ''): ?>
                            · <?php p($l->t('Shelf')); ?>: <bdi class="library-bidi-human" dir="auto"><?php p((string)$item['shelf']); ?></bdi>
                        <?php endif; ?>
                    </p>
                    <div class="library-detail-actionbar">
                        <div class="library-detail-primary-actions">
                            <a href="<?php p($item['openUrl'] ?? '#'); ?>" class="button primary" target="_blank" rel="noopener"><?php p($l->t('Open')); ?></a>
                            <?php if (!empty($item['downloadUrl']) && ($item['scanStatus'] ?? '') !== 'missing'): ?>
                                <a download href="<?php p($item['downloadUrl']); ?>" class="button secondary"><?php p($l->t('Download source')); ?></a>
                            <?php endif; ?>
                            <a href="<?php p($item['listsUrl'] ?? '#'); ?>" class="button secondary"><?php p($l->t('Add to list')); ?></a>
                            <details class="library-detail-more-actions">
                                <summary><?php p($l->t('More actions')); ?></summary>
                                <div>
                                    <a href="<?php p($item['filesUrl'] ?? '#'); ?>" class="button secondary"><?php p($l->t('Show in Files')); ?></a>
                                    <span id="library-item-cover-explanation" class="hidden-visually"><bdi class="library-bidi-human" dir="auto"><?php p((string)($item['coverQualityExplanation'] ?? '')); ?></bdi></span>
                                    <a href="<?php p($item['coverRefreshPageUrl'] ?? ($item['coverUrl'] ?? '#')); ?>" class="button secondary library-cover-refresh-action" title="<?php p((string)($item['coverQualityExplanation'] ?? $l->t('Library asks Nextcloud preview first, then format-specific cover fallbacks, and finally shows a stable placeholder.'))); ?>" aria-label="<?php p($l->t('Refresh cover preview')); ?>" aria-describedby="library-item-cover-explanation"><?php p($l->t('Refresh cover preview')); ?></a>
                                </div>
                            </details>
                        </div>
                        <div class="library-detail-secondary-actions">
                            <form method="post" action="<?php p($item['starUrl'] ?? ''); ?>" class="library-inline-form library-star-form">
                                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                <input type="hidden" name="returnTo" value="details" />
                                <input type="hidden" name="starred" value="<?php p(($item['starred'] ?? false) ? '0' : '1'); ?>" />
                                <button type="submit" class="library-star-button <?php p(($item['starred'] ?? false) ? 'library-star-button--starred' : ''); ?>" aria-pressed="<?php p(($item['starred'] ?? false) ? 'true' : 'false'); ?>" title="<?php p(($item['starred'] ?? false) ? $l->t('Unstar this publication') : $l->t('Star this publication')); ?>" aria-label="<?php p(($item['starred'] ?? false) ? $l->t('Unstar this publication') : $l->t('Star this publication')); ?>"><?php p(($item['starred'] ?? false) ? '★' : '☆'); ?></button>
                            </form>
                            <form method="post" action="<?php p($item['workflowStatusUrl'] ?? ''); ?>" class="library-inline-form library-workflow-status-form">
                                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                <input type="hidden" name="returnTo" value="details" />
                                <span class="library-workflow-status-pill"><span><?php p($l->t('Workflow status')); ?></span><select name="workflowStatus" data-library-submit-on-change aria-label="<?php p($l->t('Workflow status')); ?>">
                                    <?php foreach ($workflowStatuses as $status => $label): ?>
                                        <option value="<?php p($status); ?>" <?php if (($item['workflowStatus'] ?? '') === $status) { print_unescaped('selected'); } ?>><?php p($label); ?></option>
                                    <?php endforeach; ?>
                                </select></span>
                                <button type="submit" class="button secondary library-workflow-status-submit-fallback"><?php p($l->t('Save status')); ?></button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </article>

        <div class="library-detail-workbench">
            <div class="library-detail-primary">
        <section class="library-panel library-detail-section-meta" aria-labelledby="library-publication-metadata-heading">
            <h3 id="library-publication-metadata-heading"><?php p($l->t('Publication metadata')); ?></h3>
            <!-- health anchors: href="#library-field-title" href="#library-field-creators" href="#library-field-publicationDate" -->
            <details class="library-metadata-health library-metadata-health-details" aria-label="<?php p($l->t('Metadata health')); ?>">
                <summary><?php p($l->t('Metadata status')); ?></summary>
                <h3><?php p($l->t('Completeness')); ?> <span class="library-summary-badge"><?php p((string)$metadataHealth['score']); ?>%</span></h3>
                <span class="library-muted"><?php p($l->t('%s of %s useful fields complete', [(string)$metadataHealth['complete'], (string)$metadataHealth['total']])); ?></span>
                <div class="library-weak-field-jump-list" aria-label="<?php p($l->t('Missing details')); ?>">
                    <span><?php p($l->t('Missing details')); ?>:</span>
                    <?php if (count($metadataHealth['weakFields']) === 0): ?>
                        <span class="library-muted"><?php p($l->t('None')); ?></span>
                    <?php else: ?>
                        <?php foreach ($metadataHealth['weakFields'] as $field => $label): ?>
                            <a href="#library-field-<?php p((string)$field); ?>"><?php p((string)$label); ?></a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <h3><?php p($l->t('Confidence')); ?></h3><p><?php p($confidenceLabel); ?></p>
                <h3><?php p($l->t('Attention')); ?></h3><p><?php p($attentionItems === [] ? $l->t('No current problems') : implode(' · ', $attentionItems)); ?></p>
                <h3><?php p($l->t('Personal')); ?></h3><p><?php p($l->t('Starred: %s · Rating: %s/5 · Workflow: %s', [$metadataStatus['personal']['starred'] ? $l->t('Yes') : $l->t('No'), (string)$metadataStatus['personal']['rating'], $workflowStatuses[$metadataStatus['personal']['workflow']] ?? $l->t('None')])); ?></p>
            </details>
            <form method="post" action="<?php p($item['updateUrl'] ?? ''); ?>" class="library-item-form library-detail-edit-form library-detail-edit-form--autosave" aria-labelledby="library-publication-metadata-heading" data-autosave="metadata">
                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                <input type="hidden" name="returnTo" value="details" />
                <input type="hidden" name="metadataAutosave" value="0" />
                <input type="hidden" name="metadataRevision" value="<?php p((string)($item['metadataRevision'] ?? '')); ?>" />
                <div class="library-detail-save-row">
                    <p class="library-save-feedback library-detail-autosave-status" role="status" aria-live="polite"><?php p($metadataSaved ? $l->t('Metadata saved') : $l->t('Changes save automatically.')); ?></p>
                    <button type="submit" class="button primary library-detail-save-button library-localization-long-control"><?php p($l->t('Save metadata')); ?></button>
                </div>
                <?php if (($item['metadataError'] ?? '') !== ''): ?>
                    <p class="library-validation-feedback library-detail-field-full" role="alert"><?php p($l->t('Metadata was not saved') . ': ' . (string)$item['metadataError']); ?></p>
                <?php endif; ?>
                <div class="library-detail-fieldset library-detail-fieldset-identity library-detail-field-full">
                    <h4><?php p($l->t('Identity')); ?></h4>
                <label class="library-detail-field-wide library-detail-title-field" id="library-field-title">
                    <?php p($l->t('Title')); ?>
                    <input type="text" name="title" value="<?php p((string)($item['title'] ?? '')); ?>" />
                </label>
                <label class="library-detail-field-wide">
                    <?php p($l->t('Subtitle')); ?>
                    <input type="text" name="subtitle" value="<?php p((string)($item['subtitle'] ?? '')); ?>" />
                </label>
                <label>
                    <?php p($l->t('Type')); ?>
                    <select name="publicationType">
                        <?php foreach ($publicationTypes as $type => $typeLabel): ?>
                            <option value="<?php p($type); ?>" <?php if (($item['publicationType'] ?? 'other') === $type) { print_unescaped('selected'); } ?>><?php p($typeLabel); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="library-detail-field-wide library-creators-field" id="library-field-creators">
                    <span class="library-field-label-help" title="<?php p($metadataHelp['creators']); ?>" aria-label="<?php p($l->t('Creators help: %s', [$metadataHelp['creators']])); ?>"><?php p($l->t('Creators')); ?></span>
                    <div class="library-creator-chip-editor" data-creator-chip-editor>
                        <div class="library-creator-chip-list" aria-label="<?php p($l->t('Creators')); ?>">
                            <?php foreach ($creatorNames as $creator): ?>
                                <span class="library-creator-chip"><span><?php p($creator); ?></span><button type="button" class="library-creator-chip-remove" aria-label="<?php p($l->t('Remove creator: %s', [$creator])); ?>">×</button></span>
                            <?php endforeach; ?>
                        </div>
                        <input type="text" class="library-creator-chip-input" placeholder="<?php p($l->t('Add creator and press Enter')); ?>" />
                        <input type="hidden" name="creatorFormat" value="lines" />
                        <input type="hidden" name="creators" value="<?php p($creatorLines); ?>" />
                    </div>
                </label>
                </div>
                <div class="library-detail-fieldset library-detail-fieldset-identifiers library-identifiers-fieldset library-detail-field-full">
                    <h4><span class="library-field-label-help" tabindex="0" title="<?php p($metadataHelp['identifiers']); ?>" aria-label="<?php p($l->t('Identifiers help: %s', [$metadataHelp['identifiers']])); ?>"><?php p($l->t('Identifiers')); ?></span></h4>
                    <?php foreach ($identifiers as $identifierIndex => $identifier): ?>
                        <div class="library-identifier-row">
                            <label>
                                <?php p($l->t('Scheme')); ?>
                                <select name="identifiers[<?php p((string)$identifierIndex); ?>][scheme]">
                                    <option value="isbn" <?php if (($identifier['scheme'] ?? '') === 'isbn') { print_unescaped('selected'); } ?>><?php p(strtoupper('isbn')); ?></option>
                                    <option value="issn" <?php if (($identifier['scheme'] ?? '') === 'issn') { print_unescaped('selected'); } ?>><?php p(strtoupper('issn')); ?></option>
                                </select>
                            </label>
                            <label class="library-detail-field-wide">
                                <?php p($l->t('Identifier value')); ?>
                                <input type="text" name="identifiers[<?php p((string)$identifierIndex); ?>][displayValue]" value="<?php p((string)($identifier['displayValue'] ?? '')); ?>" />
                            </label>
                            <?php if (($identifier['displayValue'] ?? '') !== '' && empty($identifier['valid'])): ?>
                                <p class="library-identifier-warning" role="status"><?php p($l->t('Invalid identifier checksum')); ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="library-detail-fieldset library-detail-fieldset-publication library-detail-field-full">
                    <h4><?php p($l->t('Publication')); ?></h4>
                <label class="library-detail-field-wide">
                    <?php p($l->t('Publication')); ?>
                    <input type="text" name="publication" value="<?php p((string)($item['publication'] ?? '')); ?>" />
                </label>
                <label id="library-field-series"><span class="library-field-label-help" title="<?php p($l->t('Book series name, stored separately from the existing Publication field.')); ?>"><?php p($l->t('Series')); ?></span><input type="text" name="series" maxlength="255" value="<?php p((string)($item['series'] ?? '')); ?>" /></label>
                <label id="library-field-seriesNumber"><span class="library-field-label-help" title="<?php p($l->t('Text such as 01, 2.5 or Volume II. Leading zeros and labels are preserved.')); ?>"><?php p($l->t('Part in series')); ?></span><input type="text" name="seriesNumber" maxlength="64" value="<?php p((string)($item['seriesNumber'] ?? '')); ?>" /></label>
                <label id="library-field-genre"><span class="library-field-label-help" title="<?php p($l->t('A genre label such as Science fiction. Separate from subjects, file format and publication type.')); ?>"><?php p($l->t('Genre')); ?></span><input type="text" name="genre" maxlength="255" value="<?php p((string)($item['genre'] ?? '')); ?>" /></label>
                <label id="library-field-publicationDate">
                    <span class="library-field-label-help" title="<?php p($metadataHelp['publicationDate']); ?>" aria-label="<?php p($l->t('Publication date help: %s', [$metadataHelp['publicationDate']])); ?>"><?php p($l->t('Publication date')); ?></span>
                    <input type="text" name="publicationDate" value="<?php p((string)($item['publicationDate'] ?? '')); ?>" />
                </label>
                <label class="library-detail-field-wide" id="library-field-publisher">
                    <?php p($l->t('Publisher')); ?>
                    <input type="text" name="publisher" list="library-publisher-suggestions" value="<?php p((string)($item['publisher'] ?? '')); ?>" />
                    <datalist id="library-publisher-suggestions">
                        <?php foreach ($publisherSuggestions as $publisher): ?>
                            <option value="<?php p($publisher); ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </label>
                <label id="library-field-language">
                    <span class="library-field-label-help" title="<?php p($metadataHelp['language']); ?>" aria-label="<?php p($l->t('Language help: %s', [$metadataHelp['language']])); ?>"><?php p($l->t('Language')); ?></span>
                    <select name="language[]" multiple class="library-language-picklist">
                        <?php foreach ($languageOptions as $code => $label): ?>
                            <option value="<?php p($code); ?>" <?php if (in_array($code, $selectedLanguages, true)) { print_unescaped('selected'); } ?>><?php p($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="library-detail-field-wide" id="library-field-subjects">
                    <span class="library-field-label-help" title="<?php p($metadataHelp['subjects']); ?>" aria-label="<?php p($l->t('Subjects help: %s', [$metadataHelp['subjects']])); ?>"><?php p($l->t('Subjects')); ?></span>
                    <input type="text" name="subjects" class="library-subject-field" value="<?php p(implode('; ', $selectedSubjects)); ?>" />
                </label>
                <label class="library-detail-field-wide" id="library-field-classifications">
                    <span class="library-field-label-help" title="<?php p($metadataHelp['classifications']); ?>" aria-label="<?php p($l->t('Classifications help: %s', [$metadataHelp['classifications']])); ?>"><?php p($l->t('Classifications')); ?></span>
                    <input type="text" name="classifications" list="library-classification-suggestions" value="<?php p(implode('; ', is_array($item['classifications'] ?? null) ? $item['classifications'] : [])); ?>" />
                    <datalist id="library-classification-suggestions">
                        <option value="reference collection" label="<?php p($l->t('reference collection')); ?>"></option>
                        <option value="manual" label="<?php p($l->t('manual')); ?>"></option>
                        <option value="catalogue" label="<?php p($l->t('catalogue')); ?>"></option>
                        <option value="OCR-needed" label="<?php p($l->t('OCR needed')); ?>"></option>
                    </datalist>
                </label>
                </div>
                <div class="library-detail-fieldset library-detail-fieldset-personal library-detail-field-full">
                    <h4><?php p($l->t('Personal')); ?></h4>
                <fieldset class="library-detail-rating" id="library-field-personalRating">
                    <legend title="<?php p($l->t('Your private rating. Choose one to five stars, or clear it.')); ?>"><?php p($l->t('Personal rating')); ?></legend>
                    <div class="library-detail-rating-stars">
                        <?php for ($star = 5; $star >= 1; --$star): ?>
                            <input type="radio" id="library-detail-rating-<?php p((string)$star); ?>" name="personalRating" value="<?php p((string)$star); ?>" <?php if ((int)($item['personalRating'] ?? 0) === $star) { print_unescaped('checked'); } ?> />
                            <label for="library-detail-rating-<?php p((string)$star); ?>" title="<?php p($l->t('Personal rating') . ': ' . $star . '/5'); ?>" aria-label="<?php p($l->t('Personal rating') . ': ' . $star . '/5'); ?>">★</label>
                        <?php endfor; ?>
                    </div>
                    <input type="radio" id="library-detail-rating-clear" name="personalRating" value="" <?php if (($item['personalRating'] ?? null) === null || (int)$item['personalRating'] === 0) { print_unescaped('checked'); } ?> />
                    <label class="library-detail-rating-clear" for="library-detail-rating-clear"><?php p($l->t('Clear rating')); ?></label>
                </fieldset>
                <label class="library-detail-field-full library-detail-description-field" id="library-field-description">
                    <?php p($l->t('Description')); ?>
                    <textarea name="description" rows="10"><?php p((string)($item['description'] ?? '')); ?></textarea>
                </label>
                </div>
            </form>
        </section>
            </div>
            <div class="library-detail-secondary">

        <details class="library-panel library-detail-diagnostic-section library-detail-section-file" aria-labelledby="library-file-metadata-heading">
            <summary id="library-file-metadata-heading"><?php p($l->t('File metadata')); ?> <span class="library-summary-badge"><?php p($l->t('Scan status: %s', [$scanStatusLabels[(string)($item['scanStatus'] ?? 'unknown')] ?? $scanStatusLabels['unknown']])); ?></span></summary>
            <dl class="library-item-metadata">
                <?php foreach ($fileRows as $label => $value): ?>
                    <dt><?php p($fileRowLabels[$label]); ?></dt>
                    <dd class="<?php p($label === 'scanError' && trim((string)$value) !== '' ? 'library-scan-error' : ''); ?>">
                        <?php if ($label === 'path' && trim((string)$value) !== '' && $fileOpenUrl !== ''): ?><a href="<?php p($fileOpenUrl); ?>"><?php endif; ?>
                        <bdi class="<?php p(in_array($label, $fileRowMachineFields, true) ? 'library-bidi-machine' : 'library-bidi-human'); ?>" dir="<?php p(in_array($label, $fileRowMachineFields, true) ? 'ltr' : 'auto'); ?>"><?php p(trim((string)$value) !== '' ? (string)$value : '—'); ?></bdi>
                        <?php if ($label === 'path' && trim((string)$value) !== '' && $fileOpenUrl !== ''): ?></a><?php endif; ?>
                    </dd>
                <?php endforeach; ?>
            </dl>
            <?php if (($item['scanStatus'] ?? '') === 'missing'): ?>
                <form method="post" action="<?php p($item['forgetMissingUrl'] ?? ''); ?>" class="library-forget-missing-form">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                    <input type="hidden" name="returnTo" value="details" />
                    <p class="library-muted"><?php p($l->t('This removes this Library catalogue entry for a missing file. It does not delete source files from Nextcloud Files.')); ?></p>
                    <button type="submit" class="button secondary"><?php p($l->t('Forget missing item')); ?></button>
                </form>
            <?php endif; ?>
        </details>

        <details class="library-panel library-detail-diagnostic-section library-detail-section-provenance" aria-labelledby="library-provenance-heading">
            <summary id="library-provenance-heading"><?php p($l->t('Provenance')); ?> <span class="library-summary-badge"><?php p($l->n('Scanner difference: %n', 'Scanner differences: %n', $scannerConflictCount)); ?></span></summary>
            <dl class="library-item-metadata">
                <dt><?php p($l->t('Metadata source')); ?></dt>
                <dd><bdi class="library-bidi-human" dir="auto"><?php p((string)($item['metadataSource'] ?? '')); ?></bdi></dd>
                <dt data-library-field="userEdited"><?php p($l->t('User edited')); ?></dt>
                <dd><?php p(($item['userEdited'] ?? false) ? $l->t('yes') : $l->t('no')); ?></dd>
            </dl>
            <p data-library-help class="library-muted"><?php p($l->t('User-edited publication metadata is preserved across rescans. Scanner values remain provenance-labelled.')); ?></p>
            <div class="library-field-provenance" aria-label="<?php p($l->t('Field sources')); ?>">
                <h4><?php p($l->t('Field-level provenance')); ?></h4>
                <div class="library-metadata-correction-summary" aria-label="<?php p($l->t('Metadata correction summary')); ?>">
                    <strong><?php p($l->t('Read-only summary')); ?></strong>
                    <span><?php p($l->t('Scanner candidates')); ?>: <?php p((string)$scannerCandidateCount); ?></span>
                    <span><?php p($l->t('Fields differing from scanner')); ?>: <?php p((string)$scannerConflictCount); ?></span>
                </div>
                <?php $resetFieldsUrl = (string)($item['resetFieldsUrl'] ?? ''); ?>
                <?php if ($resetFieldsUrl !== '' && count($fieldValues) > 0): ?>
                    <form method="post" action="<?php p($resetFieldsUrl); ?>" class="library-fields-reset-form">
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                        <input type="hidden" name="returnTo" value="details" />
                        <button type="submit" class="button secondary" <?php if ($rejectedFields !== []): ?>disabled title="<?php p($l->t('This source value exceeds field limits. Edit the field instead.')); ?>"<?php endif; ?>><?php p($l->t('Reset all fields to scanner')); ?></button>
                    </form>
                <?php endif; ?>
                <div class="library-provenance-differences">
                    <p data-library-help class="library-muted"><?php p($l->t('Only fields with suggested updates are shown first.')); ?></p>
                    <?php if ($scannerConflictCount === 0): ?>
                        <p class="library-muted"><?php p($l->t('No scanner differences for this item.')); ?></p>
                    <?php else: ?>
                        <table>
                            <caption class="hidden-visually"><?php p($l->t('Fields differing from scanner')); ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?php p($l->t('Field')); ?></th>
                                    <th scope="col"><?php p($l->t('Current value')); ?></th>
                                    <th scope="col"><?php p($l->t('Scanner candidate')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($fieldProvenanceRows as $field => $label): ?>
                                    <?php $rawCurrentValue = $item[$field] ?? ''; ?>
                                    <?php $currentValue = is_array($rawCurrentValue) ? json_encode(array_values($rawCurrentValue)) : (string)$rawCurrentValue; ?>
                                    <?php $candidateValue = (string)($fieldValues[$field] ?? ''); ?>
                                    <?php $resetUrl = (string)($item['resetFieldUrl'] ?? ''); ?>
                                    <?php $fieldDiffersFromScanner = trim($candidateValue) !== '' && $candidateValue !== $currentValue; ?>
                                    <?php if (!$fieldDiffersFromScanner) { continue; } ?>
                                    <tr class="library-field-conflict">
                                        <th scope="row"><?php p($label); ?></th>
                                        <td><bdi class="library-bidi-human" dir="auto"><?php p(trim($currentValue) !== '' ? $currentValue : '—'); ?></bdi></td>
                                        <td>
                                            <bdi class="library-bidi-human" dir="auto"><?php p(trim($candidateValue) !== '' ? $candidateValue : '—'); ?></bdi>
                                            <?php if ($resetUrl !== ''): ?>
                                                <form method="post" action="<?php p($resetUrl); ?>" class="library-field-reset-form">
                                                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                                    <input type="hidden" name="returnTo" value="details" />
                                                    <input type="hidden" name="field" value="<?php p((string)$field); ?>" />
                                                    <button type="submit" class="button secondary" <?php if (in_array($field,$rejectedFields,true)): ?>disabled title="<?php p($l->t('This source value exceeds field limits. Edit the field instead.')); ?>"<?php endif; ?>><?php p($l->t('Reset to scanner')); ?></button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
                <details class="library-provenance-all-fields">
                    <summary><?php p($l->t('Show all scanner provenance')); ?></summary>
                <table>
                    <caption class="hidden-visually"><?php p($l->t('Field-level provenance')); ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?php p($l->t('Field')); ?></th>
                            <th scope="col"><?php p($l->t('Scanner source')); ?></th>
                            <th scope="col"><?php p($l->t('Current value')); ?></th>
                            <th scope="col"><?php p($l->t('Scanner candidate')); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($fieldProvenanceRows as $field => $label): ?>
                            <?php $rawCurrentValue = $item[$field] ?? ''; ?>
                            <?php $currentValue = is_array($rawCurrentValue) ? json_encode(array_values($rawCurrentValue)) : (string)$rawCurrentValue; ?>
                            <?php $candidateValue = (string)($fieldValues[$field] ?? ''); ?>
                            <?php $resetUrl = (string)($item['resetFieldUrl'] ?? ''); ?>
                            <?php $fieldDiffersFromScanner = trim($candidateValue) !== '' && $candidateValue !== $currentValue; ?>
                            <tr class="<?php p($fieldDiffersFromScanner ? 'library-field-conflict' : ''); ?>">
                                <th scope="row"><?php p($label); ?></th>
                                <td><bdi class="library-bidi-human" dir="auto"><?php p(\OCA\Library\Service\ItemMetadata::scannerFieldSource($field, $fieldSources, $fieldValues, (string)($item['metadataSource'] ?? ''))); ?></bdi></td>
                                <td>
                                    <bdi class="library-bidi-human" dir="auto"><?php p(trim($currentValue) !== '' ? $currentValue : '—'); ?></bdi>
                                    <?php if ($fieldDiffersFromScanner): ?>
                                        <span class="library-field-conflict-badge" aria-label="<?php p($l->t('Current value differs from suggested value')); ?>"><?php p($l->t('Suggested update')); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <bdi class="library-bidi-human" dir="auto"><?php p(trim($candidateValue) !== '' ? $candidateValue : '—'); ?></bdi>
                                    <?php if ($resetUrl !== '' && trim($candidateValue) !== '' && $candidateValue !== $currentValue): ?>
                                        <form method="post" action="<?php p($resetUrl); ?>" class="library-field-reset-form">
                                            <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                            <input type="hidden" name="returnTo" value="details" />
                                            <input type="hidden" name="field" value="<?php p((string)$field); ?>" />
                                            <button type="submit" class="button secondary" <?php if (in_array($field,$rejectedFields,true)): ?>disabled title="<?php p($l->t('This source value exceeds field limits. Edit the field instead.')); ?>"<?php endif; ?>><?php p($l->t('Reset to scanner')); ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </details>
            </div>
        </details>

        <details class="library-panel library-detail-diagnostic-section library-detail-section-nextcloud" aria-labelledby="library-nextcloud-metadata-heading">
            <summary id="library-nextcloud-metadata-heading"><?php p($l->t('Nextcloud metadata')); ?> <span class="library-summary-badge"><?php p($l->n('%n tag', '%n tags', count($tags))); ?> · <?php p($l->n('%n comment', '%n comments', (int)($comments['count'] ?? 0))); ?></span></summary>
            <div class="library-nextcloud-tags" aria-label="<?php p($l->t('Nextcloud tags')); ?>">
                <strong><?php p($l->t('Nextcloud tags')); ?></strong>
                <?php if (count($tags) === 0): ?>
                    <span class="library-muted"><?php p($l->t('No Nextcloud tags')); ?></span>
                <?php else: ?>
                    <?php foreach ($tags as $tag): ?>
                        <span class="library-tag"><bdi class="library-bidi-human" dir="auto"><?php p((string)$tag['name']); ?></bdi></span>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <div class="library-detail-tag-editor" data-library-surface="nextcloudTagEditor" aria-label="<?php p($l->t('Nextcloud tag editor')); ?>">
                <?php if ($tagFeedback !== null): ?>
                    <p class="library-tag-feedback library-tag-feedback-<?php p((string)($tagFeedback['type'] ?? 'info')); ?>" data-tag-result="<?php p((string)($tagFeedback['status'] ?? '')); ?>"><bdi id="library-tag-feedback-value" class="library-bidi-human" dir="auto"><?php p((string)($tagFeedback['message'] ?? '')); ?></bdi></p>
                <?php endif; ?>
                <?php if (count($tags) > 0): ?>
                    <div class="library-tag-chip-list" aria-label="<?php p($l->t('Remove Nextcloud tag')); ?>">
                        <?php foreach ($tags as $tagIndex => $tag): ?>
                            <form method="post" action="<?php p((string)($tag['removeUrl'] ?? '')); ?>" class="library-tag-chip-form">
                                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                <input type="hidden" name="returnTo" value="details" />
                                <span class="library-tag library-tag-removable">
                                    <span id="library-remove-tag-name-<?php p((string)$tagIndex); ?>"><bdi class="library-bidi-human" dir="auto"><?php p((string)$tag['name']); ?></bdi></span>
                                    <span id="library-remove-tag-action-<?php p((string)$tagIndex); ?>" class="hidden-visually"><?php p($l->t('Remove tag')); ?></span>
                                    <button type="submit" class="library-tag-chip-remove" aria-labelledby="library-remove-tag-action-<?php p((string)$tagIndex); ?> library-remove-tag-name-<?php p((string)$tagIndex); ?>">×</button>
                                </span>
                            </form>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <form method="post" action="<?php p($item['tagUrl'] ?? ''); ?>" class="library-tag-form">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                    <input type="hidden" name="returnTo" value="details" />
                    <label>
                        <?php p($l->t('Add Nextcloud tag')); ?>
                        <input type="text" name="nextcloudTagName" list="library-nextcloud-tag-suggestions" placeholder="<?php p($l->t('photography, project-library...')); ?>" />
                    </label>
                    <datalist id="library-nextcloud-tag-suggestions">
                        <?php foreach ($tagSuggestions as $tagName): ?>
                            <option value="<?php p((string)$tagName); ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <p data-library-help class="library-muted library-tag-feedback-help"><?php p($l->t('Tag result feedback can report: Tag already assigned, Tag is not assignable, or Empty tag ignored.')); ?></p>
                    <button type="submit"><?php p($l->t('Add tag')); ?></button>
                </form>
                <div class="library-tag-suggestion-picker" aria-label="<?php p($l->t('Suggested Nextcloud tags')); ?>">
                    <strong><?php p($l->t('Suggested Nextcloud tags')); ?></strong>
                    <?php if (count($tagSuggestions) === 0): ?>
                        <span class="library-muted"><?php p($l->t('No assignable tag suggestions')); ?></span>
                    <?php else: ?>
                        <?php foreach ($tagSuggestions as $tagName): ?>
                            <form method="post" action="<?php p($item['tagUrl'] ?? ''); ?>" class="library-inline-form">
                                <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                                <input type="hidden" name="returnTo" value="details" />
                                <input type="hidden" name="nextcloudTagName" value="<?php p((string)$tagName); ?>" />
                                <button type="submit" title="<?php p($l->t('Add suggested tag')); ?>: <?php p((string)$tagName); ?>"><?php p((string)$tagName); ?></button>
                            </form>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="library-nextcloud-comments" aria-label="<?php p($l->t('Nextcloud comments')); ?>">
                <strong><?php p($l->t('Nextcloud comments')); ?></strong>
                <?php if (($comments['count'] ?? 0) === 0): ?>
                    <span class="library-muted"><?php p($l->t('No Nextcloud comments')); ?></span>
                <?php else: ?>
                    <span><?php p($l->n('%n comment', '%n comments', (int)$comments['count'])); ?></span>
                    <ul class="library-comment-list">
                        <?php foreach (($comments['recent'] ?? []) as $comment): ?>
                            <li>
                                <span class="library-muted"><?php p((string)($comment['actorId'] ?? '')); ?> · <?php p((string)($comment['createdAt'] ?? '')); ?></span>
                                <span><?php p((string)($comment['message'] ?? '')); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <form method="post" action="<?php p($item['commentUrl'] ?? ''); ?>" class="library-detail-comment-form">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>" />
                    <input type="hidden" name="returnTo" value="details" />
                    <label>
                        <?php p($l->t('Add Nextcloud comment')); ?>
                        <textarea name="commentMessage" rows="2" placeholder="<?php p($l->t('file-level note...')); ?>"></textarea>
                    </label>
                    <button type="submit"><?php p($l->t('Add comment')); ?></button>
                </form>
            </div>
        </details>
            </div>
        </div>
    </main>
</div>
