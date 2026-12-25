#!/usr/bin/env bash
# Disposable fresh-install schema check: scripts/check-database-engine.sh 34.0.4 pgsql
set -euo pipefail
version="${1:-34.0.4}"
engine="${2:-sqlite}"
[[ "$version" =~ ^(33\.0\.9|34\.0\.4|35\.0\.0)$ ]] || { echo 'Unsupported matrix version' >&2; exit 2; }
[[ "$engine" =~ ^(sqlite|mysql|pgsql)$ ]] || { echo 'Unsupported matrix database' >&2; exit 2; }
repo="$(cd "$(dirname "$0")/.." && pwd)"
id="library-db-${version//./-}-$engine-$$"
net="$id-net"
nc="$id-nc"
db="$id-db"
password="LibraryMatrix${RANDOM}${RANDOM}"
network_created=0
nc_created=0
db_created=0
cleanup() {
    status=$?
    [[ "$nc_created" == 1 ]] && docker rm -f -v "$nc" >/dev/null 2>&1 || true
    [[ "$db_created" == 1 ]] && docker rm -f -v "$db" >/dev/null 2>&1 || true
    [[ "$network_created" == 1 ]] && docker network rm "$net" >/dev/null 2>&1 || true
    exit "$status"
}
trap cleanup EXIT
docker network create "$net" >/dev/null
network_created=1
if [[ "$engine" == pgsql ]]; then
    docker run -d --name "$db" --network "$net" --network-alias db \
        -e POSTGRES_PASSWORD="$password" -e POSTGRES_DB=nextcloud postgres:16-alpine >/dev/null
    db_created=1
    for _ in $(seq 1 90); do docker exec "$db" pg_isready -h 127.0.0.1 -U postgres -d nextcloud >/dev/null 2>&1 && break; sleep 1; done
    if ! docker exec "$db" pg_isready -h 127.0.0.1 -U postgres -d nextcloud >/dev/null; then docker logs "$db" >&2; exit 1; fi
elif [[ "$engine" == mysql ]]; then
    docker run -d --name "$db" --network "$net" --network-alias db \
        -e MARIADB_ROOT_PASSWORD="$password" -e MARIADB_DATABASE=nextcloud "${LIBRARY_MARIADB_IMAGE:-mariadb:11}" >/dev/null
    db_created=1
    for _ in $(seq 1 90); do docker exec "$db" mariadb -h 127.0.0.1 -uroot -p"$password" -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 1; done
    docker exec "$db" mariadb -h 127.0.0.1 -uroot -p"$password" -e 'SELECT 1' >/dev/null
fi
docker run -d --name "$nc" --network "$net" --tmpfs /var/www/html/data:uid=33,gid=33,mode=0770 "nextcloud:$version-apache" >/dev/null
nc_created=1
for _ in $(seq 1 120); do docker exec "$nc" test -f /var/www/html/version.php >/dev/null 2>&1 && break; sleep 1; done
docker exec "$nc" test -f /var/www/html/version.php
install=(--database "$engine" --admin-user library-matrix --admin-pass "$password" --data-dir /var/www/html/data)
if [[ "$engine" != sqlite ]]; then
    install+=(--database-host db --database-name nextcloud --database-user "$( [[ "$engine" == pgsql ]] && echo postgres || echo root )" --database-pass "$password")
fi
docker exec -u www-data "$nc" php occ maintenance:install "${install[@]}" >/dev/null
if [[ -n "${LIBRARY_BASELINE_ARCHIVE:-}" ]]; then
    [[ -f "$LIBRARY_BASELINE_ARCHIVE" ]] || { echo 'Baseline archive missing' >&2; exit 1; }
    docker cp "$LIBRARY_BASELINE_ARCHIVE" "$nc:/tmp/library-baseline.tar.gz"
    docker exec "$nc" tar -xzf /tmp/library-baseline.tar.gz -C /var/www/html/custom_apps
    docker exec "$nc" chown -R www-data:www-data /var/www/html/custom_apps/library
    docker exec -u www-data "$nc" php occ app:enable library
    if [[ -n "${LIBRARY_UPGRADE_FIXTURE:-}" ]]; then
        python3 "$repo/tests/gui/fixtures/reader-epubs.py" "$LIBRARY_UPGRADE_FIXTURE"
        docker cp "$LIBRARY_UPGRADE_FIXTURE/Reader-3.epub" "$nc:/tmp/rc3-book.epub"
        docker cp "$repo/scripts/performance/rc3-upgrade-fixture.php" "$nc:/tmp/rc3-upgrade-fixture.php"
        docker exec "$nc" chmod 644 /tmp/rc3-upgrade-fixture.php /tmp/rc3-book.epub
        docker exec -u www-data "$nc" php /tmp/rc3-upgrade-fixture.php seed
    fi
    docker exec "$nc" rm -rf /var/www/html/custom_apps/library
fi
if [[ -n "${LIBRARY_TEST_ARCHIVE:-}" ]]; then
    [[ -f "$LIBRARY_TEST_ARCHIVE" ]] || { echo 'Candidate archive missing' >&2; exit 1; }
    docker cp "$LIBRARY_TEST_ARCHIVE" "$nc:/tmp/library-candidate.tar.gz"
    docker exec "$nc" tar -xzf /tmp/library-candidate.tar.gz -C /var/www/html/custom_apps
else
    docker exec "$nc" mkdir -p /var/www/html/custom_apps/library
    for entry in appinfo lib templates reader css js l10n img README.md CHANGELOG.md LICENSE; do
        docker cp "$repo/$entry" "$nc:/var/www/html/custom_apps/library/"
    done
fi
docker exec "$nc" chown -R www-data:www-data /var/www/html/custom_apps/library
if [[ -n "${LIBRARY_BASELINE_ARCHIVE:-}" ]]; then
    # The candidate has a newer app version, so occ upgrade runs its migrations.
    :
else
    docker exec -u www-data "$nc" php occ app:enable library
fi
docker exec -u www-data "$nc" php occ upgrade >/dev/null
if [[ "${REQUIRE_INTEGRITY:-0}" == 1 ]]; then
    docker exec "$nc" test -s /var/www/html/custom_apps/library/appinfo/signature.json
    integrity="$(docker exec -u www-data "$nc" php occ integrity:check-app library 2>&1)"
    [[ -z "$integrity" ]] || { echo "$integrity" >&2; exit 1; }
fi
docker cp "$repo/scripts/check-physical-schema.php" "$nc:/tmp/library-check-physical-schema.php"
docker exec "$nc" chmod 644 /tmp/library-check-physical-schema.php
docker exec -u www-data "$nc" php /tmp/library-check-physical-schema.php
if [[ -n "${LIBRARY_BASELINE_ARCHIVE:-}" && -n "${LIBRARY_UPGRADE_FIXTURE:-}" ]]; then
    docker exec -u www-data "$nc" php /tmp/rc3-upgrade-fixture.php verify
fi
if [[ -n "${LIBRARY_EXPECTED_VERSION:-}" ]]; then
    installed=$(docker exec "$nc" php -r 'echo simplexml_load_file("/var/www/html/custom_apps/library/appinfo/info.xml")->version;')
    [[ "$installed" == "$LIBRARY_EXPECTED_VERSION" ]] || { echo "Unexpected installed version: $installed" >&2; exit 1; }
fi
if [[ -n "${LIBRARY_TEST_ARCHIVE:-}" && -n "${LIBRARY_EXPECTED_VERSION:-}" ]]; then
    docker exec "$nc" sh -ec '
        cd /var/www/html/custom_apps/library/js
        set -- library-main-*.mjs
        test "$#" -eq 1
        curl -fsS "http://127.0.0.1/custom_apps/library/js/$1" -o /tmp/library-served-catalogue.mjs
        cmp "$1" /tmp/library-served-catalogue.mjs
    '
    echo "installed_frontend_verified=true"
fi
if [[ -n "${LIBRARY_ROOT_BENCH_COUNT:-}" ]]; then
    docker cp "$repo/scripts/benchmark-root-deletion.php" "$nc:/tmp/library-benchmark-root-deletion.php"
    docker exec -u www-data "$nc" php /tmp/library-benchmark-root-deletion.php "$LIBRARY_ROOT_BENCH_COUNT"
fi
docker cp "$repo/tests/php/scan_path_database_integration.php" "$nc:/tmp/scan_path_database_integration.php"
docker exec "$nc" chmod 644 /tmp/scan_path_database_integration.php
docker exec -u www-data "$nc" php /tmp/scan_path_database_integration.php
echo "database_matrix_passed=true version=$version engine=$engine"
