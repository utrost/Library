# How Library stores and processes a publication

A Library publication starts as a file visible to a Nextcloud account. Scanning creates its catalogue identity. Corrections, curated relationships and reading activity then acquire their own lifetimes. A move can preserve the book and its history, a rescan can refresh one field while protecting another, and a recipient can read the same publication with a private reading position.

This specification follows the 0.6.4-rc.8 source checkout. Table names in the text omit the common `library_` prefix. The diagrams identify the joins and the dictionary lists the physical columns, keys and defaults. [ER diagrams](library-data-model.md) · [Field and index dictionary](library-data-dictionary.md)

## What persists where

| Record | Authority | How Library uses it |
| --- | --- | --- |
| Publication bytes, sidecars and linked text notes | Nextcloud Files and its storage backend | Resolve the live node, permissions and revision before reading or writing. An OPF can supply metadata to another file. |
| Shelf, indexed file and book | `roots`, `files`, `items` | Store the configured folder, its latest file observation and the catalogue description. One owner can index many copies of the same title or ISBN. |
| Credits, scalar fields and identity assignments | `items`, identifiers, author/series/genre directories and link tables | The book carries its source credits and accepted per-book corrections. Linked identities supply preferred names, directory pages and ID-based filtering. |
| Personal state | Owner fields on `items`, personal lists, saved collections, `shared_preferences`, note links and `read_state` | The acting account owns its list order, notes and reading activity. Recipient preferences refer back to the owner’s book. |
| Search, facets and summaries | Derived indexes, flags and preference-backed snapshots | Rebuildable data accelerates catalogue queries, suggestions, shelf counts, Home and statistics. A thumbnail owner row lets maintenance locate the cache after shelf removal. |
| Operational evidence | Job, result, event, journal and history tables | Freeze inputs, record decisions, checkpoint work and retain evidence for retry or conditional undo. A completed catalogue edit and a completed source write have separate receipts. |
| Private files and settings | Nextcloud appdata, app configuration, user preferences and credentials manager | Appdata holds cover thumbnails, author portraits, legacy reader positions and write-back originals. Preferences hold saved extraction rules and reader options. Personal provider keys use the credentials manager. |
| Collaboration and device-local data | Nextcloud tags, comments, shares and app tokens, plus the reader’s browser | File tags and comments follow Files access. Browser settings include reader appearance, trusted-device offline data and local reading-time tracking. |

### Following one book

Suppose a scan finds `Books/Orbits.epub`. Its Nextcloud node ID is 842. For this account, Library creates file row 61 and item 94. A join from `items.library_file_id = 61` reaches the file record, whose `file_id = 842` resolves the live EPUB. The private list entry remembers item 94 and node 842. A naming event queued by this scan carries `file_id = 61`. These numbers are illustrative.

A rename that preserves node 842 updates the cached path. An ordinary second copy gets a different file row and item, even if its ISBN matches. A duplicate review can relate the copies. If the owner shares item 94, the recipient reads the owner’s publication through the grant and saves a position under the recipient’s own user ID.

## 1. Register a shelf and schedule work

The owner chooses a folder. Library normalizes its path, stores its label and enabled flag, and keys it by owner and path hash. A manual scan can cover all enabled shelves, one shelf or a folder inside it. A scheduled scan uses the account’s interval, next due time and last full checkpoint. Files change events coalesce by owner and path hash in `scan_changes`. A generation distinguishes a newer event at the same path. [Root service](../lib/Service/RootService.php) · [Change journal](../lib/Service/ScanChangeJournal.php)

When a scan is due, the scheduler checks the account, enabled shelves and active scans. It chooses full reconciliation for a missing or outdated checkpoint, a changed scanner or root set, or the periodic full pass. Incremental scans plan file and subtree targets from the journal. Configured Local external shelves can also refresh their Files cache for changes made directly on disk. A successful pass acknowledges the generations it actually processed. Newer events and interrupted work remain available. [Automatic scans](automatic-scans.md) · [Scheduler](../lib/Service/ScheduledScanService.php)

## 2. Discover, reconcile and index

1. A worker claims the queued `scan_jobs` row and reports progress. It enumerates accessible candidates and resolves their Nextcloud file identities. Sidecar discovery distinguishes a metadata companion from a catalogue publication.
2. The scanner upserts `files` by `(user_id, file_id)`. It updates the observed path, shelf, MIME type, size, ETag and timestamps. If an old ID has disappeared, a unique compatible Local identity can reconnect the old Library row. A replacement at the same path otherwise starts a separate item. Filing reservations protect partially moved books during this step. [File reconciliation](../lib/Service/FileIndexService.php)
3. The scanner compares the input fingerprint and extractor revision. Eligible unchanged books skip extraction. Otherwise it combines filename defaults, embedded format metadata and applicable OPF fields in increasing precedence. Sources include EPUB package metadata, PDF metadata and comic metadata where available. Invalid fields and extraction failures can produce diagnostics and review evidence while usable fields survive. [Extraction and precedence](../lib/Metadata/PublicationMetadataService.php)
4. Library creates or refreshes the single item linked to that file. It records provenance, identifiers, review flags and derived lookup data. On rescan, a manual field correction survives a different scanner proposal. An older manually edited record with no protection list receives whole-item protection. The owner can inspect the competing values in Book details. [Item persistence](../lib/Service/ItemService.php) · [Metadata authority](metadata-authority.md)
5. After checking scope and absence, reconciliation marks unseen files missing. The file and book records can still support review and recovery. Storage failures or ambiguous evidence can stop reconciliation. Scan totals distinguish additions, moves, unchanged files, missing files and extraction problems. A job may complete with reported errors. A clean full run can update the full-scan checkpoint. [Scanner](../lib/Service/LibraryScanner.php) · [Scan job transitions](../lib/Service/ScanJobService.php)

The normal job sequence is `queued → running → completed`. Cancellation accepts queued or running work. A worker error or a running job with a stale heartbeat can produce `failed`. Recovery uses a 15-minute running heartbeat threshold and retains counters. Already indexed records can be reused on the next run.

## 3. Edit, classify and browse

Book details loads the owner’s item and a metadata revision. On save, Library validates the submitted fields and linked identities, rechecks the revision under the item lock and commits the accepted changes together. Changed publication fields gain provenance and protection. History records before/after evidence for supported changes. A stale revision sends the edit back for review. Where queued file sync is selected, the save can also capture an intent for the supported changed fields. [Editor save](../lib/Controller/ItemController.php) · [Change history](../lib/Service/ChangeHistoryService.php)

| Data contract | Values and behavior |
| --- | --- |
| Publication type | `book`, `comic`, `magazine`, `journal`, `manual`, `catalogue` or `other`. |
| Reading workflow | Unset, `to-read`, `reading`, `finished`, `reference`, `paused`, `abandoned` or `needs-action`. Personal rating can be unset or an integer from 0 to 5. |
| Credits and series | Author links are ordered by position. Series links retain slot, part and original credit. Manual reassignments can coexist with a changed imported source. A previewed merge redirects the retired identity and journals the affected links. Undo checks the recorded after-state. |
| Synchronization codes | Author codes are 0 synced, 1 pending, 2 conflict and 3 failed. Series codes are 0 synced, 1 pending, 2 failed and 3 conflict. Interpret each column with its own service. |
| Periodical fields | `publication` can name a periodical. Printed issue, collection position, publication date, cover-date wording and the end of the cover-date range retain separate values. |
| Identifiers | ISBN, ISSN, ASIN and GGKEY observations retain display and normalized values, provenance and validity. Different books can carry the same identifier. |
| Language, subjects and classifications | Language codes are stored in the item’s scalar language field. Subjects and classifications are lists. Ambiguous source languages enter review. An accepted or ignored language mapping can be reused across matching books. |
| Browsing vocabulary | Publisher and subject spelling mappings affect grouping. Broader subject topics expand to descendant labels. A topic edit checks for cycles. Genre identities, assignment links and ancestor closure remain in storage alongside this subject model. |

Catalogue queries combine item fields with indexed file status, materialized facets, search grams and linked identities. A saved collection re-executes its filters. A private list instead stores particular books, positions and entry notes. List writes check the list revision. The availability check compares the stored file identity and live access, so an unavailable book can remain identifiable in its old list position. [Field values](../lib/Service/ItemMetadata.php) · [Derived indexes](../lib/Service/ItemDerivedIndex.php) · [Subject topics](../lib/Service/SubjectTopics.php) · [Personal lists](../lib/Service/PersonalListService.php)

## 4. Review and enrich the catalogue

| Trigger | Stored work and decision | Result and recovery |
| --- | --- | --- |
| Review incoming books | Group by shelf and the file’s first-indexed day. Save an inbox decision against the item revision. | A previously reviewed book returns when the revision changes. Batch undo is scoped to the recorded decisions. [Intake service](../lib/Service/CurationInboxService.php) |
| Extract from paths or filenames | A folder analysis freezes its rule, scope, upper item ID and cursor in `infer_jobs`. Per-book proposals go into `infer_results`. An `inference_batches` record freezes the reviewed selection. | Apply compares the preview to the live book. The applied snapshot supports conditional undo. Expiry removes old previews and evidence. [Extraction guide](extracting-metadata.md) |
| Apply a magazine naming rule | A `naming_runs` specification expands its seed chunks into per-book previews. The owner can exclude rows, approve the run and remember the rule. | The worker applies ready rows. An enabled rule consumes coalesced `naming_events` on future scans. Undo uses the saved evidence. [Naming service](../lib/Service/NamingRunService.php) |
| Look up a publication or shelf | The owner chooses a provider and initiates a search. Bulk jobs retain query, source identity, candidates, choices and per-book receipts. Shelf jobs freeze membership in chunks linked by `shelf_parent`. Instance-wide rate slots, budget windows and dispatch logs govern provider access. | Review the edition and fields, then apply to the catalogue. A later source or metadata change can prevent undo. An approved file patch has its own queue and verification outcome. [Bulk lookup](bulk-metadata-lookup.md) · [Provider queue](../lib/Service/ProviderFileQueue.php) |
| Organise selected books | `curation_jobs` freezes selected IDs and the change specification. A worker prepares one `curation_rows` record per book, with the old and proposed values. | Approval advances ready rows in bounded transactions. Conflict, pause, cancellation and completion remain visible. Conditional undo affects eligible applied rows. [Curation worker](../lib/Service/CurationJobService.php) |
| Compare duplicates | A manual job freezes book evidence and matching keys, then creates candidate pairs. The optional browsing index maintains terms and pair hints between manual runs. | Reviewers can keep both, dismiss the pair, or mark a preferred copy. Decisions are tied to the comparison evidence. Removing a book makes its frozen pairs unavailable. Other pairs remain reviewable until the job expires or is discarded. [Duplicate review](duplicate-review.md) |

## 5. Write or move files

**Metadata sync.** A bulk run freezes the selection and fields. Negative `file_sync_rows.item_id` values hold seed chunks until the worker expands them into book rows. The worker inspects the actual document and any eligible paired OPF. A reviewed bulk run waits for approval. The manual-edit and queued-edit paths can advance an eligible change automatically under the selected sync action or preference. Ambiguous destinations or conflicting values require review. [File-sync state transitions](../lib/Service/FileSyncRuns.php)

For eligible writable storage, the writer stages a candidate, retains the original in private appdata, rechecks source identity, permissions and revision, and verifies the resulting file. Each destination has recovery evidence. A paired write succeeds for the item after both destinations verify. Changed input can invalidate the preview, insufficient space can pause the run, and a partially written result can enter recovery. Restore checks the current file against the receipt before replacing it with the retained original. [Format and storage contract](metadata-storage.md#approved-catalogue-to-file-sync) · [Write-back service](../lib/Service/WriteBackService.php)

**Filing.** The owner previews a destination and the selected items. The worker identifies companions and collisions, then waits for review. An approved row reserves source and destination paths by account. The transfer records progress, verifies the destination, relinks the existing Library file row, and performs eligible source cleanup. Cross-mount copies can receive new Nextcloud node IDs while preserving the catalogue item. A failed cleanup remains distinguishable from a failed copy. Retry uses the saved checkpoints. [Filing jobs](../lib/Service/FilingJobs.php) · [Transfer and relinking](../lib/Service/FilingTransfer.php)

**PDF OCR.** An assessment or manual decision records text quality against the source node ID and ETag in `ocr_state`. Handoff tasks create a working copy and record the expected source, return and review information. A worker checks for the returned document at the scheduled time. The owner can keep a reviewed searchable copy or request replacement of an eligible source. Replacement rechecks the review token, source revision and metadata evidence and uses the write-back recovery path. A changed or unavailable result requires attention. [OCR workflow](pdf-ocr-workflow.md) · [Task transitions](../lib/Service/OcrWorkflow.php)

## 6. Share and read

1. The owner previews a named-user grant. A Files-backed shelf grant requires suitable existing Files access. A Library-only selected-book grant freezes the reviewed list membership into `share_books`. Later list edits do not expand that grant. Grant creation checks the shelf, recipient and reviewed selection again. [Grant service](../lib/Service/RootShareService.php)
2. For each shared catalogue view, cover, read or download, Library resolves the current grant and permitted file. The recipient’s star, workflow state and last-opened time are private overlays. A shelf path change, disable or removal triggers grant revocation. A revoked Library grant closes that route to the book. Independently granted Files access has its own lifetime. [Shared catalogue](../lib/Service/SharedCatalogue.php) · [Recipient preferences](../lib/Service/SharedBookPreferences.php)
3. Opening the reader resolves the current file and edition. A position save checks the expected generation for the reader, item and adapter. The accepted event becomes current, with up to twelve earlier position checkpoints. A stale device must reload before saving over a newer position. An edition change can leave older checkpoints available as history. Annotations store adapter-specific anchors. A linked Files note has its own document permissions. [Reading state](reading-state.md) · [Reader state store](../lib/Reader/ReadingStateStore.php)
4. OPDS and external reader connections authenticate through an account’s registered device and adapter. For KOReader, explicit pairing binds the external digest to a specific item, file, revision and grant. The observation table tracks a device’s last observed generation for the binding. Unpairing removes that binding and its observations. Clearing personal reading history, revoking device access and deleting a publication are distinct operations. [Device connections](../lib/Reader/ReaderConnections.php) · [KOReader sync](../lib/Reader/KoreaderSync.php)

## 7. Export, delete and recover

| Action | Persistent effect |
| --- | --- |
| Export or import corrected metadata | Export selected book metadata or sidecar representations. Import matches destination books and previews the proposed fields. This exchange requires existing destination publications. |
| Transfer curation data | A versioned portable job emits records by kind and source key. Restore stages the archive, validates and reviews matches, resolves dependencies and assigns destination IDs. Unmatched list entries can retain an unavailable title. Reader history restore additionally checks access and edition identity. Export waits for pending or failed author and series projections. Topic nodes, captions and broader links round-trip using destination identities. Edition membership, device credentials and publication binaries fall outside the archive. [Curation transfer](../lib/Service/CurationPortabilityService.php) · [Reader archive](reading-state.md#export-restore-and-clear-positions) |
| Mark for deletion | Set `items.marked_for_deletion_at`. Ordinary browsing hides the item, and the deletion review can clear the mark. |
| Confirm **Delete book** | Preview the actual source and possible companions. Confirmation rechecks identity, revision and permissions under lock. Delete through Files, retain shared sidecars, and remove an eligible empty parent only after the source deletion succeeds. Library marks the indexed file missing and records cleanup warnings if a later step fails. [File deletion service](../lib/Service/BookFileDeletionService.php) |
| Remove a catalogue item or shelf | The deletion service explicitly cleans up the affected catalogue rows and derived relationships. Shelf removal fences concurrent inserts and clears the affected owner’s scan journal. Source publications stay in Files. A retained receipt or unavailable list reference is resolved according to its own lifecycle. [Catalogue deletion service](../lib/Service/ItemDeletionService.php) |
| Remove an account | The deletion listener removes account-owned Library records, grants involving the account, reader state and devices, private portraits, write-back files and cover caches through their owning services. Nextcloud manages account and source-file lifecycles. [Cleanup service](../lib/Service/LibraryCleanupService.php) · [Account deletion listener](../lib/Listener/UserDeletedListener.php) |
| Restore an installation | Restore the matching app, database, config, appdata and publication storage from one consistent backup. Include external mounts that hold books. A rescan repopulates observations but cannot reconstruct private corrections, links, positions or undo receipts. [Backup and recovery](recovery.md) |

## Background processing and retention

The durable job row describes the work. Nextcloud’s background job system supplies execution. Scans have heartbeats, lookup and curation jobs have leases, and file operations have per-destination checkpoints. A periodic sweep recovers queued work. Maintenance prunes expired records in bounded steps. Filesystem writes and SQL commits have separate failure points, which is why the file workflows record what was staged, applied and verified. [Registered jobs](../appinfo/info.xml) · [Worker queue](../lib/Service/WorkerQueue.php) · [Maintenance](../lib/BackgroundJob/MaintenanceJob.php)

| Evidence | Retention behavior |
| --- | --- |
| Path inference and duplicate review | Prepared inference batches have a short review window. Apply or undo retains the batch for seven days. Folder analyses and manual duplicate snapshots expire after seven days. Saved duplicate decisions have a separate lifetime. |
| Provider review | Working lookup jobs normally have a 30-day window. An applied receipt can be retained in an archived job until 90 days after application. |
| Curation and history | Bulk curation jobs have a 90-day window. Item change history normally expires after 180 days. |
| Write-back originals | Ordinary retained originals expire after seven days. The expiry worker preserves jobs that still require writing or recovery and checks associated file-sync rows. |
| Reader position | The current position and its bounded history persist per account, book and adapter. Personal data clearing and account removal provide explicit cleanup paths. |

## Edition formats and managed shelves

An owner can link a second owned catalogue format from Book details. A link preserves each item’s source identity, grants and reader state. Applying a title or publisher correction checks the membership and revisions, then updates each linked item in one transaction. A concurrent change requires a fresh review. Unlinking retains the current per-item values. Deleting the final member removes the empty group. [Edition service](../lib/Service/EditionService.php)

A managed shelf tracks per-item observations in `shelf_sync`. A shelf’s filing rule and generation determine which convention applies. Discovery, preview, move and verification record progress before adopting the new location. [Managed shelf workflows](managed-shelves.md) · [Relationship lifecycles](relationship-lifecycles.md)
