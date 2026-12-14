<?php
declare(strict_types=1);

namespace OCA\Library\Controller;

use OCA\Library\Service\AuthorStorageService;
use OCA\Library\Service\JobSchedules;
use OCA\Library\Service\ScanJobService;
use OCA\Library\Service\SeriesStorageService;
use OCA\Library\Service\WorkerActivity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCA\Library\Service\WorkerMeasurements;
use OCA\Library\Service\WorkerQueue;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\Server;
use OCP\IUserSession;

final class BackgroundJobsController extends Controller {
    public function __construct(string $appName, IRequest $request, private IUserSession $session,
        private WorkerActivity $activity, private ScanJobService $scans,
        private AuthorStorageService $authors, private SeriesStorageService $series, private JobSchedules $schedules) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(bool $inventory = false): JSONResponse {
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
        if ($inventory) {
            $jobs['inventory'] = $this->schedules->inventory($uid, $status);
            if (Server::get(IGroupManager::class)->isAdmin($uid)) {
                $jobs['queueHealth'] = Server::get(WorkerQueue::class)->health(Server::get(WorkerMeasurements::class));
            }
        }
        return new JSONResponse($jobs, 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Nextcloud enforces administrator access and CSRF on this action. */
    public function configure(string $job, int $seconds): JSONResponse {
        try {
            $this->schedules->configure($job, $seconds);
        } catch (\InvalidArgumentException) {
            return new JSONResponse(['error' => 'invalid_job_interval'], 422);
        }
        return new JSONResponse(['seconds' => $seconds]);
    }
}
