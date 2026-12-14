<?php
declare(strict_types=1);
namespace OCA\Library\BackgroundJob;
use OCA\Library\Service\MetadataBatchService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

final class MetadataLookupJob extends TimedJob {
    public function __construct(ITimeFactory $time,private MetadataBatchService $batches,private LoggerInterface $logger,private \OCA\Library\Service\ProviderFileQueue $files,private \OCA\Library\Service\ProviderUsage $usage, JobSchedules $jobSchedules) {
        parent::__construct($time); $this->setInterval($jobSchedules->interval(self::class)); $this->setAllowParallelRuns(false);
    }
    public function run($argument): void { $this->runBatch(); }

    public function runBatch(): int {
        $total = 0;
        $failure = null;
        try { $total += (int)$this->files->advance(); }
        catch (\Throwable $error) { $failure = $error; }
        $deadline=microtime(true)+20;
        try { while (microtime(true)<$deadline && $this->batches->advance()) { $total++; sleep(1); /* Shared provider pacing also protects other workers. */ } }
        catch (\Throwable $error) { $failure ??= $error; }
        if ($failure !== null) throw $failure;
        return $total;
    }
}
