<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Http\SharedBookDownloadResponse;
use OCA\Library\Reader\OpdsDocument;
use OCA\Library\Reader\OpdsLibrary;
use OCA\Library\Reader\ReaderConnections;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;

final class OpdsController extends Controller {
    private const HEADERS = ['Cache-Control'=>'private, no-store', 'Vary'=>'Authorization', 'X-Content-Type-Options'=>'nosniff'];

    public function __construct(string $appName, IRequest $request, private ReaderConnections $connections,
        private OpdsLibrary $library, private IURLGenerator $urls, private CoverController $covers, private RootShareController $shares, private \OCP\IUserSession $session) {
        parent::__construct($appName,$request);
    }

    private function authenticated(callable $action): Response {
        $header = $this->request->getHeader('Authorization');
        if (stripos($header,'Basic ') === 0 && strlen($header) <= 512) {
            $raw = base64_decode(substr($header,6),true);
            [$login,$key] = array_pad(explode(':',$raw === false ? '' : $raw,2),2,'');
        } else {
            $login = $this->request->getHeader('PHP_AUTH_USER');
            $key = $this->request->getHeader('PHP_AUTH_PW');
        }
        $device = $this->connections->opds($this->session->getUser()?->getUID() ?? '',$key);
        if ($device === null) {
            $r = new DataDisplayResponse('',401,self::HEADERS + ['WWW-Authenticate'=>'Basic realm="Library OPDS", charset="UTF-8"']);
            if ($login !== '' || $key !== '') $r->throttle();
            return $r;
        }
        try {
            $response = $action($device['user_id']);
        } catch (\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) {
            $response = new DataDisplayResponse('',404);
        } catch (\InvalidArgumentException) {
            $response = new DataDisplayResponse('',400);
        } catch (\OCP\Files\StorageNotAvailableException) {
            $response = new DataDisplayResponse('',503);
        }
        foreach (self::HEADERS as $name=>$value) $response->addHeader($name,$value);
        if ($response->getStatus() < 400) $this->connections->used($device);
        return $response;
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'library-reader-connection')]
    public function index(string $view = 'root', int $group = 0, string $after = '0', string $q = ''): Response {
        return $this->authenticated(function (string $uid) use ($view,$group,$after,$q) {
            $feed = $this->library->feed($uid,$view,$group,$after,$q);
            $scope = $group > 0 ? ['view'=>$view, 'group'=>$group] : [];
            $search = $this->urls->linkToRouteAbsolute('library.opds.search', $scope);
            $xml = OpdsDocument::feed($feed, $this->library->url(), $search);
            return new DataDisplayResponse($xml,200,['Content-Type'=>OpdsDocument::type($feed['acquisition']) . ';charset=utf-8']);
        });
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'library-reader-connection')]
    public function search(string $view = 'books', int $group = 0): Response {
        return $this->authenticated(function (string $uid) use ($view, $group) {
            $template = $this->library->searchTemplate($uid, $view, $group);
            return new DataDisplayResponse(OpdsDocument::search($template),200,['Content-Type'=>'application/opensearchdescription+xml']);
        });
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'library-reader-connection')]
    public function download(int $grant, int $itemId): Response {
        return $this->authenticated(function (string $uid) use ($grant,$itemId) {
            $lease = $this->library->lease($uid,$grant,$itemId);
            if ($lease === null) return new DataDisplayResponse('',404);
            $extension = strtolower(pathinfo($lease->file->getName(), PATHINFO_EXTENSION));
            if (!isset(OpdsLibrary::FORMATS[$extension])) {
                $lease->close();
                return new DataDisplayResponse('',404);
            }
            $response = new SharedBookDownloadResponse($lease,$this->request);
            $response->addHeader('Content-Type',OpdsLibrary::FORMATS[$extension]);
            return $response;
        });
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'library-reader-connection')]
    public function cover(int $grant, int $itemId): Response {
        return $this->authenticated(function (string $uid) use ($grant,$itemId) {
            if ($grant > 0) return $this->shares->coverForRecipient($uid,$grant,$itemId);
            $lease = $this->library->lease($uid,$grant,$itemId);
            if ($lease === null) return new DataDisplayResponse('',404);
            try { return $this->covers->coverForAccount($uid,$itemId); }
            finally { $lease->close(); }
        });
    }
}
