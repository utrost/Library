#!/usr/bin/env bash
# Drain author and series linking before browser tests on a disposable instance.
set -euo pipefail
container="${1:?Supply the disposable Nextcloud container}"
case "$(docker inspect --format '{{index .Config.Labels "library.disposable"}}' "$container")" in
    personal-lists|fresh-mixed) ;;
    *) echo 'Refusing an unlabelled instance.' >&2; exit 1 ;;
esac
occ() { docker exec -u www-data "$container" php occ "$@"; }
for round in {1..12}; do
    listing=$(occ background-job:list --output=json)
    ids=$(python3 -c '
import json, sys

workers = ("AuthorBackfillJob", "SeriesBackfillJob")
for job in json.load(sys.stdin):
    namespace, _, name = job["class"].rpartition("\\")
    if namespace != "OCA\\Library\\BackgroundJob":
        continue
    if name == "QueuedWorkerJob":
        argument = job.get("argument")
        if isinstance(argument, str):
            argument = json.loads(argument)
        if isinstance(argument, dict) and argument.get("worker") in workers:
            print(job["id"])
    elif name in workers:
        print(job["id"])
' <<<"$listing")
    [[ -n "$ids" ]] || exit 0
    while IFS= read -r job; do
        occ background-job:execute "$job" --force-execute
    done <<<"$ids"
    pending=$(docker exec -u www-data "$container" php -r '
require "/var/www/html/lib/base.php";
$db = \OCP\Server::get(\OCP\IDBConnection::class);
echo (int)$db->executeQuery("SELECT COUNT(*) FROM *PREFIX*library_items WHERE author_sync_status<>0 OR series_sync_status<>0")->fetchOne();
')
    [[ "$pending" == 0 ]] && exit 0
done
