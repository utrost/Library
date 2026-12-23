#!/usr/bin/env bash
# Verify subject discovery and reviewed bulk assignment in a labeled private Nextcloud.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
work=$(mktemp -d -t library-subject-smoke-XXXXXXXX)
export LIBRARY_LISTS_WORK_DIR="$work/site"
export LIBRARY_LISTS_PREFIX="library-subjects-$$"
export LIBRARY_LISTS_DATABASE=mysql
export NC_VERSION="${NC_VERSION:-34.0.6}"
cleanup() { bash scripts/dev-lists-instance.sh stop; rm -rf "$work"; }
trap cleanup EXIT
bash scripts/dev-lists-instance.sh start
source "$LIBRARY_LISTS_WORK_DIR/$NC_VERSION.env"
[[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$LIBRARY_LISTS_CONTAINER")" == personal-lists ]]
python3 scripts/generate-mixed-publications.py "$work/books" 4
docker cp "$work/books/mixed-pdf-0001.pdf" "$LIBRARY_LISTS_CONTAINER:/tmp/library-subject-fixture.pdf"
docker cp tests/integration/subject-discovery.php "$LIBRARY_LISTS_CONTAINER:/tmp/library-subject-discovery.php"
docker exec "$LIBRARY_LISTS_CONTAINER" chmod 0644 /tmp/library-subject-fixture.pdf /tmp/library-subject-discovery.php
fixture() { docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_LISTS_CONTAINER" php /tmp/library-subject-discovery.php "$@"; }
docker cp tests/integration/catalogue-filter-rules.php "$LIBRARY_LISTS_CONTAINER:/tmp/library-filter-rules.php"
docker exec "$LIBRARY_LISTS_CONTAINER" chmod 0644 /tmp/library-filter-rules.php
fixture tree-ui | docker exec -i -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_LISTS_CONTAINER" php /tmp/library-filter-rules.php
export PW_SUBJECT_FIXTURE="$work/fixture.json"
fixture seed > "$PW_SUBJECT_FIXTURE"
fixture verify
fixture pagination
fixture suggestions
cp tests/fixtures/comic-archives/Fixture4.cbr "$work/books/"
docker cp "$work/books" "$LIBRARY_LISTS_CONTAINER:/tmp/library-subject-books"
docker exec "$LIBRARY_LISTS_CONTAINER" chmod -R a+rX /tmp/library-subject-books
for fixture_name in subject-hierarchy subject-hierarchy-sharing inherited-subjects; do
  docker cp "tests/integration/$fixture_name.php" "$LIBRARY_LISTS_CONTAINER:/tmp/library-$fixture_name.php"
  docker exec "$LIBRARY_LISTS_CONTAINER" chmod 0644 "/tmp/library-$fixture_name.php"
  docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_LISTS_CONTAINER" php "/tmp/library-$fixture_name.php"
done

# The publisher workflow reuses reviewed subject jobs and the same disposable catalogue.
docker cp tests/integration/publisher-merge.php "$LIBRARY_LISTS_CONTAINER:/tmp/library-publisher-merge.php"
docker exec "$LIBRARY_LISTS_CONTAINER" chmod 0644 /tmp/library-publisher-merge.php
export PW_PUBLISHER_FIXTURE="$work/publishers.json"
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_LISTS_CONTAINER" php /tmp/library-publisher-merge.php seed > "$PW_PUBLISHER_FIXTURE"
npx playwright test tests/gui/catalogue/subject-discovery.spec.ts tests/gui/catalogue/publisher-merge.spec.ts --project=desktop-chromium --workers=1
