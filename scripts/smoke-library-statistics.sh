#!/usr/bin/env bash
# Verify Statistics against a disposable Nextcloud and leave production data untouched.
set -euo pipefail
cd "$(dirname "$0")/.."
work=$(mktemp -d -t library-statistics-XXXXXXXX)
export NC_VERSION="${NC_VERSION:-34.0.6}"
export LIBRARY_LISTS_PREFIX="library-statistics-smoke-$$"
export LIBRARY_LISTS_WORK_DIR="$work"
cleanup() {
  bash scripts/dev-lists-instance.sh stop
  rm -rf -- "$work"
}
trap cleanup EXIT
bash scripts/dev-lists-instance.sh start
source "$work/$NC_VERSION.env"
docker cp tests/php/statistics_fixture.php "$LIBRARY_LISTS_CONTAINER:/tmp/statistics_fixture.php"
docker exec "$LIBRARY_LISTS_CONTAINER" chmod 0644 /tmp/statistics_fixture.php
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_LISTS_CONTAINER" php /tmp/statistics_fixture.php | tee "$work/fixture.log"
grep -Fxq 'Library statistics fixtures passed.' "$work/fixture.log"
PW_LIBRARY_STATISTICS=1 npm run test:gui -- tests/gui/integrations/library-statistics.spec.ts --project="${LIBRARY_STATISTICS_BROWSER:-desktop-chromium}" --output="${LIBRARY_STATISTICS_RESULTS:-test-results}"
