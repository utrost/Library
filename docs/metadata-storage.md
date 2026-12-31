# Metadata Storage and Nextcloud Integration

The database stores the catalogue and its relationships. A catalogue edit can also queue a verified write to eligible source files. In 0.6.3, a managed shelf records catalogue and file observations per field and compares later revisions against that baseline. Reading positions, lists and notes stay attached to the Library book ID when its source is relinked. [Shelf sync behavior](managed-shelves.md) · [Database schema](database-schema.md#managed-shelf-sync)

The historical [metadata field audit](metadata-field-contract-audit.md) and [filing proposal](v0.2-metadata-and-filing.md) explain earlier design choices. The [author](v0.3-author-management.md) and [series](v0.3-series-management.md) guides describe identity relationships.

Library is file-first and Nextcloud-native, but the publication catalogue is richer than simple file properties. The storage model therefore deliberately separates file identity, catalogue metadata and Nextcloud-wide collaboration metadata.

## Principles

- Nextcloud Files remains the canonical storage for original publication files.
- Library references stable Nextcloud file IDs, not paths, as source-file identity.
- Library stores canonical publication metadata in its own app tables.
- Nextcloud system tags are used as a shared cross-archive classification layer.
- Nextcloud comments are exposed as file-level discussion/notes, not structured metadata.
- Nextcloud FilesMetadata can mirror selected Library summary fields later, but is not the primary catalogue database.
- Manifest and ZIP exports let you transfer catalogue values. Explicit publishing shelves write supported fields into the publication.

## Series and genre storage (alpha.15)

The nullable `library_items.series_name`, `series_number` and `genre` columns store the API fields `series`, `seriesNumber` and `genre`. Series and genre are limited to 255 Unicode characters; series position is text limited to 64 characters. Control characters and non-string values are rejected. Empty strings clear values. Leading zeros, decimals and labels remain intact.

These fields participate in manual editing, scanner-candidate review/reset, bulk edits and corrected-metadata JSON export/import. Partial imports preserve omitted fields; older editor requests that omit the new fields preserve them. New manual edits protect changed fields during rescans; older edited rows retain whole-item protection.

The original beta.2 migration added nullable columns without rewriting historical metadata. `publication` continues to hold legacy series/periodical data; no ambiguous automatic backfill is performed. Reviewed inference Apply/Undo is implemented, including ordered authors. The importer populates dedicated series fields from EPUB/OPF metadata as described below. In 0.3, account-private series identities and `seriesId` browsing are available; a dedicated genre identity/filter and automatic embedded genre import remain future work. The metadata pipeline revision for the beta.2 importer was `metadata-pipeline-v8`; later revisions are described in the [schema reference](database-schema.md). Source documents are never modified by these edits.

## Approved catalogue-to-file sync

A frozen selection owns a durable run and one result per item. The background worker stages and hashes the source, verifies the proposed metadata, rechecks access, file identity, catalogue values and revision, then applies the reviewed change under the existing write-back lock. On an explicit embedded shelf the book is the destination. On an unmigrated legacy two-way shelf, a write can include an eligible companion OPF. Receipts retain the destinations approved for that run after migration. An item succeeds when each approved destination verifies. An excluded destination retains its previous value. Receipts let a restarted worker recognize a completed installation. [Catalogue catch-up steps](managed-shelves.md#catch-up-earlier-catalogue-edits)

| Catalogue field | EPUB package OPF or eligible legacy sidecar OPF | PDF |
|---|---|---|
| Title, ordered authors, publisher, language, description, subjects, publication date | Dublin Core, creators in document order | Dublin Core XMP with ordered creators and dates |
| Identifiers | Add supported identifiers while retaining the package UID and existing identifiers | Add supported identifiers to XMP and retain existing values |
| Publication and printed issue | PRISM publicationName and number | Same PRISM properties in XMP |
| Cover-date wording, end date and collection position | Library coverDateLabel, coverDateEnd and collectionPosition properties | Same Library properties in XMP |

Dates retain their supplied precision. A printed issue such as `No. 064` stays distinct from collection position `67`. PRISM uses `http://prismstandard.org/namespaces/basic/2.0/` and the Library extension uses `https://github.com/utrost/Library/ns/metadata/1/`. The writer preserves unrelated XML and refuses structures it cannot safely edit.

EPUB inputs are limited to 128 MiB and eligible legacy companion OPFs to 2 MiB. The bulk PDF path accepts inputs up to 2 GiB and reserves up to 8 MiB for appended metadata. A verified result slightly over 2 GiB can still be compared for an unchanged repeat. The staged incremental update preserves the entire PDF input as a byte prefix and reopens the resulting document before applying it. Signed, encrypted and interactive-form PDFs are ineligible.

The `file_sync_backup_bytes` app setting controls the account budget and `file_sync_min_free_bytes` sets the filesystem reserve. Space checks cover both temporary staging and the appdata originals and candidates. If those share a filesystem, both are charged. A verified successful write releases the private candidate. Originals have seven-day expiry except where needed for unresolved recovery. File-sync receipts and outcomes are owner-scoped. Only the affected file paths are recorded for refresh.

### Disposable Nextcloud 34.0.6 measurements

Each row is one end-to-end local-storage trial on a generated PDF. Timings cover run creation/preview, approved apply plus verification, and conditional restore. The PHP peak excludes the PDF child, whose separate benchmark peaked at 75.1 MiB. Staging is the original plus candidate in temporary files. During apply the same pair can also occupy appdata until verification releases the candidate.

| PDF | Preview | Apply and verify | Restore | PHP peak | Temporary pair | Retained original |
|---|---:|---:|---:|---:|---:|---:|
| 128 MiB | 1.04 s | 2.89 s | 1.05 s | 38 MiB | 256 MiB + 804 B | 128 MiB |
| 512 MiB | 2.30 s | 8.28 s | 3.19 s | 38.5 MiB | 1 GiB + 804 B | 512 MiB |
| 1 GiB | 3.80 s | 16.17 s | 6.17 s | 38.5 MiB | 2 GiB + 806 B | 1 GiB |
| 2 GiB | 7.02 s | 32.96 s | 11.83 s | 38.5 MiB | 4 GiB + 806 B | 2 GiB |

The harness checks embedded re-import, zero-write repeat and SHA-256 restoration at each size. Timings include local storage contention and are illustrative. Reproduce in a disposable installation with `LIBRARY_FIXTURE_USER` set using `tests/integration/file-sync-large.php <MiB>`. The pair, failure and fresh-import fixtures are in `tests/integration/file-sync.php`.

## Embedded ebook metadata

An EPUB contains its own OPF package document. Library reads metadata from that document on embedded and legacy shelves. Explicit embedded shelf directions ignore external OPF files. Scans on unmigrated legacy shelves can also read an OPF stored beside the publication. Filename inference supplies missing values.

| Source field | Library field and behaviour |
| --- | --- |
| `dc:title`, repeated `dc:creator` | Title and ordered authors |
| Repeated `dc:subject` | Subjects; these do not automatically create Nextcloud system tags |
| `dc:description` | Description; HTML becomes plain text with paragraph breaks; the first nonempty value is used |
| `dc:language` | Language; the first nonempty value is used as supplied |
| `dc:publisher`, `dc:date` | Publisher and publication date |
| `calibre:series`, `calibre:series_index` | Series and part in series in the development importer |
| EPUB 3 `belongs-to-collection`, refined `collection-type=series`, `group-position` | Series and part in series in the development importer |

The new series importer also retains the legacy `publication` value for existing browsing. It preserves position text such as `1.0`; it does not invent a position when absent or import an orphan position without a series name. EPUB 3 positions must reference the same collection as the selected series. When both Calibre and EPUB 3 series declarations exist, the existing Calibre preference is retained and its position is used.

On a shelf that reads external OPFs, sidecar values take precedence over embedded values. Library checks for a same-basename `.opf` first, then for `metadata.opf`. If a sidecar changes the series name, an embedded position for the old series is discarded. If it names the same series and omits a position, the embedded position is retained. Manual Library corrections retain the existing rescan protection and can be compared with refreshed scanner candidates.

Multiple languages, combining repeated descriptions, Calibre custom columns and importing Calibre ratings remain outside this slice. Library personal ratings and notes retain their existing meaning. No database migration or source-file write is required for the series improvement.

### Developer library sample

A read-only inspection on 2026-10-13 used the first 40 EPUB catalogue records by item ID under the developer user's `english_fiction` path. All 40 files were readable and below the 32 MiB audit limit; 22 contained `calibre:*` metadata. This is a convenience sample from one folder, not a representative estimate of the entire library.

The installed `0.2.0-beta.1` catalogue contained descriptions for 32 books and 51 subjects across 18 books. Extractor description-presence and subject-count checks agreed with those catalogue values. Every file had one language entry. One file contained empty subject and description elements, which the importer correctly omitted. No sampled book had an OPF sidecar or repeated language/description entries.

Six books declared a series, stored only in the legacy publication field. Five also declared a position that the old importer omitted: `2`, `1.0`, `24`, `3.0`, and `1.0`. One further book declared an orphan position without a series name. These findings motivated the dedicated series mapping and position extraction above.

The importer has been deployed to developer Nextcloud 34.0.3. A targeted refresh of all 40 sampled records produced the expected series values with zero metadata warnings and unchanged source-file markers. Chromium verified all six series-bearing real books. Chromium and Firefox verified Calibre and EPUB 3 fixtures, manual corrections surviving re-extraction, and refreshed scanner candidates in an isolated account. The scheduled full refresh completed with zero scan errors and unchanged source markers and manual corrections. See beta.2 verification for the archive, warning counts and NC33–35 checks. The scheduler detects the extractor revision change and selects a full reconciliation; unchanged sources can then receive the new fields. The signed beta.1 archive remains unchanged.

## Three different metadata layers

### 1. Technical source-file metadata

Stored in `library_files` and refreshed by scans:

```text
id
user_id
root_id
file_id
cached_path
mime_type
extension
etag
mtime
size
metadata_input_fingerprint
metadata_extractor_revision
scan_status
scan_error
last_scanned_at
created_at
updated_at
```

This answers: which Nextcloud file backs this catalogue item?

Metadata extraction is best-effort. If a supported file is corrupt or a local extractor fails, Library keeps the file-index row, records `scan_status=metadata_error` plus a bounded safe `scan_error`, and still attempts a filename-derived catalogue item. User-facing diagnostics use stable codes and `libdiag-...` correlation IDs; raw exception text, SQLSTATE/table names, absolute paths and token-looking details stay in server-only logs or are sanitized from legacy persisted values before projection. A bad file should be diagnostic noise, not a root-scan stopper.

### 2. Library publication metadata

Stored in Library's own app tables, beginning with `library_items`:

```text
id
user_id
library_file_id
title
subtitle
publication_form / current column: publication_type
creators
authors_json
series_name
series_number
genre
publication / series-like grouping
publication_date
language
publisher
metadata_source
user_edited
protected_fields_json
field_sources
field_values
starred
last_opened_at
description
workflow_status
workflow_sort_rank (indexed order for reading-status browsing; 7 means Not set)
subjects_json
genres_json (historical subject data; copied and removed by the 0.3 forward migration)
classifications_json
personal_rating
cover_override_url
cover_override_data
cover_override_mime_type
cover_revision
needs_metadata
cover_review
no_publication
title_from_filename
no_description
weak_metadata
unreviewed_import
created_at
updated_at
```

This answers: what publication-like object should Library display? The current implementation also stores scanner field sources and scanner candidate values as JSON maps so user-edited rows can compare current values with refreshed scanner candidates and reset one field or the whole item when wanted. ISBN, ISSN, ASIN and GGKEY values live in the child `library_item_identifiers` table. Display spelling is preserved. ISBN/ISSN use checksum validation; ASIN accepts ten letters/digits and GGKEY accepts 1–64 letters, digits, `_` or `-`. GGKEY normalization preserves case through a hexadecimal search key. Search with `ASIN:value` or `GGKEY:value` when the scheme could be confused with ISBN; bare eight-digit source identifiers are never guessed as ISSNs. Invalid labelled values remain visible for review. Repeated subjects, classifications and Nextcloud tag facets are also projected into `library_item_facets` for exact filters and high-cardinality suggestions. Arbitrary catalogue text search is accelerated by `library_item_search_grams`, a materialized per-item gram table.

`protected_fields_json` is a nullable JSON list of publication field names and, when manually changed, `identifiers`. New edits record only fields whose canonical value changed. A subsequent scan refreshes unprotected values and derived indexes while preserving protected values. Resetting a field to its scanner candidate removes it from this list. For a book edited before this migration, NULL deliberately retains the previous whole-item rescan protection; no migration guesses which fields the user corrected. Inference Apply/Undo also uses whole-item protection until its snapshots track per-field ownership. Scanner candidates remain separate from canonical edits for review. Personal rating, stars and reading status do not protect publication metadata.

Subject and classification values submitted as separate editor chips remain separate JSON values, including names containing commas. Legacy text input uses semicolon or newline separators. Valid multi-language source codes are stored in the same semicolon convention as the editor; catalogue language links match complete codes case-insensitively. The current exact-token language predicate needs a populated-library performance measurement before release. Source documents are not rewritten.

`publication_type` is the current implementation column name. The product language should move toward `publication_form` because this field describes the form of the publication, not the binary file format.

### 3. Nextcloud-wide collaboration metadata

Surfaced from Nextcloud APIs for the primary source file:

```text
system tags
comments
```

This answers: how does this file relate to wider Nextcloud interests, projects and collections?

Examples of good system tags:

```text
photography
simiono
camera-repair
manuals
music
piano
project-library
needs-metadata
reference
```

Tags should connect things across Nextcloud. They should not replace structured fields such as title, creator, issue number, date, language or identifier.

## Recommended v0.1 behaviour

For each Library item, show:

```text
Catalogue metadata
  title, form/type, publication, creators, date, language, publisher

Source file
  path, file id, format/mimetype, scan status

Nextcloud tags
  system tags currently assigned to the primary source file

Comments
  recent file-level Nextcloud comments as notes/discussion
```

The first integration slices read and display existing system tags and recent comments. Library can also add an existing or newly created user-visible/assignable system tag to the primary source file, remove an assigned visible/assignable tag from that source file, and add a plain Nextcloud file comment as a file-level note.

## Future canonical schema direction

The current `library_items` table is intentionally simple. The durable direction is:

```text
library_files
  technical file identity/index

library_items
  canonical publication item, one primary file in v0.1

library_item_creators
  repeated creator names with roles and order

library_item_identifiers
  isbn, issn, doi, catalogue numbers, manual numbers, etc.

library_item_tags
  optional Library-native tags/categories if system tags are not enough

library_extracted_metadata
  raw/candidate metadata with source and extractor version
```

Format adapters such as EPUB, PDF and CBZ must map into this general model. EPUB package OPF, standalone OPF files, PDF document metadata, ComicInfo.xml and filename/folder inference are candidate sources, not separate catalogue schemas.

The first local extraction slice maps EPUB package OPF (`metadata_source=epub-opf`), standalone OPF (`metadata_source=opf`) and basic PDF info dictionary fields (`metadata_source=pdf-info`) into the same `library_items` columns. PDF remains conservatively `other` unless stronger evidence says otherwise.

On shelves that still use legacy OPF discovery, a publication such as `Camera_1957_04.pdf` can read from `Camera_1957_04.opf` or the folder’s `metadata.opf`. Sidecar metadata is marked `metadata_source=sidecar-opf`; sidecar values override embedded/PDF candidates while still respecting Library's existing user-edit precedence. Companion OPF files are not indexed as separate catalogue items when they accompany a primary PDF/EPUB/CBZ; rescans clean up stale sidecar OPF catalogue rows by marking the file index row `scan_status=sidecar` and removing scanner-created catalogue items. The conservative exception is that manually edited OPF sidecar items stay visible as standalone records instead of being silently hidden or deleted; a later merge/migration workflow can adopt those corrections into the primary publication item deliberately. In this legacy workflow, standalone OPF files can still be indexed as metadata records.

## Nextcloud FilesMetadata mirror

Nextcloud 34 exposes `OCP\FilesMetadata\IFilesMetadataManager`. Library may later mirror a compact summary such as:

```text
library-title
library-form
library-year
library-tags
library-item-id
```

That mirror is useful for WebDAV/search/app integration, but Library's own normalized tables remain authoritative.

## Sidecars/export/import preview

File-first portability matters, but v0.1 should not write sidecars by default. The current app can export user-edited corrected metadata as side-effect-free JSON, preview/apply that export against matched existing catalogue rows, map corrected rows to proposed `.library.json` paths through a sidecar manifest, accept that sidecar manifest or one individual `.library.json` sidecar object as an import source for matched scanned items, and download those proposed JSON files as a sidecar ZIP archive. These export/import paths remain side-effect-free for source folders. A later write-back feature can create reviewable files such as OPF or `.library.json` sidecars beside source publications.

```text
.Library/metadata.json
```

or per-file sidecars if the user explicitly opts in. Writing OPF/JSON sidecars into source folders and reconstructing a catalogue in a fresh install remain future work.

## Filename and folder parsing

Real magazine and comic archives often have no OPF/ComicInfo metadata, or the metadata appears only in scanner-friendly file and folder names. Library therefore treats filename/folder parsing as a first-class low-precedence metadata source (`metadata_source=filename-pattern`). It currently recognizes conservative patterns such as:

```text
Camera 1957-04.pdf
The New Yorker - 2023-11-20.pdf
c't 2024-17.pdf
Aperture No. 251 Spring 2023.pdf
Tintin 010 - The Shooting Star.cbz
Camera/1957/04.pdf
```

Filename/folder candidates may populate `publication`, `title`, `subtitle`, `publication_date` and `publication_type` (`magazine` for periodical-like date/issue patterns, `comic` for numbered CBZ title patterns). Embedded PDF/EPUB/ComicInfo metadata and OPF sidecars still override filename-derived candidates, and user-edited Library metadata still overrides all scanner candidates on rescan.

## Real-world-ish metadata fixture matrix

The extractor hardening track preserves a small real-world-ish metadata fixture matrix. It covers EPUB with sparse OPF metadata, PDF with missing or encoded Info fields, CBZ without ComicInfo.xml, nested ComicInfo.xml, and sidecar OPF collisions. These cases should produce best-effort filename or embedded candidates, not scanner aborts, and failures should surface through `metadata_error`/`scan_error` diagnostics.

## Inference approval batches (alpha.17)

`library_inference_batches` stores user-owned immutable proposals, before/after metadata snapshots, original source-file identity/content markers, rule context and batch status. IDs are random 128-bit values; every operation also checks session ownership. Public replies expose only reviewed fields and paths after live access checks, never the internal full snapshots.

Apply/Undo lock the batch and target metadata rows in a transaction, recheck exact snapshots, and update selected columns plus provenance through ItemService. Search, facets and review flags are refreshed in the same transaction. MySQL/PostgreSQL use the public Nextcloud row-lock API introduced in 33; SQLite claims a write lock before reading. Apply/Undo has developer MariaDB/NC34 evidence and the alpha.23 disposable NC33–35 matrix; PostgreSQL runtime evidence remains pending.

Prepared reviews expire after 30 minutes. Apply/Undo transitions retain history for seven days; history/prepare requests remove expired rows for the current user. A registered five-minute maintenance job deletes at most 500 globally expired rows per run, using the expiry index and rechecking the expiry in each delete so concurrent transitions are retained. The limit is 100 unexpired batches per user, 40 books per batch, and 256 KiB per prepared payload. After-snapshots increase the applied payload size. Physical deletion follows the configured Nextcloud background runner; expiry authorization is enforced immediately. `UserDeletedEvent` removes all user-owned Library tables, list entries through list ownership, app preferences and queued scans for that user. It preserves other users and does not delete source documents itself.

Author Apply accepts validated ordered arrays in `library_items.authors_json`, with a compatible display in `creators`. Both columns and author facets are restored by Undo. Names are trimmed and exact duplicates removed without changing their order or splitting punctuation. Limits are 32 names, 255 Unicode characters each and 1,024 characters in the combined display. Subjects are accepted as one explicit label. Approval context is supplied by the user's client and retained as provenance; the server validates field values, access and snapshots, rather than re-running the browser parser.

### Author migration and indexing

`authors_json` is nullable for unmigrated rows. New EPUB/OPF scans retain ordered creator nodes; canonical arrays survive import, edits and scanner resets. `field_values.authors` retains the scanner's structured candidate while the existing creators provenance remains authoritative. Legacy rows are backfilled in transactions of one item, at most 200 per maintenance run, replacing only creator facets. Other metadata, provenance, facet types and search grams are retained. Unknown/manual legacy conventions are opaque; untouched trusted extractor output uses the established semicolon convention. Oversized invalid legacy names retain their creator text for manual correction.

Author filters merge indexed individual identities and compatible full-field matches. Up to 500 distinct candidates use an inline ID set; larger sets use complete indexed subqueries, with no truncation or duplicate books. Suggestions remain bounded and respect the current filters. Author pages, pagination and saved filters use the same predicate.

Adding structured author snapshots invalidates previously prepared reviews whose older snapshots lack that column. Reload the sample and review again; historical batches remain subject to the existing conservative stale checks.


## Whole-folder inference analysis (alpha.18)

`library_infer_jobs` stores owner, root, frozen folder/file identities and rule definition, initial count/highest item ID, cursor/progress, result byte count, status and seven-day expiry. `library_infer_results` stores one immutable proposal/revision per job/item, with owner and status indexes for pages/filters. Public responses omit internal assignment file IDs.

`InferenceParser` executes bounded advanced/guided rules with browser-preview semantics, including explicit ordered authors and deepest-folder precedence. PHP/JavaScript parity has 518 vectors. Analysis snapshots saved folder assignments on the server, never trusts client-supplied assignment availability, and revalidates live assignment identities for each worker slice. It does not mutate catalogue rows, indexes or source documents.

`InferenceAnalysisJob` processes at most 40 items/eight seconds per invocation and queues a continuation with its cursor. Owner-authorized CSRF-protected advancement while the page is open processes at most 20 items/eight seconds. One scope query supplies each slice. Per-item job-row locking serializes overlapping invocations and cancellation; SQLite claims its database write lock. Results commit with their cursor, avoiding duplicates after retry. New item IDs beyond the start boundary are excluded. File identity/location/access is checked before parsing and again before saved results are disclosed; changed revisions become unavailable for selection. Existing approval batches independently reject stale Apply/Undo.

Quota: five unexpired jobs/account; 100,000 initially indexed books/job; saved definition up to 512 KiB; each result at most 64 KiB and all results at most 64 MiB/job. Storage-limit stops are explicitly partial. Analysis expires after seven days; the five-minute maintenance job selects up to five expired jobs and deletes at most 400 result rows/job/run before deleting their empty parent. Account deletion also removes analysis tables and queued analysis arguments. Discard removes analysis results, preserving independently applied metadata and approval history.

Apply remains an explicit review of at most 40 books/256 KiB per atomic batch. Its provenance context references the analysis ID; it does not need to copy a potentially large folder-rule registry into every approval. There is no automatic or global multi-page Apply. Large-library HTTP/SQL measurements and the renewed NC33–35 matrix are recorded in the alpha.23 report. A complete 100k-book analysis and PostgreSQL runtime integration remain unverified.

Deployment note: stop/restart long-running Nextcloud job workers when replacing application PHP classes. The developer instance had a worker running for two days with old Library methods; restarting its container resolved mixed-version worker failures. Fresh worker and browser runs then passed.


## Other implemented storage

- Curated genres use account-owned identities, book links, source candidate evidence and account-wide mapping decisions. The source `genre` value and subjects remain separate metadata. Accepting a candidate applies a curated link without changing files; deliberately removed links are not recreated by rescan. See [genre management](v0.3-genre-management.md).
- Language review retains the source value in metadata provenance on new scans, normalizes clear names/codes to canonical catalogue codes, and stores ambiguous per-book evidence plus account-wide decisions. Approved mappings protect only the corrected language field; source files remain untouched. See [language review](v0.3-language-review.md).
- Private lists use `library_lists` and `library_list_entries`; names, descriptions, order and per-book notes are app-owned and user-scoped through the list owner. They are distinct from `library_saved_collections`, which stores saved filters.
- Manual duplicate scans use five `library_dup_*` job/snapshot/key/pair/choice tables. Optional browsing suggestions use four separate index/state/term/hint tables. These store comparison evidence and review choices; they do not delete or merge source publications. Alpha.24 batches worker SQL while retaining live access/revision checks. See [duplicate review](duplicate-review.md).
- `library_scan_schedule` stores per-account automatic-scan intervals, due times and the last dispatched scan job. The scan history and counters remain in `library_scan_jobs`; reliable execution depends on Nextcloud Cron.
- `library_thumbnail_users` tracks cache owners after root removal. Private thumbnail bytes live in Nextcloud appdata, not in this registry table or source folders. Cache keys include source revisions; administrator budgets and expiry maintenance bound storage.
- Guided rules, advanced patterns and folder assignments live in per-user app preferences; they do not have dedicated schema tables. Administrator thumbnail settings use app configuration.

See the [schema inventory](database-schema.md), [automatic scans](automatic-scans.md), [metadata extraction guide](extracting-metadata.md) and [performance runbook](https://github.com/utrost/Library/blob/aa9e1a1e502290cb869e7f3c81ae850474007f6a/docs/performance-benchmarking.md) for details.


## Invalid extracted authors (alpha.25)

Source authors that exceed the supported limits or contain invalid values are omitted from scanner reset candidates and flagged with `metadata_authors_invalid`. Other valid fields can refresh; existing accepted authors and user corrections remain intact. Manual/import validation stays strict. Correcting the source author field clears the warning on rescan. The pipeline revision is v6. See the acceptance report.

## Scanner index fingerprint (alpha.26)

`library_items.scanner_index_hash` is an internal nullable string(64), added by `Version000200Date20260927160000`. It tracks canonical inputs and the derived-index generator revision. Matching fingerprints avoid facet, search, identifier and duplicate-index rewrites. A NULL legacy marker is established only after comparing stored index contents; stale/missing contents rebuild. Explicit index repair invalidates the marker. Missing-file transitions and generator-revision changes force rebuilding.

Scanner parsing happens before a short owner-scoped transaction; canonical updates, derived indexes and the marker commit together. Failed derived writes roll back the whole refresh. Manual corrections remain protected. The marker is excluded from public catalogue exports. See measurements and repeat commands.

## Scalar validation and warning caching (alpha.27)

Scanner pipeline v7 validates scalar metadata against database field limits before persistence. Invalid extracted fields are isolated; prior accepted values and user corrections survive. Complete rejected UTF-8 proposals are retained up to 8 KiB per field within a 60,000-byte proposal JSON limit; `field_values.rejectedFields` records affected names. Reset and batch-edit paths enforce the same limits. Review disables unsafe acceptance/reset actions with hover help.

Recognized deterministic warnings can reuse a stable source/sidecar fingerprint after successful item persistence. Their Review status and diagnostic remain visible. Explicit Retry, changed sources/sidecars/paths or pipeline revisions, and missing items invalidate caching; transient failures are retried. `library_scan_jobs.cached_warning_skips` exposes the number reused. Unchanged indexed v6 records can adopt v7 only after their saved scalar proposals pass validation. See measured verification.

## Incremental scan journal (alpha.28)

`library_scan_changes` stores owner-scoped, hashed file/directory targets and a monotone generation per target. Repeated Nextcloud node events coalesce. The scheduled worker snapshots target generations before scanning and deletes only matching generations after the scan job completes successfully. Later events, failed jobs and cancellations retain their entries. `library_scan_schedule` holds the last complete full-scan time, metadata/index revision and enabled-root digest. A first full pass, changed root/revision or seven-day age triggers full reconciliation. Manual full scans remain available. See [automatic scans](automatic-scans.md) and verification.
