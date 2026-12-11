#!/usr/bin/env bash
# Run from a checkout of the candidate. Keep artifacts and evidence outside the checkout.
set -euo pipefail
candidate=$(realpath "${1:?Provide the candidate archive}")
baselines=$(realpath "${2:?Provide the directory of published baseline archives and checksums}")
out=$(realpath -m "${3:?Provide a new evidence directory}")
mkdir "$out"
repo=$(cd "$(dirname "$0")/../.." && pwd)
version=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["version"])' "$repo/package.json")
verify() {
    local expected actual
    read -r expected _ < "$1.sha256"
    actual=$(sha256sum "$1")
    [[ "$expected" =~ ^[0-9a-f]{64}$ && "${actual%% *}" == "$expected" ]] || { echo "Checksum mismatch: $1" >&2; exit 1; }
}
verify "$candidate"
for base in 0.3.0 0.5.0-rc.1 0.5.0-rc.2; do verify "$baselines/library-$base.tar.gz"; done
sha256sum "$candidate" "$baselines"/library-{0.3.0,0.5.0-rc.1,0.5.0-rc.2}.tar.gz > "$out/archives.sha256"
run_case() {
    local nc=$1 db=$2 base=$3 old=''
    local name="$nc-$db-$base"
    if [[ "$base" != fresh ]]; then old="$baselines/library-$base.tar.gz"; fi
    if LIBRARY_BASELINE_ARCHIVE="$old" LIBRARY_TEST_ARCHIVE="$candidate" LIBRARY_EXPECTED_VERSION="$version" \
      LIBRARY_UPGRADE_FIXTURE="$out/$name-fixture" REQUIRE_INTEGRITY=1 \
      bash "$repo/scripts/check-database-engine.sh" "$nc" "$db" > "$out/$name.log" 2>&1; then
        echo "PASS $name"
    else
        echo "FAIL $name ($out/$name.log)" >&2
        failed=1
    fi
}
failed=0
for nc in 33.0.9 34.0.4 35.0.0; do
    for db in sqlite mysql pgsql; do
        run_case "$nc" "$db" fresh
        run_case "$nc" "$db" 0.3.0
    done
done
run_case 34.0.4 mysql 0.5.0-rc.1
run_case 34.0.4 mysql 0.5.0-rc.2
exit "$failed"
