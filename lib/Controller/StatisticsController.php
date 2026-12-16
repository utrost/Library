<?php

declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Service\LibraryStatisticsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class StatisticsController extends Controller {
    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private LibraryStatisticsService $statistics) {
        parent::__construct($appName,$request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function overview(): JSONResponse {
        $user = $this->session->getUser();
        $headers = ['Cache-Control'=>'private, no-store'];
        return $user === null ? new JSONResponse([], 403, $headers)
            : new JSONResponse($this->statistics->overview($user->getUID()), 200, $headers);
    }
}
