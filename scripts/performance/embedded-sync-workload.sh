#!/usr/bin/env bash
# Run from a checkout against a dedicated dev-lists-instance.sh Nextcloud instance.
set -euo pipefail
container=${LIBRARY_LISTS_CONTAINER:?Source the disposable instance environment}
[[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$container")" == personal-lists ]]
count=${1:-50000}
[[ "$count" =~ ^[0-9]+$ && "$count" -ge 4 && "$count" -le 50000 ]]
repo=$(cd "$(dirname "$0")/../.." && pwd)
uid="library-perf-$(openssl rand -hex 6)"
dir="/tmp/$uid"
docker exec -u www-data "$container" mkdir -m 0700 "$dir"
docker cp "$repo/scripts/performance/embedded-sync-workload.php" "$container:$dir/workload.php"
docker cp "$repo/tests/fixtures/comic-archives/Fixture4.cbr" "$container:$dir/book.cbr"
docker exec "$container" chmod 0644 "$dir/workload.php" "$dir/book.cbr"
workload() {
    docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 -e LIBRARY_BENCHMARK_USER="$uid" "$container" \
        php -d memory_limit=1024M "$dir/workload.php" "$1" "$count" "${@:2}"
}
advance() {
    local state
    while true; do
        state=$(workload advance "$1")
        echo "$state"
        [[ "$(jq -r '.phase' <<<"$state")" == "$2" ]] && return
        [[ "$(jq -r '.phase' <<<"$state")" == "$3" ]] || return 1
    done
}
echo "account=$uid container=$container books=$count"
workload create "$dir/book.cbr"
docker exec -u www-data "$container" php occ files:scan --path="$uid/files/Books"
workload index
workload edits
for terminal in applied unchanged; do
    frozen=$(workload compare)
    echo "$frozen"
    run=$(jq -er '.run' <<<"$frozen")
    if [[ "$terminal" == applied ]]; then
        workload interactive "$run"
        advance "$run" review previewing
        workload results "$run"
        workload approve "$run"
        advance "$run" complete applying
    else
        advance "$run" complete previewing
    fi
    workload results "$run" "$terminal"
done
