<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\ReaderSource;
use OCA\Library\Reader\RenderedResourceCache;
use OCA\Library\Service\EpubBook;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCA\Library\Reader\ReadingStateStore;
use OCA\Library\Reader\ReadingHistory;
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
        string $appName, IRequest $request, private ReaderSource $sources, private RenderedResourceCache $cache, private IUserSession $session,
        private IURLGenerator $urls, private \OCA\Library\Reader\DefaultNextcloudFileProvider $files, private ReadingStateStore $positions, private IL10N $l10n, private ICrypto $crypto, private ReadingHistory $readingHistory,
    ) {
        parent::__construct($appName, $request);
    }

    private function uid(): string {
        return $this->session->getUser()?->getUID() ?? throw new NotFoundException();
    }

    private function route(string $name,int $itemId,int $grant): string {
        $params=['itemId'=>$itemId];
        if ($grant>0) $params['grant']=$grant;
        return $this->urls->linkToRoute('library.reader.' . $name,$params);
    }

    /** Keep navigation within the same catalogue or the current shared shelf. */
    private function returnLocation(string $catalogue, int $grant): ?string {
        $raw=$this->request->getParam('readerReturnTo');
        if (!is_string($raw) || strlen($raw)>4096 || !str_starts_with($raw,'/') || str_starts_with($raw,'//')
            || str_contains($raw,'\\') || preg_match('/[[:cntrl:]]/',$raw)) return null;
        $parts=parse_url($raw);
        $paths = [rtrim(parse_url($catalogue, PHP_URL_PATH), '/')];
        if ($grant > 0) $paths[] = parse_url($this->urls->linkToRoute('library.root_share.show', ['grantId' => $grant]), PHP_URL_PATH);
        if (!is_array($parts) || !in_array(rtrim($parts['path'] ?? '', '/'), $paths, true)) return null;
        parse_str($parts['query'] ?? '', $query);
        if (array_intersect(['details','item','itemGrant','returnTo'],array_keys($query))) return null;
        return $raw;
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(int $itemId, ?int $chapter = null, int $grant = 0): TemplateResponse {
        $read=$this->route('show',$itemId,$grant);
        $params = ['itemId'=>$itemId, 'catalogue'=>$grant>0
                ? $this->urls->linkToRoute('library.page.index', ['share' => $grant])
                : $this->urls->linkToRoute('library.page.index'), 'details' => $grant>0 ? $this->urls->linkToRoute('library.page.index', ['details' => $itemId, 'grant' => $grant])
                : $this->urls->linkToRoute('library.page.index') . '?details=' . $itemId,
            'read' => $read, 'chapterUrl' => $read . (str_contains($read,'?') ? '&' : '?') . 'chapter=',
            'position' => $this->route('position',$itemId,$grant)];
        $return=$this->returnLocation($params['catalogue'], $grant);
        if ($return!==null) {
            $params['catalogue']=$return;
            $params['details'].='&returnTo='.rawurlencode($return);
        }
        $status = 200;
        try {
            $source = $this->sources->find($this->uid(), $itemId,$grant);
            $params['title'] = $source['title'];
            if ($grant > 0) {
                $params['download'] = $this->urls->linkToRoute('library.root_share.content',['grantId'=>$grant,'itemId'=>$itemId]);
            } else {
                $params['download']=$this->files->getDownloadUrl($this->uid(),$source['path']);
            }
            if (!$source['libraryOnly']) {
                $params['files'] = $grant > 0
                    ? $this->urls->linkToRoute('library.root_share.files', ['grantId' => $grant, 'itemId' => $itemId])
                    : $this->urls->getAbsoluteURL('/f/' . $source['file']->getId());
            }
            $state = $this->positions->read($this->uid(), $itemId, ReadingStateStore::EPUB);
            $last = $state['events'][0] ?? [];
            $same = ($last['revision'] ?? null) === $source['revision'];
            $saved = $chapter === null && $same ? $last['locator'] : [];
            $index = $chapter ?? $saved['chapter'] ?? 0;
            $image = $this->route('image',$itemId,$grant);
            $resource = $saved['resource'] ?? null;
            $params += $this->chapter($source,$itemId,$index,$read,$image,$resource);
            $params['tools']=$this->urls->linkToRoute('library.reader_tools.marks',['itemId'=>$itemId,'grant'=>$grant]);
            $params['workspace']=$this->urls->linkToRoute('library.reader_tools.workspace');
            $params['toolsModule']=$this->urls->linkTo('library','reader/epub-tools.mjs').'?v=11';
            if ($grant===0) $params['nativeFile']=parse_url($this->urls->getAbsoluteURL('/f/'.$source['file']->getId()),PHP_URL_PATH);
            $params['textUrl']=$this->route('text',$itemId,$grant);
            $params['grant']=$grant;
            $params['userKey']=hash('sha256',$this->uid());
            $params['size']=(int)$source['file']->getSize();
            $params += ['revision' => $source['revision'], 'version' => $state['version'],
                'block' => $saved['block'] ?? 0, 'fraction' => $saved['fraction'] ?? 0,
                'textBlock' => $saved['textBlock'] ?? '', 'character' => $saved['character'] ?? '', 'inset' => $saved['inset'] ?? 0,
                'pageToken' => $params['markup'] === null ? '' : $this->pageToken($itemId, $source['revision'], $params['chapter'], $params['total'], $params['resource'],$grant),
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
        } catch (\OCA\Library\Exception\ProtectedEpubException $e) {
            $status = 422;
            $params['error'] = $this->l10n->t('This EPUB is encrypted. Open an authorized copy in a reader that supports its protection.');
        } catch (\OCP\Files\StorageNotAvailableException $e) {
            $status = 503;
            $params['error'] = $this->l10n->t('Book storage is temporarily unavailable. Try again when it is online.');
        } catch (\UnexpectedValueException $e) {
            $status = 422;
            $params['error'] = $this->l10n->t('This section could not be read. The reader supports unprotected, reflowable EPUB files.');
        }
        if (!empty($params['unsupportedFixed'])) {
            $status = 422;
            $params['sectionMessage'] = $this->l10n->t('This EPUB uses fixed pages. Open it in a fixed-layout reader.');
        } elseif (!empty($params['protected'])) {
            $params['sectionMessage']=$this->l10n->t('This section is encrypted. Open an authorized copy in a reader that supports its protection.');
        }
        Util::addStyle('library', 'library-reader-v4');
        Util::addStyle('library', 'reader-parity-v2');
        Util::addScript('library', 'library-reader-v5');
        Util::addScript('library', 'library-reader-return-v1');
        return new TemplateResponse('library', 'reader', $params, TemplateResponse::RENDER_AS_USER, $status, self::HEADERS);
    }

    private function chapter(array $source,int $itemId,int $index,string $read,string $image,?string $resource): array {
        $key = ['spine-layout-v4', $this->uid(), $itemId, $source['revision'], $read, $image, $index, $resource];
        return $this->cache->remember($key, false, fn () => $this->sources->withBook($source['file'],
            static function (EpubBook $book) use ($index, $read, $image, $resource) {
                $book->load();
                return $book->chapter($index, $read, $image, $resource);
            }));
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function text(int $itemId,int $chapter,string $revision,int $grant=0,bool $illustrations=false): JSONResponse {
        try {
            $source=$this->sources->find($this->uid(),$itemId,$grant);
            if ($source['revision']!==$revision) return new JSONResponse([],409,self::HEADERS);
            $page=$this->chapter($source,$itemId,$chapter,$this->route('show',$itemId,$grant),$this->route('image',$itemId,$grant),null);
            $markup=$page['markup'];
            $result=['resource'=>$page['resource'],'text'=>$markup===null ? null : \OCA\Library\Reader\ChapterText::fromMarkup($markup)];
            if ($illustrations && !$grant && $markup!==null) $result['images']=\OCA\Library\Reader\ChapterText::illustrations($markup);
            return new JSONResponse($result,200,self::HEADERS);
        } catch (NotFoundException|\OCP\Files\NotPermittedException|\OutOfBoundsException) {
            return new JSONResponse([],404,self::HEADERS);
        } catch (\LengthException|\UnexpectedValueException) {
            return new JSONResponse([],422,self::HEADERS);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function image(int $itemId, string $resource = '', int $grant = 0): DataDisplayResponse {
        try {
            $source = $this->sources->find($this->uid(), $itemId,$grant);
            $key = ['spine-layout-v4', $this->uid(), $itemId, $source['revision'], $grant, $resource];
            [$bytes, $mime] = $this->cache->remember($key, true, fn () => $this->sources->withBook($source['file'],
                static function (EpubBook $book) use ($resource) {
                    $book->load();
                    return $book->image($resource);
                }));
            return new DataDisplayResponse($bytes, 200, self::HEADERS + ['Content-Type' => $mime]);
        } catch (NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException|\LengthException|\OutOfBoundsException|\UnexpectedValueException $e) {
            return new DataDisplayResponse('', 404, self::HEADERS);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function history(int $itemId, int $grant = 0, string $adapter = ReadingStateStore::EPUB): JSONResponse {
        try {
            return new JSONResponse($this->readingHistory->checkpoints($this->uid(), $itemId, $grant, $adapter), 200, self::HEADERS);
        } catch (\OutOfBoundsException|NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException) {
            return new JSONResponse([], 404, self::HEADERS);
        }
    }

    #[NoAdminRequired]
    public function restore(int $itemId, string $version, string $checkpoint, int $grant = 0, string $adapter = ReadingStateStore::EPUB): JSONResponse {
        try {
            $next = $this->readingHistory->restore($this->uid(), $itemId, $grant, $adapter, $version, $checkpoint);
            return new JSONResponse(['version'=>$next], 200, self::HEADERS);
        } catch (\OutOfBoundsException|NotFoundException|\OCP\Files\NotPermittedException|\OCP\Files\StorageNotAvailableException) {
            return new JSONResponse([], 404, self::HEADERS);
        } catch (\DomainException) {
            return new JSONResponse([], 409, self::HEADERS);
        }
    }

    private function pageToken(int $itemId, string $revision, int $chapter, int $total, string $resource, int $grant): string {
        $scope = ['library-epub', $this->uid(), $itemId, $revision, $chapter, $total, $resource];
        if ($grant>0) $scope[]=$grant;
        return bin2hex($this->crypto->calculateHMAC(json_encode($scope, JSON_THROW_ON_ERROR)));
    }

    #[NoAdminRequired]
    public function position(int $itemId, string $revision, string $version, int $chapter, int $block, int $fraction,
        ?int $textBlock = null, ?int $character = null, ?int $inset = null, string $resource = '', int $total = 0,
        string $pageToken = '', string $device = '', string $event = '', ?int $clientTime = null, int $grant = 0): JSONResponse {
        try {
            $source = $this->sources->find($this->uid(), $itemId,$grant);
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
        } elseif (!hash_equals($this->pageToken($itemId, $revision, $chapter, $total, $resource,$grant), $pageToken)) {
            return new JSONResponse([], 409, self::HEADERS);
        }
        $locator = compact('chapter', 'block', 'fraction', 'total', 'resource');
        if ($grant>0) $locator['grant']=$grant;
        if ($textBlock !== null) $locator += compact('textBlock', 'character', 'inset');
        if ($event === '') $event = substr(hash('sha256', $version . json_encode($locator, JSON_THROW_ON_ERROR)), 0, 32);
        $next = $this->positions->record($this->uid(), $itemId, ReadingStateStore::EPUB, $version,
            $source['file']->getId(), $revision, $locator, $device, $event, $clientTime);
        return new JSONResponse($next === null ? [] : ['version' => $next], $next === null ? 409 : 200, self::HEADERS);
    }
}
