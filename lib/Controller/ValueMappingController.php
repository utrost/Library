<?php
declare(strict_types=1);
namespace OCA\Library\Controller;

use OCA\Library\Exception\BatchLimitExceededException;
use OCA\Library\Service\CatalogueQueryService;
use OCA\Library\Service\CurationJobService;
use OCA\Library\Service\MetadataValueMappingService;
use OCP\Server;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;

final class ValueMappingController extends Controller {
    public function __construct(string $appName, IRequest $request, private MetadataValueMappingService $mappings,
        private IUserSession $session, private IURLGenerator $urls) {
        parent::__construct($appName, $request);
    }
    private function uid(): string {
        $user = $this->session->getUser();
        if ($user === null) throw new \OutOfBoundsException('user');
        return $user->getUID();
    }
    private function field(): string {
        $field = (string)$this->request->getParam('field', 'publisher');
        if (!in_array($field, ['publisher','subject'], true)) throw new \InvalidArgumentException('field');
        return $field;
    }
    private function directoryQuery(): string {
        $query = $this->request->getParam('directoryQuery', '');
        if (!is_string($query) || !str_starts_with($query, '?') || strlen($query) > 8192) return '';
        parse_str(substr($query, 1), $params);
        return ($params['subjects'] ?? null) === '1' ? '?' . http_build_query($params) : '';
    }
    private function page(?array $preview = null, string $message = '', array $merge = []): TemplateResponse {
        Util::addStyle('library', 'style');
        \OCP\Util::addStyle('library', 'ui-contract');
        \OCA\Library\Service\UiAssets::maintenance();
        $uid = $this->uid();
        $field = $this->field();
        $search = trim((string)$this->request->getParam('search', ''));
        $publisherMerge = $field === 'publisher' && $this->request->getParam('merge') === '1';
        $pageSize = 30;
        $page = max(1, min(100000, (int)$this->request->getParam('page', 1)));
        $sort = $this->request->getParam('sort') === 'name_desc' ? 'name_desc' : 'name';
        $offset = ($page - 1) * $pageSize;
        $loadValues = fn(int $start) => $field === 'publisher'
            ? Server::get(CatalogueQueryService::class)->publisherMergeValues($uid, $search, $start, $pageSize + 1, $sort)
            : $this->mappings->popularValues($uid, $field, $search, $start, $pageSize + 1, $sort);
        $valuesError = false;
        try {
            $values = $loadValues($offset);
            if ($page > 1 && !$values) {
                $page = 1;
                $values = $loadValues(0);
            }
        } catch (\OCP\DB\Exception) {
            $values = [];
            $valuesError = true;
        }
        return new TemplateResponse('library', 'value-mappings', [
            'field'=>$field, 'search'=>$search, 'sort'=>$sort, 'valuesError'=>$valuesError,
            'directoryQuery'=>$this->directoryQuery(),
            'selectedSource' => trim((string)$this->request->getParam('source', '')),
            'values'=>array_slice($values, 0, $pageSize), 'page'=>$page, 'hasNext'=>count($values) > $pageSize,
            'mappings'=>$publisherMerge ? [] : $this->mappings->mappings($uid, $field),
            'preview'=>$preview, 'message'=>$message,
            'publisherMerge'=>$publisherMerge,
            'merge'=>$merge + ['target'=>'','sources'=>trim((string)$this->request->getParam('source', '')), 'requestId'=>bin2hex(random_bytes(16)), 'error'=>''],
            'baseUrl'=>$this->urls->linkToRoute('library.value_mapping.index'),
            'catalogueUrl'=>$this->urls->linkToRoute('library.page.index'),
            'languageUrl'=>$this->urls->linkToRoute('library.language_review.index'),
            'valueMappingsUrl'=>$this->urls->linkToRoute('library.value_mapping.index'),
            'settingsUrl'=>$this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'library']),
            'requesttoken'=>Util::callRegister(),
        ]);
    }
    private function redirect(string $field, string $message): RedirectResponse {
        return new RedirectResponse($this->urls->linkToRoute('library.value_mapping.index', [
            'field'=>$field, 'message'=>$message, 'directoryQuery'=>$this->directoryQuery(),
            'search'=>$message === 'invalid' ? '' : (string)$this->request->getParam('search', ''),
            'sort'=>$this->request->getParam('sort') === 'name_desc' ? 'name_desc' : 'name',
            'page'=>max(1, min(100000, (int)$this->request->getParam('page', 1))),
        ]));
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse|RedirectResponse {
        try {
            $view = $this->page(null, (string)$this->request->getParam('message', ''));
            $params = $view->getParams();
            if ((int)$this->request->getParam('page', 1) !== $params['page'] && !$params['valuesError']) {
                $query = ['field'=>$params['field'], 'search'=>$params['search'], 'sort'=>$params['sort'], 'page'=>$params['page']];
                if ($params['directoryQuery'] !== '') $query['directoryQuery'] = $params['directoryQuery'];
                if ($params['publisherMerge']) $query['merge'] = '1';
                if ($params['selectedSource'] !== '') $query['source'] = $params['selectedSource'];
                return new RedirectResponse($this->urls->linkToRoute('library.value_mapping.index', $query));
            }
            return $view;
        }
        catch (\InvalidArgumentException) { return $this->redirect('publisher', 'invalid'); }
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function publisherValues(string $search = ''): DataResponse {
        $search = trim($search);
        if ($search === '' || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search) > 512) {
            return new DataResponse([], 400);
        }
        $catalogue = Server::get(CatalogueQueryService::class);
        if ($this->request->getParam('field') === 'publication') {
            $page = $catalogue->publicationDirectory($this->uid(), [], $search, false, 1, recordedOnly: true);
            return new DataResponse(array_column($page['rows'], 'label'));
        }
        $rows = $catalogue->publisherMergeValues($this->uid(), $search);
        return new DataResponse(array_column($rows, 'facet_value'));
    }

    #[NoAdminRequired]
    public function preview(): TemplateResponse|RedirectResponse {
        try {
            $preview = $this->mappings->preview($this->uid(), $this->field(),
                (string)$this->request->getParam('source', ''), (string)$this->request->getParam('target', ''));
            return $this->page($preview);
        } catch (\InvalidArgumentException) { return $this->redirect('publisher', 'invalid'); }
    }
    #[NoAdminRequired]
    public function previewPublisherMerge(): TemplateResponse|RedirectResponse {
        if ($this->request->getParam('field') !== 'publisher' || $this->request->getParam('merge') !== '1') {
            return $this->redirect('publisher', 'invalid');
        }
        $target = $this->request->getParam('target', '');
        $sources = $this->request->getParam('sources', '');
        $requestId = $this->request->getParam('mergeRequestId', '');
        if (!is_string($target) || strlen($target) > 2048 || !is_string($sources) || strlen($sources) > 14400 || !is_string($requestId)) {
            return $this->page(merge: ['error'=>'invalid_selection']);
        }
        $labels = preg_split('/\R/u', trim($sources), -1, PREG_SPLIT_NO_EMPTY);
        $draft = ['target'=>$target, 'sources'=>$sources];
        try {
            if ($labels === false) throw new \InvalidArgumentException('invalid_selection');
            $labels = array_values(array_filter(array_map('trim', $labels), static fn(string $label): bool => $label !== ''));
            $job = Server::get(CurationJobService::class)->createPublisherMerge($this->uid(), $labels, $target, $requestId);
            $url = $this->urls->linkToRoute('library.page.index', ['curation'=>'1','curationTab'=>'jobs','curationJob'=>$job['id']]);
            return new RedirectResponse($url);
        } catch (BatchLimitExceededException) {
            return $this->page(merge: $draft + ['error'=>'batch_limit']);
        } catch (\DomainException|\InvalidArgumentException $error) {
            return $this->page(merge: $draft + ['error'=>$error->getMessage()]);
        }
    }
    #[NoAdminRequired]
    public function save(): RedirectResponse {
        try {
            $field = $this->field();
            $this->mappings->save($this->uid(), $field,
                (string)$this->request->getParam('source', ''), (string)$this->request->getParam('target', ''));
            return $this->redirect($field, 'saved');
        } catch (\InvalidArgumentException|\OutOfBoundsException) { return $this->redirect('publisher', 'invalid'); }
    }
    #[NoAdminRequired]
    public function remove(string $key): RedirectResponse {
        try {
            $field = $this->field();
            $this->mappings->remove($this->uid(), $field, $key);
            return $this->redirect($field, 'removed');
        } catch (\InvalidArgumentException) { return $this->redirect('publisher', 'invalid'); }
    }
}
