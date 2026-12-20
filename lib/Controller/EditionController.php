<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Service\EditionService;
use OCA\Library\Exception\MetadataConflictException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{RedirectResponse, TemplateResponse};
use OCP\AppFramework\Http\Attribute\{NoAdminRequired, NoCSRFRequired};
use OCP\{IRequest, IUserSession, IURLGenerator, Util};

final class EditionController extends Controller {
    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private IURLGenerator $urls, private EditionService $editions) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(int $item, string $q = ''): TemplateResponse {
        return $this->page($item, $q);
    }

    private function page(int $item, string $query, int $status = 200): TemplateResponse {
        $uid = $this->session->getUser()?->getUID();
        try {
            if ($uid === null) throw new \OutOfBoundsException();
            $view = $this->editions->details($uid, $item);
            $query = mb_substr($query, 0, 255);
            $data = $view + ['candidates'=>$this->editions->candidates($uid, $item, $query), 'query'=>$query,
                'url'=>$this->urls->linkToRoute('library.edition.index', ['item'=>$item]),
                'catalogue'=>$this->urls->linkToRoute('library.page.index'), 'item'=>$item, 'requestToken'=>Util::callRegister()];
        } catch (\OutOfBoundsException) {
            $data = [];
            $status = 404;
        }
        $response = new TemplateResponse('library', 'edition', $data + ['status'=>$status]);
        $response->setStatus($status);
        $response->addHeader('Cache-Control', 'private, no-store');
        return $response;
    }

    #[NoAdminRequired]
    public function update(int $item, string $version = '', string $action = '', int $other = 0,
        string $candidateRevision = '', string $field = '', string $value = ''): RedirectResponse|TemplateResponse {
        try {
            $uid = $this->session->getUser()?->getUID();
            if ($uid === null) throw new \OutOfBoundsException();
            $this->editions->change($uid, $item, $version, $action, $other, $candidateRevision, $field, $value);
            return new RedirectResponse($this->urls->linkToRoute('library.edition.index', ['item'=>$item]));
        } catch (\OutOfBoundsException|\DomainException|MetadataConflictException) {
            return $this->page($item, '', 409);
        } catch (\InvalidArgumentException|\LengthException) {
            return $this->page($item, '', 422);
        }
    }
}
