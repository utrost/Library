#!/usr/bin/env bash
# Verify shared browsing and settings in a private, disposable MariaDB instance.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."

fixture="$(mktemp -d -t library-shared-workspace-XXXXXXXX)"
export LIBRARY_LISTS_WORK_DIR="$fixture"
export LIBRARY_LISTS_PREFIX="${fixture##*/}"
export LIBRARY_LISTS_DATABASE=mysql
export NC_VERSION="${NC_VERSION:-34.0.6}"
container="$LIBRARY_LISTS_PREFIX-${NC_VERSION//./-}"
imaginary="$container-imaginary"
cleanup() {
    local result=$?
    docker stop "$imaginary" >/dev/null 2>&1 || true
    bash scripts/dev-lists-instance.sh stop || result=1
    rm -rf "$fixture"
    exit "$result"
}
trap cleanup EXIT
bash scripts/dev-lists-instance.sh start
source "$fixture/$NC_VERSION.env"

export PW_RECIPIENT_USER=library-recipient PW_RECIPIENT_PASSWORD=Disposable-recipient-2026
export PW_OTHER_USER=library-other PW_OTHER_PASSWORD=Disposable-other-2026
for name in recipient other; do
    docker exec -u www-data -e "OC_PASS=Disposable-$name-2026" "$container" php occ user:add --password-from-env "library-$name"
done
occ() { docker exec -u www-data "$container" php occ "$@"; }
seed() { docker exec -u www-data "$container" php /tmp/library-sharing-lifecycle-fixture.php "$@"; }

python3 scripts/generate-mixed-publications.py "$fixture/books" 4
# Make the EPUB depend on its embedded cover and the PDF on the bounded page-one renderer.
python3 - "$fixture/books" <<'PYFIXTURE'
from pathlib import Path
import sys
import zipfile

sys.path.insert(0, str(Path('lib/Metadata/reader/pypdf-7.2.0-py3-none-any.whl').resolve()))
from pypdf import PdfReader, PdfWriter

books = Path(sys.argv[1])
writer = PdfWriter(clone_from=PdfReader(books / 'mixed-pdf-0001.pdf'))
writer.add_attachment('fixture-padding.bin', bytes(34 * 1024 * 1024))
writer.write(books / 'large-cover.pdf')
with zipfile.ZipFile(books / 'mixed-cbz-0003.cbz') as comic:
    cover = comic.read('001.png')
with zipfile.ZipFile(books / 'mixed-epub-0002.epub') as source, zipfile.ZipFile(books / 'illustrated.epub', 'w') as illustrated:
    for info in source.infolist():
        content = source.read(info)
        if info.filename.endswith('.opf'):
            content = content.replace(b'</manifest>', b'<item id="cover-image" href="cover.png" media-type="image/png" properties="cover-image"/></manifest>')
            content = content.replace(b'</metadata>', b'<meta name="cover" content="cover-image"/></metadata>')
        illustrated.writestr(info, content)
    illustrated.writestr('OEBPS/cover.png', cover)
PYFIXTURE
docker exec "$container" sh -ec 'command -v python3 >/dev/null || { apt-get update -qq && apt-get install -y --no-install-recommends python3; }'
docker cp "$fixture/books/large-cover.pdf" "$container:/tmp/library-fixture.pdf"
docker cp "$fixture/books/illustrated.epub" "$container:/tmp/library-fixture.epub"
docker cp tests/php/sharing_lifecycle_fixture.php "$container:/tmp/library-sharing-lifecycle-fixture.php"
docker exec "$container" chmod 0644 /tmp/library-fixture.pdf /tmp/library-fixture.epub /tmp/library-sharing-lifecycle-fixture.php
docker run --rm -d --name "$imaginary" --network "$container-net" --network-alias imaginary \
    ghcr.io/nextcloud-releases/aio-imaginary@sha256:b8aac484efe1542ef1312f1eb00e313ac36117329c4dfb56d8734c63f92a1620 -return-size >/dev/null
occ config:system:set preview_imaginary_url --value=http://imaginary:9000
occ config:system:set enabledPreviewProviders 0 --value='OC\Preview\ImaginaryPDF'
occ config:system:set preview_max_filesize_image --type=integer --value=4

occ user:setting "$PW_RECIPIENT_USER" files_sharing default_accept no
for stage in invite-root accept-root seed search; do seed "$stage"; done
export PW_SHARE_WORKSPACE="$fixture/workspace.json"
seed workspace > "$PW_SHARE_WORKSPACE"
seed workspace-settings
node node_modules/playwright/cli.js test --project=desktop-chromium --project=mobile-chromium \
    tests/gui/sharing/recipient-catalogue.spec.ts tests/gui/settings/settings-workspace.spec.ts
seed workspace-mixed
PW_SHARE_WORKSPACE_MIXED=1 node node_modules/playwright/cli.js test --project=desktop-chromium \
    tests/gui/sharing/recipient-catalogue.spec.ts --grep 'owned and shared'

occ app:enable files_external
occ config:system:set files_external_allow_create_new_local --type=boolean --value=true
docker exec -u www-data "$container" mkdir /tmp/library-folder-actions-fixture
occ files_external:create FolderActionsFixture local null::null -c datadir=/tmp/library-folder-actions-fixture
docker cp tests/php/folder_scan_fixture.php "$container:/tmp/library-folder-scan-fixture.php"
docker exec "$container" chmod 0644 /tmp/library-folder-scan-fixture.php
node node_modules/playwright/cli.js test --project=desktop-chromium --project=mobile-chromium \
    tests/gui/catalogue/folder-actions.spec.ts

docker cp tests/integration/opf-inventory.php "$container:/tmp/library-opf-inventory.php"
docker exec "$container" chmod 0644 /tmp/library-opf-inventory.php
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/library-opf-inventory.php retire
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/library-opf-inventory.php compare

# These journeys create shelves and run their workers inside this disposable Nextcloud.
docker cp tests/integration/managed-shelf.php "$container:/tmp/managed.php"
docker cp tests/integration/filing-conventions.php "$container:/tmp/conventions.php"
docker exec "$container" chmod 0644 /tmp/managed.php /tmp/conventions.php
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php embedded-modes
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php verified-recovery
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php catchup-outcomes
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php migrate-opf
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php migrate-interrupted
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php migrate-baselines
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php migrate-provenance
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php migrate-conflict
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php migrate-missing
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php migrate-paired-baselines
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php pending-age
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php retain-recovery
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php format-local
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php fresh-shelf
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php working-only
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php directions
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php automatic-relink
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php stable-moves
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php missing-attention
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php mixed-saves
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php overlapping-scans
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/managed.php capacity-recovery
node node_modules/playwright/cli.js test tests/gui/shelves/managed-sync.spec.ts tests/gui/shelves/filing-conventions.spec.ts
bash scripts/smoke-managed-shelf-storage.sh --incident 4
bash scripts/smoke-managed-shelf-storage.sh --verified
