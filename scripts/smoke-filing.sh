#!/usr/bin/env bash
# Install this checkout in a fresh loopback-only instance and exercise real file moves.
set -euo pipefail
cd "$(dirname "$0")/.."
export NC_VERSION="${NC_VERSION:-34.0.4}"
export LIBRARY_LISTS_WORK_DIR
LIBRARY_LISTS_WORK_DIR=$(mktemp -d -t library-filing-XXXXXXXX)
export LIBRARY_LISTS_PREFIX="library-filing-${LIBRARY_LISTS_WORK_DIR##*-}"
LIBRARY_LISTS_PREFIX=${LIBRARY_LISTS_PREFIX,,}
container="$LIBRARY_LISTS_PREFIX-${NC_VERSION//./-}"
if docker inspect "$container" >/dev/null 2>&1; then exit 2; fi
trap 'bash scripts/dev-lists-instance.sh stop; echo "Filing test output in $LIBRARY_LISTS_WORK_DIR"' EXIT
bash scripts/dev-lists-instance.sh start >"$LIBRARY_LISTS_WORK_DIR/start.log" 2>&1
source "$LIBRARY_LISTS_WORK_DIR/$NC_VERSION.env"
occ() { docker exec -u www-data "$container" php occ "$@"; }
occ app:enable files_external
occ config:system:set files_external_allow_create_new_local --type=boolean --value=true
python3 scripts/generate-mixed-publications.py "$LIBRARY_LISTS_WORK_DIR/books" 4 >/dev/null
docker cp "$LIBRARY_LISTS_WORK_DIR/books/mixed-pdf-0001.pdf" "$container:/tmp/library-fixture.pdf"
docker cp tests/php/filing_integration.php "$container:/tmp/filing.php"
docker exec "$container" chmod 0644 /tmp/filing.php /tmp/library-fixture.pdf
docker exec -u www-data "$container" mkdir /tmp/filing-writable /tmp/filing-readonly
docker exec -u www-data "$container" cp /tmp/library-fixture.pdf /tmp/filing-readonly/ReadOnly.pdf
occ files_external:create FilingExternal local null::null -c datadir=/tmp/filing-writable
occ files_external:create FilingReadOnly local null::null -c datadir=/tmp/filing-readonly
mount_id=$(occ files_external:list --output=json | python3 -c 'import json,sys; print(next(m["mount_id"] for m in json.load(sys.stdin) if m["mount_point"]=="/FilingReadOnly"))')
occ files_external:option "$mount_id" readonly true
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/filing.php | tee "$LIBRARY_LISTS_WORK_DIR/transfers.log"
PLAYWRIGHT_HTML_OUTPUT_DIR="$LIBRARY_LISTS_WORK_DIR/report" npx playwright test tests/gui/details/filing.spec.ts \
  --project=desktop-chromium --project=mobile-chromium --output="$LIBRARY_LISTS_WORK_DIR/results"
