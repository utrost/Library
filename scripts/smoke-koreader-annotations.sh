#!/usr/bin/env bash
# Run with the official KOReader Linux tarball extracted and a private Nextcloud fixture.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
container="${LIBRARY_LISTS_CONTAINER:?Source the disposable instance environment first}"
label="$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$container")"
[[ "$label" == personal-lists && "${PW_USER:?}" == library-smoke ]] || { echo 'Disposable Library fixture required' >&2; exit 2; }
export PW_KOREADER_RUNTIME="${PW_KOREADER_RUNTIME:?Supply the extracted lib/koreader directory}"
test -x "$PW_KOREADER_RUNTIME/luajit"
work="$(mktemp -d -t library-koreader-annotations-XXXXXXXX)"
trap 'rm -rf "$work"' EXIT
python3 - "$work/annotations.epub" <<'PYFIX'
from sys import argv
from zipfile import ZipFile, ZIP_STORED

sections = {
    'first': ['A shared phrase appears in both chapters.', 'Choose the exact destination.'],
    'second': ['A shared phrase appears in both chapters.', 'A 🐚 repeated phrase waits here.',
               'A 🐚 repeated phrase waits here.', 'A note survives the connection.'],
}
with ZipFile(argv[1], 'w') as book:
    book.writestr('mimetype', 'application/epub+zip', ZIP_STORED)
    book.writestr('META-INF/container.xml', '<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>')
    manifest = ''.join(f'<item id="{name}" href="{name}.xhtml" media-type="application/xhtml+xml"/>' for name in sections)
    spine = ''.join(f'<itemref idref="{name}"/>' for name in sections)
    book.writestr('package.opf', '<package version="2.0" xmlns="http://www.idpf.org/2007/opf" unique-identifier="book"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>KOReader annotation fixture</dc:title><dc:language>en</dc:language><dc:identifier id="book">fixture</dc:identifier></metadata>'
                  f'<manifest>{manifest}</manifest><spine>{spine}</spine></package>')
    for name, paragraphs in sections.items():
        paragraphs_html = ''.join(f'<p>{text}</p>' for text in paragraphs)
        book.writestr(f'{name}.xhtml', f'<html xmlns="http://www.w3.org/1999/xhtml"><head><title>{name}</title></head><body>{paragraphs_html}</body></html>')
PYFIX
docker cp "$work/annotations.epub" "$container:/tmp/library-koreader-fixture.epub"
docker cp tests/integration/koreader-annotations.php "$container:/tmp/library-koreader-annotations.php"
docker exec "$container" chmod 0644 /tmp/library-koreader-fixture.epub /tmp/library-koreader-annotations.php
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/library-koreader-annotations.php > "$work/fixture.json"
export PW_KOREADER_WORK="$work"
npx playwright test tests/gui/integrations/koreader-annotations.spec.ts --project=desktop-chromium
