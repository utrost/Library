#!/usr/bin/env bash
# Disposable, loopback-only Nextcloud for the personal-lists development loop.
set -euo pipefail
repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
nc_version="${NC_VERSION:-34.0.4}"
instance="${LIBRARY_LISTS_PREFIX:-library-lists}-${nc_version//./-}"
work_dir="${LIBRARY_LISTS_WORK_DIR:-/tmp/library-lists-dev}"
mkdir -p "$work_dir"
env_file="$work_dir/$nc_version.env"
action="${1:-start}"
database="${LIBRARY_LISTS_DATABASE:-sqlite}"
[[ "$database" == sqlite || "$database" == mysql || "$database" == pgsql ]] || { echo 'Supported fixture databases: sqlite, mysql, pgsql' >&2; exit 2; }

owned_instance() {
  [[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$instance" 2>/dev/null)" == personal-lists ]]
}

deploy() {
  owned_instance || { echo 'Refusing to deploy to an instance without the personal-lists label' >&2; exit 1; }
  docker exec "$instance" mkdir -p /var/www/html/custom_apps/library
  if [[ -n "${LIBRARY_TEST_ARCHIVE:-}" ]]; then
    docker cp "$LIBRARY_TEST_ARCHIVE" "$instance:/tmp/library-candidate.tar.gz" >/dev/null
    docker exec "$instance" rm -rf /var/www/html/custom_apps/library
    docker exec "$instance" tar -xzf /tmp/library-candidate.tar.gz -C /var/www/html/custom_apps
  else
    for entry in appinfo lib templates reader css js l10n img README.md CHANGELOG.md LICENSE; do
      docker cp "$repo_dir/$entry" "$instance:/var/www/html/custom_apps/library/" >/dev/null
    done
  fi
  docker exec "$instance" chown -R www-data:www-data /var/www/html/custom_apps/library
  docker exec -u www-data "$instance" php occ app:enable library
  docker exec -u www-data "$instance" php occ upgrade
  # Same-version redeploys must invalidate Apache OPcache as well as CLI code.
  docker exec "$instance" apache2ctl -k graceful
  echo "deployed=$instance"
}

case "$action" in
  start)
    if docker inspect "$instance" >/dev/null 2>&1; then
      owned_instance || { echo 'Container name already in use' >&2; exit 1; }
      echo "already_running=$instance environment=$env_file"; exit 0
    fi
    network_args=()
    if [[ "$database" == mysql ]]; then
      docker network create --label library.disposable=personal-lists "$instance-net" >/dev/null
      docker run --rm -d --label library.disposable=personal-lists --name "$instance-db" --network "$instance-net" --network-alias db \
        -e MARIADB_RANDOM_ROOT_PASSWORD=yes -e MARIADB_DATABASE=nextcloud -e MARIADB_USER=library \
        -e MARIADB_PASSWORD=Disposable-database-2026 mariadb:11 >/dev/null
      db_ready=0
      for _ in $(seq 1 120); do
        if docker exec "$instance-db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then db_ready=1; break; fi
        sleep 1
      done
      [[ "$db_ready" == 1 ]] || { echo 'Fixture database initialization timed out' >&2; exit 1; }
      network_args=(--network "$instance-net")
    fi
    if [[ "$database" == pgsql ]]; then
      docker network create --label library.disposable=personal-lists "$instance-net" >/dev/null
      docker run --rm -d --label library.disposable=personal-lists --name "$instance-db" --network "$instance-net" --network-alias db \
        -e POSTGRES_DB=nextcloud -e POSTGRES_USER=library -e POSTGRES_PASSWORD=Disposable-database-2026 postgres:18-alpine >/dev/null
      db_ready=0
      for _ in $(seq 1 120); do
        if docker exec "$instance-db" pg_isready -U library -d nextcloud >/dev/null 2>&1; then db_ready=1; break; fi
        sleep 1
      done
      [[ "$db_ready" == 1 ]] || { echo 'Fixture database initialization timed out' >&2; exit 1; }
      network_args=(--network "$instance-net")
    fi
    mount_args=()
    if [[ -n "${LIBRARY_READER_FIXTURE_DIR:-}" ]]; then
      [[ -d "$LIBRARY_READER_FIXTURE_DIR" ]] || { echo 'Missing reader fixture directory' >&2; exit 2; }
      mount_args=(--mount "type=bind,src=$LIBRARY_READER_FIXTURE_DIR,dst=/mnt/library-reader-fixtures,readonly")
    fi
    docker run --rm -d --label library.disposable=personal-lists --name "$instance" "${network_args[@]}" "${mount_args[@]}" -p 127.0.0.1::80 "${LIBRARY_LISTS_IMAGE:-nextcloud:$nc_version-apache}" >/dev/null
    ready=0
    for _ in $(seq 1 120); do
      if docker exec "$instance" test -f /var/www/html/version.php >/dev/null 2>&1; then ready=1; break; fi
      sleep 1
    done
    [[ "$ready" == 1 ]] || { echo 'Instance initialization timed out' >&2; exit 1; }
    db_args=(--database sqlite)
    if [[ "$database" == mysql ]]; then
      db_args=(--database mysql --database-host db --database-name nextcloud --database-user library --database-pass Disposable-database-2026)
    fi
    if [[ "$database" == pgsql ]]; then
      db_args=(--database pgsql --database-host db --database-name nextcloud --database-user library --database-pass Disposable-database-2026)
    fi
    docker exec -u www-data "$instance" php occ maintenance:install "${db_args[@]}" --admin-user library-smoke --admin-pass 'Disposable-lists-2026' --data-dir /var/www/html/data
    port=$(docker port "$instance" 80/tcp | sed 's/.*://')
    docker exec -u www-data "$instance" php occ config:system:set trusted_domains 1 --value="127.0.0.1:$port" >/dev/null
    docker exec -u www-data "$instance" php occ config:system:set overwrite.cli.url --value="http://127.0.0.1:$port" >/dev/null
    docker exec -u www-data "$instance" php occ config:app:set --value false firstrunwizard wizard_enabled >/dev/null
    # Install the frozen beta first when supplied, to exercise the actual upgrade migration.
    if [[ -n "${LIBRARY_BETA_ARCHIVE:-}" ]]; then
      docker cp "$LIBRARY_BETA_ARCHIVE" "$instance:/tmp/library-beta.tar.gz" >/dev/null
      docker exec "$instance" sh -c 'tar -xzf /tmp/library-beta.tar.gz -C /var/www/html/custom_apps && chown -R www-data:www-data /var/www/html/custom_apps/library'
      docker exec -u www-data "$instance" php occ app:enable library
    fi
    docker exec -u www-data "$instance" php occ background:cron >/dev/null
    # With an older package installed, populate and correct real books before upgrading.
    if [[ -z "${LIBRARY_BETA_ARCHIVE:-}" ]]; then deploy; fi
    if [[ -n "${LIBRARY_BOOK_FIXTURE_ARCHIVE:-}" ]]; then
      docker cp "$LIBRARY_BOOK_FIXTURE_ARCHIVE" "$instance:/tmp/books.tar.gz" >/dev/null
      docker exec "$instance" sh -c 'mkdir -p /var/www/html/data/library-smoke/files/LibraryLists && tar -xzf /tmp/books.tar.gz -C /var/www/html/data/library-smoke/files/LibraryLists && chown -R www-data:www-data /var/www/html/data/library-smoke'
      docker exec -u www-data "$instance" php occ files:scan --path=library-smoke/files/LibraryLists
      docker exec -u www-data "$instance" php -r 'require "/var/www/html/lib/base.php"; \OC::$server->get(\OCA\Library\Service\RootService::class)->saveRoot("library-smoke", "/LibraryLists", "Gutenberg English", true); $result = \OC::$server->get(\OCA\Library\Service\LibraryScanner::class)->scan("library-smoke"); echo json_encode($result), PHP_EOL;'
    fi
    if [[ -n "${LIBRARY_BETA_ARCHIVE:-}" ]]; then
      docker cp "$repo_dir/scripts/performance/upgrade-fixture.php" "$instance:/tmp/library-upgrade-fixture.php"
      docker exec "$instance" chmod 0644 "/tmp/library-upgrade-fixture.php"
      docker exec -u www-data "$instance" php /tmp/library-upgrade-fixture.php seed
      deploy
      docker exec -u www-data "$instance" php /tmp/library-upgrade-fixture.php verify
      docker exec -u www-data "$instance" php -r 'require "/var/www/html/lib/base.php"; $result = \OC::$server->get(\OCA\Library\Service\LibraryScanner::class)->scan("library-smoke"); if ($result["errors"]) exit(1);'
      docker exec -u www-data "$instance" php /tmp/library-upgrade-fixture.php verify
    fi
    # Authenticate directly into the app under test. Dashboard recommendation
    # previews can fail independently before any Library page is opened.
    docker exec -u www-data "$instance" php occ config:system:set defaultapp --value=library >/dev/null
    (umask 077; printf 'export PW_BASE_URL=%q\nexport PW_USER=library-smoke\nexport PW_PASSWORD=Disposable-lists-2026\nexport LIBRARY_LISTS_CONTAINER=%q\n' "http://127.0.0.1:$port" "$instance" > "$env_file")
    echo "ready=$instance environment=$env_file"
    ;;
  deploy) deploy ;;
  test)
    owned_instance || { echo 'Refusing to test an instance without the personal-lists label' >&2; exit 1; }
    source "$env_file"
    cd "$repo_dir"
    docker cp tests/php/personal_lists_integration.php "$instance:/tmp/personal_lists_integration.php" >/dev/null
    docker exec "$instance" chmod 0644 "/tmp/personal_lists_integration.php"
    docker exec -u www-data "$instance" php /tmp/personal_lists_integration.php
    PLAYWRIGHT_HTML_OUTPUT_DIR="$work_dir/reports/$nc_version" npx playwright test tests/gui/lists/personal-lists.spec.ts --output="$work_dir/results/$nc_version"
    ;;
  stop)
    if docker inspect "$instance" >/dev/null 2>&1; then
      owned_instance || { echo 'Refusing to remove an instance without the personal-lists label' >&2; exit 1; }
      docker rm -f -v "$instance" >/dev/null
    fi
    if [[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$instance-db" 2>/dev/null || true)" == personal-lists ]]; then
      docker rm -f -v "$instance-db" >/dev/null
    fi
    if [[ "$(docker network inspect --format '{{index .Labels "library.disposable"}}' "$instance-net" 2>/dev/null || true)" == personal-lists ]]; then
      docker network rm "$instance-net" >/dev/null
    fi
    rm -f "$env_file"
    ;;
  *) echo 'Usage: dev-lists-instance.sh start|deploy|test|stop' >&2; exit 2 ;;
esac
