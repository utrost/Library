<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;

/** Administrator and CSRF checks use Nextcloud's controller defaults. */
final class ProviderSettingsController extends Controller {
    public function __construct(string $appName, IRequest $request, private IConfig $config, private IURLGenerator $urls, private \OCP\IAppConfig $appConfig) {
        parent::__construct($appName, $request);
    }

    public function save(): RedirectResponse {
        $comicVine = $this->request->getParam('comicVineEnabled');
        $openLibrary = $this->request->getParam('openLibraryEnabled');
        $googleBooks = $this->request->getParam('googleBooksEnabled');
        $loc = $this->request->getParam('locEnabled');
        $dnb = $this->request->getParam('dnbEnabled');
        $removeKey = $this->request->getParam('removeGoogleBooksKey');
        $submittedKey = $this->request->getParam('googleBooksApiKey', '');
        foreach ([$comicVine, $openLibrary, $googleBooks, $dnb, $loc, $removeKey] as $checkbox) {
            if ($checkbox !== null && $checkbox !== '1') {
                return $this->redirectWithResult('invalid-request');
            }
        }
        if (!is_string($submittedKey)) {
            return $this->redirectWithResult('invalid-request');
        }
        $key = trim($submittedKey);
        if (strlen($key) > 256 || ($key !== '' && preg_match('/\A[A-Za-z0-9_-]+\z/', $key) !== 1)) {
            return $this->redirectWithResult('invalid-key');
        }
        if ($removeKey === '1' && $key !== '') {
            return $this->redirectWithResult('invalid-request');
        }

        $budgets = [];
        foreach (array_keys(\OCA\Library\Service\ProviderUsage::PROVIDERS) as $provider) {
            $value = $this->request->getParam($provider.'Budget');
            if ($value === null) continue;
            if (!is_string($value) || !preg_match('/^[0-9]{1,8}$/D',$value)) return $this->redirectWithResult('invalid-request');
            $budgets[$provider] = (string)(int)$value;
        }
        foreach ($budgets as $provider=>$value) $this->config->setAppValue('library',$provider.'_daily_budget',$value);
        $this->config->setAppValue('library', 'comicvine_enabled', $comicVine === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'openlibrary_lookup_enabled', $openLibrary === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'google_books_lookup_enabled', $googleBooks === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'dnb_lookup_enabled', $dnb === '1' ? 'yes' : 'no');
        $this->config->setAppValue('library', 'loc_lookup_enabled', $loc === '1' ? 'yes' : 'no');
        if ($removeKey === '1') {
            $this->appConfig->deleteKey('library','google_books_api_key');
        } elseif ($key !== '') {
            $this->appConfig->setValueString('library', 'google_books_api_key', $key, false, true);
        }
        return $this->redirectWithResult('saved');
    }

    public function test(string $provider): RedirectResponse {
        $class = match ($provider) {
            'googlebooks' => \OCA\Library\Service\GoogleBooksLookupService::class,
            'loc' => \OCA\Library\Service\LocLookupService::class,
            'dnb' => \OCA\Library\Service\DnbLookupService::class,
            'openlibrary' => \OCA\Library\Service\OpenLibraryLookupService::class,
            default => null,
        };
        if ($class === null) return $this->redirectWithResult('invalid-request');
        try {
            \OCP\Server::get($class)->testConnection();
            return $this->redirectWithResult('test-ok');
        } catch (\OCA\Library\Exception\MetadataProviderRetryException) {
            return $this->redirectWithResult('rate-limited');
        } catch (\RuntimeException) {
            return $this->redirectWithResult('test-failed');
        }
    }

    private function redirectWithResult(string $result): RedirectResponse {
        return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', [
            'section' => 'library',
            'libraryProviderResult' => $result,
        ]) . '#library-provider-settings');
    }
}
