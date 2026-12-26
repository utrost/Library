<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use OCA\Library\BackgroundJob\QueuedWorkerJob;
use OCA\Library\Service\JobSchedules;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, IRepairStep};

final class RetireOcr implements IRepairStep {
    public function __construct(private IJobList $jobs, private IDBConnection $db) {}

    public function getName(): string { return 'Retire Library OCR workers and retain existing file backups'; }

    public function run(IOutput $output): void {
        foreach (['OcrJob', 'ServerOcrJob'] as $name) {
            $this->jobs->remove(JobSchedules::JOB_NAMESPACE . $name);
            foreach ([false, true] as $delayed) {
                $this->jobs->remove(QueuedWorkerJob::class, ['worker' => $name, 'delayed' => $delayed]);
            }
        }
        $this->db->executeStatement("UPDATE *PREFIX*library_ocr_tasks SET status='cancelled'
            WHERE status IN ('pending','sent','ready','review','attention','keeping','ocr_queued','recognizing')");
        $this->db->executeStatement("UPDATE *PREFIX*library_ocr_tasks SET status='recovery_required'
            WHERE status IN ('replacing','applying')");
    }
}
