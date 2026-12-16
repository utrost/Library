<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Exception\MetadataProviderRetryException;
use OCA\Library\Service\BookAccessService;
use OCA\Library\Service\ComicVineReference;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

final class ComicVineController extends Controller {
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private BookAccessService $access, private ComicVineReference $reference, private IURLGenerator $urls) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function key(#[\SensitiveParameter] string $apiKey = '', string $action = ''): RedirectResponse {
        $uid = $this->session->getUser()?->getUID() ?? '';
        try {
            if (!in_array($action, ['store', 'remove'], true)) throw new \InvalidArgumentException();
            $this->reference->changeKey($uid, trim($apiKey), $action === 'remove');
            $result = 'saved';
        } catch (\Throwable) {
            $result = 'error';
        }
        return new RedirectResponse($this->urls->linkToRoute('settings.PersonalSettings.index',
            ['section' => 'library', 'comicVineKey' => $result]) . '#library-comicvine-key');
    }

    #[NoAdminRequired]
    public function lookup(int $itemId, string $series = '', int $run = 0, string $number = '', int $offset = 0): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        $item = $uid === null ? null : $this->access->find($uid, $itemId);
        if (!$item || !ComicVineReference::eligible($item)) return new JSONResponse([], 404, self::HEADERS);
        try {
            return new JSONResponse($this->reference->lookup($uid, $series, $run, $number, $offset), 200, self::HEADERS);
        } catch (MetadataProviderRetryException $retry) {
            return new JSONResponse(['error' => 'rate_limited', 'seconds' => $retry->retryAfter], 429, self::HEADERS + ['Retry-After' => (string)$retry->retryAfter]);
        } catch (\InvalidArgumentException) {
            return new JSONResponse(['error' => 'invalid'], 400, self::HEADERS);
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            if (in_array($code, ['disabled', 'missing_key', 'invalid_key'], true)) {
                return new JSONResponse(['error' => $code], 403, self::HEADERS);
            }
        } catch (\Throwable) {
            // HTTP and database exceptions can contain private request arguments.
        }
        return new JSONResponse(['error' => 'unavailable'], 503, self::HEADERS);
    }
}
