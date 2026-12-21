<?php

declare(strict_types=1);

namespace OCA\Library\Settings;

use OCA\Library\AppInfo\Application;
use OCA\Library\Service\FileIndexService;
use OCA\Library\Service\RootService;
use OCA\Library\Service\ScanJobService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Settings\ISettings;
use OCP\Util;

class Personal implements ISettings {
    public function __construct(
        private string $userId,
        private RootService $rootService,
        private FileIndexService $fileIndexService,
        private ScanJobService $scanJobService,
        private IURLGenerator $urlGenerator,
        private ?IFactory $l10nFactory = null,
        private ?\OCA\Library\Service\DuplicateIndexService $duplicateIndex = null,
        private ?\OCA\Library\Service\ScheduledScanService $scheduledScans = null,
        private ?\OCP\IConfig $config = null,
        private ?\OCP\IGroupManager $groups = null,
        private ?ReadingApps $readingApps = null,
        private ?\OCA\Library\Service\PersonalProviderKeys $providerKeys = null,
        private ?\OCA\Library\Service\FilingConventions $filingConventions = null,
        private ?\OCA\Library\Service\NamingRunService $naming = null,
        private ?\OCA\Library\Service\FilingConvention $renderer = null,
        private ?\OCP\IDBConnection $db = null,
    ) {
    }

    #[\Override]
    public function getForm(): TemplateResponse {
        Util::addStyle(Application::APP_ID, 'style');
        \OCP\Util::addStyle('library', 'ui-contract');
        Util::addScript(Application::APP_ID, 'library-help');
        Util::addScript(Application::APP_ID, 'scan-progress-worker');
        Util::addScript(Application::APP_ID, 'settings-operations');
        Util::addScript(Application::APP_ID, 'background-jobs');
        Util::addScript(Application::APP_ID, 'settings-folder-picker-dialog');
        Util::addScript(Application::APP_ID, 'settings-workspace');
        Util::addStyle(Application::APP_ID, 'settings-workspace');
        \OCA\Library\Service\UiAssets::maintenance();

        $language = $this->l10nFactory?->findLanguage(Application::APP_ID) ?? 'en';
        $publicationCountsByRoot = $this->fileIndexService->publicationCountsByRoot($this->userId);
        $roots = $this->rootsWithActionUrls($this->rootService->listRoots($this->userId, includeConvention: true), $publicationCountsByRoot);
        $admin = $this->groups?->isAdmin($this->userId) ?? false;
        $providers = [];
        foreach (['googlebooks' => 'google-books', 'comicvine' => 'comic-vine'] as $section => $provider) {
            $providers[$section] = [
                'enabled' => $this->providerKeys?->enabled($provider) ?? false,
                'configured' => $this->providerKeys?->get($provider, $this->userId) !== null,
                'url' => $this->urlGenerator->linkToRoute('library.provider_settings.personalKey', ['provider' => $provider]),
            ];
        }
        return new TemplateResponse(Application::APP_ID, 'settings-personal', [
            'providerKeys' => $providers,
            'syncManualEdits' => $this->config?->getUserValue($this->userId, 'library', 'sync_manual_edits', '0') === '1',
            'syncManualEditsUrl' => $this->urlGenerator->linkToRoute('library.item.saveFileSyncPreference'),
            'backgroundJobsUrl' => $this->urlGenerator->linkToRoute('library.background_jobs.index', []),
            'adminSettingsUrl' => ($this->groups?->isAdmin($this->userId) ?? false)
                ? $this->urlGenerator->linkToRoute('settings.AdminSettings.index', ['section' => 'library']) . '#library-background-jobs'
                : '',
            'readingApps' => $this->readingApps?->parameters() ?? [],
            'scanSchedule' => $this->scheduledScans?->status($this->userId) ?? ['interval' => 0, 'nextRunAt' => 0, 'lastJobId' => 0],
            'scanScheduleUrl' => $this->urlGenerator->linkToRoute('library.scan_schedule.save'),
            'scanScheduleCron' => $this->config?->getAppValue('core', 'backgroundjobs_mode', 'ajax') === 'cron',
            'duplicateSuggestions' => $this->duplicateIndex?->status($this->userId)['enabled'] ?? false,
            'duplicateSettingsUrl' => $this->urlGenerator->linkToRoute('library.duplicate_suggestion.settings'),
            'language' => $language,
            'direction' => $this->l10nFactory?->getLanguageDirection($language) ?? 'ltr',
            'roots' => $roots,
            'conventionOptions' => $admin ? $this->filingConventions?->assignmentOptions() : null,
            'conventionAssignUrl' => $this->urlGenerator->linkToRoute('library.convention.update'),
            'totalPublications' => array_sum($publicationCountsByRoot),
            'fileStatusCounts' => $this->fileIndexService->fileStatusCounts($this->userId),
            'healthMeasuredAt' => time(),
            'latestScanJob' => $this->prepareJob($this->scanJobService->latestJob($this->userId), $roots),
            'scanFileBaseUrl' => $this->urlGenerator->getAbsoluteURL('/f/'),
            'scanJobHistory' => array_map(fn (array $job): array => $this->prepareJob($job, $roots) ?? $job, $this->scanJobService->recentJobs($this->userId, 5)),
            'rootSaveUrl' => $this->urlGenerator->linkToRoute('library.root.save'),
            'scanRunUrl' => $this->urlGenerator->linkToRoute('library.scan.run'),
            'scanRetryMetadataErrorsUrl' => $this->urlGenerator->linkToRoute('library.scan.retryMetadataErrors'),
            'scanRecheckMissingFilesUrl' => $this->urlGenerator->linkToRoute('library.scan.recheckMissingFiles'),
            'scanProgressUrl' => $this->urlGenerator->linkToRoute('library.scan.progress'),
            'scanChangedFilesUrl' => $this->urlGenerator->linkToRoute('library.page.index', ['sort' => 'recent']),
            'scanAddedFilesUrl' => $this->urlGenerator->linkToRoute('library.page.index', ['sort' => 'recent']),
            'scanMovedFilesUrl' => $this->urlGenerator->linkToRoute('library.page.index', ['sort' => 'recent']),
            'scanMissingFilesUrl' => $this->urlGenerator->linkToRoute('library.page.index', ['status' => 'missing']),
            'scanMetadataErrorsUrl' => $this->urlGenerator->linkToRoute('library.page.index', ['status' => 'metadata_error', 'needsMetadata' => '1']),
            'scanMetadataErrorsExportUrl' => $this->urlGenerator->linkToRoute('library.health.metadataErrorsTsv'),
            'diagnosticsExportUrl' => $this->urlGenerator->linkToRoute('library.health.diagnosticsTsv'),
            'metadataExportUrl' => $this->urlGenerator->linkToRoute('library.export.metadata'),
            'metadataSidecarManifestUrl' => $this->urlGenerator->linkToRoute('library.export.sidecarManifest'),
            'metadataSidecarBundleUrl' => $this->urlGenerator->linkToRoute('library.export.sidecarBundle'),
            'metadataImportPreviewUrl' => $this->urlGenerator->linkToRoute('library.import.preview'),
            'metadataImportApplyUrl' => $this->urlGenerator->linkToRoute('library.import.apply'),
            'catalogueUrl' => $this->urlGenerator->linkToRoute('library.page.index'),
            'sharedLibrariesUrl' => $this->urlGenerator->linkToRoute('library.root_share.index'),
        ], '');
    }

    /**
     * @param array<int, array<string, mixed>> $roots
     * @return array<int, array<string, mixed>>
     */
    private function rootsWithActionUrls(array $roots, array $publicationCountsByRoot): array {
        $rules = $this->naming?->enabledRules($this->userId) ?? [];
        $destinations = json_decode($this->config?->getUserValue($this->userId,'library','filing_genre_rules','{}') ?? '{}',true) ?: [];
        $genres = [];
        if ($destinations && $this->db) {
            foreach (array_chunk(array_keys($destinations),200) as $ids) {
                $marks = implode(',',array_fill(0,count($ids),'?'));
                $rows = $this->db->executeQuery("SELECT id,display_name FROM *PREFIX*library_genres WHERE user_id=? AND id IN ($marks)", [$this->userId,...$ids])->fetchAll();
                foreach ($rows as $genre) $genres[$destinations[$genre['id']]][] = $genre['display_name'];
            }
        }
        return array_map(function (array $root) use ($publicationCountsByRoot,$rules,$genres): array {
            $root['genrePrefills'] = $genres[$root['id']] ?? [];
            $root['namingRules'] = array_filter($rules,static function($rule) use ($root) {
                $filters = $rule['spec']['filters'];
                $folder = rtrim($filters['folder'] ?? '', '/').'/';
                $path = rtrim($root['path'],'/').'/';
                return (empty($filters['shelf']) || $filters['shelf'] === ($root['label'] ?: $root['path']))
                    && (str_starts_with($folder,$path) || str_starts_with($path,$folder));
            });
            if (!empty($root['filingDefinition'])) {
                try { $root['examplePath'] = $this->renderer?->examplePath($root['filingDefinition']); }
                catch (\DomainException) { $root['examplePath'] = null; }
            }
            $rootId = (int)$root['id'];
            $root['publicationCount'] = $publicationCountsByRoot[$rootId] ?? 0;
            $root['rootUpdateUrl'] = $this->urlGenerator->linkToRoute('library.root.update', ['rootId' => $rootId]);
            $root['rootToggleUrl'] = $this->urlGenerator->linkToRoute('library.root.toggle', ['rootId' => $rootId]);
            $root['rootDeleteUrl'] = $this->urlGenerator->linkToRoute('library.root.delete', ['rootId' => $rootId]);
            $root['syncUrl'] = $this->urlGenerator->linkToRoute('library.shelfsync.index', ['root' => $rootId]);
            $root['conventionsUrl'] = $this->urlGenerator->linkToRoute('library.convention.index', [
                'edit' => $root['filingConventionId'] ?? 0, 'fromShelf' => $rootId,
            ]);
            $root['rootShareUrl'] = $this->urlGenerator->linkToRoute('library.root_share.index', ['rootId' => $rootId]);
            $root['rootScanUrl'] = $this->urlGenerator->linkToRoute('library.scan.runRoot', ['rootId' => $rootId]);
            return $root;
        }, $roots);
    }

    /**
     * @param array<string, mixed>|null $job
     * @return array<string, mixed>|null
     */
    private function withCancelUrl(?array $job): ?array {
        if ($job === null) {
            return null;
        }
        $job['cancelUrl'] = $this->urlGenerator->linkToRoute('library.scan.cancel', ['jobId' => (int)$job['id']]);
        return $job;
    }

    private function prepareJob(?array $job, array $roots): ?array {
        $job = $this->withCancelUrl($job);
        if ($job === null) {
            return null;
        }
        $job['scopeLabel'] = (string)($job['scopeType'] ?? 'all');
        if ($job['scopeLabel'] === 'folder') $job['scopeLabel'] = (string)($job['scopePath'] ?? '');
        if ($job['scopeLabel'] === 'root' && ($job['rootId'] ?? null) !== null) {
            foreach ($roots as $root) {
                if ((int)$root['id'] === (int)$job['rootId']) {
                    $label = trim((string)($root['label'] ?? ''));
                    $path = (string)$root['path'];
                    $job['scopeLabel'] = $label !== '' && $label !== $path ? "root: {$label} ({$path})" : $path;
                    break;
                }
            }
            if ($job['scopeLabel'] === 'root') {
                $job['scopeLabel'] = 'removed Library folder';
            }
        }
        return $job;
    }

    #[\Override]
    public function getSection(): string {
        return 'library';
    }

    #[\Override]
    public function getPriority(): int {
        return 20;
    }
}
