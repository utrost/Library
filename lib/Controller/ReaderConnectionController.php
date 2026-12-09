<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\ReaderConnections;
use OCA\Library\Reader\KoreaderSync;
use OCA\Library\Reader\ReadingArchive;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class ReaderConnectionController extends Controller {
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(string $appName, IRequest $request, private IUserSession $session, private ReaderConnections $connections, private KoreaderSync $sync, private ReadingArchive $archive) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function check(string $login): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],401,self::HEADERS);
        $status=$this->connections->deviceStatus($uid,$login);
        return new JSONResponse($status ?? [],$status===null ? 404 : 200,self::HEADERS);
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
    public function bind(int $itemId, int $grant = 0): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([],401,self::HEADERS);
        if ($itemId < 1 || $grant < 0) return new JSONResponse([],400,self::HEADERS);
        try {
            return new JSONResponse(['document'=>$this->sync->bind($uid,$itemId,$grant)],200,self::HEADERS);
        } catch (\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) {
            return new JSONResponse([],404,self::HEADERS);
        } catch (\DomainException) {
            return new JSONResponse([],409,self::HEADERS);
        } catch (\UnexpectedValueException|\OCP\Files\StorageNotAvailableException) {
            return new JSONResponse([],422,self::HEADERS);
        }
    }

    #[NoAdminRequired]
    public function forget(string $document): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([],401,self::HEADERS);
        try {
            $this->sync->remove($uid,$document);
        } catch (\OutOfBoundsException) {
            return new JSONResponse([],404,self::HEADERS);
        }
        return new JSONResponse([],200,self::HEADERS);
    }

    #[NoAdminRequired]
    public function restored(string $document, ?string $version=null): JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],401,self::HEADERS);
        try {
            return new JSONResponse($this->sync->restoredPlace($uid,$document,$version),200,self::HEADERS);
        } catch (\OutOfBoundsException) {
            return new JSONResponse([],404,self::HEADERS);
        } catch (\DomainException) {
            return new JSONResponse([],409,self::HEADERS);
        }
    }

    #[NoAdminRequired]
    public function clear(string $confirmation=''): JSONResponse {
        $uid=$this->session->getUser()?->getUID();
        if ($uid===null) return new JSONResponse([],401,self::HEADERS);
        if ($confirmation!=='clear-reading-positions') return new JSONResponse([],400,self::HEADERS);
        $this->archive->clear($uid);
        return new JSONResponse([],200,self::HEADERS);
    }

    #[NoAdminRequired]
    public function revoke(string $login): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 401, self::HEADERS);
        $this->connections->revoke($uid, $login);
        return new JSONResponse([], 200, self::HEADERS);
    }
}
