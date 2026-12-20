# Managed shelf sync verification

Epic #670 was exercised locally on disposable Nextcloud 34.0.4 installations. The development archive used for the populated upgrade and final browser journeys had SHA-256 `1be02348052b63220d643c2a0492093a51d2bcc1224925fd18eecfc417ebc77a`. The MariaDB bulk and scale runs used the same backend. All 411 files under `lib`, `appinfo` and `templates` matched the final archive by content hash.

| Measurement | Observed |
| --- | --- |
| Synthetic catalogue, MariaDB | Enabling a shelf with 100,000 records took 14.4 ms. Bounded discovery queued all 100,000 in 9.46 s. A separate in-memory comparison of nine fields per book took 51 ms. |
| Physical baseline | The bounded baseline for 800 generated EPUBs took 26.16 s. |
| Acknowledgement | The 800-book edit was accepted in 103 ms. The shelf-policy save produced visible confirmation after 339 ms in desktop Chromium and 307 ms in mobile Chromium. |
| Writes and exceptions | Workers and content verification took 234.66 s. All 800 catalogue values changed, 788 EPUBs contained the new value and all 12 read-only originals retained their previous content. |
| External changes | After restoring a read-only external mount, an explicit reconciliation imported a direct disk edit in 31–60 ms across two runs. Notification delivery and time spent waiting for the next cron run are additional. |

The large-catalogue timing covers database discovery and comparison of synthetic values. The physical baseline and worker timings use real files. Production throughput also depends on storage latency, cron frequency and competition from other jobs.

## External edits and moved books

The source merged in [#695](https://github.com/utrost/Library/pull/695) was exercised on disposable Nextcloud 34.0.4. The archive checksum and scale timings above identify the earlier #670 build. First-time fingerprinting now reads eligible files in full. Throughput with this change on a large physical shelf remains unmeasured.

| Check | Result on the development build |
|---|---|
| Managed shelf integration | 36 checks passed, including same-shelf relinking, a catalogue-only correction and write-before-filing order. |
| External metadata and moves | 16 checks passed. A Calibre part change from 2 to 3 refiled the same book. Multiple genres imported from EPUB and PDF. Conflicting subtitle edits remained available for a decision. A unique cross-shelf relink kept the original list entry and reading position. Identical copies and a changed replacement were skipped. |
| Local external storage | 13 checks passed, including administrator-only configuration, owner-scoped scanning, refresh time, an offline mount and a disk edit discovered after reconnection. |
| Browser | Three Chromium journeys passed. Desktop exercised a two-book relink. Desktop and mobile both exercised shelf setup, conflict resolution and resuming a layout. |

To repeat the external-edit fixture, use a **disposable installed instance** with the test code matching the app. Copy `tests/integration/managed-shelf.php` into the container, then invoke it as the web-server user with `LIBRARY_DISPOSABLE_FIXTURE=1` and the argument `external-edits`. The no-argument invocation covers the managed-shelf regressions. For the browser spec, place that fixture at `/tmp/managed.php` inside the disposable container and source its Playwright environment. [Browser journeys](playwright-journeys.md#current-journeys)

## Installed checks

- Upgraded a populated SQLite installation from the preceding main build. The same three Library IDs, shelf settings and file hashes survived. Nextcloud reported maintenance off and no outstanding database upgrade. Also exercised the migration and worker on MariaDB.
- Verified EPUB, PDF and OPF metadata, a private correction, multiple editions, preserved unknown OPF metadata, PDF Info/XMP disagreement, shared and exclusive OPFs, stale decisions and a clean second pass. A field that disagreed did not block an independent publisher update.
- Verified an external rename, replacement at a reused path, explicit relinking, a custom location, resumption of the shelf layout and a collision. Disabling sync stopped a queued move. A nested enabled shelf controlled its own book after a parent scan.
- Simulated a stopped worker after physical replacement and before acknowledgement. Two subsequent passes recognised one verified write and preserved the resulting bytes. The external-storage check took the backing directory offline, preserved the last successful observation, restored the mount and retried.
- A recipient could browse a granted book. The same account could neither change the owner's shelf policy nor inspect private reconciliation details.
- Desktop and mobile Chromium exercised policy setup, keyboard resolution, an external rename and the return to automatic filing. Existing filing journeys also exercised verified cross-mount transfers, collisions, list identity and read-only destinations.

Run the fixture and reproduction instructions in the [human test handbook](human-test-handbook.md#work-with-a-managed-shelf). For a real mount outage test, source the environment of the disposable instance and run `bash scripts/smoke-managed-shelf-storage.sh`. The runner checks the container label and uses a separate mount for each run.
