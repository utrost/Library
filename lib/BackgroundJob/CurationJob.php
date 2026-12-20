<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;
use OCA\Library\Service\{CurationJobService,ChangeHistoryService};
use Psr\Log\LoggerInterface;
final class CurationJob extends TimedJob {
    public function __construct(ITimeFactory $time,private CurationJobService $jobs,private ChangeHistoryService $history,private LoggerInterface $logger,private \OCA\Library\Service\WriteBackService $writeBack,private \OCA\Library\Service\CurationPortabilityService $portability,private \OCA\Library\Service\HomeHealthSnapshot $homeHealth, JobSchedules $jobSchedules) { parent::__construct($time);$this->setInterval($jobSchedules->interval(self::class));$this->setAllowParallelRuns(false); }
    public function run($argument): void { $this->runBatch(); }

    public function runBatch(): int {
        $total = 0;
        $failure = null;
        try { $total += (int)$this->homeHealth->refreshOne(); }
        catch (\Throwable $error) { $failure = $error; }
        try { $total += (int)\OCP\Server::get(\OCA\Library\Service\SubjectTopics::class)->migrateOne(); }
        catch (\Throwable $error) { $failure ??= $error; }
        $deadline=microtime(true)+20;$organisationAvailable=true;$archivesAvailable=true;
        while (microtime(true)<$deadline) {
            $organisationProgress=false;$archiveProgress=false;
            if ($organisationAvailable) {
                try { $organisationProgress=$this->jobs->advance(); }
                catch (\Throwable $error) { $organisationAvailable=false; $failure ??= $error; }
            }
            if ($archivesAvailable && microtime(true)<$deadline) {
                try { $archiveProgress=$this->portability->advance(); }
                catch (\Throwable $error) { $archivesAvailable=false; $failure ??= $error; }
            }
            $total += (int)$organisationProgress + (int)$archiveProgress;
            if (!$organisationProgress && !$archiveProgress) break;
        }
        if ($failure !== null) throw $failure;
        return $total;
    }
}
