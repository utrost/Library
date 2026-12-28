import io
import runpy
import tarfile
from pathlib import Path

check = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/check-app-ocr.py'))['violations']


def test_packaged_ocr_entry_points_are_rejected_but_backup_history_is_allowed(tmp_path):
    files = {
        'appinfo/routes.php': "['name'=>'ocr#start','url'=>'/api/ocr/run']",
        'appinfo/info.xml': '<info><background-jobs><job>Library\\OcrJob</job></background-jobs></info>',
        'js/ui.mjs': 'const component = "OcrWorkbench"',
        'bin/tesseract': '',
        'lib/Metadata/reader/example.py': 'from paddleocr import PaddleOCR',
        'cli/pdf-ocr/pyproject.toml': '',
        'lib/BackgroundJob/ServerOcrJob.php': '',
        'lib/Service/WorkerQueue.php': "'OcrJob'",
        'lib/Migration/RetireOcr.php': "'OcrJob'",
        'lib/Service/WriteBackService.php': "isset($review['ocr'])",
    }
    archive = tmp_path / 'app.tar.gz'
    with tarfile.open(archive, 'w:gz') as package:
        for path, body in files.items():
            content = body.encode()
            entry = tarfile.TarInfo('library/' + path)
            entry.size = len(content)
            package.addfile(entry, io.BytesIO(content))
    assert set(check(archive)) == set(files) - {'lib/Migration/RetireOcr.php', 'lib/Service/WriteBackService.php'}
