<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Service\AuthorStorageService;
use OCA\Library\Service\ScanJobService;
use OCA\Library\Service\SeriesStorageService;
use OCA\Library\Service\WorkerActivity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class BackgroundJobsController extends Controller {
    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private WorkerActivity $activity, private ScanJobService $scans,
        private AuthorStorageService $authors, private SeriesStorageService $series) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): JSONResponse {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) return new JSONResponse([], 401);
        $scan = $this->scans->latestJob($uid);
        $status = $scan['status'] ?? 'idle';
        $jobs = ['scans' => $this->activity->snapshot('scans', $uid) + [
            'status' => $status, 'remaining' => in_array($status, ['queued', 'running'], true) ? null : 0,
            'failed' => ($scan['errorCount'] ?? 0) + ($scan['metadataErrors'] ?? 0), 'unit' => 'files',
        ]];
        foreach (['authors' => $this->authors, 'series' => $this->series] as $job => $storage) {
            $counts = $storage->status($uid);
            $jobs[$job] = $this->activity->snapshot($job, $uid) + [
                'remaining' => $counts['pending'], 'failed' => $counts['failed'],
                'review' => $counts['conflict'], 'unit' => 'books',
            ];
        }
        return new JSONResponse($jobs, 200, ['Cache-Control' => 'private, no-store']);
    }
}
