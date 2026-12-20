#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
rt=${LIBRARY_LISTS_CONTAINER:?Set the disposable Nextcloud container}
[[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$rt")" == personal-lists ]]
work=$(mktemp -d -t library-reading-identity-XXXXXXXX)
remote=/tmp/${work##*/}
cleanup() { docker exec "$rt" rm -rf -- "$remote"; rm -rf -- "$work"; }
trap cleanup EXIT
python3 tests/gui/fixtures/reader-epubs.py "$work/editions"
python3 scripts/generate-mixed-publications.py "$work/mixed" 4 >/dev/null
mkdir -p "$work/input"
cp "$work/editions/Reader-2.epub" "$work/input/Reader-2.epub"
cp "$work/mixed/mixed-pdf-0001.pdf" "$work/input/fixture.pdf"
cp tests/php/reading_identity_integration.php "$work/input/check.php"
cp tests/php/catalogue_relationships_integration.php "$work/input/relationships.php"
docker cp "$work/input" "$rt:$remote"
docker exec "$rt" chmod -R a+rX "$remote"
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 -e LIBRARY_READER_FIXTURE_DIR="$remote" "$rt" php "$remote/check.php"
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 -e LIBRARY_READER_FIXTURE_DIR="$remote" "$rt" php "$remote/relationships.php"
