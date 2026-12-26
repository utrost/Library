from pathlib import Path
import re
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[1]


def test_admin_inventory_exposes_recurring_checks_and_each_queued_workflow():
    manifest = ElementTree.parse(ROOT / 'appinfo/info.xml')
    registered = {entry.text.split('\\')[-1] for entry in manifest.findall('.//background-jobs/job')}
    assert registered == {'ScheduledScanJob', 'ScanRecoveryJob', 'WorkerSweepJob', 'MaintenanceJob', 'ManagedShelfJob'}
    queue = (ROOT / 'lib/Service/WorkerQueue.php').read_text()
    queued = set(re.findall(r"'(\w+Job)'", queue.split('public const NAMES = [', 1)[1].split('];', 1)[0]))
    queued.update(re.findall(r"'(\w+Job)'", queue.split('private const INDEX_WORKERS = [', 1)[1].split('];', 1)[0]))
    assert 'GenreDiscoveryJob' not in queued
    assert len(queued) == 10 and 'OcrJob' not in queued and not queued & registered
    for worker in registered | queued:
        assert (ROOT / 'lib/BackgroundJob' / (worker + '.php')).is_file()
    template = (ROOT / 'templates/job-schedules.php').read_text()
    titles = template.split('$titles = [', 1)[1].split('];', 1)[0]
    assert set(re.findall(r"'(\w+)' =>", titles)) == registered | queued | {
        'singleWrite', 'ScanJob', 'DuplicateJob', 'DuplicateIndexJob', 'InferenceAnalysisJob',
    }
    schedules = (ROOT / 'lib/Service/JobSchedules.php').read_text()
    defaults = schedules.split('const DEFAULTS = [', 1)[1].split('];', 1)[0]
    assert set(re.findall(r"'(\w+)' =>", defaults)) == registered - {'ScanRecoveryJob', 'ManagedShelfJob'}
    assert 'ReplacePollingWorkers' in [item.text.rsplit('\\', 1)[-1] for item in manifest.findall('.//post-migration/step')]
