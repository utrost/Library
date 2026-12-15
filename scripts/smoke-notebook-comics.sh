#!/usr/bin/env bash
# Run against an instance prepared by scripts/dev-lists-instance.sh.
set -euo pipefail
cd "$(dirname "$0")/.."
container="${LIBRARY_LISTS_CONTAINER:?Source the disposable instance environment first}"
label="$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$container")"
[[ "$label" == personal-lists && "${PW_USER:?}" == library-smoke ]] || { echo 'Disposable Library fixture required' >&2; exit 2; }
for fixture in cbz-file-sync annotation-notebook; do
    target="/tmp/$fixture.php"
    docker cp "tests/integration/$fixture.php" "$container:$target"
    docker exec "$container" chmod 0644 "$target"
    result="$(docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php "$target")"
    printf '%s\n' "$result"
    if [[ "$fixture" == annotation-notebook ]]; then export PW_NOTEBOOK_TITLE="$result"; fi
done
npx playwright test tests/gui/integrations/annotation-notebook.spec.ts --project=desktop-chromium --project=desktop-firefox
