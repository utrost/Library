<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Reader\FixedPageSource;
use OCA\Library\Reader\ReaderAnnotations;
use OCA\Library\Reader\DefaultNextcloudFileProvider;
use OCA\Library\Service\RootShareService;
use OCP\Files\IRootFolder;
use OCA\Library\Reader\ReadingStateStore;
use OCA\Library\Reader\RenderedResourceCache;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCA\Library\Service\SeriesDirectoryService;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

final class FixedReaderController extends Controller {
    private const HEADERS = ['Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff'];

    public function __construct(string $appName, IRequest $request, private FixedPageSource $sources,
        private RenderedResourceCache $cache, private ReadingStateStore $states, private IUserSession $session,
        private IURLGenerator $urls, private DefaultNextcloudFileProvider $files, private IRootFolder $root, private RootShareService $sharing,
        private SeriesDirectoryService $series) {
        parent::__construct($appName, $request);
    }

    private function uid(): string {
        return $this->session->getUser()?->getUID() ?? throw new NotFoundException();
    }

    private function url(string $action, int $item, int $grant, array $extra = []): string {
        return $this->urls->linkToRoute('library.fixed_reader.'.$action, ['itemId'=>$item, 'grant'=>$grant] + $extra);
    }

    private function nextIssue(string $uid, int $item): ?array {
        foreach ($this->series->nextComicCandidates($uid, $item) as $candidate) {
            $id = (int)$candidate['id'];
            try {
                $lease = $this->sources->lease($uid, $id, 0);
                try {
                    if (!FixedPageSource::isPdf($lease->file)) return ['id'=>$id, 'url'=>$this->url('show', $id, 0)];
                } finally {
                    $lease->close();
                }
            } catch (NotFoundException|NotPermittedException|\OCP\Files\StorageNotAvailableException) {
                continue;
            }
        }
        return null;
    }

    private function problem(\Exception $e): JSONResponse {
        $status = match (true) {
            $e instanceof NotFoundException, $e instanceof NotPermittedException => 404,
            $e instanceof \DomainException => 409,
            $e instanceof \OutOfBoundsException => 416,
            $e instanceof \LengthException, $e instanceof \UnexpectedValueException => 422,
            default => 503,
        };
        $reason = in_array($e->getMessage(), ['edition','archive-size','archive-budget','page-size','solid-block',
            'seek','remote-pdf','decoder-unavailable','damaged-page','damaged','empty','marks-limit'], true) ? $e->getMessage() : 'unavailable';
        return new JSONResponse(['error'=>$reason], $status, self::HEADERS);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(int $itemId, int $grant = 0, string $readerReturnTo = ''): TemplateResponse|JSONResponse {
        try {
            $lease = $this->sources->lease($this->uid(), $itemId, $grant);
            $back = $grant ? $this->urls->linkToRoute('library.page.index', ['share' => $grant]) : $this->urls->linkToRoute('library.page.index');
            $returnPaths = [parse_url($back, PHP_URL_PATH)];
            if ($grant > 0) $returnPaths[] = parse_url($this->urls->linkToRoute('library.root_share.show', ['grantId' => $grant]), PHP_URL_PATH);
            $query = parse_url($readerReturnTo, PHP_URL_QUERY);
            parse_str(is_string($query) ? $query : '', $returnQuery);
            if (!array_intersect(['details', 'item', 'itemGrant', 'returnTo'], array_keys($returnQuery))
                && str_starts_with($readerReturnTo, '/') && !str_starts_with($readerReturnTo, '//') && strlen($readerReturnTo) <= 4096
                && !preg_match('/[[:cntrl:]\\\\]/', $readerReturnTo) && in_array(parse_url($readerReturnTo, PHP_URL_PATH), $returnPaths, true)) $back = $readerReturnTo;
            $uid = $this->uid();
            $shared = $grant ? $this->sharing->visibleGrant($uid, $grant) : null;
            if ($grant && $shared === null) throw new NotFoundException();
            $download = $grant > 0
                ? $this->urls->linkToRoute('library.root_share.content', ['grantId'=>$grant, 'itemId'=>$itemId])
                : $this->files->getDownloadUrl($uid, $this->root->getUserFolder($uid)->getRelativePath($lease->file->getPath()));
            return new TemplateResponse('library', 'fixed-reader', ['download'=>$download, 'back'=>$back, 'name'=>$lease->file->getName(),
                'canExport'=>$grant===0 && \OCA\Library\Reader\ReaderSource::supports($lease->file), 'frame'=>$this->url('frame', $itemId, $grant)], TemplateResponse::RENDER_AS_USER, 200, self::HEADERS);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function frame(int $itemId, int $grant = 0): TemplateResponse|JSONResponse {
        try {
            $uid = $this->uid();
            $lease = $this->sources->lease($uid, $itemId, $grant);
            $file = $lease->file;
            $rev = FixedPageSource::revision($file);
            $state = $this->states->read($uid, $itemId, ReadingStateStore::FIXED);
            $entry = $state['events'][0] ?? [];
            $params = ['title'=>$file->getName(),'pdf'=>FixedPageSource::isPdf($file), 'size'=>(int)$file->getSize(), 'revision'=>$rev,
                'state'=>($entry['revision'] ?? null) === $rev ? $entry['locator'] : [], 'version'=>$state['version'],
                'tools'=>$this->urls->linkToRoute('library.reader_tools.marks',['itemId'=>$itemId,'grant'=>$grant]),
                'workspace'=>$this->urls->linkToRoute('library.reader_tools.workspace'),
                'userKey'=>hash('sha256',$uid),'item'=>$itemId,'grant'=>$grant,
                'read'=>$this->urls->linkToRoute('library.fixed_reader.show', ['itemId'=>$itemId]),
                'batchPdfRanges'=>FixedPageSource::isPdf($file) && $file->getSize() > FixedPageSource::REMOTE_PDF_LIMIT,
                'module'=>$this->urls->linkTo('library', 'reader/fixed-v2.mjs').'?v=12'];
            if ($grant===0 && \OCA\Library\Reader\ReaderSource::supports($file)) {
                $params['nativeFile']=parse_url($this->urls->getAbsoluteURL('/f/'.$file->getId()),PHP_URL_PATH);
                $params['download']=$this->files->getDownloadUrl($uid,$this->root->getUserFolder($uid)->getRelativePath($file->getPath()));
            }
            if ($grant===0 && !$params['pdf']) $params['nextIssue']=$this->nextIssue($uid, $itemId);
            foreach (['bytes','index','page','position','marks','saveMarks'] as $action) {
                $params[$action] = $this->url($action, $itemId, $grant, ['revision'=>$rev]);
            }
            return new TemplateResponse('library', 'fixed-frame', ['config'=>$params], TemplateResponse::RENDER_AS_BASE, 200, self::HEADERS);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function bytes(int $itemId, string $revision, int $grant = 0, string $ranges = ''): DataDisplayResponse|JSONResponse {
        try {
            $lease = $this->sources->lease($this->uid(), $itemId, $grant, $revision);
            if ($ranges !== '') {
                [$bytes, $description] = $this->sources->ranges($lease->file, $ranges);
                return new DataDisplayResponse($bytes, 200, self::HEADERS + ['Content-Type'=>'application/octet-stream',
                    'X-Library-Pdf-Ranges'=>$description, 'Content-Length'=>(string)strlen($bytes)]);
            }
            [$bytes, $range] = $this->sources->range($lease->file, $this->request->getHeader('Range'));
            return new DataDisplayResponse($bytes, 206, self::HEADERS + ['Content-Type'=>'application/pdf',
                'Content-Range'=>$range, 'Accept-Ranges'=>'bytes', 'Content-Length'=>(string)strlen($bytes)]);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    private function comicIndex(File $file, array $key): array {
        return $this->cache->comic($key, false, fn () => $this->sources->comic($file, null));
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(int $itemId, string $revision, int $grant = 0): JSONResponse {
        try {
            $uid = $this->uid();
            $lease = $this->sources->lease($uid, $itemId, $grant, $revision);
            $index = $this->comicIndex($lease->file, [$uid,$itemId,$grant,$revision]);
            if (!$index['pages']) throw new \UnexpectedValueException('empty');
            return new JSONResponse(['count'=>count($index['pages']), 'kind'=>$index['kind']], 200, self::HEADERS);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function page(int $itemId, string $revision, int $page = 1, int $grant = 0): DataDisplayResponse|JSONResponse {
        try {
            $uid = $this->uid();
            $lease = $this->sources->lease($uid, $itemId, $grant, $revision);
            $key = [$uid,$itemId,$grant,$revision];
            [$data,$mime] = $this->cache->comic([...$key,$page], true, function () use ($key,$lease,$page) {
                $member = $this->comicIndex($lease->file, $key)['pages'][$page-1] ?? throw new \OutOfBoundsException();
                if (isset($member['skip'])) throw new \LengthException($member['skip']);
                return $this->sources->comic($lease->file, $member);
            });
            return new DataDisplayResponse($data, 200, self::HEADERS + ['Content-Type'=>$mime]);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    #[NoAdminRequired]
    public function position(int $itemId, string $revision, string $version, int $page, int $total,
        string $layout, string $direction, string $fit, float $zoom, int $rotation, float $x, float $y, int $grant = 0, float $offset = 0, int $half = 0): JSONResponse {
        try {
            $uid = $this->uid();
            $lease = $this->sources->lease($uid, $itemId, $grant, $revision);
            if ($page < 1 || $page > $total || $total > 1000000 || !in_array($layout,['single','facing','continuous'],true)
                || !in_array($direction,['ltr','rtl'],true) || !in_array($fit,['width','page','custom'],true)
                || !is_finite($zoom) || $zoom < 0.25 || $zoom > 4 || !in_array($rotation,[0,90,180,270],true)
                || !in_array($half,[0,1],true) || !is_finite($offset) || abs($offset) > 0.5 || !is_finite($x) || !is_finite($y) || min($x,$y)<0 || max($x,$y)>1) throw new \UnexpectedValueException();
            $locator = compact('page','total','layout','direction','fit','zoom','rotation','x','y','grant','offset','half');
            return $this->save($uid, $itemId, ReadingStateStore::FIXED, $version, $lease->file, $revision, $locator);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function marks(int $itemId, string $revision, int $grant = 0): JSONResponse {
        try {
            $uid = $this->uid();
            $lease = $this->sources->lease($uid, $itemId, $grant, $revision);
            if (!FixedPageSource::isPdf($lease->file)) throw new NotFoundException();
            $state=ReaderAnnotations::read($this->states,$uid,$itemId,$revision,true);
            $marks=[];
            foreach ($state['entries'] as $m) {
                if (isset($m['rects']) && $m['revision']===$revision) {
                    $marks[]=['id'=>$m['id'],'page'=>$m['section']+1,'text'=>$m['quote'],'note'=>$m['note'],'rects'=>$m['rects']];
                }
            }
            return new JSONResponse(['version'=>$state['version'],'marks'=>$marks], 200, self::HEADERS);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    #[NoAdminRequired]
    public function saveMarks(int $itemId, string $revision, string $version, array $marks, int $grant = 0): JSONResponse {
        try {
            $uid = $this->uid();
            $lease = $this->sources->lease($uid, $itemId, $grant, $revision);
            if (!FixedPageSource::isPdf($lease->file)) throw new NotFoundException();
            if (count($marks)>128 || strlen(json_encode($marks, JSON_THROW_ON_ERROR))>48000) throw new \LengthException('marks-limit');
            $state=ReaderAnnotations::read($this->states,$uid,$itemId,$revision,true);
            $clean=array_values(array_filter($state['entries'],static fn($m)=>!isset($m['rects']) || $m['revision']!==$revision));
            foreach ($marks as $m) {
                if (!is_array($m) || !is_int($m['page'] ?? null) || $m['page']<1 || $m['page']>1000000
                    || (isset($m['id']) && !is_string($m['id'])) || !is_array($m['rects'] ?? null) || !is_string($m['note'] ?? null) || !is_string($m['text'] ?? null)) {
                    throw new \UnexpectedValueException();
                }
                $clean[]=ReaderAnnotations::pdfMark($m,$revision,$m['id'] ?? bin2hex(random_bytes(16)));
            }
            try { $locator=['entries'=>ReaderAnnotations::validate($clean)]; }
            catch (\InvalidArgumentException) { throw new \UnexpectedValueException(); }
            if ($grant) $locator['grant']=$grant;
            return $this->save($uid,$itemId,ReaderAnnotations::ADAPTER,$version,$lease->file,$revision,$locator,0);
        } catch (\Exception $e) { return $this->problem($e); }
    }

    private function save(string $uid, int $item, string $adapter, string $version, File $file, string $rev,
        array $locator, int $history = ReadingStateStore::HISTORY_LIMIT): JSONResponse {
        $next = $this->states->record($uid,$item,$adapter,$version,(int)$file->getId(),$rev,$locator,'web',
            bin2hex(random_bytes(16)),null,$history);
        return new JSONResponse(['version'=>$next], $next === null ? 409 : 200, self::HEADERS);
    }
}
