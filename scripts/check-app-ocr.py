"""Reject recognition entry points and standalone tooling in a packaged Library app."""
import re
import sys
import tarfile
from pathlib import PurePosixPath
from xml.etree import ElementTree

# The upgrade repair removes the old Nextcloud jobs on installations that skipped releases.
REPAIR = 'lib/Migration/RetireOcr.php'
ENGINE = re.compile(r'paddleocr|paddle_backend|tesseract|finereader|ocrmypdf|pdf[-_]ocr', re.I)
ENTRY = re.compile(r'Ocr(?:Workbench|Controller|Job)|ServerOcr|/ocr(?:/|["\x27])|ocr#', re.I)


def violations(archive):
    with tarfile.open(archive, 'r:*') as package:
        for member in package:
            path = PurePosixPath(member.name)
            relative = '/'.join(path.parts[1:])
            if not relative:
                continue
            if relative.startswith('cli/') or (relative != REPAIR and (
                ENGINE.search(relative) or re.search(r'(?:^|[/_-])ocr|Ocr[A-Z]|ServerOcr', relative)
            )):
                yield relative
                continue
            if not member.isfile():
                continue
            if relative == 'appinfo/info.xml':
                info = ElementTree.fromstring(package.extractfile(member).read())
                registrations = [e.text or '' for e in info.findall('.//background-jobs/job') + info.findall('.//commands/command')]
                if any(re.search('ocr|tesseract|finereader', value, re.I) for value in registrations):
                    yield relative
            elif relative in {'appinfo/routes.php', 'lib/Service/WorkerQueue.php'} or relative.startswith(('js/', 'templates/', 'bin/', 'lib/BackgroundJob/', 'lib/Metadata/reader/')):
                if path.suffix in {'.php', '.js', '.mjs', '.sh', '.py'}:
                    text = package.extractfile(member).read().decode()
                    if ENGINE.search(text) or ENTRY.search(text):
                        yield relative


if __name__ == '__main__':
    found = list(violations(sys.argv[1]))
    if found:
        sys.exit('OCR functionality in Library app archive: ' + ', '.join(found))
