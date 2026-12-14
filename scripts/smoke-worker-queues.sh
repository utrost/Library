#!/usr/bin/env bash
# Test an optional packaged upgrade and reconcile disposable Local files.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
work=$(mktemp -d -t library-workers-XXXXXXXX)
export LIBRARY_LISTS_WORK_DIR="$work"
export LIBRARY_LISTS_PREFIX="${work##*/}"
export LIBRARY_LISTS_DATABASE=mysql
export NC_VERSION="${NC_VERSION:-34.0.6}"
trap 'bash scripts/dev-lists-instance.sh stop; rm -rf "$work"' EXIT
bash scripts/dev-lists-instance.sh start
source "$work/$NC_VERSION.env"
occ() { docker exec -u www-data "$LIBRARY_LISTS_CONTAINER" php occ "$@"; }
copy() {
    docker cp "$1" "$LIBRARY_LISTS_CONTAINER:/tmp/$2"
    docker exec "$LIBRARY_LISTS_CONTAINER" chmod 0644 "/tmp/$2"
}
fixture() {
    docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_LISTS_CONTAINER" php "/tmp/$1"
}
python3 scripts/generate-mixed-publications.py "$work/books" 4
occ app:enable files_external
occ config:system:set files_external_allow_create_new_local --type=boolean --value=true
docker exec -u www-data "$LIBRARY_LISTS_CONTAINER" mkdir /tmp/library-direct-disk
occ files_external:create DiskReconciliation local null::null -c datadir=/tmp/library-direct-disk
copy "$work/books/mixed-pdf-0001.pdf" library-direct-fixture.pdf
copy tests/php/direct_disk_scan_integration.php direct-disk.php
copy tests/php/worker_queue_integration.php worker-queues.php
fixture direct-disk.php
fixture worker-queues.php
