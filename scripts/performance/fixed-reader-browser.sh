#!/usr/bin/env bash
# Requires the repository's Nextcloud comic-archives development image and Playwright Chromium.
set -euo pipefail
cd "$(dirname "$0")/../.."
: "${LIBRARY_LISTS_IMAGE:?Set LIBRARY_LISTS_IMAGE to the disposable Nextcloud image with Python rarfile, unrar and 7z}"
scratch=$(mktemp -d)
export NC_VERSION=${NC_VERSION:-34.0.6}
export LIBRARY_LISTS_WORK_DIR="$scratch/site" LIBRARY_READER_FIXTURE_DIR="$scratch/books"
export LIBRARY_LISTS_PREFIX="library-fixed-test-$$" LIBRARY_LISTS_DATABASE=mysql
unset LIBRARY_TEST_ARCHIVE LIBRARY_BOOK_FIXTURE_ARCHIVE
cleanup() {
  bash scripts/dev-lists-instance.sh stop >/dev/null
  rm -rf -- "$scratch"
}
trap cleanup EXIT
mkdir "$scratch/books"
python3 tests/gui/fixtures/fixed-pages.py "$scratch/books" --large
chmod 755 "$scratch/books"
chmod 644 "$scratch/books/"*
bash scripts/dev-lists-instance.sh start
source "$LIBRARY_LISTS_WORK_DIR/$NC_VERSION.env"
rt=$LIBRARY_LISTS_CONTAINER
docker exec "$rt" mkdir /tmp/fixed7
docker cp tests/gui/fixtures/reader-bridge.png "$rt:/tmp/fixed7/1.png"
docker exec -w /tmp/fixed7 "$rt" 7z a -t7z /tmp/small.cbr 1.png >/dev/null
docker exec -w /tmp/fixed7 "$rt" sh -ec 'dd if=/dev/urandom of=padding.dat bs=1048576 count=33 status=none; 7z a -t7z -ms=on -mx=1 /tmp/solid.cb7 1.png padding.dat >/dev/null'
docker cp "$rt:/tmp/small.cbr" "$scratch/books/Seven.cbr"
docker cp "$rt:/tmp/solid.cb7" "$scratch/books/Solid.cb7"
chmod 644 "$scratch/books/Seven.cbr" "$scratch/books/Solid.cb7"
bash scripts/performance/large-reader-site.sh "$rt"
mount_id=$(docker exec -u www-data "$rt" php occ files_external:list --output=json |
  python3 -c 'import json,sys; print(next(m["mount_id"] for m in json.load(sys.stdin) if m["mount_point"]=="/LargeAtlas"))')
docker exec -u www-data "$rt" php occ files_external:option "$mount_id" enable_sharing true
docker cp scripts/performance/fixed-reader-site.php "$rt:/tmp/fixed-reader-site.php"
docker exec "$rt" chmod 644 /tmp/fixed-reader-site.php
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$rt" php /tmp/fixed-reader-site.php ids > "$scratch/ids.json"
sha256sum "$scratch/books/"* > "$scratch/before.sha256"
node scripts/performance/fixed-reader-probe.cjs "$scratch/ids.json"
sha256sum --status -c "$scratch/before.sha256"
