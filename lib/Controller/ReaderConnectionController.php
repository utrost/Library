<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\ReaderConnections;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class ReaderConnectionController extends Controller {
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(string $appName, IRequest $request, private IUserSession $session, private ReaderConnections $connections) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function create(string $label, string $adapter = ReaderConnections::OPDS, #[\SensitiveParameter] string $appPassword = ''): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 401, self::HEADERS);
        try {
            return new JSONResponse($this->connections->create($uid, $label, $adapter, $appPassword), 201, self::HEADERS);
        } catch (\InvalidArgumentException) {
            return new JSONResponse([], 400, self::HEADERS);
        } catch (\DomainException) {
            return new JSONResponse([], 422, self::HEADERS);
        } catch (\OverflowException) {
            return new JSONResponse([], 409, self::HEADERS);
        }
    }

    #[NoAdminRequired]
    public function revoke(string $login): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 401, self::HEADERS);
        $this->connections->revoke($uid, $login);
        return new JSONResponse([], 200, self::HEADERS);
    }
}
