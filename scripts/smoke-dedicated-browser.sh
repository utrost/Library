#!/usr/bin/env bash
# Each suite owns a fresh instance. Its synthetic users and source files can be changed freely.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
suite="${1:-}"
case "$suite" in incoming|curation|scale) ;; *) echo 'Usage: smoke-dedicated-browser.sh incoming|curation|scale' >&2; exit 2 ;; esac

work="$(mktemp -d -t library-gui-XXXXXXXX)"
export LIBRARY_LISTS_WORK_DIR="$work"
export LIBRARY_LISTS_PREFIX="${work##*/}-$suite"
export NC_VERSION="${NC_VERSION:-34.0.4}"
export LIBRARY_LISTS_IMAGE="${LIBRARY_LISTS_IMAGE:-nextcloud@sha256:9558b1cea2f5fb992a78ea6ed93890922ec623e0a853741303e6369e54d3b902}"
cleanup() {
    local result=$?
    bash scripts/dev-lists-instance.sh stop || result=1
    rm -rf "$work"
    exit "$result"
}
trap cleanup EXIT
bash scripts/dev-lists-instance.sh start
source "$work/$NC_VERSION.env"

install_fixture() {
    docker cp "$1" "$LIBRARY_LISTS_CONTAINER:/tmp/$2"
    docker exec "$LIBRARY_LISTS_CONTAINER" chmod 0644 "/tmp/$2"
}
fixture_php() {
    docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_LISTS_CONTAINER" php "$@"
}
browser_tests() {
    local group="$1"
    shift
    PLAYWRIGHT_HTML_OUTPUT_DIR="playwright-report/$group" PLAYWRIGHT_HTML_OPEN=never \
        npx playwright test --reporter=line,html --output="test-results/$group" "$@"
}

if [[ "$suite" == incoming || "$suite" == scale ]]; then
    python3 scripts/generate-mixed-publications.py "$work/books" 4
fi

if [[ "$suite" == incoming ]]; then
    bash scripts/smoke-comic-vine.sh
    install_fixture "$work/books/mixed-pdf-0001.pdf" library-fixture.pdf
    install_fixture tests/php/incoming_workflow_fixture.php incoming-fixture.php
    fixture_php /tmp/incoming-fixture.php seed > "$work/incoming.json"
    browser_tests incoming tests/gui/details/incoming-workflow.spec.ts
elif [[ "$suite" == curation ]]; then
    browser_tests author-replacement tests/gui/details/replace-author.spec.ts
    install_fixture tests/php/curation_http_fixture.php curation-http.php
    fixture_php /tmp/curation-http.php
    fixture_php /tmp/curation-http.php text
    fixture_php /tmp/curation-http.php complex
    fixture_php /tmp/curation-http.php backups
    export PW_CURATION_HTTP_FIXTURE="$work/curation.json"
    docker exec -u www-data "$LIBRARY_LISTS_CONTAINER" cat /tmp/library-curation-http.json > "$PW_CURATION_HTTP_FIXTURE"
    PW_USER="$(node -p 'require(process.env.PW_CURATION_HTTP_FIXTURE).owner')"
    PW_PASSWORD="$(node -p 'require(process.env.PW_CURATION_HTTP_FIXTURE).password')"
    export PW_USER PW_PASSWORD
    browser_tests curation tests/gui/details/curation-notes-text.spec.ts tests/gui/details/writeback-complex.spec.ts tests/gui/details/curation-access.spec.ts
    fixture_php /tmp/curation-http.php german
    docker exec -u www-data "$LIBRARY_LISTS_CONTAINER" cat /tmp/library-curation-http.json > "$PW_CURATION_HTTP_FIXTURE"
    browser_tests german tests/gui/details/curation-german.spec.ts
else
    install_fixture tests/php/curation_scale.php curation-scale.php
    fixture_php -d memory_limit=768M /tmp/curation-scale.php
    PW_USER=library-scale PW_PASSWORD=Disposable-scale-2026 PW_SCALE_FIXTURE=1 \
        browser_tests catalogue-scale tests/gui/details/curation-scale.spec.ts

    install_fixture "$work/books/mixed-epub-0002.epub" library-fixture.epub
    LIBRARY_BOUNDARY_FORMAT=epub LIBRARY_BOUNDARY_EVIDENCE="$work/boundary" LIBRARY_KEEP_BOUNDARY_FIXTURE=1 \
        bash scripts/smoke-curation-boundary.sh
    PW_CURATION_BOUNDARY_FIXTURE="$work/boundary/fixture.json" \
        browser_tests organisation-boundary tests/gui/details/curation-boundary.spec.ts
fi
