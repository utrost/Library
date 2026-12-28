# Local CI and test deployment

Run these commands on a workstation with Docker, Node 24, npm 11, Python 3.11 (and `uv` on Ubuntu systems without `ensurepip`), and the repository's signing certificate and private key stored outside the checkout. The commands do not start GitHub Actions. They write logs and receipts under ignored `dist/local-ci/` and keep secrets out of the archive.

## Checks

Commit the source you want to check, then run:

```sh
bash scripts/local-ci.sh quick
bash scripts/local-ci.sh full
```

`quick` installs pinned Python and npm dependencies locally, runs the production dependency audit and app-specific security gates, then runs the Python, PHP, parser, translation, frontend, build, link and lint checks. PHP runs in the cached `php:8.3-cli` Docker image when host PHP is unavailable.

`full` adds pinned CodeQL JavaScript/Python analysis and the disposable 40-book Nextcloud 34 GUI rehearsal. The first run downloads the checksum-verified CodeQL CLI and fixed query-pack versions into the user's cache. The GUI rehearsal runs in an isolated Git worktree. Its temporary signing certificate and archive never replace the archive in this checkout. A successful full run writes `dist/local-ci/last-success.json` for the exact commit and app version. Failed or partial runs do not write that receipt.

## Signed package and test deployment

Set the two signing paths in your shell without storing their values in the repository:

```sh
export NEXTCLOUD_SIGNING_PRIVATE_KEY=/path/outside/repository/library.key
export NEXTCLOUD_SIGNING_CERTIFICATE=/path/outside/repository/library.crt
bash scripts/local-cd.sh package
bash scripts/local-cd.sh preflight
bash scripts/local-cd.sh deploy-test
```

`package` uses the existing signed release packager, which repeats its source checks locally and writes a checksum, SBOM and provenance. `preflight` validates those artifacts, the full local CI receipt, the installed signing certificate and migration-file parity. `deploy-test` backs up the installed app directory, replaces it under maintenance mode, runs `occ upgrade`, refreshes Apache and checks the version, integrity, maintenance state and unchanged catalogue counts. If installation fails, it attempts to restore the prior app files and version; the private rollback directory is printed. Set `LIBRARY_TEST_CONTAINER` if the local test container is not named `nextcloud`.

The deployment command refuses changed migration files because app-file rollback alone cannot undo a database migration. For a migration release, take a database backup and use the separate migration procedure. The local test deployment does not publish to GitHub Releases or the Nextcloud App Store.

For a stable release, run the existing NC33–35 and database compatibility scripts locally against the exact signed archive in addition to this test-instance pipeline. Record their results before publication.

## GitHub Actions status

The repository's CI and Security workflows still have automatic GitHub triggers. Local commands do not consume Actions minutes, but pushing or opening/updating a PR may still schedule hosted jobs. Do not push solely to run these checks. Disabling the hosted workflows requires separate approval because it also removes the shared security checks.

## Faster Library queue pickup

A Nextcloud worker limited to `OCA\Library\BackgroundJob\QueuedWorkerJob` can pick up Library’s queued moves while the normal Nextcloud cron remains available. Run it in the same Nextcloud installation with the same database, Redis file locks and external storage mounts as cron. For a Compose installation with a service named `cron`, a worker can inherit those mounts and restart after bounded runs:

```yaml
services:
  library-worker:
    extends:
      service: cron
    user: www-data
    working_dir: /var/www/html
    entrypoint: [php, /var/www/html/occ, --no-warnings, background-job:worker]
    command: [--interval, '3', --stop_after, 15m, 'OCA\Library\BackgroundJob\QueuedWorkerJob']
    restart: unless-stopped
    stop_grace_period: 2m
```

Start the worker after verifying the installed Library build. Stop it alongside cron for an app replacement and restart it so the process loads the new code. The class also serves Library’s other on-demand jobs. It polls every three seconds while idle and runs each claim under Nextcloud and Library locks. Normal cron can take over when the worker is down.

For a large managed shelf, add a separate service under `services` in the same Compose project:

```yaml
  library-shelf-worker:
    extends:
      service: library-worker
    command: [--interval, '60', --stop_after, 15m, 'OCA\Library\BackgroundJob\ManagedShelfJob']
```

Start it with `docker compose up -d --no-deps library-shelf-worker`. It handles up to 24 publications per batch. With both queues busy, twelve slots go to scheduled checks and twelve to newly discovered books or edits. The timed job is eligible once a minute and prevents overlapping runs. Stop this service alongside the other workers during upgrades. To return to the general cron schedule, stop the dedicated service.

`scripts/smoke-filing.sh` measures pickup from approval to the beginning of a filing run, and transfer from that start to completion. The test exercises concurrent pickup, a restarted worker and a CLI cron fallback. The Moves API exposes the corresponding `queuedAt`, `startedAt` and `finishedAt` values in milliseconds. Use a disposable file and an empty queue to compare pickup latency across deployments.
