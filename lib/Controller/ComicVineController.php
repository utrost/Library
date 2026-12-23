<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Exception\MetadataProviderRetryException;
use OCA\Library\Service\BookAccessService;
use OCA\Library\Service\ComicVineReference;
use OCA\Library\Service\ComicVineReview;
use OCA\Library\Service\FileSyncDocuments;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class ComicVineController extends Controller {
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private BookAccessService $access, private ComicVineReference $reference, private ?ComicVineReview $reviews = null) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function lookup(int $itemId, string $series = '', int $run = 0, string $number = '', int $offset = 0, int $issue = 0): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        $item = $uid === null ? null : $this->access->find($uid, $itemId);
        if (!$item || !ComicVineReference::eligible($item)) return new JSONResponse([], 404, self::HEADERS);
        try {
            if ($issue < 0) throw new \InvalidArgumentException('invalid');
            $data = $issue > 0
                ? ($this->reviews ?? \OCP\Server::get(ComicVineReview::class))->prepare($uid, $item, $run, $issue)
                : $this->reference->lookup($uid, $series, $run, $number, $offset);
            if ($issue > 0) {
                $data['authorMatches'] = \OCP\Server::get(\OCA\Library\Service\ReviewedAuthorCredits::class)->matches($uid, array_column($data['credits'], 'name'));
                $data['fileFields'] = [];
                try {
                    $formats = \OCP\Server::get(FileSyncDocuments::class)->estimate($uid, $itemId)['formats'];
                    $fields = array_keys($data['fields']);
                    // Bare comic archives only support the fields mapped to ComicInfo.xml.
                    if (!array_intersect($formats, ['opf', 'pdf', 'epub'])) {
                        $fields = array_intersect($fields, ['title', 'series', 'printedIssue', 'publisher', 'description', 'authors']);
                    }
                    $data['fileFields'] = array_values($fields);
                } catch (\DomainException|\LengthException|\OutOfBoundsException|\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\OCP\Files\ConnectionLostException) {
                    // The provider comparison remains available for catalogue edits.
                }
            }
            return new JSONResponse($data, 200, self::HEADERS);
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
