# Specification for catalogue and embedded file metadata sync

This specification defines the target behavior tracked in [epic #987](https://github.com/utrost/Library/issues/987). On a shelf configured to write files, saving a supported publication field commits the catalogue change and its pending file update together. Closing the browser, restarting the worker, or running a scan must preserve that promise. **Saved to catalogue**, **Waiting to write PDF**, and **Verified in PDF** describe three different outcomes.

## What the shelf owner chooses

| Direction | After the first scan |
| --- | --- |
| Catalogue only | Index files and show changed source values alongside protected corrections. Save edits in Library. |
| Files → catalogue | Import supported changes from the publication’s embedded metadata. Show source-managed fields as such in the editor. An explicit local override lasts until the owner releases it. |
| Catalogue → files | Publish edits into the publication. If an external tool changes a published field, show the difference. The owner can reapply the catalogue value or accept the external value. |
| Two-way | Propagate a change from either side. Use the last verified values to merge edits by field. Apply the shelf’s conflict rule when independent edits changed the same field differently. |

The file side of every sync is the publication itself. Scans read embedded metadata from EPUB, PDF, CBZ and CBR. External OPFs have no role in discovery, field selection, write-back, filing, conflict handling or recovery of new writes. The OPF package document **inside** an EPUB is part of the book and remains essential. Scanning frequency, direct-disk discovery and filing conventions are separate settings.

For a new book, read available metadata to seed the catalogue and record which values came from each source. For an existing shelf, preview the effect of a policy change. Let the owner apply it to future edits or also reconcile existing differences. Two nonempty values that differ before the first baseline have no known edit order. Show them in the preview. An absent tag, an unsupported field and an explicit request to clear a value must remain distinguishable.

## Shelf-owned settings in 0.6.7

Set the metadata direction and scan frequency on each shelf. New shelves start with catalogue-only metadata and manual scans. During upgrade, each previously inherited shelf receives its existing edit permission and effective scan interval. It continues to use the same editors, fields and formats until the owner selects a broader policy. The upgrade does not start a catch-up. The personal write switch and personal scan schedule are retired.

## Previous settings and upgrade behavior

| Existing control or state | Disposition and upgrade requirement |
| --- | --- |
| Standalone, shared and paired external OPFs | Retire discovery, precedence, sidecar writes and sidecar-triggered rescans. Retire OPF-specific conflicts from new activity. Historical receipts remain available for recovery. |
| **Use personal settings** (`sync_mode=legacy`) and **Also write my edits to supported book files** (`sync_manual_edits`) | Existing inherited shelves keep their current workflow, format and field permissions until the owner explicitly selects a broader policy. Upgrading with the personal preference enabled cannot opt existing shelves into a general catalogue-to-files policy. An upgrade must preserve previously authorized writes and must not silently enable additional fields, formats or editing workflows. Choosing future behavior and reconciling historical edits are separate actions. |
| Book details write checkbox, bulk **File updates**, and provider **Save and write to file** | Consolidate policy evaluation across these entry points. On an explicitly configured shelf, normal saves follow shelf direction. A separate action can save a local exception. An exception applies only to the selected edit. The preview and save must agree on the effective outcome for each shelf. |
| **Sync this book**, selected books and all matching books | Retain these scopes for comparison, catch-up and repair. An ordinary eligible save on a write-enabled shelf queues its own work. |
| **Manually edited** (`user_edited`) and protected-field history | Retain as selection and provenance. Verify outstanding changes against the publication. |
| Scan schedules, direct-disk detection, filing conventions, conflict choices, backup budgets and restore controls | Retain their functions. Import-only and two-way policies continue. Catalogue-to-files becomes an explicit shelf direction. |

Upgrade acceptance covers inherited shelves with the personal preference both on and off, explicit import and two-way shelves, and a previously approved job in progress. For each case, compare the effective eligible writes before and after upgrade. Show any proposed expansion of authority to the owner before it takes effect.

For a shelf already using managed import or two-way sync, the upgrade carries forward values previously verified in the same embedded publication. A queued catalogue change can therefore finish under its existing permission. If the file changed the same field independently, the shelf applies its conflict rule. A value observed only in an external OPF cannot authorize overwriting the book. A missing book with a pending write appears for location after a complete discovery confirms its absence.

## One path from any edit to a verified result

Saving a publication change on a publishing shelf brings the registered Nextcloud shelf job forward. Edits to the same book share one pending row. The next worker poll can pick up the edit. The physical write and its verification happen in the worker, so a stopped worker leaves the change pending. The periodic shelf job also recovers committed work after a restart.


1. The editor, bulk tools, provider imports and organisation actions submit the affected book IDs, fields and revisions to the same policy decision. A catalogue change and its outstanding write are recorded in one database transaction. A catalogue-only action returns that outcome explicitly. Personal notes, ratings and identity-only changes keep their catalogue semantics.
2. Keep one pending update per book and destination. Further saves merge fields and keep the latest desired value. Reverting a field to its verified value removes that field from pending work. A worker that finishes an older revision acknowledges only that revision. Edits arriving during a write remain eligible.
3. Before writing, confirm access, identity and the live publication revision. Compare normalized field values against their last verified observations. Equal values need no write. If the file changed independently, merge unrelated fields and park only disputed fields. Preserve role, ordering, date precision and classification scheme wherever these carry meaning.
4. Apply all ready fields to a destination in one operation. Reserve staging and recovery space before replacing bytes. Keep one recoverable original per actual replacement under the retention policy. Verify each stored destination by reading back the fields and record its receipt. A restart after installation checks the destination before trying again. Only verified embedded fields count as synced. A field without a supported embedded mapping retains its catalogue value and an explicit file-sync outcome.

## When a book needs attention

**Needs attention** means someone can take a named action now. **Waiting** means Library owns the next step. Keep one open issue per cause at the smallest useful scope. A read-only mount affecting 800 books gets one storage issue with 800 affected books. Each book links to it and keeps its pending edits. A recurring scan updates the existing issue. When the cause clears, recheck the affected work, close the issue and resume automatically.

| Case | Automatic handling | When to ask and what to offer |
| --- | --- | --- |
| **Moved or missing file** | Follow a stable Nextcloud file ID through a rename or move. Keep the catalogue ID, reading state and pending edits. Recheck destination shelf policy and permissions before writing. If storage is offline or a scan is incomplete, wait for discovery. For a changed file ID, automatically relink only after confirming absence on reachable storage and finding exactly one missing record and one eligible, unused replacement with the same verified bytes and format. Recheck ownership, sharing, usage and live content immediately before relinking. | After discovery, a pending write with no safe match offers **Locate file**. Multiple candidates offer **Choose replacement** with paths and matching evidence. A move outside enabled shelves offers **Keep catalogue only** or **Locate file**. A confirmed missing book with no pending work stays in the missing-files view. |
| **Conflicting field values** | Compare each participating representation with its own last verified field value. Equivalent values preserve their formatting. In two-way mode propagate a single changed value, merge edits to different fields, and recognize both sides arriving at the same value. In one-way mode apply authorized source edits when the destination still matches its baseline. For destination-only changes, record the difference in activity and preserve it until a new write to that field is requested. | If an intended write would overwrite an independent change to the same field, apply an explicitly configured winner within the allowed direction. Otherwise show baseline and current values, with **Use catalogue value**, **Use file value** or **Keep local override** as permitted by the shelf. Treat an intentional clear as an edit. Initial disagreements follow the activation preview. A choice is valid only for the values and revisions shown. |
| **Write protection** | Check destination capabilities before staging a backup. A read-only source works normally for import. For an authorized outbound edit, retain the desired fields and group failures by their underlying cause. Continue processing other books. Recheck when permissions, the file revision or shelf policy changes. | For a read-only mount offer **Restore write access** and **Recheck** once for the mount. For a protected publication identify the restriction and offer to locate an authorized writable copy. Revalidate identity and the desired fields before writing to a replacement. The owner can explicitly accept **Keep catalogue only** for a field or book. Record an accepted exception so later scans of the same situation stay quiet. |
| **Writing or verification error** | A lock, temporary storage outage or interrupted connection enters **Waiting to retry**. Show the next retry time and back off with jitter. After an uncertain write, inspect the stored destination first. Record success if its identity and intended fields verify. Retry only outstanding work if the original revision still matches. Pause space-limited writes by storage and resume when space returns. | A reproducible format error, failed read-back with unexpected bytes, or exhausted transient retry budget opens one issue. Show the destination, last verified step and a concrete action such as **Free space**, **Retry after repair** or **Review recovery copy**. Preserve recovery bytes while the result is uncertain. |

Proposed default for transient write failures is an initial attempt followed by retries after roughly 1 minute, 5 minutes, 30 minutes, 2 hours and 6 hours. Apply jitter to scheduling. A successful storage probe can wake affected work sooner. A shared outage consumes a retry budget at storage scope. A known protection or format restriction goes straight to its actionable state. Keep attempts and the next eligible time across worker restarts.

The book details and bulk activity views must expose the same persisted state. Show the effective direction, affected fields, last verified revision, pending age and next action. A book with three verified fields and one blocked field stays partially synced. Counts of waiting books, disputed fields and shared storage incidents must identify their units. After a shelf changes direction or a file moves, re-evaluate unstarted work under the effective policy before taking a write lock.

For example, a two-way shelf has the same publisher in Library and the EPUB. Calibre changes the EPUB publisher while Library changes the title. Both edits can converge without a prompt. If Calibre and Library each choose a different title, only the title needs the conflict rule. The publisher can still finish.

## Format contract

The comparison and status rules are shared. Each format adapter declares its readable and writable fields, storage requirements and verification method. The preview uses those capabilities for the actual book.

Publish a field-by-format matrix for title, subtitle, credited contributors and roles, publisher, dates, language, description, series and position, issue, subjects, classification schemes and identifiers. For each mapping, distinguish readable, round-trip writable, ambiguous and unsupported values. Use that matrix in selection, comparison, write and verification. An unsupported field stays visible with its reason in the bulk result. An edit that can only be represented by changing its meaning requires a user decision.

| Destination | Required behavior |
| --- | --- |
| EPUB | Update the package metadata once per batch of fields, preserve the package identifier and other archive entries, and reopen the stored package to verify. |
| PDF | Read the relevant Info and XMP representations. Surface disagreements readers can observe. Catalogue sync can update an unsigned PDF with an empty AcroForm after checking its field list and page widgets. Preserve the form during read-back. Keep encrypted, signed and interactive documents protected. Keep independent-reader regression fixtures for PDFs with multiple trailers. |
| CBZ | Update supported ComicInfo.xml fields together and preserve page contents and order. Preserve contributor roles. Ask for role mapping when the catalogue credit alone cannot identify the role. |
| CBR | Detect the actual archive type. Use the original-format writer for supported single-volume, non-solid RAR4/5 archives when the worker has the tools. Show the specific limitation otherwise. Conversion to CBZ remains an explicit operation. |

## Retiring existing external OPFs

For a publishing shelf, `occ library:opf:inventory OWNER --root ID --freeze-repairs` lists individual books whose own user or reviewed provider values can be embedded. `occ library:opf:prepare-book OWNER ROOT PATH ITEM TOKEN` creates a File updates comparison. Review and approve it there, then rerun the inventory before retiring the OPF. Fields without independent attribution remain held for review.


Switch discovery, extraction, file writing and filing together before cleanup. Pin existing catalogue values and their provenance during the transition. A first embedded-only scan supplies a new observation for comparison. An empty embedded field must not clear a correction that originally came from a sidecar.

An administrator can inventory enabled shelves with `occ library:opf:inventory OWNER`. Add `--root ID` to inspect one shelf. Each JSON line records a Files path, its observed role and the neighbouring candidate names. OPF rows include the Files ID, ETag, size and modification time. A nonzero exit with `discovery_required` or `unavailable` means discovery or access needs attention before interpreting the results. Running the inventory leaves books, OPFs and catalogue entries in place. A migration must verify current evidence again before removal.

Use `occ library:opf:inventory OWNER --root ID --compare-books` to see each neighbouring publication's catalogue value, catalogue provenance and independently read embedded value for the external fields. A shared record needs an identifiable book matching the complete set of values. Fields covered only by combining different books remain disputed. Unmapped XML and values found only in the OPF stay in the report. This comparison does not schedule writes or remove files.

On an explicitly embedded-only shelf, add `--freeze-verified` to obtain a cleanup token when the OPF fields are covered and every affected publication agrees with its catalogue for those fields. Inspect the reported books and unresolved fields. Run `occ library:opf:retire-verified OWNER ROOT PATH TOKEN` for one reviewed OPF. The command checks the physical neighbours, book contents and catalogue revisions under locks before moving the OPF to Nextcloud trash. Resolve missing or disputed values in the relevant book or catalogue and repeat the comparison. Unmapped XML continues to require review.

- **Standalone files.** Inventory the actual Files nodes inside enabled shelves, including external mounts. Confirm standalone status on accessible storage and retire standalone OPFs and their catalogue entries through Nextcloud. Restrict removal to the identified external file. A catalogue row labelled indexed is insufficient evidence of standalone status.
- **Paired or shared files.** Use the catalogue of each book to establish its intended metadata. Read each book independently of the OPF. Schedule only missing, representable changes and verify them in the stored publication. Never assign folder-wide OPF values to every neighbouring book by proximity. Record unmapped or disputed values once for resolution before deleting their sole source.
- **Cleanup receipt.** Freeze the OPF file ID, path and revision alongside the migration result. Recheck these before removal. Resume interrupted cleanup by receipt, and refresh only the affected paths. Removal operates on external Files nodes. It never traverses an EPUB as a directory or removes a book, cover or enclosing folder. Once retired, an external OPF cannot reappear as a catalogue entry on the next scan.

## Repairing embedded writes

New metadata sync writes hold the original and the proposed publication until every changed destination verifies and the book checkpoint commits. Recovery cleanup then releases both copies. An interrupted cleanup resumes from its durable receipt. Failed or uncertain writes keep their recovery data. Receipts for successful writes can outlive the file copies. With working-data-only retention active, verified conversions and eligible earlier receipts also release their copies. The following optional post-success undo behavior applies only to installations retaining completed evidence. The recovery budget covers the active publication and outstanding failures. An owner who wants post-success undo can opt in before a write with the Nextcloud user setting library/keep_verified_sync_originals=1. The default is off.

When a file-update run exhausts its backup allowance or free staging space, queue recovery checks the outstanding byte requirement on its next sweep. The file stays in its current state while capacity is unavailable. Use Pause during that wait to require a manual resume. Pauses saved by earlier versions also require a manual resume. An owner waiting on backup capacity can release up to five expired, unreferenced backups per recovery sweep. The worker checks expiry and outstanding restore or managed-write activity again under lock. A missed Files notification retains its original until the live content and notification are verified.


Show the failing book, field, reason and last verified step. Storage permissions and exhausted backup capacity are shared operational problems. Restore access or release eligible expired backups, recheck capacity and resume with bounded staging. Retain recovery originals still needed by unfinished writes. For an unsupported metadata structure, identify the representation and retain the original while fixing the writer against a reproducible fixture. For a signed or protected publication, preserve the original and request a writable edition or an explicit catalogue-only exception. For an undiagnosed writing error, inspect the worker diagnostic and the stored revision before retrying. A failure stays outstanding until verified or explicitly accepted.

In **File write status**, **Waiting since** shows the first recorded time for the outstanding book. Coalescing another edit preserves it. A verified completion clears it. **Last worker activity** records when reconciliation processed the book, including a failed attempt. On the shelf, **Oldest waiting book** and **Last worker activity** cover that shelf only. Rows created before activity timestamps became available display a time once observed. Consult **Retry after** or the displayed repair action when progress stops.

## Scans, scheduling and recovery at scale

Use the existing Nextcloud change journal to identify changed publications. An external OPF create, edit, rename or removal contributes zero publication metadata work. On a folder change, ordinary discovery can still find books. A full scan repairs inventory and baselines. Both scan types feed observations into the same reconciliation logic. Recognize Library’s own write by the verified destination revision. Later external changes must still be observed. Mark a book missing only after confirming absence on reachable storage. A move with stable identity should update the path and preserve pending edits.

Saving should wake a worker immediately. Display the oldest pending edit, last worker progress, counts by outcome and the reason a book is waiting. Reserve capacity for interactive work and scans during bulk runs, with a share for the oldest bulk work so it can finish. Limit simultaneous writes and staged bytes per storage. Back off transient failures. Park permanent failures and choices for review until their input changes or the owner retries. Pausing a run takes effect between destinations.

For historical edits, freeze a paged selection of books, fields and revisions. Use the edited flag to find candidates, then compare actual values. Report matching, eligible, conflicted, unsupported and inaccessible destinations, the size of affected publications, and the estimated recovery and staging space. Reuse unchanged comparisons and revalidate changed revisions on apply. Show server bytes written separately from any measured client traffic. A verified embedded change can cause a client to transfer the publication again. Coalescing pending field edits reduces repeat replacements of the same book.

## Delivery and release checks

First unify save outcomes and inventory outstanding work from the existing managed, manual and provider paths. Preserve shelf direction, catalogue corrections and recovery receipts. Checkpoint in-flight legacy writes before switching the reader. Recompare the embedded destination for any pending approval that included an OPF. Keep legacy restore available for already-applied writes. Route each destination through a single writer during migration. Then introduce the shared comparison and scheduling logic, enable formats as their fixtures pass, and expose historical catch-up through the same engine.

| Exercise | Release check |
| --- | --- |
| Save title and publisher, edit again before pickup, then close the browser | Latest values survive restart and each changed destination is replaced once. A second scan produces zero replacement writes and zero new backups. |
| Change an unrelated field externally during a write, then change the same field on both sides | Preserve the unrelated edit. Surface or resolve the competing edit under the selected policy. Show the final stored value per destination. |
| Interrupt after EPUB installation and before its receipt, with a protected PDF in the same selection | Verify the stored EPUB on resume. Report the reason for the blocked PDF, retain its pending values and continue other books. |
| Put a standalone OPF, a conflicting folder OPF, a paired OPF and an EPUB with its internal package document on a shelf | Only publications enter the inventory. Scanning and writing use the EPUB’s internal package. Editing or removing external OPFs neither restores stale catalogue values nor queues file writes. |
| Move a book with pending edits within a shelf, then exercise a cross-storage move with one eligible match and another with two identical candidates | Preserve the book ID in both unambiguous cases. Only the ambiguous case asks for a replacement. An offline source mount cannot establish absence. |
| Lock one file temporarily, make a mount read-only, and rescan twice while 800 writes are pending on that mount | The temporary lock clears automatically. Show one actionable mount issue, reserve zero backup bytes for the blocked writes, and resume those edits when access returns. |
| Simulate a worker restart during backoff and an independent file replacement after a write of uncertain outcome | Preserve the retry schedule. Verify an already-installed result once. Hold the unexpected replacement for a recovery decision and continue unrelated work. |
| Run a 50,000-book mixed-format catch-up alongside ordinary saves and scans | Measure queue age, save-to-verification latency, books/hour, bytes staged and written, and peak retained backups by format and storage. Confirm ordinary saves progress during the batch, the batch resumes from its checkpoint, and a repeat writes zero bytes on unchanged destinations. Set throughput targets from these measurements on representative storage. |

Existing implementation references include [shelf reconciliation](../lib/Service/ManagedShelfSync.php), [file-sync runs](../lib/Service/FileSyncRuns.php), [destination comparison](../lib/Service/FileSyncDocuments.php), [scan scheduling](automatic-scans.md), [write-back measurements](metadata-storage.md) and [comic archive capabilities](user-guide.md#comic-author-credits).

## Implementation issues

- [#988](https://github.com/utrost/Library/issues/988) — Define shelf sync directions and field-level conflict rules.
- [#989](https://github.com/utrost/Library/issues/989) — Persist and coalesce eligible writes from every catalogue editing workflow.
- [#990](https://github.com/utrost/Library/issues/990) — Make discovery and scanning use embedded publication metadata.
- [#991](https://github.com/utrost/Library/issues/991) — Verify embedded metadata mappings for EPUB, PDF, CBZ and CBR.
- [#992](https://github.com/utrost/Library/issues/992) — Recover interrupted writes and bound staging, backups and retries.
- [#993](https://github.com/utrost/Library/issues/993) — Preserve pending sync work through renames and external moves.
- [#994](https://github.com/utrost/Library/issues/994) — Show saved, waiting, verified and actionable sync outcomes.
- [#995](https://github.com/utrost/Library/issues/995) — Reconcile historical catalogue edits in a resumable bulk run.
- [#996](https://github.com/utrost/Library/issues/996) — Migrate legacy sync work and retire external OPFs.
- [#997](https://github.com/utrost/Library/issues/997) — Verify embedded sync on a 50,000-book workload and publish operator guidance.

### Embedded field selection for historical comparison

| Edited field | EPUB and PDF | CBZ and CBR |
| --- | --- | --- |
| Title, publisher, description, language | Compare package or document metadata | Title, Publisher, Summary, LanguageISO |
| Authors | Compare ordered author values | Compare role-specific credits. Ambiguous assignments require review. |
| Series, publication, series part, printed issue | Compare the fields supported by the installed writer | Series and publication share the ComicInfo Series slot. Two different requests stay local. A printed issue can use Number when it matches the intended number. |
| Publication date, cover date wording and end | Compare the supported date fields | Catalogue only |
| Subjects, identifiers, LCC, DDC | Compare supported values and classification schemes with known edit history | Catalogue only |

The historical comparison retains the names of unmapped edited fields in the result. A partially representable book can still publish its supported fields. A book with only unmapped fields uses zero staging and backup bytes. A later restore failure or an interrupted replacement keeps its recovery status.

### Catch-up decisions and results

**Preview catalogue replacements and clears** freezes the recorded edits in the selected books. The preview marks representable differences ready, including an empty catalogue value. Approve the run once to write its ready destinations. File identity, file contents and catalogue revision are checked again at installation. Interactive credit choices, required fields and structural protections still apply. The normal historical comparison continues to ask about differences without a baseline.

A legacy record with unknown earlier corrections keeps whole-book protection. Subsequent known edits are recorded alongside that uncertainty. In File updates, select the fields for the unknown-history group once. Each book keeps its own later edits. Historical genre text and subtitle can be embedded in EPUB and PDF. Completed runs distinguish partial writes and partial matches and list catalogue-only fields on each row.

**Show failure groups and I/O totals** groups the original selection by failure reason. **Compare this group again** opens a new preview limited to that group's books and recorded fields. Earlier generic PDF protection results can be compared again to distinguish encryption, signatures and interactive or unrecognized forms.

For completed comparisons, File updates reports the size of the sources compared, logical bytes supplied to the PDF inspector, bytes copied into staging for comparison and the size of verified installations. The PDF reader can reread sections. Local read-only PDF comparisons can pass an already-authorized regular file descriptor directly to the inspector. Storage without a suitable descriptor uses private staging. Actual replacements keep the normal staging, hash verification and recovery policy. Older runs have no comparison byte measurements.

A verified embedded write advances an existing scanner fingerprint in the write checkpoint only when its input fingerprint, root, storage and extractor revision match. The Files notification and journal generation are preserved. Replayed notifications use the scanner's normal unchanged-file path. Changed inputs, missing checkpoints and independent writes fall back to normal scanning.

### Reproducing the mixed-format workload

On a disposable Nextcloud installed with `scripts/dev-lists-instance.sh`, source the instance environment and run `scripts/performance/embedded-sync-workload.sh 50000`. The harness creates a new account and equal numbers of EPUB, PDF, CBZ and CBR files on local storage. It indexes them through Nextcloud and Library, seeds historical protected publisher edits, and runs the normal embedded comparison and approval services. Each worker process exits after at most 500 steps and the next process continues the same run. JSON lines report phase durations, outcomes by format, estimated staging bytes and retained recovery bytes. The final comparison requires every book to match and zero new write receipts. These small fixtures exercise book count and worker checkpoints. File sizes and storage characteristics affect throughput.


The workload also creates an ordinary catalogue edit and discovers another file in an isolated account while the historical run is active. It reports save-to-verification and folder-scan latency. Each worker checkpoint reports elapsed processing time and completed books by format. After installation, the harness hashes every stored publication and verifies its embedded publisher, reusing a metadata read only for byte-identical publications of the same format. The unchanged repeat checks the file hash, size, Files ETag and modification time against the installation manifest.

**Comparison source bytes** counts the publication bytes staged to read the selected fields. **Installation source bytes** counts the original publication bytes staged again for approved replacements. **Installed bytes** counts the verified replacement publications. The staging reservation includes additional headroom. The recovery totals include retained originals and any write candidates still required for recovery. In-place CBR updates retain the candidate as well as the original. These measurements do not measure client uploads or physical block-device traffic. The benchmark report should identify the worker count, host, storage, database and fixture size beside measured throughput. Record browser navigation timings separately alongside the [browser benchmark program](https://github.com/utrost/Library/issues/936).

The [disposable rehearsal report](embedded-sync-rehearsal.md) records fixture sizes, storage, measured latency and verified outcomes.

### Switching an existing shelf to embedded destinations

New shelves start with embedded destinations and the existing per-workflow write permissions. Reopening or relabelling an existing shelf preserves its policy. Older clients choosing import or two-way on an embedded shelf retain the historical EPUB and PDF managed scope.

Run `occ library:opf:migrate-shelf OWNER ROOT` to see the current direction, its replacement and any interrupted write that needs recovery. Pass `--apply` to switch that shelf. Running it again leaves the epoch unchanged. Recovery and restore keep their original receipts. Finish an interrupted write or restore before switching.

An inherited shelf keeps its personal editor and provider permissions. An existing import or two-way shelf retains its managed EPUB and PDF scope. Enabling managed comic writes requires an explicit direction change. Scanning and new file updates on a migrated shelf use the publication itself. A queued single-book edit is checked against its frozen publication and catalogue revision. A previously approved group that included an OPF receives a new embedded comparison in File updates. Review the publication there before applying it. A sidecar-only approval grants no permission to modify a book.

Migration changes the reader and writer policy. To retire files, inventory the shelf separately and use the revision-bound retirement commands.
