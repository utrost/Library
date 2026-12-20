<?php
declare(strict_types=1);
namespace OCA\Library\Settings;
use OCP\Settings\ISettings;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\IConfig;
use OCP\IRequest;
use OCA\Library\Service\CoverThumbnailService;
final class Admin implements ISettings {
    public function __construct(private CoverThumbnailService $covers, private IURLGenerator $urls, private IConfig $config, private IRequest $request, private \OCA\Library\Service\ProviderUsage $usage) {}
    public function getForm(): TemplateResponse {
        \OCP\Util::addStyle('library','style');
        \OCP\Util::addStyle('library', 'ui-contract');
        \OCP\Util::addScript('library','library-help');
        \OCP\Util::addScript('library','pdf-covers-v1');
        \OCP\Util::addScript('library', 'background-jobs');
        \OCP\Util::addScript('library', 'provider-settings');
        \OCP\Util::addStyle('library', 'settings-workspace');
        $result = $this->request->getParam('libraryProviderResult', '');
        return new TemplateResponse('library','settings-admin', [
            'backgroundJobsUrl' => $this->urls->linkToRoute('library.background_jobs.index', ['inventory' => 1]),
            'jobIntervalUrl' => $this->urls->linkToRoute('library.background_jobs.configure'),
            'personalSettingsUrl' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']) . '#library-scan-schedule-heading',
            'canScheduleJobs' => true,
            'schedulerMode' => $this->config->getAppValue('core', 'backgroundjobs_mode', 'ajax'),
            'maintenanceWindow' => (int)$this->config->getSystemValue('maintenance_window_start', 100),
            'browserPdf' => $this->config->getAppValue('library','browser_pdf_covers','0')==='1',
            'pdfSlots' => $this->config->getAppValue('library','pdf_render_slots','2'),
            'coverTestUrl' => $this->urls->linkToRoute('library.cover.show',['itemId'=>123456789]),
            'thumbnailSettings' => $this->covers->settings(),
            'saveUrl' => $this->urls->linkToRoute('library.thumbnail_settings.save'),
            'filingConventionsUrl'=>$this->urls->linkToRoute('library.convention.index'),
            'usage' => $this->usage->report(),
            'testUrl' => $this->urls->linkToRoute('library.provider_settings.test'),
            'comicVineEnabled' => $this->config->getAppValue('library', 'comicvine_enabled', 'no') === 'yes',
            'providerSaveUrl' => $this->urls->linkToRoute('library.provider_settings.save'),
            'providerResult' => in_array($result, ['saved', 'invalid-key', 'invalid-request', 'test-ok', 'test-failed', 'rate-limited'], true) ? $result : '',
            'openLibraryEnabled' => $this->config->getAppValue('library', 'openlibrary_lookup_enabled', 'yes') === 'yes',
            'googleBooksEnabled' => $this->config->getAppValue('library', 'google_books_lookup_enabled', 'no') === 'yes',
            'locEnabled' => $this->config->getAppValue('library', 'loc_lookup_enabled', 'yes') === 'yes',
            'dnbEnabled' => $this->config->getAppValue('library', 'dnb_lookup_enabled', 'yes') === 'yes',
            'legacyGoogleBooksKey' => \OCP\Server::get(\OCP\IAppConfig::class)->hasKey('library', 'google_books_api_key', null),
            'personalGoogleUrl' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section'=>'library']) . '#library-googlebooks-key',
        ]);
    }
    public function getSection(): string { return 'library'; }
    public function getPriority(): int { return 50; }
}
