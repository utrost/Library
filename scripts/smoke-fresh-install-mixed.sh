#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COUNT="${LIBRARY_FRESH_MIXED_COUNT:-1000}"
IMAGE="${LIBRARY_NC34_IMAGE:-nextcloud@sha256:9558b1cea2f5fb992a78ea6ed93890922ec623e0a853741303e6369e54d3b902}"
CONTAINER="${LIBRARY_FRESH_CONTAINER:-library-nc34-mixed-$$}"
ADMIN_USER="${LIBRARY_FRESH_USER:-library-smoke}"
ADMIN_PASS="${LIBRARY_FRESH_PASSWORD:-library-disposable-password-$$}"
FIXTURE_DIR="$(mktemp -d -t library-mixed-XXXXXX)"
SIGN_DIR="$(mktemp -d -t library-test-sign-XXXXXX)"
RUN_LOG="$(mktemp -t library-real-scale-XXXXXX.log)"
PORT=""
CONTAINER_CREATED=0

cleanup() {
    local status=$?
    if [[ "$CONTAINER_CREATED" == 1 ]]; then
        if [[ $status -ne 0 ]]; then
            # This instance contains only generated fixtures. Log exception locations without request data.
            docker exec "$CONTAINER" tail -n 150 /var/www/html/data/nextcloud.log 2>/dev/null | python3 -c '
import json, sys
for line in sys.stdin:
    try: event = json.loads(line)
    except ValueError: continue
    if event.get("level", 0) < 3: continue
    error = event.get("exception", {})
    while isinstance(error, dict) and error:
        print("fresh_instance_exception", error.get("Exception"), error.get("File"), error.get("Line"),
              [(frame.get("class"), frame.get("function"), frame.get("line")) for frame in error.get("Trace", [])[:4]])
        error = error.get("Previous")
' || true
        fi
        docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
    fi
    rm -rf "$FIXTURE_DIR" "$SIGN_DIR" "$RUN_LOG"
    if [[ $status -ne 0 ]]; then
        printf 'fresh_install_mixed_smoke_ok=false\n' >&2
    fi
    exit "$status"
}
trap cleanup EXIT

require_command() {
    command -v "$1" >/dev/null 2>&1 || { echo "required command missing: $1" >&2; exit 1; }
}
for command in docker node npm python3 curl sha256sum tar openssl; do require_command "$command"; done
[[ "$COUNT" =~ ^[0-9]+$ ]] && (( COUNT >= 4 && COUNT % 4 == 0 )) || {
    echo "LIBRARY_FRESH_MIXED_COUNT must be a positive multiple of four" >&2
    exit 1
}
EXPECTED_BROWSER_CARDS=$(( COUNT < 100 ? COUNT : 100 ))
[[ "$ADMIN_USER" =~ ^[A-Za-z0-9._@-]+$ ]] || { echo "LIBRARY_FRESH_USER contains unsupported characters" >&2; exit 1; }

cd "$ROOT"
VERSION="$(python3 -c 'import re,pathlib; print(re.search(r"<version>([^<]+)</version>", pathlib.Path("appinfo/info.xml").read_text()).group(1))')"
ARCHIVE="$ROOT/dist/library-$VERSION.tar.gz"
CHECKSUM="$ARCHIVE.sha256"

# Numeric title suffixes can also match the timestamp or sequence in a staged file path.
GUI_SEARCH_TITLE="Asterism Field Guide"
python3 "$ROOT/scripts/generate-mixed-publications.py" "$FIXTURE_DIR" "$COUNT" --language-review --search-title "$GUI_SEARCH_TITLE"
SOURCE_HASH_BEFORE="$(cd "$FIXTURE_DIR" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)"
printf 'source_tree_sha256_before=%s\n' "$SOURCE_HASH_BEFORE"

if docker container inspect "$CONTAINER" >/dev/null 2>&1; then
    echo "container name already exists: $CONTAINER" >&2
    exit 1
fi
IMAGE="$(docker build --quiet --build-arg NEXTCLOUD_IMAGE="$IMAGE" "$ROOT/docker/comic-archives")"
docker run -d --label library.disposable=fresh-mixed --name "$CONTAINER" --tmpfs /var/www/html/data:uid=33,gid=33,mode=0770 -p 127.0.0.1::80 "$IMAGE" >/dev/null
CONTAINER_CREATED=1
for _ in $(seq 1 180); do
    if docker exec "$CONTAINER" test -f /var/www/html/version.php >/dev/null 2>&1 \
        && docker exec "$CONTAINER" test -d /var/www/html/custom_apps >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
docker exec "$CONTAINER" test -f /var/www/html/version.php
docker exec "$CONTAINER" test -d /var/www/html/custom_apps

docker exec -u www-data "$CONTAINER" php occ maintenance:install \
    --database sqlite \
    --admin-user "$ADMIN_USER" \
    --admin-pass "$ADMIN_PASS" \
    --data-dir /var/www/html/data
docker exec -u www-data "$CONTAINER" php occ config:app:set --value false firstrunwizard wizard_enabled >/dev/null

PORT="$(docker port "$CONTAINER" 80/tcp | python3 -c 'import sys; print(sys.stdin.read().strip().rsplit(":", 1)[1])')"
BASE_URL="http://127.0.0.1:$PORT"
docker exec -u www-data "$CONTAINER" php occ config:system:set trusted_domains 1 --value="127.0.0.1:$PORT" >/dev/null
docker exec -u www-data "$CONTAINER" php occ config:system:set overwrite.cli.url --value="$BASE_URL" >/dev/null

for _ in $(seq 1 120); do
    if curl --fail --silent --show-error "$BASE_URL/status.php" >/dev/null 2>&1; then break; fi
    sleep 1
done
curl --fail --silent --show-error "$BASE_URL/status.php" >/dev/null
NC_VERSION="$(docker exec -u www-data "$CONTAINER" php occ status --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["versionstring"])')"
[[ "$NC_VERSION" == 34.* ]] || { echo "expected Nextcloud 34, got $NC_VERSION" >&2; exit 1; }
printf 'nextcloud_version=%s\n' "$NC_VERSION"

# The GUI rehearsal signs with a disposable certificate. Stable archives still
# pass the ordinary signature-required package audit. Never publish this archive.
chmod 0700 "$SIGN_DIR"
openssl req -x509 -newkey rsa:4096 -nodes \
    -keyout "$SIGN_DIR/library.key" -out "$SIGN_DIR/library.crt" \
    -days 1 -subj '/CN=library' > "$SIGN_DIR/openssl.log" 2>&1
chmod 0600 "$SIGN_DIR/library.key"
NEXTCLOUD_CONTAINER="$CONTAINER" \
NEXTCLOUD_SIGNING_PRIVATE_KEY="$SIGN_DIR/library.key" \
NEXTCLOUD_SIGNING_CERTIFICATE="$SIGN_DIR/library.crt" \
    npm run package:release -- --signed
(
    cd "$ROOT/dist"
    sha256sum -c "$(basename "$CHECKSUM")"
)
npm run audit:release-package
ARCHIVE_SHA256="$(sha256sum "$ARCHIVE" | cut -d' ' -f1)"
printf 'release_package_version=%s\n' "$VERSION"
printf 'release_package_sha256=%s\n' "$ARCHIVE_SHA256"
printf 'nextcloud_image=%s\n' "$IMAGE"

docker cp "$ARCHIVE" "$CONTAINER:/tmp/library.tar.gz"
docker exec -u root "$CONTAINER" sh -eu -c '
    mkdir -p /var/www/html/custom_apps
    rm -rf /var/www/html/custom_apps/library
    tar -xzf /tmp/library.tar.gz -C /var/www/html/custom_apps
    chown -R www-data:www-data /var/www/html/custom_apps/library
'
docker exec -u www-data "$CONTAINER" php occ app:enable library
docker exec -u www-data "$CONTAINER" php occ upgrade
# Apache may have served core requests before the packaged app was installed.
docker exec "$CONTAINER" apache2ctl -k graceful
ROUTES="$(docker exec -u www-data "$CONTAINER" php occ router:list)"
grep -q 'library.page.index' <<<"$ROUTES"
INSTALLED_VERSION="$(docker exec -u www-data "$CONTAINER" php occ app:list --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["enabled"]["library"])')"
[[ "$INSTALLED_VERSION" == "$VERSION" ]] || { echo "installed Library version mismatch: $INSTALLED_VERSION" >&2; exit 1; }
printf 'library_version=%s\n' "$INSTALLED_VERSION"

SCHEMA_JSON="$(docker exec -u www-data "$CONTAINER" php -r '
require "/var/www/html/config/config.php";
$pdo = new PDO("sqlite:" . $CONFIG["datadirectory"] . "/owncloud.db");
$prefix = $CONFIG["dbtableprefix"] ?? "oc_";
$expected = []; foreach (simplexml_load_file("/var/www/html/custom_apps/library/appinfo/database.xml")->table as $table) { $expected[] = str_replace("*dbprefix*", "", (string)$table->name); }
$stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type=\"table\"");
$actual = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), "name");
$present = array_values(array_filter($expected, fn($name) => in_array($prefix . $name, $actual, true)));
$migrations = $pdo->prepare("SELECT version FROM " . $prefix . "migrations WHERE app = ? ORDER BY version");
$migrations->execute(["library"]); $versions = $migrations->fetchAll(PDO::FETCH_COLUMN);
$declaredMigrations = glob("/var/www/html/custom_apps/library/lib/Migration/Version*.php") ?: [];
echo json_encode(["declared_table_count"=>count($expected),"physical_table_count"=>count($present),"tables"=>$present,"migration_file_count"=>count($declaredMigrations),"migration_count"=>count($versions),"last_migration"=>end($versions)]);
')"
SCHEMA_ARTIFACT="${LIBRARY_SCHEMA_ARTIFACT:-$(mktemp /tmp/library-fresh-schema.XXXXXXXX.json)}"
printf '%s\n' "$SCHEMA_JSON" > "$SCHEMA_ARTIFACT"
printf 'schema_artifact=%s\n' "$SCHEMA_ARTIFACT"
python3 -c 'import json,sys; d=json.loads(sys.argv[1]); assert d["physical_table_count"] == d["declared_table_count"] > 0, d; assert d["migration_count"] == d["migration_file_count"] > 0, d' "$SCHEMA_JSON"
printf 'physical_table_count=%s\n' "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["physical_table_count"])' "$SCHEMA_JSON")"
printf 'migration_count=%s\n' "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["migration_count"])' "$SCHEMA_JSON")"
printf 'last_migration=%s\n' "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["last_migration"])' "$SCHEMA_JSON")"

export NC_CONTAINER="$CONTAINER" NC_URL="$BASE_URL" NC_USER="$ADMIN_USER"
docker exec -u root "$CONTAINER" mkdir -p "/var/www/html/data/$ADMIN_USER/files"
docker exec -u root "$CONTAINER" chown -R www-data:www-data "/var/www/html/data/$ADMIN_USER"
# Exercise the real metadata writer on an isolated shelf before seeding the mixed catalogue.
docker cp scripts/metadata-fields-fixture.php "$CONTAINER:/tmp/library-metadata-fields-fixture.php"
docker cp tests/integration/corrected-import.php "$CONTAINER:/tmp/library-corrected-import.php"
docker exec "$CONTAINER" chmod 0644 /tmp/library-metadata-fields-fixture.php /tmp/library-corrected-import.php
import_fixture=("docker" "exec" "-u" "www-data" "-e" "LIBRARY_SMOKE_USER=$ADMIN_USER" "-e" "LIBRARY_SMOKE_NAME=Library metadata smoke $(date +%s)" "$CONTAINER" "php" "/tmp/library-metadata-fields-fixture.php")
"${import_fixture[@]}" create >/dev/null
"${import_fixture[@]}" corrected-import
"${import_fixture[@]}" cleanup >/dev/null
REAL_SCALE_SOURCES="$FIXTURE_DIR" \
REAL_SCALE_EXTENSIONS=pdf,epub,cbz,cbr \
REAL_SCALE_KEEP_STAGE=1 \
npm run smoke:real-scale -- "$COUNT" | tee "$RUN_LOG"
grep -q 'real_scale_stage_ok=true' "$RUN_LOG"
grep -q 'scanned_tree_unchanged=true' "$RUN_LOG"
grep -q 'real_scale_temp_token_remaining=0' "$RUN_LOG"
EXPECTED_PER_FORMAT=$((COUNT / 4))
python3 - "$RUN_LOG" "$EXPECTED_PER_FORMAT" <<'PY'
import json
import sys
from pathlib import Path
line = next((line for line in Path(sys.argv[1]).read_text().splitlines() if line.startswith("selected_formats=")), "")
if not line:
    raise SystemExit("selected_formats marker missing")
observed = json.loads(line.split("=", 1)[1])
expected = {fmt: int(sys.argv[2]) for fmt in ("pdf", "epub", "cbz", "cbr")}
if observed != expected:
    raise SystemExit(f"selected format mix mismatch: {observed} != {expected}")
PY
printf 'selected_formats={"pdf":%d,"epub":%d,"cbz":%d,"cbr":%d}\n' "$EXPECTED_PER_FORMAT" "$EXPECTED_PER_FORMAT" "$EXPECTED_PER_FORMAT" "$EXPECTED_PER_FORMAT"

DB_COUNTS="$(docker exec -u www-data "$CONTAINER" php -r '
require "/var/www/html/config/config.php";
$pdo = new PDO("sqlite:" . $CONFIG["datadirectory"] . "/owncloud.db"); $p = $CONFIG["dbtableprefix"] ?? "oc_";
$out = [];
foreach ($pdo->query("SELECT extension, COUNT(*) c FROM {$p}library_files GROUP BY extension") as $row) { $out["formats"][strtolower($row["extension"])] = (int)$row["c"]; }
foreach ($pdo->query("SELECT scan_status, COUNT(*) c FROM {$p}library_files GROUP BY scan_status") as $row) { $out["statuses"][$row["scan_status"]] = (int)$row["c"]; }
$out["files"] = (int)$pdo->query("SELECT COUNT(*) FROM {$p}library_files")->fetchColumn();
$out["items"] = (int)$pdo->query("SELECT COUNT(*) FROM {$p}library_items")->fetchColumn();
echo json_encode($out);
')"
printf 'mixed_catalogue_counts=%s\n' "$DB_COUNTS"
python3 -c 'import json,sys; d=json.loads(sys.argv[1]); n=int(sys.argv[2]); each=n//4; assert d["files"]==n and d["items"]==n,d; assert all(d["formats"].get(x)==each for x in ("pdf","epub","cbz","cbr")),d; assert d["statuses"].get("indexed")==n,d; assert d["statuses"].get("metadata_error",0)==0,d; assert d["statuses"].get("sidecar",0)==0,d' "$DB_COUNTS" "$COUNT"
printf 'files=%d\nitems=%d\nindexed_status=%d\nmetadata_error_status=0\nsidecar_status=0\n' "$COUNT" "$COUNT" "$COUNT"

SOURCE_HASH_AFTER="$(cd "$FIXTURE_DIR" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)"
printf 'source_tree_sha256_after=%s\n' "$SOURCE_HASH_AFTER"
[[ "$SOURCE_HASH_BEFORE" == "$SOURCE_HASH_AFTER" ]] || { echo 'source_tree_unchanged=false' >&2; exit 1; }
echo 'source_tree_unchanged=true'

GUI_ROOT_PATH="$(python3 - "$RUN_LOG" <<'PY'
import sys
from pathlib import Path
for line in Path(sys.argv[1]).read_text().splitlines():
    if line.startswith('stage_root='):
        print(line.split('=', 1)[1])
        break
else:
    raise SystemExit('stage_root marker missing')
PY
)"
GUI_ITEM_ID="$(docker exec -u www-data -e GUI_SEARCH_TITLE="$GUI_SEARCH_TITLE" -e GUI_USER="$ADMIN_USER" "$CONTAINER" php -r '
require "/var/www/html/lib/base.php";
$db = \OCP\Server::get(\OCP\IDBConnection::class);
$ids = $db->executeQuery("SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND i.title=? AND f.extension=?", [getenv("GUI_USER"), getenv("GUI_SEARCH_TITLE"), "epub"])->fetchFirstColumn();
if (count($ids) !== 1) throw new RuntimeException("Expected one indexed search fixture");
echo $ids[0];
')"
[[ "$GUI_ROOT_PATH" == /* ]] || { echo 'Playwright root fixture path missing' >&2; exit 1; }
[[ "$GUI_ITEM_ID" =~ ^[1-9][0-9]*$ ]] || { echo 'Playwright item fixture ID missing' >&2; exit 1; }
[[ -n "$GUI_SEARCH_TITLE" ]] || { echo 'Playwright EPUB fixture title missing' >&2; exit 1; }
# The ownership/CSRF browser checks require an independent unprivileged account.
docker exec -u www-data -e OC_PASS=Disposable-lists-other-2026 "$CONTAINER" php occ user:add --password-from-env library-lists-other
docker exec -u www-data "$CONTAINER" php occ background:cron
# The unified editor needs the canonical author and series links from the scan.
bash "$ROOT/scripts/run-entity-backfill-fixtures.sh" "$CONTAINER" >/dev/null
MIGRATION_PENDING="$(docker exec -u www-data "$CONTAINER" php -r '
require "/var/www/html/config/config.php";
$pdo = new PDO("sqlite:" . $CONFIG["datadirectory"] . "/owncloud.db");
$prefix = $CONFIG["dbtableprefix"] ?? "oc_";
$stmt = $pdo->prepare("SELECT COUNT(*) FROM {$prefix}library_items WHERE user_id=? AND (author_sync_status<>0 OR series_sync_status<>0)");
$stmt->execute([$argv[1]]);
echo $stmt->fetchColumn();
' "$ADMIN_USER")"
[[ "$MIGRATION_PENDING" == "0" ]] || { echo "author_or_series_migration_pending=$MIGRATION_PENDING" >&2; exit 1; }
echo 'author_and_series_migration_ready=true'
docker exec -d -u www-data "$CONTAINER" php occ --no-warnings --quiet background-job:worker --stop_after=30m 'OCA\Library\BackgroundJob\ScanJob'
# Exercise series title search/order across pages in an owned, isolated account.
docker cp "$ROOT/tests/php/author_directory_fixture.php" "$CONTAINER:/tmp/author_directory_fixture.php" >/dev/null
docker cp "$ROOT/tests/php/series_profile_browse_integration.php" "$CONTAINER:/tmp/series_profile_browse_integration.php" >/dev/null
docker exec -u root "$CONTAINER" chmod 0644 /tmp/author_directory_fixture.php /tmp/series_profile_browse_integration.php
docker exec -u www-data "$CONTAINER" php /tmp/author_directory_fixture.php setup >/dev/null
docker cp "$ROOT/tests/php/directory_search_integration.php" "$CONTAINER:/tmp/directory_search_integration.php" >/dev/null
docker exec -u root "$CONTAINER" chmod 0644 /tmp/directory_search_integration.php
docker exec -u www-data "$CONTAINER" php /tmp/directory_search_integration.php
docker exec -u www-data "$CONTAINER" php /tmp/series_profile_browse_integration.php
docker exec -u www-data "$CONTAINER" php /tmp/author_directory_fixture.php cleanup >/dev/null
PW_BASE_URL="$BASE_URL" \
PW_USER="$ADMIN_USER" \
PW_PASSWORD="$ADMIN_PASS" \
PW_EXPECTED_CARDS=1 \
PW_TOTAL_CARDS="$EXPECTED_BROWSER_CARDS" \
PW_ROOT_PATH="$GUI_ROOT_PATH" \
PW_ITEM_ID="$GUI_ITEM_ID" \
PW_SEARCH_TITLE="$GUI_SEARCH_TITLE" \
npm run test:gui -- --grep-invert @dedicated-fixture | tee -a "$RUN_LOG"
echo 'playwright_gui_ok=true' | tee -a "$RUN_LOG"

# Exercise first-use Home with a separate account and twelve mixed publications.
personal_user=library-personal-reader
docker exec -e OC_PASS="$ADMIN_PASS" -u www-data "$CONTAINER" php occ user:add --password-from-env "$personal_user" >/dev/null
python3 "$ROOT/scripts/generate-mixed-publications.py" "$SIGN_DIR/personal-books" 16
python3 "$ROOT/tests/gui/fixtures/reader-epubs.py" "$SIGN_DIR/personal-reader"
cp "$SIGN_DIR/personal-reader/Reader-3.epub" "$SIGN_DIR/personal-books/mixed-epub-0005.epub"
personal_folder="$BASE_URL/remote.php/dav/files/$personal_user/Twelve%20books"
curl -fsS -u "$personal_user:$ADMIN_PASS" -X MKCOL "$personal_folder"
for book in "$SIGN_DIR"/personal-books/*.{pdf,epub,cbz}; do
    curl -fsS -u "$personal_user:$ADMIN_PASS" -T "$book" "$personal_folder/${book##*/}"
done
PW_BASE_URL="$BASE_URL" PW_USER="$personal_user" PW_PASSWORD="$ADMIN_PASS" PW_PERSONAL_BOOKS_FOLDER='/Twelve books' \
    npm run test:gui -- tests/gui/catalogue/personal-bookshelf.spec.ts --project=desktop-chromium

SOURCE_HASH_AFTER_GUI="$(cd "$FIXTURE_DIR" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)"
printf 'source_tree_sha256_after_gui=%s\n' "$SOURCE_HASH_AFTER_GUI"
[[ "$SOURCE_HASH_BEFORE" == "$SOURCE_HASH_AFTER_GUI" ]] || { echo 'source_tree_unchanged_after_gui=false' >&2; exit 1; }
echo 'source_tree_unchanged_after_gui=true'

# Use a separate, self-cleaning shelf to exercise mixed rule review, Apply and Undo.
NC_CONTAINER="$CONTAINER" NC_URL="$BASE_URL" node scripts/smoke-inference-apply.mjs | tee -a "$RUN_LOG"

docker exec -u www-data "$CONTAINER" php -r '
require "/var/www/html/config/config.php";
$pdo = new PDO("sqlite:" . $CONFIG["datadirectory"] . "/owncloud.db"); $p = $CONFIG["dbtableprefix"] ?? "oc_";
$pdo->exec("UPDATE {$p}library_items SET user_edited=1, metadata_source=\"user\" WHERE id=(SELECT MIN(id) FROM {$p}library_items)");
echo "corrected_metadata_fixture_seeded=true\\n";
'

LIBRARY_CATALOGUE_FAST_BUDGET_SECONDS="${LIBRARY_CATALOGUE_FAST_BUDGET_SECONDS:-1.0}" \
LIBRARY_CATALOGUE_MEASURE_HYDRATE=1 npm run smoke:catalogue-performance | tee -a "$RUN_LOG"
npm run smoke:vue | tee -a "$RUN_LOG"
npm run smoke:sidebar-http | tee -a "$RUN_LOG"
# Use the browser installed by the pinned Playwright setup, not the runner's system Chrome.
playwright_chrome_bin=$(node -e "console.log(require('@playwright/test').chromium.executablePath())")
CHROME_BIN="${CHROME_BIN:-$playwright_chrome_bin}" \
LIBRARY_BROWSER_SMOKE_BASIC=1 LIBRARY_BROWSER_EXPECTED_CARDS="$EXPECTED_BROWSER_CARDS" npm run smoke:browser | tee -a "$RUN_LOG"

grep -q 'catalogue_temp_token_remaining=0' "$RUN_LOG"
grep -q 'vue_temp_token_remaining=0' "$RUN_LOG"
grep -q 'browser_temp_token_remaining=0' "$RUN_LOG"
grep -q 'browser_basic_sidebar_opened=true' "$RUN_LOG"
grep -q 'browser_basic_sidebar_rendered=true' "$RUN_LOG"
grep -q 'browser_basic_sidebar_closed=true' "$RUN_LOG"

NC_CONTAINER="$CONTAINER" NC_URL="$BASE_URL" node scripts/smoke-author-preferred-suggestions.mjs

NC_CONTAINER="$CONTAINER" NC_URL="$BASE_URL" node scripts/smoke-author-directory.mjs

NC_CONTAINER="$CONTAINER" NC_URL="$BASE_URL" node scripts/smoke-book-deletion.mjs

echo 'fresh_install_mixed_smoke_ok=true'
