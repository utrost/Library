# Automatic Library scans

From 0.6.7 each shelf has its own schedule. Choose Manual only, Every hour, Every 6 hours or Every day in that shelf’s settings. Existing inherited intervals are copied at upgrade. The personal scheduler behavior described below applies to older versions.

Open **Personal settings → Library → Scans and jobs → Automatic scans**. The personal schedule starts **Off**. Choose **Every hour**, **Every 6 hours** or **Every day** and select **Save schedule**. The first run becomes eligible after the chosen interval.

In **0.6.4-rc.9**, new and upgraded shelves start at **Use personal schedule**. To set a different interval, open **Shelves → Shelf actions → Shelf settings**, choose the frequency for that shelf and select **Save shelf schedule**. The row shows the effective frequency and, when available, the next eligible time in UTC.

For example, leave the personal schedule **Off**, choose **Every hour** for Intake and **Manual only** for Archive. Intake becomes eligible in an hour. Archive waits for a manual scan, even if its folder sits inside Intake. Selecting **Use personal schedule** restores inheritance. **Scan this shelf** or **Scan enabled shelves** requests a manual run on enabled shelves.

## What gets updated

When every shelf inherits, the first scheduled scan covers all enabled shelves together. With an override, the scheduler queues one due shelf at a time and keeps a separate full-scan checkpoint for each. Later scans use the file-change journal. A missing or outdated checkpoint triggers a full scan for the relevant scope. The next eligible run also performs a full scan when the checkpoint is at least seven days old.

A scan adds newly discovered publications and refreshes metadata for changed books or OPF sidecars. It preserves your corrections and exposes new scanner values for review. Once it confirms that a file is missing, it retains the catalogue record and your notes. Unchanged files with a valid fingerprint and extractor revision skip extraction. If duplicate suggestions are enabled, catalogue updates also refresh that index.

Changes made through Library's metadata editor are already saved immediately; they do not wait for a scan. File changes need to be visible to Nextcloud. If files were copied directly into server storage outside Nextcloud, its file cache may need updating first.

## Timing and controls

By default, Nextcloud background jobs check for due schedules every five minutes. The scan runs when a worker is available; the due time is not an exact appointment. Reliable unattended execution needs a working system Cron configuration. Library shows a warning when Nextcloud uses another background mode.

The scheduler checks up to 50 due personal schedules and up to 50 accounts with due shelves per pass. A pending or running scan for your account postpones automatic queuing by five minutes. Running scans with no heartbeat for 15 minutes are atomically marked failed by maintenance or the scheduler, retaining their counters and history. The next due scheduling pass can then queue a replacement. Queued jobs are not expired merely because Cron is delayed. Disabled accounts and accounts without enabled roots are skipped until the next interval. If execution fails, inspect scan history; the next scheduled attempt remains due at the configured interval.

Progress, completion totals, errors and cancellation use the existing scan history. Turning the personal schedule **Off** cancels queued inherited scans. Explicit shelf schedules continue. Changing a shelf’s schedule replaces its queued scheduled work and keeps other due shelves eligible. A scan already running continues unless cancelled in scan history. Removing an account also removes its schedule.

Since alpha.28, typed Nextcloud create, write, touch, before-delete, delete, rename and copy events populate an owner-scoped, coalesced change journal. Capturing folder deletion before its node disappears also covers deletion of a configured root folder. Changed publication files are checked directly. A same-basename OPF change also checks the matching PDF/EPUB/CBZ; `metadata.opf` and folder changes scan the affected subtree. Incremental scans read journal targets in pages of up to 400. A scheduled shelf scan acknowledges only its own captured generations and becomes eligible again if it has more work. Acknowledgement checks each captured generation, so edits arriving during a job remain pending. Failure or cancellation also leaves them pending. A single changed directory may still traverse a large subtree in one job. Explicit **Scan enabled shelves** still runs a full scan.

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

By default the list is empty. Enable an [automatic scan schedule](#timing-and-controls) for unattended discovery. A scheduled scan refreshes configured shelves in its scope even when the file-change journal is empty. A manual scan of a configured root also refreshes it.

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
