#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
container="${LIBRARY_LISTS_CONTAINER:?Source the disposable instance environment}"
[[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$container")" == personal-lists && "$PW_USER" == library-smoke ]]
docker cp tests/integration/comic-credits.php "$container:/tmp/credit-test.php"
docker cp tests/fixtures/comic-archives/Fixture4.cbr "$container:/tmp/credit-fixture.cbr"
docker cp tests/fixtures/comic-archives/Fixture5.cbr "$container:/tmp/credit-fixture5.cbr"
docker cp tests/integration/rar-archive-check.py "$container:/tmp/rar-archive-check.py"
docker exec "$container" chmod 0644 /tmp/rar-archive-check.py /tmp/credit-test.php /tmp/credit-fixture.cbr /tmp/credit-fixture5.cbr
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/credit-test.php
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$container" php /tmp/credit-test.php direct
docker exec -u www-data "$container" python3 /tmp/rar-archive-check.py
PW_COMIC_CREDIT_FIXTURE=1 npx playwright test tests/gui/integrations/comic-credit-sync.spec.ts --project=desktop-chromium --project=desktop-firefox
