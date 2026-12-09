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
use OCA\Library\Reader\ReaderPositions;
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
        private IURLGenerator $urls, private ReaderPositions $positions, private IL10N $l10n,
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
            $raw = $this->positions->get($this->uid(), $itemId);
            $saved = json_decode($raw, true) ?: [];
            $same = ($saved['revision'] ?? null) === $source['revision'];
            $index = $chapter ?? ($same ? $saved['chapter'] : 0);
            $image = $this->urls->linkToRoute('library.reader.image', ['itemId' => $itemId]);
            $params += $this->sources->withBook($source['file'], function (EpubBook $book) use ($index, $params, $image) {
                $book->load();
                return $book->chapter($index, $params['read'], $image);
            });
            $params += ['revision' => $source['revision'], 'version' => hash('sha256', $raw),
                'block' => $same && $chapter === null ? $saved['block'] : 0,
                'fraction' => $same && $chapter === null ? $saved['fraction'] : 0,
                'explicit' => $chapter !== null, 'changed' => $saved && !$same];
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
        Util::addScript('library', 'library-reader-v2');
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

    #[NoAdminRequired]
    public function position(int $itemId, string $revision, string $version, int $chapter, int $block, int $fraction): JSONResponse {
        try {
            $source = $this->sources->find($this->uid(), $itemId);
        } catch (NotFoundException|\OCP\Files\NotPermittedException $e) {
            return new JSONResponse([], 404, self::HEADERS);
        }
        if ($chapter < 0 || $chapter >= 10000 || $block < 0 || $block > 50000 || $fraction < 0 || $fraction > 1000) {
            return new JSONResponse([], 400, self::HEADERS);
        }
        if (!hash_equals($source['revision'], $revision)) {
            return new JSONResponse([], 409, self::HEADERS);
        }
        $next = json_encode(compact('revision', 'chapter', 'block', 'fraction'), JSON_THROW_ON_ERROR);
        try {
            if (!$this->positions->save($this->uid(), $itemId, $version, $next)) {
                return new JSONResponse([], 409, self::HEADERS);
            }
        } catch (\OCP\Lock\LockedException $e) {
            return new JSONResponse([], 409, self::HEADERS);
        }
        return new JSONResponse(['version' => hash('sha256', $next)], 200, self::HEADERS);
    }
}
