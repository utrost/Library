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
    name = job["class"].split("\\")[-1]
    if name == "QueuedWorkerJob":
        argument = job.get("argument")
        if isinstance(argument, str):
            argument = json.loads(argument)
        if isinstance(argument, dict) and argument.get("worker") in workers:
            print(job["id"])
    elif name in workers and sys.argv[1] == "1":
        # Older releases register a recurring job that remains after the run.
        print(job["id"])
' "$round" <<<"$listing")
    [[ -n "$ids" ]] || exit 0
    while IFS= read -r job; do
        occ background-job:execute "$job" --force-execute
    done <<<"$ids"
done
