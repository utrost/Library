from pathlib import Path
import re
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[1]


def test_settings_covers_every_library_worker_and_recurring_interval():
    workers = {file.stem for file in (ROOT / 'lib/BackgroundJob').glob('*Job.php')}
    manifest = ElementTree.parse(ROOT / 'appinfo/info.xml')
    registered = {entry.text.split('\\')[-1] for entry in manifest.findall('.//background-jobs/job')}
    template = (ROOT / 'templates/job-schedules.php').read_text()
    titles = template.split('$titles = [', 1)[1].split('];', 1)[0]
    assert set(re.findall(r"'(\w+)' =>", titles)) == workers | {'singleWrite'}
    schedules = (ROOT / 'lib/Service/JobSchedules.php').read_text()
    defaults = schedules.split('const DEFAULTS = [', 1)[1].split('];', 1)[0]
    assert set(re.findall(r"'(\w+)' =>", defaults)) == registered
    for worker in workers:
        source = (ROOT / 'lib/BackgroundJob' / (worker + '.php')).read_text()
        assert ('->interval(self::class)' in source) == (worker in registered)
