<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IConfig;
use OCP\AppFramework\Http\JSONResponse;
use OCA\Library\Service\ProviderUsage;
use OCA\Library\Service\ComicVineReference;
use OCP\IUserSession;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCA\Library\Service\PersonalProviderKeys;
use OCP\IRequest;
use OCP\IURLGenerator;

/** Administrator and CSRF checks use Nextcloud's controller defaults. */
final class ProviderSettingsController extends Controller {
    public function __construct(string $appName, IRequest $request, private IConfig $config, private IURLGenerator $urls, private \OCP\IAppConfig $appConfig, private IUserSession $session, private PersonalProviderKeys $keys, private ProviderUsage $usage, private \OCP\IL10N $l) {
        parent::__construct($appName, $request);
    }

    public function save(): RedirectResponse {
        $comicVine = $this->request->getParam('comicVineEnabled');
        $openLibrary = $this->request->getParam('openLibraryEnabled');
        $googleBooks = $this->request->getParam('googleBooksEnabled');
        $loc = $this->request->getParam('locEnabled');
        $dnb = $this->request->getParam('dnbEnabled');
        $removeKey = $this->request->getParam('removeGoogleBooksKey');
        foreach ([$comicVine, $openLibrary, $googleBooks, $dnb, $loc, $removeKey] as $checkbox) {
            if ($checkbox !== null && $checkbox !== '1') {
                return $this->redirectWithResult('invalid-request');
            }
        }
        $budgets = [];
        foreach (array_keys(\OCA\Library\Service\ProviderUsage::PROVIDERS) as $provider) {
            $value = $this->request->getParam($provider.'Budget');
            if ($value === null) continue;
            if (!is_string($value) || !preg_match('/^[0-9]{1,8}$/D',$value)) return $this->redirectWithResult('invalid-request');
            $budgets[$provider] = (string)(int)$value;
        }
        foreach ($budgets as $provider=>$value) $this->config->setAppValue('library',ProviderUsage::budgetKey($provider),$value);
        $this->config->setAppValue('library', 'comicvine_enabled', $comicVine === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'openlibrary_lookup_enabled', $openLibrary === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'google_books_lookup_enabled', $googleBooks === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'dnb_lookup_enabled', $dnb === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'loc_lookup_enabled', $loc === '1' ? 'yes' : 'no');
        if ($removeKey === '1') {
            $this->appConfig->deleteKey('library','google_books_api_key');
        }
        return $this->redirectWithResult('saved');
    }

    #[NoAdminRequired]
    public function personalKey(string $provider, #[\SensitiveParameter] string $apiKey = '', string $action = ''): RedirectResponse {
        $result = 'saved';
        try {
            if (!in_array($action, ['store', 'remove'], true)) throw new \InvalidArgumentException();
            $this->keys->change($provider, $this->session->getUser()?->getUID() ?? '', trim($apiKey), $action === 'remove');
        } catch (\Throwable) {
            $result = 'error';
        }
        $section = $provider === 'google-books' ? 'googlebooks' : 'comicvine';
        return new RedirectResponse($this->urls->linkToRoute('settings.PersonalSettings.index',
            ['section'=>'library', 'providerKey'=>$result, 'keySection'=>$section]) . '#library-' . $section . '-key');
    }

    public function test(string $provider): JSONResponse {
        $class = match ($provider) {
            'comicvine' => ComicVineReference::class,
            'googlebooks' => \OCA\Library\Service\GoogleBooksLookupService::class,
            'loc' => \OCA\Library\Service\LocLookupService::class,
            'dnb' => \OCA\Library\Service\DnbLookupService::class,
            'openlibrary' => \OCA\Library\Service\OpenLibraryLookupService::class,
            default => null,
        };
        if ($class === null) return new JSONResponse([], 400);
        $l = $this->l;
        $ok = false;
        try {
            $adapter = \OCP\Server::get($class);
            if ($adapter instanceof ComicVineReference || $adapter instanceof \OCA\Library\Service\GoogleBooksLookupService) {
                $adapter->testConnection($this->session->getUser()?->getUID() ?? '');
            } else {
                $adapter->testConnection();
            }
            $ok = true;
            $message = $l->t('Connection succeeded.');
        } catch (\OCA\Library\Exception\MetadataProviderRetryException $e) {
            $message = $l->t('Request limit reached. Try again in %s seconds.', [(string)$e->retryAfter]);
        } catch (\RuntimeException|\DomainException $e) {
            $message = match ($e->getMessage()) {
                'missing_key', 'provider_unconfigured' => $l->t('Add your API key in Personal settings → Library.'),
                'disabled', 'provider_disabled' => $l->t('Enable this provider and save your settings first.'),
                'invalid_key' => $l->t('The provider rejected your API key.'),
                'rate_limited' => $l->t('Provider request limit reached.'),
                default => $l->t('Connection failed. Check the provider settings.'),
            };
        }
        $report = $this->usage->providerReport($provider);
        return new JSONResponse(['ok'=>$ok, 'message'=>$message, 'used'=>$report['hour'] ?? $report['today'], 'month'=>$report['month']]);
    }

    private function redirectWithResult(string $result): RedirectResponse {
        return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', [
            'section' => 'library',
            'libraryProviderResult' => $result,
        ]) . '#library-provider-settings');
    }
}
