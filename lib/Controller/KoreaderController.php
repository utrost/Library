<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\KoreaderSync;
use OCA\Library\Reader\ReaderConnections;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IRequest;

final class KoreaderController extends Controller {
    private const HEADERS = ['Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff'];

    public function __construct(string $appName, IRequest $request, private ReaderConnections $connections, private KoreaderSync $sync) {
        parent::__construct($appName,$request);
    }

    private function authenticated(callable $action, bool $annotations = false): JSONResponse {
        $login = $this->request->getHeader('X-Auth-User');
        $key = $this->request->getHeader('X-Auth-Key');
        $device = $this->connections->koreader($login,$key);
        if ($device === null) {
            $response = new JSONResponse(['message'=>'Unauthorized'],401,self::HEADERS);
            if ($login !== '' || $key !== '') $response->throttle();
            return $response;
        }
        try {
            return new JSONResponse($action($device),200,self::HEADERS);
        } catch (\OutOfBoundsException|NotFoundException|NotPermittedException) {
            return new JSONResponse(['message'=>'Document unavailable'],404,self::HEADERS);
        } catch (\DomainException) {
            return new JSONResponse(['message'=>$annotations ? 'Check the paired EPUB and annotation sync state.'
                : 'Check the file revision and pull the current position before pushing.'],409,self::HEADERS);
        } catch (\InvalidArgumentException) {
            return new JSONResponse(['message'=>$annotations ? 'Invalid annotation exchange' : 'Invalid progress'],400,self::HEADERS);
        } catch (\LengthException|\UnexpectedValueException|\OCA\Library\Exception\ProtectedEpubException) {
            return new JSONResponse(['message'=>'The EPUB or annotation collection could not be processed.'],422,self::HEADERS);
        } catch (\OCP\Lock\LockedException) {
            return new JSONResponse(['message'=>'Document temporarily busy'],409,self::HEADERS);
        } catch (StorageNotAvailableException) {
            return new JSONResponse(['message'=>'Storage unavailable'],503,self::HEADERS);
        }
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-koreader')]
    #[AnonRateLimit(limit:120,period:60)]
    public function auth(): JSONResponse {
        return $this->authenticated(function (array $device) {
            $this->connections->used($device);
            return ['authorized'=>'OK'];
        });
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-koreader')]
    #[AnonRateLimit(limit:120,period:60)]
    public function pull(string $document): JSONResponse {
        return $this->authenticated(fn(array $device) => $this->sync->exchange($device,$document,null));
    }

    private function field(string $key, int $max): string {
        $value = $this->request->getParam($key);
        if (!is_string($value) || $value === '' || strlen($value)>$max || !mb_check_encoding($value,'UTF-8')
            || preg_match('/[\p{Cc}]/u',$value)) throw new \InvalidArgumentException();
        return $value;
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-koreader')]
    #[AnonRateLimit(limit:120,period:60)]
    public function push(): JSONResponse {
        return $this->authenticated(function (array $device) {
            if ((int)$this->request->getHeader('Content-Length') > 16384) throw new \InvalidArgumentException();
            $document = $this->field('document',32);
            $percentage = $this->request->getParam('percentage');
            if ((!is_float($percentage) && !is_int($percentage)) || !is_finite((float)$percentage)
                || $percentage<0 || $percentage>1) throw new \InvalidArgumentException();
            $point = ['progress'=>$this->field('progress',2048),'percentage'=>$percentage==0 || $percentage==1 ? (int)$percentage : $percentage,
                'device'=>$this->field('device',80),'device_id'=>$this->field('device_id',128)];
            return $this->sync->exchange($device,$document,$point);
        });
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action:'library-koreader')]
    #[AnonRateLimit(limit:120,period:60)]
    public function annotations(string $document): JSONResponse {
        return $this->authenticated(function (array $device) use ($document) {
            $binding = $this->request->getParam('binding', '');
            $sequence = $this->request->getParam('sequence', 0);
            $changes = $this->request->getParam('changes', []);
            if ((int)$this->request->getHeader('Content-Length') > 200000 || !is_string($binding)
                || !is_int($sequence) || !is_array($changes)) throw new \InvalidArgumentException();
            return \OCP\Server::get(\OCA\Library\Reader\KoreaderAnnotations::class)
                ->exchange($device, $document, $this->field('sha256', 64), $binding, $sequence, $changes);
        }, true);
    }
}
