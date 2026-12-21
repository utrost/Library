# Automatic Library scans

Available in **0.2.0-alpha.21** under **Library settings → Folders and scanning → Automatic scans**.

Choose **Off**, **Every hour**, **Every 6 hours**, or **Every day**, then **Save schedule**. The first scan is due after that interval; the next due time is shown in UTC. The default is Off. Daily is a sensible starting point for a large library. Use **Scan enabled roots** for an immediate run.

In **Shelves and sharing → Shelf settings**, each shelf initially uses the personal schedule. An owner may select **Manual only**, hourly, every six hours or daily, then **Save shelf schedule**. Explicit schedules remain active when the personal schedule is Off. Disabled shelves do not dispatch. Open the shelf row to see its resolved interval and next eligibility. **Scan this shelf** remains independent.

Accounts with overrides dispatch one due shelf at a time under the account overlap guard. Each shelf has its own full-scan checkpoint and journal generations. A successful scoped scan acknowledges its captured generations only. Changing a schedule releases its queued claim and leaves running jobs and unrelated shelves alone.

## What gets updated

The first scheduled run scans all enabled roots. Later scheduled runs use a durable journal of Nextcloud file changes; a full reconciliation runs at least every seven days and after root or scanner-version changes:

- Adds newly discovered supported publications.
- Refreshes extracted metadata for changed books or changed OPF sidecars.
- Preserves Library corrections and exposes new scanner values for review.
- Marks disappeared publications as missing. It does not delete their catalogue records or your notes.
- Skips metadata extraction for unchanged files when their stored fingerprint and extractor revision are still valid.
- Updates the optional duplicate-suggestion index through the normal catalogue update hooks.

Changes made through Library's metadata editor are already saved immediately; they do not wait for a scan. File changes need to be visible to Nextcloud. If files were copied directly into server storage outside Nextcloud, its file cache may need updating first.

## Timing and controls

Nextcloud background jobs check for due schedules every five minutes. The scan runs when a worker is available; the due time is not an exact appointment. Reliable unattended execution needs a working system Cron configuration. Library shows a warning when Nextcloud uses another background mode.

At most 50 due accounts are considered in one scheduling pass. A pending or running scan for your account postpones automatic queuing by five minutes. Running scans with no heartbeat for 15 minutes are atomically marked failed by maintenance or the scheduler, retaining their counters and history. The next due scheduling pass can then queue a replacement. Queued jobs are not expired merely because Cron is delayed. Disabled accounts and accounts without enabled roots are skipped until the next interval. If execution fails, inspect scan history; the next scheduled attempt remains due at the configured interval.

Progress, completion totals, errors and cancellation use the existing scan history. Turning scheduling Off cancels its queued scan. A scan already running continues unless cancelled in scan history. Removing an account also removes its schedule.

Since alpha.28, typed Nextcloud create, write, touch, before-delete, delete, rename and copy events populate an owner-scoped, coalesced change journal. Capturing folder deletion before its node disappears also covers deletion of a configured root folder. Changed publication files are checked directly. A same-basename OPF change also checks the matching PDF/EPUB/CBZ; `metadata.opf` and folder changes scan the affected subtree. The 0.3 candidate reads at most 400 journal targets per scheduled job, then queues another job while changes remain. Acknowledgement checks each captured generation, so edits arriving during a job remain pending. Failure or cancellation also leaves them pending. A single changed directory may still traverse a large subtree in one job. Explicit **Scan enabled roots** still runs a full scan.

## Large external shelves and retries

Full and changed-directory scans discover registered candidates through public Files search in pages of 200, including mounted storage. The scanner records file IDs, storage identities and relative paths in a private temporary manifest before opening publications. It verifies the ordered membership again after processing. On a Local mount with an unknown cached folder size, looking up the folder can trigger a shallow file-cache scan and refresh its ETag. The membership check allows indexing to finish when the same files are still present.

A scoped root job fails if storage identity or membership changes. After storage is available and the shelf is stable, scan the affected root again. The retry reuses publications already indexed and skips extraction for unchanged inputs with valid fingerprints. An unreadable file is skipped and logged with its file ID. Before marking an unseen row missing, the scanner checks both its saved identity and its physical path. If absence cannot be verified, reconciliation stops. Direct storage changes can require a root-scoped Nextcloud file-cache scan before Library can discover them.

## Shelves edited directly on disk

For an enabled **Local external storage** shelf, an administrator can opt into a recursive Nextcloud Files cache refresh before Library scans that shelf. In 0.6.3, open **Shelf sync**, enable **Detect changes made directly on disk** and select **Save**. The shelf owner can use **Scan now** for a one-off queued refresh, even when scheduled disk detection is off. **Last disk refresh** shows when the cache refresh succeeded. Follow the scan job and then Shelf sync to see catalogue and filing results.

From version 0.6.2 onward, administrators can configure the same list through `occ`. Read the current value first. Setting the value replaces the entire comma-separated list. Use Library root IDs.

```bash
occ config:app:get library direct_disk_root_ids
occ config:app:set library direct_disk_root_ids --value='<Library root ID>[,<ID>...]'
```

By default the list is empty. Enable an [automatic scan schedule](#timing-and-controls) for unattended discovery. Each scheduled scan refreshes the selected shelves even when the file-change journal is empty. A manual scan of a configured root also refreshes it.

Use a targeted shelf for files edited with an OCR tool or modified directly on
the server. A scan visits each selected subtree, so keep frequently refreshed
shelves at a manageable size. Choose an OCR output that updates the file’s
modification time. A rewrite that preserves both size and modification time may
be invisible to Nextcloud’s cache. A missing or unreadable mount reports a scan
error and preserves the catalogue for retry. Confirmed deletions on a reachable
shelf disappear from ordinary browsing. Review its retained records under
**Review → File problems → Missing files**.

## Developer verification

Alpha.21 verification covers new and changed files, deleted books, OPF changes, preserved corrections, unchanged-file extraction skips, schedule persistence, cancellation, disabled accounts and account cleanup on developer Nextcloud 34.0.3. The developer account is configured daily. The alpha.26 full ordinary scan covered publication files in 50 minutes. Alpha.28 adds the change journal; alpha.28 verification records its disposable-account and real-library measurements.
