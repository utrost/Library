<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Service\ItemService;
use OCA\Library\Service\DnbLookupService;
use OCA\Library\Service\LocLookupService;
use OCA\Library\Service\GoogleBooksLookupService;
use OCA\Library\Service\OpenLibraryLookupService;
use OCA\Library\Service\SecurityAuditLogger;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class MetadataLookupController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private IUserSession $session,
        private ItemService $items,
        private OpenLibraryLookupService $lookup,
        private GoogleBooksLookupService $googleBooks,
        private SecurityAuditLogger $audit,
        private \OCA\Library\Service\MetadataBatchService $batches,
        private DnbLookupService $dnb,
        private LocLookupService $loc,
        private \OCA\Library\Service\ProviderHistory $history,
        private \OCA\Library\Service\ProviderFileQueue $files,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function search(int $itemId): JSONResponse {
        $userId = $this->ownedItemUserId($itemId);
        if ($userId === null) {
            $this->audit->warning('library.metadata_lookup.search', $this->session->getUser()?->getUID() ?? '', 'search', 'item', 'not_authorized', ['target_id' => $itemId]);
            return $this->response(['error' => 'not_found'], 404);
        }
        try {
            $provider = $this->provider();
            $slug = match ($provider) { $this->loc=>'loc', $this->dnb=>'dnb', $this->googleBooks=>'googlebooks', default=>'openlibrary' };
            $results = $this->history->search($userId,$itemId,$slug,['isbn'=>$this->text('isbn'),'title'=>$this->text('title'),'author'=>$this->text('author')],$provider,\OCA\Library\Service\ProviderHistory::queryForItem($this->items->findItem($userId,$itemId) ?? throw new \OutOfBoundsException('not_found')));
            $this->audit->info('library.metadata_lookup.search', $userId, 'search', 'item', 'success', ['target_id' => $itemId, 'target_count' => count($results)]);
            return $this->response(['provider' => match ($provider) { $this->loc => 'Library of Congress', $this->dnb => 'DNB', $this->googleBooks => 'Google Books', default => 'Open Library' }, 'results' => $results, 'lastRun'=>$this->history->last($userId,$itemId,$slug)]);
        } catch (\InvalidArgumentException) {
            $this->audit->warning('library.metadata_lookup.search', $userId, 'search', 'item', 'rejected', ['target_id' => $itemId, 'reason' => 'invalid_query']);
            return $this->response(['error' => 'invalid_query'], 400);
        } catch (\RuntimeException $error) {
            return $this->providerFailure('library.metadata_lookup.search', $userId, 'search', $itemId, $error);
        }
    }

    #[NoAdminRequired]
    public function editions(int $itemId): JSONResponse {
        $uid = $this->ownedItemUserId($itemId);
        if ($uid === null) {
            $this->audit->warning('library.metadata_lookup.editions', $this->session->getUser()?->getUID() ?? '', 'view', 'item', 'not_authorized', ['target_id' => $itemId]);
            return $this->response(['error' => 'not_found'], 404);
        }
        try {
            if ($this->provider() !== $this->lookup) throw new \InvalidArgumentException('invalid_provider');
            $offset = $this->request->getParam('offset', '0');
            if (!is_string($offset) || !preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $offset)) throw new \InvalidArgumentException('invalid_offset');
            $page = $this->lookup->editions($uid, $this->text('workId'), (int)$offset);
            $this->audit->info('library.metadata_lookup.editions', $uid, 'view', 'item', 'success', ['target_id' => $itemId, 'target_count' => count($page['results'])]);
            return $this->response($page);
        } catch (\InvalidArgumentException) {
            $this->audit->warning('library.metadata_lookup.editions', $uid, 'view', 'item', 'rejected', ['target_id' => $itemId, 'reason' => 'invalid_edition_page']);
            return $this->response(['error' => 'invalid_edition_page'], 400);
        } catch (\RuntimeException $error) {
            return $this->providerFailure('library.metadata_lookup.editions', $uid, 'view', $itemId, $error);
        }
    }

    #[NoAdminRequired]
    public function edition(int $itemId): JSONResponse {
        $userId = $this->ownedItemUserId($itemId);
        if ($userId === null) {
            $this->audit->warning('library.metadata_lookup.edition', $this->session->getUser()?->getUID() ?? '', 'view', 'item', 'not_authorized', ['target_id' => $itemId]);
            return $this->response(['error' => 'not_found'], 404);
        }
        try {
            $adapter=$this->provider();
            $edition = $this->batches->prepareEditor($userId,$itemId,match ($adapter) { $this->loc => 'loc', $this->dnb => 'dnb', $this->googleBooks => 'googlebooks', default => 'openlibrary' },$this->text('editionId'));
            $this->audit->info('library.metadata_lookup.edition', $userId, 'view', 'item', 'success', ['target_id' => $itemId]);
            $edition['authorMatches'] = \OCP\Server::get(\OCA\Library\Service\ReviewedAuthorCredits::class)->matches($userId, $edition['authors'] ?? []);
            return $this->response($edition);
        } catch (\InvalidArgumentException) {
            $this->audit->warning('library.metadata_lookup.edition', $userId, 'view', 'item', 'rejected', ['target_id' => $itemId, 'reason' => 'invalid_edition']);
            return $this->response(['error' => 'invalid_edition'], 400);
        } catch (\DomainException $error) {
            return $this->response(['error' => $error->getMessage() === 'job_limit' ? 'job_limit' : 'lookup_changed'], 409);
        } catch (\RuntimeException $error) {
            return $this->providerFailure('library.metadata_lookup.edition', $userId, 'view', $itemId, $error);
        }
    }

    #[NoAdminRequired]
    public function receipts(int $itemId): JSONResponse {
        $uid=$this->ownedItemUserId($itemId);
        if ($uid===null) return $this->response(['error'=>'not_found'],404);
        return $this->response(['files'=>$this->files->recent($uid,$itemId),'runs'=>$this->history->recent($uid,$itemId),'receipts'=>$this->batches->receiptsForItem($uid,$itemId)]);
    }

    private function providerFailure(string $event, string $uid, string $operation, int $itemId, \RuntimeException $error): JSONResponse {
        $code = $error->getMessage();
        if ($event === 'library.metadata_lookup.editions' && $code === 'provider_unconfigured') $code = 'provider_unavailable';
        [$reason, $status] = match ($code) {
            'rate_limited' => ['rate_limited', 429],
            'provider_disabled' => ['provider_disabled', 503],
            'provider_unconfigured' => ['provider_unconfigured', 503],
            default => ['provider_unavailable', 502],
        };
        $this->audit->warning($event, $uid, $operation, 'item', $status === 429 ? 'rejected' : 'failure', [
            'target_id' => $itemId,
            'reason' => $reason,
            'http_status' => $status,
        ]);
        return $this->response(['error' => $reason], $status);
    }

    #[NoAdminRequired]
    public function lastRun(int $itemId): JSONResponse {
        $uid=$this->ownedItemUserId($itemId);
        if ($uid===null) return $this->response(['error'=>'not_found'],404);
        return $this->response(['run'=>$this->history->last($uid,$itemId,$this->text('provider'))]);
    }

    #[NoAdminRequired]
    public function retryFile(int $itemId): JSONResponse {
        $uid=$this->ownedItemUserId($itemId);
        if ($uid===null || !$this->files->retry($uid,$itemId,$this->text('id'))) return $this->response(['error'=>'not_found'],404);
        return $this->response(['status'=>'pending']);
    }

    private function ownedItemUserId(int $itemId): ?string {
        $userId = $this->session->getUser()?->getUID();
        return $userId !== null && $itemId > 0 && $this->items->findItem($userId, $itemId) !== null ? $userId : null;
    }

    private function response(array $body, int $status = 200): JSONResponse {
        return new JSONResponse($body, $status, ['Cache-Control' => 'private, no-store']);
    }

    private function text(string $name): string {
        $value = $this->request->getParam($name, '');
        if (!is_string($value)) {
            throw new \InvalidArgumentException($name);
        }
        return $value;
    }

    private function provider(): OpenLibraryLookupService|GoogleBooksLookupService|DnbLookupService|LocLookupService {
        return match ($this->text('provider')) {
            '', 'openlibrary' => $this->lookup,
            'googlebooks' => $this->googleBooks,
            'loc' => $this->loc,
            'dnb' => $this->dnb,
            default => throw new \InvalidArgumentException('invalid_provider'),
        };
    }
}
