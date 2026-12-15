#!/usr/bin/env bash
# Build a disposable Nextcloud, verify both grant types, then remove the fixture.
set -euo pipefail
cd "$(dirname "$0")/.."
work=$(mktemp -d -t library-reader-journey-XXXXXXXX)
export NC_VERSION="${NC_VERSION:-34.0.6}"
export LIBRARY_LISTS_PREFIX="reader-journey-$$"
export LIBRARY_LISTS_WORK_DIR="$work/site"
export LIBRARY_READER_FIXTURE_DIR="$work/books"
export LIBRARY_LISTS_DATABASE="${LIBRARY_LISTS_DATABASE:-mysql}"
rt="$LIBRARY_LISTS_PREFIX-${NC_VERSION//./-}"
cleanup() { bash scripts/dev-lists-instance.sh stop; rm -rf -- "$work"; }
trap cleanup EXIT
mkdir -p "$work/books"
python3 tests/gui/fixtures/reader-epubs.py "$work/books"
tar -czf "$work/home.tgz" -C "$work/books" Reader-2.epub Reader-3.epub
export LIBRARY_BOOK_FIXTURE_ARCHIVE="$work/home.tgz"
python3 tests/gui/fixtures/reader-epubs.py "$work/books" --image-openings
python3 tests/gui/fixtures/reader-unsupported.py "$work/books"
python3 tests/gui/fixtures/reader-complex-layout.py "$work/books"
python3 tests/gui/fixtures/reader-links.py "$work/books"
python3 tests/gui/fixtures/reader-options.py "$work/books"
chmod 0644 "$work/books/Audit.pdf"
chmod 0755 "$work/books"
chmod 0644 "$work/books/"*.{epub,cbz,pdf}
sha256sum "$work/books/"*.{epub,cbz,pdf} > "$work/sources"
bash scripts/dev-lists-instance.sh start
source "$LIBRARY_LISTS_WORK_DIR/$NC_VERSION.env"
[[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$rt")" == personal-lists ]]
[[ "$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/mnt/library-reader-fixtures"}}{{.RW}}{{end}}{{end}}' "$rt")" == false ]]
occ() { docker exec -u www-data "$rt" php occ "$@"; }
occ app:list --output=json | python3 -c 'import json,sys; assert not {"epubviewer","files_reader","ebookreader"}.intersection(json.load(sys.stdin)["enabled"])'
occ app:enable files_external
mount_id=$(occ files_external:create /ReadOnlyReader local null::null -c datadir=/mnt/library-reader-fixtures | awk '$NF ~ /^[0-9]+$/ {print $NF}')
[[ "$mount_id" =~ ^[0-9]+$ ]]
occ files_external:applicable "$mount_id" --add-user=library-smoke
occ files_external:option "$mount_id" readonly true
occ files:scan --path=library-smoke/files/ReadOnlyReader
docker cp tests/php/reader_access_fixture.php "$rt:/tmp/reader-access.php"
docker exec "$rt" chmod 0644 /tmp/reader-access.php
fixture() { docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$rt" php /tmp/reader-access.php "$1"; }
PW_READER_ACCESS=$(fixture seed)
export PW_READER_ACCESS
field() { python3 -c 'import json,os,sys;print(json.loads(os.environ["PW_READER_ACCESS"])[sys.argv[1]])' "$1"; }
PW_READER_EPUB2_ID=$(field Reader-2)
PW_READER_EPUB3_ID=$(field Reader-3)
PW_READER_CONTROLS_PDF=$(field Audit)
PW_READER_OPTIONS=$(python3 -c 'import json,os; print(json.dumps(json.loads(os.environ["PW_READER_ACCESS"])["options"]))')
export PW_READER_EPUB2_ID PW_READER_EPUB3_ID PW_READER_CONTROLS_PDF PW_READER_OPTIONS
export PW_READER_OTHER_USER=reader-visitor PW_READER_OTHER_PASSWORD=Disposable-reader-fixture
# Persist successful screenshots in Playwright's output directory across the two runs.
run=(npm run test:gui -- --project=desktop-chromium --workers=1)
"${run[@]}" --output="${LIBRARY_READER_RESULT_DIR:-test-results}" tests/gui/integrations/{builtin-reader,reader-access,reader-appearance,reading-handoff,reader-controls,reader-options}.spec.ts
npm run test:gui -- --project=mobile-chromium --workers=1 --output="$work/mobile" tests/gui/integrations/reader-access.spec.ts -g "fixed raster pages"
fixture revoke >/dev/null
PW_READER_REVOKED=1 "${run[@]}" --output="$work/revoked" tests/gui/integrations/reader-access.spec.ts -g 'after revocation'
[[ "$(field jobs)" == "$(fixture inspect | python3 -c 'import json,sys;print(json.load(sys.stdin)["jobs"])')" ]]
sha256sum --check "$work/sources"
