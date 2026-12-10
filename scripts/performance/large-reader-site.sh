#!/usr/bin/env bash
# Prepare an existing dev-lists-instance.sh fixture's read-only shelf for browser measurements.
set -euo pipefail
rt=${1:?Supply the disposable container name}
[[ "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$rt")" == personal-lists ]]
[[ "$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/mnt/library-reader-fixtures"}}{{.RW}}{{end}}{{end}}' "$rt")" == false ]]
occ() { docker exec -u www-data "$rt" php occ "$@"; }
occ app:enable files_external
mount_id=$(occ files_external:create /LargeAtlas local null::null -c datadir=/mnt/library-reader-fixtures | awk '$NF ~ /^[0-9]+$/ {print $NF}')
[[ "$mount_id" =~ ^[0-9]+$ ]]
occ files_external:applicable "$mount_id" --add-user=library-smoke
occ files_external:option "$mount_id" readonly true
occ files:scan --path=library-smoke/files/LargeAtlas
docker exec -i -u www-data "$rt" php <<'PHP'
<?php
require '/var/www/html/lib/base.php';
$uid = 'library-smoke';
$root = \OCP\Server::get(\OCA\Library\Service\RootService::class)->saveRoot($uid, '/LargeAtlas', 'Large books', true);
$result = \OCP\Server::get(\OCA\Library\Service\LibraryScanner::class)->scan($uid, (int)$root['id']);
if ($result['errors']) exit(1);
echo $result['indexed'], " books indexed\n";
PHP
