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
# The disposable fixture only uses local services. Skip Nextcloud's network update checks.
occ config:system:set has_internet_connection --type=boolean --value=false >/dev/null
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

fixture() { docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/filing.php "$@"; }
worker_class='OCA\Library\BackgroundJob\QueuedWorkerJob'
worker() { occ background-job:worker --interval 1 --stop_after 8s "$worker_class"; }
check_worker() {
  fixture worker-check "$1" | python3 -c '
import json, sys
result = json.load(sys.stdin)
assert result["state"] == "finished", result
timing = result["timing"]
pickup = timing["startedAt"] - timing["queuedAt"]
transfer = timing["finishedAt"] - timing["startedAt"]
assert 0 <= pickup and 0 <= transfer, result
if sys.argv[1] != "cron-fallback": assert pickup <= 6000, result
print(f"filing_worker={sys.argv[1]} pickup_ms={pickup} transfer_ms={transfer}")' "$2"
}
# Register the job class before starting multiple workers. Nextcloud's first
# registration inserts a unique row, which can race on a fresh instance.
occ background-job:worker --once "$worker_class" >"$LIBRARY_LISTS_WORK_DIR/worker-register.log" 2>&1
job=$(fixture worker-prepare)
worker >"$LIBRARY_LISTS_WORK_DIR/worker-first.log" 2>&1 & first=$!
worker >"$LIBRARY_LISTS_WORK_DIR/worker-concurrent.log" 2>&1 & concurrent=$!
fixture worker-confirm "$job" >/dev/null
wait "$first"
wait "$concurrent"
check_worker "$job" concurrent

job=$(fixture worker-prepare)
fixture worker-confirm "$job" >/dev/null
worker >"$LIBRARY_LISTS_WORK_DIR/worker-restarted.log" 2>&1
check_worker "$job" restart

job=$(fixture worker-prepare)
fixture worker-confirm "$job" >/dev/null
# Regular cron can finish a pass before visiting every eligible job. Verify
# that subsequent periodic passes still claim the same durable filing job.
for attempt in 1 2 3; do
  docker exec -u www-data "$container" php -f /var/www/html/cron.php -- --verbose >>"$LIBRARY_LISTS_WORK_DIR/worker-cron.log" 2>&1
  if fixture worker-check "$job" | python3 -c 'import json,sys; sys.exit(json.load(sys.stdin)["state"] != "finished")'; then break; fi
  sleep 2
done
check_worker "$job" cron-fallback
