<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCA\Library\BackgroundJob\GenreDiscoveryJob;
use OCA\Library\BackgroundJob\QueuedWorkerJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000600Date20261216210000 extends SimpleMigrationStep {
    public function __construct(private IJobList $jobs) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('library_subject_topics')) return null;
        $topics = $schema->createTable('library_subject_topics');
        $topics->addColumn('user_id', 'string', ['length' => 64, 'notnull' => true]);
        $topics->addColumn('links_json', 'text', ['notnull' => true]);
        $topics->setPrimaryKey(['user_id']);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->jobs->remove(GenreDiscoveryJob::class);
        foreach ([false, true] as $delayed) {
            $this->jobs->remove(QueuedWorkerJob::class, ['worker' => 'GenreDiscoveryJob', 'delayed' => $delayed]);
        }
    }
}
