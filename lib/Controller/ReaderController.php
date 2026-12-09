<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\ReaderSource;
use OCA\Library\Service\EpubBook;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCA\Library\Reader\ReadingStateStore;
use OCP\Security\ICrypto;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;

final class ReaderController extends Controller {
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(
        string $appName, IRequest $request, private ReaderSource $sources, private IUserSession $session,
        private IURLGenerator $urls, private ReadingStateStore $positions, private IL10N $l10n, private ICrypto $crypto,
    ) {
        parent::__construct($appName, $request);
    }

    private function uid(): string {
        return $this->session->getUser()?->getUID() ?? throw new NotFoundException();
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(int $itemId, ?int $chapter = null): TemplateResponse {
        $params = ['details' => $this->urls->linkToRoute('library.page.index') . '?details=' . $itemId,
            'read' => $this->urls->linkToRoute('library.reader.show', ['itemId' => $itemId]),
            'position' => $this->urls->linkToRoute('library.reader.position', ['itemId' => $itemId])];
        $status = 200;
        try {
            $source = $this->sources->find($this->uid(), $itemId);
            $params['title'] = $source['title'];
            $params['files'] = $this->urls->getAbsoluteURL('/f/' . $source['file']->getId());
            $state = $this->positions->read($this->uid(), $itemId, ReadingStateStore::EPUB);
            $last = $state['events'][0] ?? [];
            $same = ($last['revision'] ?? null) === $source['revision'];
            $saved = $chapter === null && $same ? $last['locator'] : [];
            $index = $chapter ?? $saved['chapter'] ?? 0;
            $image = $this->urls->linkToRoute('library.reader.image', ['itemId' => $itemId]);
            $params += $this->sources->withBook($source['file'], function (EpubBook $book) use ($index, $params, $image, $saved) {
                $book->load();
                return $book->chapter($index, $params['read'], $image, $saved['resource'] ?? null);
            });
            $params += ['revision' => $source['revision'], 'version' => $state['version'],
                'block' => $saved['block'] ?? 0, 'fraction' => $saved['fraction'] ?? 0,
                'textBlock' => $saved['textBlock'] ?? '', 'character' => $saved['character'] ?? '', 'inset' => $saved['inset'] ?? 0,
                'pageToken' => $params['markup'] === null ? '' : $this->pageToken($itemId, $source['revision'], $params['chapter'], $params['total'], $params['resource']),
                'explicit' => $chapter !== null, 'changed' => $last && !$same];
        } catch (NotFoundException|\OCP\Files\NotPermittedException $e) {
            $status = 404;
            $params['error'] = $this->l10n->t('This EPUB is unavailable. Check your access in Files.');
        } catch (\LengthException $e) {
            $status = 422;
            $params['error'] = $this->l10n->t('This EPUB exceeds the built-in reader’s size limit.');
        } catch (\OutOfBoundsException $e) {
            $status = 404;
            $params['error'] = $this->l10n->t('This section is unavailable.');
        } catch (\UnexpectedValueException|\OCP\Files\StorageNotAvailableException $e) {
            $status = 422;
            $params['error'] = $this->l10n->t('This section could not be read. The reader supports unprotected, reflowable EPUB files.');
        }
        Util::addStyle('library', 'library-reader-v2');
        Util::addScript('library', 'library-reader-v3');
        return new TemplateResponse('library', 'reader', $params, TemplateResponse::RENDER_AS_USER, $status, self::HEADERS);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function image(int $itemId, string $resource = ''): DataDisplayResponse {
        try {
            $source = $this->sources->find($this->uid(), $itemId);
            [$bytes, $mime] = $this->sources->withBook($source['file'], static function (EpubBook $book) use ($resource) {
                $book->load();
                return $book->image($resource);
            });
            return new DataDisplayResponse($bytes, 200, self::HEADERS + ['Content-Type' => $mime]);
        } catch (NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\LengthException|\OutOfBoundsException|\UnexpectedValueException $e) {
            return new DataDisplayResponse('', 404, self::HEADERS);
        }
    }

    private function checkpointId(array $entry): string {
        return hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR));
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function history(int $itemId): JSONResponse {
        $uid = $this->uid();
        try {
            $source = $this->sources->find($uid, $itemId);
        } catch (NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException) {
            return new JSONResponse([], 404, self::HEADERS);
        }
        $state = $this->positions->read($uid, $itemId, ReadingStateStore::EPUB);
        $entries = [];
        foreach ($state['events'] as $entry) {
            $point = $entry['locator'];
            $entries[] = [
                'id' => $this->checkpointId($entry), 'section' => $point['chapter'] + 1,
                'block' => $point['textBlock'] ?? $point['block'], 'character' => $point['character'] ?? null,
                'device' => substr($entry['device'], 0, 8), 'receivedAt' => $entry['receivedAt'],
                'sameRevision' => $source['revision'] === $entry['revision'],
            ];
        }
        return new JSONResponse(['version' => $state['version'], 'checkpoints' => $entries], 200, self::HEADERS);
    }

    #[NoAdminRequired]
    public function restore(int $itemId, string $version, string $checkpoint): JSONResponse {
        $uid = $this->uid();
        try {
            $source = $this->sources->find($uid, $itemId);
        } catch (NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException) {
            return new JSONResponse([], 404, self::HEADERS);
        }
        $state = $this->positions->read($uid, $itemId, ReadingStateStore::EPUB);
        foreach ($state['events'] as $entry) {
            if (!hash_equals($this->checkpointId($entry), $checkpoint)) continue;
            if ($source['revision'] !== $entry['revision']) break;
            $event = substr(hash('sha256', 'restore:' . $version . ':' . $checkpoint), 0, 32);
            $next = $this->positions->record($uid, $itemId, ReadingStateStore::EPUB, $version,
                $source['file']->getId(), $entry['revision'], $entry['locator'], '', $event, null);
            if ($next !== null) return new JSONResponse(['version' => $next], 200, self::HEADERS);
            break;
        }
        return new JSONResponse([], 409, self::HEADERS);
    }

    private function pageToken(int $itemId, string $revision, int $chapter, int $total, string $resource): string {
        return bin2hex($this->crypto->calculateHMAC(json_encode(['library-epub', $this->uid(), $itemId, $revision, $chapter, $total, $resource], JSON_THROW_ON_ERROR)));
    }

    #[NoAdminRequired]
    public function position(int $itemId, string $revision, string $version, int $chapter, int $block, int $fraction,
        ?int $textBlock = null, ?int $character = null, ?int $inset = null, string $resource = '', int $total = 0,
        string $pageToken = '', string $device = '', string $event = '', ?int $clientTime = null): JSONResponse {
        try {
            $source = $this->sources->find($this->uid(), $itemId);
        } catch (NotFoundException|\OCP\Files\NotPermittedException $e) {
            return new JSONResponse([], 404, self::HEADERS);
        }
        if ($chapter < 0 || $chapter >= 10000 || $block < 0 || $block > 50000 || $fraction < 0 || $fraction > 1000
            || ($textBlock !== null && ($textBlock < 0 || $textBlock > 50000 || $character === null || $character < 0
                || $character > 2097152 || $inset === null || abs($inset) > 1000))
            || ($device !== '' && !preg_match('/^[a-f0-9]{32}$/D', $device))
            || ($event !== '' && !preg_match('/^[a-f0-9]{32}$/D', $event))
            || ($clientTime !== null && ($clientTime < 0 || $clientTime > 253402300799))) {
            return new JSONResponse([], 400, self::HEADERS);
        }
        if (!hash_equals($source['revision'], $revision) || !preg_match('/^[a-f0-9]{64}$/D', $version)) {
            return new JSONResponse([], 409, self::HEADERS);
        }
        if ($pageToken === '') {
            // Previous preview clients only supply chapter, block and fraction. Check the chapter
            // against the live package before accepting their first write after upgrade.
            try {
                $page = $this->sources->withBook($source['file'], static function (EpubBook $book) use ($chapter) {
                    $book->load();
                    return $book->chapter($chapter, '', '');
                });
            } catch (\OutOfBoundsException|\UnexpectedValueException|\LengthException $e) {
                return new JSONResponse([], 422, self::HEADERS);
            }
            if ($page['markup'] === null) return new JSONResponse([], 422, self::HEADERS);
            $total = $page['total'];
            $resource = $page['resource'];
        } elseif (!hash_equals($this->pageToken($itemId, $revision, $chapter, $total, $resource), $pageToken)) {
            return new JSONResponse([], 409, self::HEADERS);
        }
        $locator = compact('chapter', 'block', 'fraction', 'total', 'resource');
        if ($textBlock !== null) $locator += compact('textBlock', 'character', 'inset');
        if ($event === '') $event = substr(hash('sha256', $version . json_encode($locator, JSON_THROW_ON_ERROR)), 0, 32);
        $next = $this->positions->record($this->uid(), $itemId, ReadingStateStore::EPUB, $version,
            $source['file']->getId(), $revision, $locator, $device, $event, $clientTime);
        return new JSONResponse($next === null ? [] : ['version' => $next], $next === null ? 409 : 200, self::HEADERS);
    }
}
