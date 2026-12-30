#!/usr/bin/env bash
# Run against the disposable instance created by dev-lists-instance.sh.
set -euo pipefail
: "${LIBRARY_LISTS_CONTAINER:?Source the disposable instance environment first}" "${PW_USER:?}"
container="$LIBRARY_LISTS_CONTAINER"
label=$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$container")
[[ "$label" == personal-lists ]] || { echo 'A disposable Library instance is required.' >&2; exit 1; }
suffix=$(openssl rand -hex 3)
mount="SyncMount-$suffix"
storage_dir="/tmp/library-managed-external-$suffix"
occ() { docker exec -u www-data "$container" php occ "$@"; }
occ app:enable files_external
occ config:system:set files_external_allow_create_new_local --type=boolean --value=true
docker exec -u www-data "$container" mkdir "$storage_dir"
occ files_external:create "$mount" local null::null --applicable-user="$PW_USER" -c "datadir=$storage_dir"
mount_id=$(occ files_external:list --output=json | python3 -c 'import json,sys; print(next(m["mount_id"] for m in json.load(sys.stdin) if m["mount_point"]==sys.argv[1]))' "/$mount")
docker cp tests/integration/managed-shelf.php "$container:/tmp/managed-storage-$suffix.php"
docker exec "$container" chmod 0644 "/tmp/managed-storage-$suffix.php"
fixture() {
    docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 -e LIBRARY_FIXTURE_USER="$PW_USER" "$container" php "/tmp/managed-storage-$suffix.php" "$@"
}
if [[ ${1:-} == --verified ]]; then
    fixture verified-external "$suffix"
elif [[ ${1:-} == --incident ]]; then
    count=${2:-4}
    fixture mount-incident setup "$suffix" "$count"
    occ files_external:option "$mount_id" readonly true
    fixture mount-incident blocked "$suffix" "$count"
    occ files_external:option "$mount_id" readonly false
    fixture mount-incident recovered "$suffix" "$count"
else
    occ files_external:option "$mount_id" readonly true
    fixture external "$suffix"
fi
