#!/usr/bin/env bash
# Transfer original fixture bytes and an exported archive between two disposable Nextcloud databases.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${LIBRARY_TRANSFER_SOURCE:?Supply the source disposable container}"
: "${LIBRARY_TRANSFER_TARGET:?Supply a separate destination disposable container}"
[[ "$LIBRARY_TRANSFER_SOURCE" != "$LIBRARY_TRANSFER_TARGET" ]]
work="$(mktemp -d -t library-reading-archive-XXXXXXXX)"
trap 'rm -rf -- "$work"' EXIT
python3 tests/gui/fixtures/reader-epubs.py "$work"
for container in "$LIBRARY_TRANSFER_SOURCE" "$LIBRARY_TRANSFER_TARGET"; do
  [[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$container")" == personal-lists ]] || exit 2
  docker cp tests/php/reading_archive_transfer.php "$container:/tmp/reading-archive-test.php"
  docker cp "$work/Reader-2.epub" "$container:/tmp/reading-archive-fixture.epub"
  docker exec "$container" chmod 0644 /tmp/reading-archive-test.php /tmp/reading-archive-fixture.epub
done
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_TRANSFER_SOURCE" php /tmp/reading-archive-test.php export
docker cp "$LIBRARY_TRANSFER_SOURCE:/tmp/reading-archive-transfer.jsonl" "$work/export.jsonl"
docker cp "$work/export.jsonl" "$LIBRARY_TRANSFER_TARGET:/tmp/reading-archive-transfer.jsonl"
docker exec "$LIBRARY_TRANSFER_TARGET" chmod 0644 /tmp/reading-archive-transfer.jsonl
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$LIBRARY_TRANSFER_TARGET" php /tmp/reading-archive-test.php restore
