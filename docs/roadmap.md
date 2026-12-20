# Library Roadmap

**Current stable release: 0.6.2.** See the [stable release and acceptance record](https://github.com/utrost/Library/releases/tag/v0.6.2).

**Implemented on main since 0.6.2.** Managed shelves support two-way metadata reconciliation, destination filing conventions, direct-disk refresh controls and content-based recovery of moved books. The external-edit and relink changes were verified locally on disposable Nextcloud 34.0.4. [Workflow and limits](managed-shelves.md) · [Verification record](managed-shelf-verification.md#external-edits-and-moved-books)

**Earlier release milestones.** The signed 0.3.0 package passed its NC33–35 certification and shipped on the Stable channel. The 0.4.0-alpha.9 developer build added Incoming review, scan reports and edition comparison. [0.3 verification](release-verification.md) · [0.4 implementation ledger](0.4-implementation-status.md) · [Alpha.9 deployment record](ux-alpha9-verification.md)

Previous deployment checkpoint: signed **0.3.0-alpha.36** added the mixed filename/path worklist. Its verification and deployment record remains historical; those features are retained in stable 0.3.0.

Prior checkpoint: alpha.32 introduced the first UI consistency pass. Its verification record is retained as historical evidence; those features are retained in stable 0.3.0.

Alpha.31 introduced confirmed book-file deletion with shared-OPF protection and empty-folder cleanup, retained in alpha.32. Historical verification: alpha.31 record.

Alpha.30 adds a shared compact browser for Authors, Series and Genres, with displayed-name sorting, bounded book previews and genre pagination. One additive index supports ordering; no author identities or book values change. Alpha.30 is a historical browser checkpoint; its features are retained in alpha.32. Verification and deployment status: alpha.30 record.

Alpha.29 fixes selective content-search performance and surname searches in the **Author** filter. See the search verification record. The alpha.29 search verification is historical and remains covered by alpha.30 regression checks; that search change required no migration.

Alpha.28 adds direct destination-author typeahead for merge/reassign, starting after three letters and offering creation after an empty search. See the alpha.28 verification record. The alpha.28 deployment is historical; those features are retained in stable 0.3.0.

Pre-release architecture: [review](pre-release-architecture-review.md) and [implementation/acceptance plan](pre-release-architecture-plan.md). Account isolation, atomic editing, deletion, authority and recovery contracts, declared database engines, schema parity checks and paged change-journal processing are merged. Disposable NC34 acceptance and the nine-combination fresh database matrix passed for the earlier candidate. The signed alpha.9 fresh and upgrade matrix passed on NC33–35. The alpha.11 populated NC34 deployment is complete; owner acceptance remains.

Status: **0.3.0** is available in the App Store Stable channel. The preserved private **0.2.0-beta.3** package remains an upgrade-test baseline.

Last updated: 2026-12-12

## Current implementation expansion

The user approved the remaining 0.4 work plus classification pickers, optional genre hierarchy/starter vocabulary and explicit in-file metadata write-back. Signed alpha.9 includes these first slices, the Nextcloud integrations and DNB/Library of Congress lookup on developer NC34; focused delivery checks pass, with broader functional and release acceptance still open. See the [scope ledger](0.4-implementation-status.md) and [source contract](curation-alpha6.md). New Arabic translation/UI work is excluded.

The earlier blanket source-write deferral below is historical. The current boundary permits **separately reviewed EPUB 2/3 metadata write-back on writable local filesystem storage**, with retained originals and guarded recovery. Remote/encrypted source writes are refused before opening a writable stream; Library-only editing remains available. Ordinary metadata Save and scans remain Library-only. Adjacent OPF/JSON, PDF and comic-archive write-back remain outside this implementation.

## Product direction

Direction approved for roadmap planning on 2026-10-20: grow Library into a personal reading and knowledge environment that helps people organise what they own, choose what to read, resume reading and recover what they learned. Nextcloud Files remains canonical storage; accepted corrections, provenance and personal activity must remain private and recoverable.

The release themes below guide sequencing. They are not delivery dates or claims that future features exist. **Target scope** is the intended release core; **experimental** work can ship separately or move later without blocking that core. Detailed outcomes and acceptance criteria live in the [post-v0.1 roadmap](post-v0.1-roadmap.md#current-direction--2026-11-05).

| Release | Theme | Target scope | Experimental or optional scope |
| --- | --- | --- | --- |
| **0.3** | Reliable personal catalogue | Finish acceptance and release certification for the existing catalogue, editor, author/series/genre organisation, scans, lists and deletion. The reversible **To delete** state for read-only mounts is deployed in alpha.38. | Freeze feature expansion until release gates close. |
| **0.4 prereleases** | Enrich and share | **Improve book details** with optional provider adapters and reviewable evidence; a first read-only, named-user shared-library slice; complete Library export/restore; bulk organisation; incoming-books and cleanup inbox with visible change history; useful Home and library-health dashboards. | Citation export after metadata completion is reliable; bounded front-matter/OCR/LLM extraction; a narrow reader progress/resume bridge. |
| **0.5 next stable** | Read and remember | Built-in EPUB reading and cross-device resume, authenticated OPDS, device settings, KOReader sync, Continue reading and portable personal activity. | EPUB Viewer uses Files handoff. Moon+ supports tested OPDS acquisition. Moon+ WebDAV progress and BOOX NeoReader locations have no verified Library adapter. Highlights, reading notes and insights have separate follow-up issues. |
| **0.6** | Explore your knowledge | Article/chapter discovery; optional full-text and semantic discovery, questions grounded in cited passages, reading paths and connections between books, highlights and notes. | Broader synthesis and personal recommendations, subject to corpus coverage, retrieval quality, permissions and resource limits. |

**0.5 reader delivery (2026-12-10).** The development build opens owned and shared reflowable EPUBs, saves an individual passage and restores it on a second device. The client matrix records the tested versions and access paths for KOReader, Foliate, Moon+ and the optional Nextcloud EPUB Viewer. PDF and comic page reading, research tools, offline use and RustReader interchange follow the EPUB milestone. The published stable release and signed candidates have their own acceptance records. [Built-in reader roadmap](built-in-reader-roadmap.md) · [Client compatibility](reader-device-compatibility.md) · [Integrated reader acceptance](reader-accessibility.md#integrated-reading-journey)

**First post-release feature slice:** one-book **Improve book details**. Start with existing metadata and identifiers, consult optional Google Books/Open Library adapters, preview field-level suggestions with evidence, and apply only accepted changes. Follow with bounded batch execution. Provider availability and terms must be checked during implementation; Goodreads and Amazon are optional investigations, not dependencies.

**0.4 organising workflow:** new files arrive → identify books → review possible duplicates → complete metadata → organise → browse. The inbox connects these steps, retains decisions when paused and records accepted changes in a visible history. Reuse existing review surfaces rather than introducing a separate destination for every capability. These additions are assigned to 0.4 and later; 0.3 remains limited to acceptance fixes and release readiness.

**Foundation before edition grouping:** distinguish work, edition, file and personal activity through a reviewed design and additive migrations. Preserve existing file IDs, relationships and corrections. Progress remains tied to a specific file/version until a verified mapping exists; no automatic cross-edition position conversion or destructive duplicate consolidation.

**Read-only sharing:** 0.4 includes the first owner-controlled grant of one Library shelf to a named Nextcloud user, with either existing read-only Files access or a fixed list of selected books served through Library. Selected-book grants require current owner read/share permission and core sharing policy; supported formats can also open in the built-in Library reader. Shared corrections, groups, public links and admin-managed roots remain later work. Sharing is not a prerequisite for reader integration.

**Nextcloud integration across releases:** stage book-linked Notes/Text documents, Unified Search, Smart Picker/link previews and a native Nextcloud Dashboard widget in 0.4; track highlights and passage links to notes as optional follow-ups after the 0.5 core; explore permission-aware links to Collectives and knowledge retrieval in 0.6. These are optional, independently deliverable integration slices, not a requirement to install every companion app. Notes remain user-owned documents with one authoritative copy; Library owns book/note relationships and reading anchors. Existing list notes and file comments retain their current meaning. See the [integration track](post-v0.1-roadmap.md#nextcloud-integration-across-releases).

### 0.5 stable release and carried-forward acceptance

The [0.4 implementation ledger](0.4-implementation-status.md) records the enrichment, sharing and curation work carried into the 0.5 line. The stable release decision supersedes the 0.4 delivery and release-preparation trackers ([#220](https://github.com/utrost/Library/issues/220), [#231](https://github.com/utrost/Library/issues/231)). Open acceptance remains with the feature issues. Reader integration delivery is recorded in [#235](https://github.com/utrost/Library/issues/235).

- Metadata lookup and batch review are tracked in [#179](https://github.com/utrost/Library/issues/179) and [#186](https://github.com/utrost/Library/issues/186). Provider policy, edition selection, signed-package acceptance and batch verification remain in [#181](https://github.com/utrost/Library/issues/181), [#183](https://github.com/utrost/Library/issues/183), [#187](https://github.com/utrost/Library/issues/187) and [#211](https://github.com/utrost/Library/issues/211).
- RC5 handles current LoC Folio records, honours the Google Books response cache lifetime, retains accepted provider attribution after rescans and supports grouped catalogue Undo. The [lookup handbook](bulk-metadata-lookup.md) describes the workflow, and the [signed RC5 verification](bulk-metadata-lookup-refinements.md#signed-rc5-acceptance) records the focused acceptance checks. The [provider contract](metadata-provider-contract.md) records the remaining policy review for saved Google Books suggestions and receipts.
- The read-only sharing implementation and deployment are tracked in [#180](https://github.com/utrost/Library/issues/180). See the [installed multi-user checks and signed-package certification](https://github.com/utrost/Library/issues/194) and the [legacy Files-share recovery results](https://github.com/utrost/Library/issues/197).
- Curation archive capacity and reviewed restore passed acceptance with the [signed 0.5.1 indexing check](https://github.com/utrost/Library/issues/221#issuecomment-7727043008). See [bulk organisation #222](https://github.com/utrost/Library/issues/222), [Incoming #223](https://github.com/utrost/Library/issues/223) and [change history #224](https://github.com/utrost/Library/issues/224) for their acceptance records.

Before Store promotion, certify the exact signed archive, including fresh installs, direct upgrades from 0.3.0 and recovery. Use the same candidate for the [public pilot](https://github.com/utrost/Library/issues/47), [manual screen-reader pass](https://github.com/utrost/Library/issues/48) and [listing screenshots](https://github.com/utrost/Library/issues/44). Review the [Snap enablement report](https://github.com/utrost/Library/issues/253) as part of the promotion decision. The [signed RC3 verification](0.5.0-rc.3-verification.md) records the completed checks for that candidate.

### Historical 0.3 release gates (completed release; retained for context)

The published stable 0.3.0 verification supersedes this pre-release checklist. It is retained as historical planning, not as outstanding 0.4 work:

- Commit the current documentation/test maintenance and close or explicitly retire unique legacy diagnostic coverage gaps; see the [maintenance audit](testing-maintenance-audit-2026-10-20.md).
- Build, sign and audit one final candidate from committed source. Certify that exact archive on NC33–35 fresh and upgraded installations, with current schema and critical-operation checks across the declared SQLite, MariaDB and PostgreSQL engines.
- Rehearse current-schema backup/restore and interrupted scan, backfill and queued-operation recovery. Corrected-metadata export remains partial until the complete export feature lands; retain the [full-instance recovery contract](recovery.md).
- Complete independent first-use and owner acceptance, including keyboard/mobile use, reader availability, account isolation, stale edits, read-only/revoked file access and disposable deletion failures.
- Repeat the populated-library cold/warm performance baseline, including broad searches and concurrent scanning; refresh public Gutenberg screenshots, listing text and supported limitations.
- Publish the accepted release assets and verify installation through the App Store. Earlier alpha evidence does not certify a later archive.

These are acceptance gates, not newly discovered implementation defects. The [App Store checklist](app-store-readiness.md) and [human handbook](human-test-handbook.md#current-03-human-cases) retain the operational detail.

## Historical 0.3 development track

| Area | State | Next decision or work |
| --- | --- | --- |
| Author identities | Directory, profile, portrait/bio, source-preserving edits, reassignment, merge, changed-import review and durable 501–5,000-book background merge/Undo landed through alpha.8. General search now checks linked preferred/sort names in the deployed alpha.11 package. | Human UX acceptance; author-name search is measured in alpha.29 (about 0.49 s backend for an author-name sample); finish or explicitly defer canonical sorting and interruption/concurrency coverage. |
| Series identities | Directory, selected-book moves, whole and empty-series merges, future-import redirects, changed-import review and conditional Undo landed in alpha.9. | Human UX acceptance; multiple series per book, nonnumeric part ordering and large background merges are later decisions. |
| Other entities | Identifiers have dedicated records. Alpha.12 adds curated genre identities. Alpha.16 adds [reversible publisher/subject spelling mappings](metadata-value-mappings.md) while keeping source values and indexed facets. Languages and publishers remain metadata fields. | Owner acceptance of mapping preview, grouped filters, undo and source fidelity on NC34; exact-package NC33–35 matrix. Add shared subject or publisher identities only when real data shows a need for dedicated pages and merge operations. |
| Language quality | Alpha.14 normalizes clear imported language names and codes, preserves the source text, and offers account-wide review for unresolved values such as `3ng` or `en-en`. The existing per-book multi-language picker remains. | Review the [language workflow](v0.3-language-review.md) on NC34, measure exact-token filter cost on the populated library, then run the exact-package NC33–35 matrix. |
| Metadata field contract | [Source-to-discovery audit](metadata-field-contract-audit.md) covers every editable book field. The comma-preserving editor path, exact-token language filter, CBZ series/creator mapping and field-level protection for new edits are deployed in alpha.11. Older edited books retain whole-item protection. | Complete human editor/scanner acceptance and measure the language predicate and full v11 re-extraction on the populated library before App Store submission. |
| Item details | Catalogue and list links now open the modern full-details view; the old direct URL remains a bookmark fallback. Alpha.25 includes the unified editor and persistent Save/Discard actions; deployment evidence is linked above. The earlier signed alpha.9 candidate passed the 40-book NC33–35 fresh and upgrade GUI matrix. | Complete H03-10 human editing and cover acceptance and run the final 0.3 exact-package version matrix. |
| Reader handoff | Open uses the live Nextcloud file ID or resolves the saved path after external-storage ID changes. Reader links open in a new tab. The developer instance's 27 stale IDs were relinked in place. Scan-time exact-path reconciliation is deployed, including reading-list guards. | Verify full and incremental scans after mount loss/recovery in the disposable matrix; the scan code has passed package checks but still needs this mount-recovery scenario. Existing duplicate rows from earlier scans need separate review. |
| App Store | A signed alpha.9 candidate passed fresh and upgraded NC33–35 package checks with the Gutenberg fixture. | Complete populated-instance and owner acceptance, refresh listing evidence, then build the final versioned release from a committed tree. |

Current feature behavior: [author management](v0.3-author-management.md), [series management](v0.3-series-management.md), alpha.9 verification. Human acceptance cases are in the [test handbook](human-test-handbook.md#current-03-human-cases).

Companion documents: [Product concept](product-concept.md), [User and admin guide](user-guide.md), [UX concept and user stories](ux-concept.md), [Personal top features](personal-top-features.md), [Usefulness and UX feature list](usefulness-and-ux-feature-list.md), [v0.1 technical specification draft](v0.1-technical-spec.md), [Metadata storage and Nextcloud integration](metadata-storage.md), [Reader compatibility](reader-compatibility.md), [Scale pilot guide](scale-pilot.md)

## Measured performance work — 2026-09-27

Alpha.22 implementation and limits: measured fixes. Alpha.23 adds bounded scan pages, additional batching, covering indexes for direct page jumps, and administrator thumbnail quotas/retention. See alpha.23 verification. Alpha.24 reduces duplicate SQL and catalogue translation CPU; see developer NC34 measurements.

Baseline and rerun instructions: 84k-book audit, [benchmark runbook](performance-benchmarking.md).

- [x] Measure real HTTP/SQL, browser surfaces, scans, jobs and disposable standard processes; retain reusable scripts and evidence.
- [x] P0: recover stale scan workers so daily scans cannot defer indefinitely; fix author-facet uniqueness collisions in maintenance/scanning.
- [x] P1: reduce deferred hydration/facet costs; optimize empty missing status queries and deep pagination.
- [x] P1: batch search-index writes and bound cover download/render cost.
- [x] Batch catalogue identifier reads while retaining user scoping.
- [x] Implement bounded scan working sets, batched facets/observations/inference reads, faster direct page jumps, administrator thumbnail budgets and expired-entry cleanup; acceptance measurements are recorded in the alpha.23 report.
- [x] Reduce manual duplicate SQL and catalogue translation CPU; developer NC34 measurements and repeatable checks are recorded in the alpha.24 report.
- [x] Reuse valid scanner indexes, commit each metadata refresh atomically, and remove redundant metadata reads; verify the full ordinary publication scheduled run in 50 minutes with source/manual-correction integrity retained; see alpha.26 measurements.
- [x] Handle exceptional embedded author values as field-level Review issues without blocking other valid metadata; alpha.25 retains accepted authors and passes field-isolation/recovery checks.
- [x] Complete and verify the full real-library scheduled scan: publication files, seven roots, zero root failures, preserved source markers and user corrections; see alpha.25 acceptance.
- [ ] Evaluate database buffer-pool sizing and concurrency under representative production load; optimize remaining transactional/access reads only with measured evidence.

## Historical v0.1 beta progress snapshot

- [x] Personal roots, scanning, metadata extraction/editing, catalogue/search, shelves and collections, Review, covers, and file handoff form the beta product baseline.
- [x] Local release gate, package audit, unsigned archive, and local source commit/tag `v0.1.0-beta.1` are complete.
- [x] The exact beta archive passed all 9 main Playwright smoke executions with 40 English Gutenberg books on Nextcloud 33.0.9, 34.0.4 and 35.0.0; see the final compatibility assessment.
- [x] The signing key and CSR were generated privately; [certificate request PR #1268](https://github.com/nextcloud/app-certificate-requests/pull/1268) was merged on 2026-09-29.
- [ ] Publish the beta source branch/tag, run hosted CI on the exact commit, and prepare the public GitHub prerelease.
- [ ] Receive the certificate, build and audit the signed archive, and submit the beta to the Nextcloud App Store.
- [ ] Finalize listing screenshots and author/contact presentation; run manual assistive-technology and representative mixed-library acceptance before calling `0.1.0` stable.

## Roadmap stance

Library should become useful in small, vertical slices. Each phase should leave the app installable and smoke-testable on a real Nextcloud instance.

Delivery remains incremental as the product ambition grows:

- Nextcloud Files remains the source of truth.
- Library starts with catalogue and reader handoff; deeper reading integration follows the 0.4–0.5 capability and maintenance decisions above.
- Per-user behaviour comes before shared/global library management.
- External metadata and bounded OCR/LLM extraction enter the 0.4 plan. They remain optional and are not prerequisites for 0.3 or basic catalogue use. OPDS and supported reader/device synchronization now belong to the 0.5 integration track; see #235.
- Nextcloud system tags are the preferred cross-archive classification layer for interests, projects, collections and statuses.

## Historical v0.1 baseline

Filename and folder names remain searchable for sparse PDFs/comics, alongside title, creators, publication, description and exact normalized ISBN/ISSN search.

What exists now:

- Minimal conventional Nextcloud app skeleton.
- App ID: `library`.
- Navigation entry and bootstrap page.
- Default reader handoff provider that generates `/f/{fileId}` links.
- User-specific `library_roots` and `library_files` tables.
- `library_items` table for one editable publication item per indexed file.
- Bootstrap UI for saving an initial root path and manually scanning enabled roots.
- Scanner that indexes PDF, EPUB, CBZ and standalone OPF files by stable Nextcloud file ID, then creates/refreshes inferred catalogue items.
- Scan-job progress/history table and UI summary for the latest queued background scan plus recent scan history: auto-refreshing scan progress and live-ish scan progress, status, root count, indexed file count, added/moved/renamed/unchanged/missing/metadata-error counts, separate root/job failure count, duration, reload-safe post-scan completion summary, review smart-view links and metadata-error TSV export with spreadsheet-formula neutralization.
- First local metadata extraction for EPUB package OPF, standalone OPF files, filename/folder patterns and basic PDF info dictionaries including UTF-16 BOM encoded PDF Info strings, PDF hex Info strings, PDF literal octal escapes, nested PDF literal parentheses, PDF Subject-as-subtitle, normalized PDF CreationDate/ModDate values, plain PDF Info dates and PDF literal line continuations.
- Four owned surfaces: **Open** for file handoff, **Catalogue** for browsing, **Review** for focused cleanup, and **Settings** for configuration and bounded diagnostics.
- Publication catalogue gallery with preview/CBZ/placeholder covers and compact cover-first cards on mobile and desktop; cover/title open the contextual sidebar, where **Open** is primary and secondary actions include **Show in Files**, **Download**, and **Advanced details**.
- Review presents exactly five groups: **Suggested updates**, **Needs details**, **File problems**, **Cover problems**, and **Imported changes**.
- Bounded catalogue pagination with page-size controls, smoke-tested through a 1000-real-file / 16.52 GiB staged the development instance scale pilot after the planned 10 → 100 → 1000 → 10000 guardrail path.
- Database-backed catalogue search/filter controls for title/author text, arbitrary substrings, description, folder path, exact creator field, publication/series/periodical title, publication year, publication type, file format, scan status, starred state, exact Nextcloud tag, review flags and root-derived shelf, plus active filter chips, first-run/filtered-empty recovery guidance, desktop and mobile filter controls, loading feedback, lazy high-cardinality typeaheads, and keyboard shortcuts for focus (`/`) and clear (`Escape`).
- Read-only Nextcloud system tag exposure on publication item cards for cross-archive interests/projects/collections.
- Dedicated item details page where the details page owns metadata, tag and comment editing while catalogue cards stay browse-only.
- Minimal Nextcloud system tag assignment/removal from item details for visible/assignable tags.
- Read-only recent Nextcloud file comments on publication item cards and item details as file-level notes/discussion.
- Minimal Nextcloud file comment writing from item details.
- Library-native personal starring and last-opened activity for catalogue items: detail-page star/unstar toggle, compact card marker, `starred=1` filter, Library-tracked **Open** redirects, recently-opened sort, and corrected-metadata export/import portability without altering scanner provenance.
- metadata field audit: useful v0.1 fields are title, subtitle, type, creators, publication/series, publication date, language, publisher, description, subject/classification lists, workflow status, starred, last-opened activity and rating (0–5 stars). sub-subject remains a subject/classification value for now instead of a separate schema column, so the model avoids inventing a rigid taxonomy before real collection cleanup shows one is needed.
- Detail-page metadata health score and weak-field jump list computed locally from transparent field completeness, plus a personal rating control.
- Per-file metadata extraction error isolation, surfaced through **Review → File problems** with bounded safe diagnostics and `libdiag-...` correlation IDs; raw exception details remain server-only and legacy SQLSTATE/exception strings are sanitized before user-facing projection.
- Batch actions apply only to explicitly selected visible items; zero selection exposes no actionable batch controls, and invalid selections fail closed.
- Metadata storage decision documented: Library DB is canonical for publication metadata; Nextcloud system tags/comments are surfaced as file-level integration metadata.
- metadata/tag/comment separation smoke is checked in: Nextcloud tag/comment actions do not mutate Library publication metadata.
- Scan/admin controls remain on the personal settings surface at `/settings/user/library`. The app remains catalogue-first and preserves its absolute Nextcloud URLs, generated for the active webroot. Alpha.160 introduced the native `@nextcloud/vue` application-shell scaffold, alpha.161 made Review a focused native destination, alpha.162 added read-only catalogue/Review sidebar details, alpha.163 retired the duplicate catalogue renderer after adding an accessible startup watchdog and exact-package failure matrix, and alpha.164 added localization and RTL support. The PHP full-details editing page and personal Settings remain; neither is a substitute catalogue.
- Concept, technical-spec and reader-handoff notes.
- Lightweight repository tests protecting the current skeleton, docs contracts, roots/file-index slice and catalogue-item slice.

This is now a development catalogue spine with a first usable shelf/gallery presentation, not a polished media server. Phase 3.1 adds preview-backed covers through Nextcloud's preview pipeline and CBZ first-image covers while keeping placeholders for unsupported files. Scanner hardening now records per-file metadata errors without aborting the rest of the root scan; browsing now includes Show in Files links, sort modes, scan status filtering, pagination, missing-file status, cover placeholder diagnostics and a real-world-ish metadata fixture matrix.

## Phase 0 — Concept and spike baseline

Goal: make the product boundary explicit before adding catalogue code.

Status: complete for the beta baseline.

Deliverables:

- Product concept captured in a short contributor-facing document.
- v0.1 scope and non-goals documented.
- Reader handoff mechanism tested against the development instance Nextcloud.
- README links to the active documentation spine.
- Local tests pass.

Exit criteria:

- A new contributor can explain what Library owns and what it deliberately delegates.
- Reader integration has a low-coupling default path.
- The next implementation slice does not require deciding whether Library is a renderer, importer or media server.

## Phase 1 — Roots and operational file index

Goal: let a user choose Library roots and produce a durable index of supported publication files.

Status: core multi-root and file-index workflows complete for beta and smoke-tested; clearer first-run/overlap guidance remains a polish item.

User outcome:

- The user can configure one or more folders as Library roots.
- The first screen may start with one path for simplicity, but the data model and scanner are multi-root from day one.
- Roots are user-specific: each user owns their own configured root list and scan state.
- A manual scan discovers supported files under enabled roots.
- The app shows a basic list of discovered items with file name, path, format, root and status.
- Moving/renaming a file should preserve identity when the Nextcloud file ID is unchanged.

Backend slices:

1. Add database migrations for `library_roots` and `library_files`; `library_roots` must include `user_id`, `path`, optional `label`, `enabled` and timestamps.
2. Add per-user root storage service that returns a list of roots, not a singleton.
3. Add a settings/root-management controller endpoint; the first UI can restrict itself to one configured path while still calling list-based backend APIs.
4. Add a scanner service that recursively walks every enabled root for the current user.
5. Detect initial supported formats: EPUB, PDF, CBZ; leave CBR behind a documented dependency decision.
6. Store file ID, root ID, storage ID if needed, cached path, MIME type, extension, etag/mtime, size, scan status and scan timestamps.
7. Deduplicate overlapping root discoveries by file ID.
8. Mark missing files conservatively instead of deleting index rows immediately.

Frontend slices:

1. Add a simple roots/settings page.
2. Add a manual scan action.
3. Add a file-index list view.
4. Show scan status and basic errors.

Tests/smokes:

- Migration/schema tests or install smoke.
- Scanner unit tests with fake file nodes where possible.
- the development instance integration smoke with a small fixture folder.
- Verify permissions: only current-user accessible roots/files appear.

Exit criteria:

- On the development instance, Library can scan a disposable folder and list at least PDF, EPUB and CBZ files by stable file ID.
- Rescanning does not duplicate unchanged files.
- Deleting or moving a fixture produces a safe status change rather than metadata loss.

## Phase 2 — Catalogue item model and metadata precedence

Goal: turn indexed files into editable publication catalogue items.

Status: editable catalogue items and metadata precedence complete for beta; EPUB/OPF, PDF and CBZ extraction also landed in Phase 3.

User outcome:

- The user sees publication-like records, not only raw files.
- The user can correct title, publication type and important metadata manually.
- Manual edits survive rescans.

Backend slices:

1. Add `library_items` table keyed to `library_files` for v0.1 one-file-one-item behaviour.
2. Add explicit publication type enum: book, comic, magazine, journal, manual, catalogue, other.
3. Add metadata-source/provenance fields for user edits, embedded metadata and filename inference.
4. Implement update rules where user-edited fields are not overwritten by rescans.
5. Add item read/update controllers.
6. Add filename/folder inference for simple cases such as series issue numbers and year folders.

Frontend slices:

1. Add item detail view.
2. Add metadata edit form.
3. Add publication type selector.
4. Show source file and cached path diagnostics.

Tests/smokes:

- Metadata precedence tests.
- Manual edit survives rescan test.
- PDF does not default to Book solely because it is PDF.
- the development instance smoke: edit a discovered PDF into Magazine and verify it remains Magazine after rescan.

Exit criteria:

- Library can present and manually correct a small mixed folder as a publication catalogue.
- Rescans improve empty metadata but do not destroy user corrections.

## Phase 2.5 — Nextcloud-native tags and comments

Goal: make Library a better Nextcloud citizen before adding deeper extractor-specific metadata.

Status: first tag/comment exposure, minimal tag assignment/removal and minimal comment writing slices landed and smoke-tested on the development instance.

User outcome:

- The user can see the system-wide Nextcloud tags already assigned to each source file.
- Tags can tie publications into interests, projects and collections such as photography, simiono, manuals or music.
- Library keeps structured publication metadata separate from cross-archive tags.

Backend/frontend slices:

1. Add a small service that reads visible Nextcloud system tags for the primary file IDs of listed Library items. **Landed.**
2. Show those tags on the catalogue item cards/detail area. **Landed for item cards.**
3. Keep tag editing minimal until richer permission behaviour is needed. **Minimal add/remove tag flows landed.**
4. Add comments as a later adjacent slice after tags. **Read-only recent comments and minimal add-comment flow landed for item cards.**

Tests/smokes:

- Contract tests for `ISystemTagManager`/`ISystemTagObjectMapper` use.
- Template test proving item cards expose `nextcloudTags`.
- Contract tests for Nextcloud comment read/write API use.
- the development instance smoke: assign a `photography` system tag to a fixture file and verify Library displays it.
- the development instance smoke: post a file-level comment through Library and verify it appears through both Library and Nextcloud's comment API.

Exit criteria:

- Existing Nextcloud file tags are visible in Library without duplicating them into Library-specific tag tables.
- Existing Nextcloud file comments are visible as file-level notes/discussion.
- Library can add a simple file-level Nextcloud comment without treating it as canonical publication metadata.

## Phase 2.6 — Details-owned editing workbench

Goal: keep the catalogue fast to scan while giving each publication a proper workbench for metadata, Nextcloud integration metadata and file diagnostics.

Status: landed for the current v0.1 development baseline. The dedicated detail route, metadata edit form, Nextcloud tag add/remove, comment add flows, scanner-candidate provenance, reset-to-scanner actions, conflict labels and summary counts have landed and are smoke-tested.

User outcome:

- The catalogue cards are browse-only and stay visually light.
- The details page owns metadata, tag and comment editing.
- The detail workbench layout separates a compact single-surface publication metadata editor from Nextcloud/file/provenance diagnostics.
- Every details-page form keeps CSRF protection and returns to the detail page after save.

Backend/frontend slices:

1. Add dedicated item detail route with publication/file/provenance/Nextcloud sections. **Landed.**
2. Move Library publication metadata editing to details. **Landed and edit/restore smoked.**
3. Move Nextcloud tag editing to details. **Landed and add/remove smoked.**
4. Move Nextcloud comment writing to details. **Landed and add/delete smoked.**
5. Simplify catalogue cards to read-only browse cards. **Landed and browser-smoked with zero catalogue POST forms.**
6. Add a scannable two-column detail workbench layout with explicit labelled primary/secondary sections. **Landed.**
7. Add field-level scanner provenance, reset-to-scanner actions, conflict labels and correction summary counts. **Landed.**
8. Later: add section-level affordances such as collapse, recent activity, hard validation and richer review queues only after real usage shows the page is too busy.

Tests/smokes:

- Static contract proving catalogue cards have no POST/request-token fields.
- HTTP smoke proving details page contains edit, tag and comment forms with `returnTo=details`.
- Browser smoke proving catalogue remains browse-only and detail workbench has labelled sections and no unlabelled controls.

Exit criteria:

- A user can browse from the catalogue without inline form clutter.
- All mutating item actions are available on the detail page and return there after completion.
- The details page is readable enough to become the durable home for future richer metadata work.

## Phase 2.75 — Presentation, shelves and catalogue finding

Goal: answer the first real product UX questions before adding deeper extraction: what does browsing feel like, where is metadata visible, and how does a mixed archive become findable?

Status: cover gallery/list, root-derived shelves, custom collections and database-backed filters are present in the beta Vue catalogue. Cover cache/crop workflows remain future work.

User outcome:

- The user sees a gallery of publication cards instead of only a raw table.
- High-signal browsing starts with compact cover-first cards: cover, title, Read and Details.
- Secondary metadata, tags, source actions and editing are available behind card Details disclosure and on the dedicated details page.
- Search and filters can narrow by title/author text, semantic publication type, file format, exact Nextcloud tag and shelf.

Backend/frontend slices:

1. Add a checked-in UX concept/user-story document for gallery, metadata visibility, shelves and search/filtering. **Landed.**
2. Derive a v0.1 Shelf from the configured Library root label/path. **Landed.**
3. Render a responsive cover gallery with stable placeholder covers. **Landed.**
4. Move noisy metadata/edit/tag/comment controls out of catalogue cards and onto dedicated details pages, leaving compact cards cover-first on all widths. **Landed through Phase 2.6/2.75.**
5. Add GET-based filters for query, type, tag and shelf. **Landed; extended with file format filter.**
6. Replace placeholders with extracted/generated cover images. **Deferred to Phase 3 cover work.**
7. Add virtual/user-defined shelves or collections without changing file ownership. **Deferred.**

Exit criteria:

- A user can explain whether Library is a shelf/gallery product, where metadata appears, and how to find items in a mixed publication archive.
- The implementation keeps shelves as catalogue presentation, not a new storage location.
- Filter by PDF, EPUB, CBZ or OPF through the file format filter without changing the semantic publication type.

## Phase 3 — Format metadata and cover extraction

Goal: populate catalogue items with useful initial metadata and covers without external services.

### Phase 3 inclusive quality — alpha.164

The first inclusive-quality slice localizes the native Library, Review, read-only
item sidebar, and startup watchdog, packages English/German/Arabic catalogues,
and establishes logical-property RTL layout and exact-package RTL/long-copy
browser gates. It preserves the alpha.163 fail-closed startup matrix. This does
not yet cover every legacy PHP surface: personal Settings, batch preview, and
remaining full-details copy stay explicitly scheduled for alpha.165, followed by
broader mixed-direction and assistive-technology coverage in alpha.166.

### Phase 3 inclusive quality — alpha.165

Alpha.165 completes personal Settings, batch preview/apply, and full PHP details/edit
localization. The shared fail-closed PHP/Vue inventory, active server-side `lang`/`dir`,
and broader German/Arabic domain terminology retain alpha.164 native behavior and the
alpha.163 startup matrix. Only mixed-direction and dedicated assistive-technology
expansion is scheduled for alpha.166.

### Phase 3 inclusive quality — alpha.166

Alpha.166 source-candidate slice: field-specific bidi presentation, semantic DOM and CDP accessibility-tree gates, and adaptation/reflow gates are implemented. AX-tree evidence is not screen-reader testing. Manual AT testing remains pending. ISBN schema/UI and new help or dialog surfaces remain out of scope.

### Phase 3.1 — Preview-backed covers

Status: first slice landed. Catalogue cards now request item covers from a Library route that resolves the owned catalogue item to its Nextcloud file and asks the public Nextcloud preview manager for a cover-sized preview. The route also does first-image cover extraction for CBZ archives when the generic preview path is unavailable. Every cover response now includes `X-Library-Cover-Status` and `X-Library-Cover-Reason` diagnostics for preview-backed, CBZ first-image and placeholder outcomes. Unsupported files still return the existing stable placeholder artwork, so the gallery remains usable while deeper EPUB/CBZ/PDF cover extraction evolves.

Status: first extraction slices landed and smoke-tested on the development instance. EPUB package OPF, standalone OPF, same-basename OPF sidecars, folder-level `metadata.opf` sidecars, basic PDF info fields, nested PDF literal parentheses, PDF Subject-as-subtitle, normalized PDF CreationDate/ModDate values, CBZ ComicInfo.xml metadata and CBZ first-image covers now populate catalogue item candidates/presentation. Sidecar OPFs are suppressed as separate catalogue items when paired with primary publication files, and stale sidecar cleanup removes scanner-created duplicate OPF items on rescan. User-edited sidecar cleanup policy is conservative: manually edited OPF sidecar items stay visible as standalone records until a deliberate merge/migration workflow exists. PDF Creator/Producer/Keywords are deliberately not promoted into canonical publication metadata until a reviewable keyword/provenance model exists. Richer real-world PDF/CBZ handling remains open.

User outcome:

- EPUBs can show embedded title/creator where available.
- CBZs can show ComicInfo.xml metadata and first-image covers where available. **First-image cover extraction landed.**
- PDFs can show basic document metadata and a preview-backed cover where practical.
- Items without cover still render as usable placeholders.

Backend slices:

1. Add metadata adapter interface. **First `PublicationMetadataService` seam landed; it should still split into narrower adapters as extraction grows.**
2. Implement EPUB metadata extraction from package metadata. **First OPF title/creator/language/publisher/date slice landed.**
3. Implement standalone OPF metadata extraction for OPF files/sidecar experiments. **First OPF title/creator/language/publisher/date slice landed for indexed `.opf` files.**
4. Prefer OPF sidecars for PDF/EPUB catalogue defaults. **Same-basename `.opf` wins over folder-level `metadata.opf`; both override embedded/PDF candidates while user edits still win.**
5. Suppress OPF sidecars as separate catalogue items when they accompany primary PDF/EPUB/CBZ files. **Landed for same-basename `.opf` and folder-level `metadata.opf`; standalone OPF still indexes.**
6. Implement CBZ ZIP inspection, first-image detection and optional `ComicInfo.xml` parsing. **First CBZ ComicInfo metadata slice landed for title, series, creators, publisher and date.**
7. Add robust filename/folder parsing for magazines and comics that lack OPF/ComicInfo metadata. **First conservative patterns landed: dated magazine filenames, year+issue filenames, folder serial/year month files and numbered comic CBZ names.**
8. Decide whether CBR is included in v0.1 based on available extraction dependencies in the Nextcloud app environment.
9. Implement PDF basic metadata extraction using a low-risk dependency path or Nextcloud capabilities. **First `/Title` and `/Author` info dictionary slice landed; PDF still stays publication type `other`.**
10. Add cover cache references without duplicating original media.
11. Add error isolation: one corrupt file must not abort the whole scan. **First per-file metadata error isolation landed with `metadata_error` scan status and visible `scanError` diagnostics.**

Frontend slices:

1. Add cover component with placeholder state.
2. Add cover grid for all items.
3. Add metadata-source indicators in detail/edit views.

Tests/smokes:

- Fixture-based extraction tests for EPUB, PDF and CBZ.
- the development instance smoke with tiny EPUB/PDF/OPF fixtures for title/creator/source mapping.
- the development instance smoke with PDF + same-basename `.opf` and PDF + folder-level `metadata.opf` sidecar precedence fixtures.
- the development instance smoke proving paired sidecar OPFs do not create catalogue rows while an orphan OPF still does.
- Corrupt/unsupported archive test.

Exit criteria:

- A folder of mixed fixtures produces visible catalogue cards with sensible titles and covers/placeholders.
- Extraction failures are visible but non-fatal.

## Phase 4 — Browsing, grouping and search

Goal: make the catalogue useful for actual collection browsing.

User outcome:

- The user can browse all items as a cover grid/list.
- The user can search titles, creators, publication names and tags.
- The user can browse by author/creator, series, publication and year.
- Magazine-like sequences can be seen as publication/year/issue groups.

Backend slices:

1. Add list/search endpoints with pagination.
2. Add filters for type, format, root and scan status. **GET filters landed for type, file format, shelf/root, Nextcloud tag and scan status.**
3. Add normalized or semi-normalized creator/series/publication structures only when needed by the UI.
4. Add sort modes: recently added, title, publication date, series position.
5. Keep query results permission-scoped to current user.

Frontend slices:

1. Build main Library grid/list view.
2. Add search input.
3. Add type tabs/filters.
4. Add grouping pages for authors/series/publications/years.
5. Add empty/error states.

Tests/smokes:

- Query/filter tests with mixed fixtures.
- Permission-scope tests.
- Browser smoke of grid/detail/open-file flow.

Exit criteria:

- The catalogue is useful enough to browse a real small collection without looking at the Files app tree.
- Search and filters remain fast enough for a normal personal library slice.

## Phase 5 — Reader handoff and Files integration polish

Goal: make opening and locating source files reliable and unsurprising.

User outcome:

- Every item has Read/Open and Show in Files actions.
- Compatible installed viewers open inline through Nextcloud.
- If inline opening is unavailable, Library gives a clear fallback.

Backend/frontend slices:

1. Keep `/f/{fileId}` as the default provider.
2. Add capability labels such as “Open in Nextcloud viewer”.
3. Add direct Files location action if practical.
4. Add fallback Download source action. **Landed as a WebDAV source-file link.**
5. Optionally add an explicit EPUB Viewer provider only if `/f/{fileId}` proves insufficient.

Tests/smokes:

- PDF, EPUB and CBZ handoff smoke on the development instance.
- Missing-file fallback test.
- Unsupported/no-reader messaging test.

Exit criteria:

- Library can confidently delegate reading without private route coupling.
- The user can always get back to the original file.

## Phase 6 — v0.1 release hardening

Goal: package a small but coherent catalogue release.

Deliverables:

- Installation and development docs.
- Upgrade/migration smoke.
- Basic accessibility and responsive UI pass.
- Translation skeleton if aligned with Nextcloud app expectations.
- App signing/release packaging research.
- Screenshot/demo fixture set.
- Known limitations documented honestly.

Exit criteria:

- Fresh install, enable, configure roots, scan, browse, edit metadata, open file and uninstall behaviours are all tested.
- Uninstalling/removing Library leaves original files intact.
- v0.1 can be shared as a developer/early-tester release even if not yet App Store ready.

## Post-v0.1 candidates

Historical allocation, superseded on 2026-10-20 by [Product direction: 0.3–0.6](#product-direction). In particular, document intelligence now belongs to the 0.6 direction, with bounded extraction experiments earlier. The headings below preserve earlier planning references.

### 0.2 — Organization

First feature: [Infer metadata from filenames and paths](v0.2-inference.md), with a guided rule builder, saved templates/folder rules, full-scope preview, selected-field apply and conditional undo. Its catalogue and job dependencies are documented; sidecar writing and physical filing can follow independently.

First 0.2 implementation: [Personal book lists and notes](v0.2-personal-lists.md), with explicit membership, list descriptions, per-book notes and manual ordering. Lists checks pass on NC33–35 with the 40 English Gutenberg books; user UX review is next. Existing custom collections remain saved filter combinations. Lists do not depend on inference.

New direction: [metadata from filenames/paths, portable metadata and filing](v0.2-metadata-and-filing.md). Start with reviewable inference and selected-field apply; add explicit OPF sidecar writing and approved physical filing through queued operations, then consider embedded metadata writers. This proposal revisits the earlier external-tool-only boundary for future releases. The alpha.10 [manual re-filing workflow](v0.2-metadata-and-filing.md#manual-re-filing-from-a-catalogue-result) lets a user move some or all books matching a catalogue search into a chosen shelf, an existing subfolder or a new folder created as part of the move. The first version includes destinations on another writable storage mount.

The beta already includes a detail metadata workbench, custom collections, conservative filename/directory inference, and read-only publication issue/date coverage. The 0.2 scope is provisional while beta feedback and new ideas are gathered. Remaining candidates:

- Improve metadata editing and review where real-library testing finds friction.
- Add creator/series/publication identity relationships only where browsing requires them.
- Add richer magazine issue grouping and next/previous issue navigation.
- Consider event-triggered incremental rescanning and duplicate hints.

### 0.3 — Author and series identities

The [author management concept](v0.3-author-management.md) is implemented through the alpha.8 slices: per-user identities, ordered book relationships, conservative import normalisation, profiles, reviewed merges, conditional Undo and large queued author operations. The [series workflow](v0.3-series-management.md) adds source-preserving grouping, moves, merges, redirects and changed-import review in alpha.9. No dedicated author aliases table is planned. The signed package matrix passed; populated-instance and owner acceptance remain.

### Later candidate — Reading ecosystem

- Reader-provider abstraction beyond the default file route.
- Reading progress only where reader apps expose stable APIs.
- Continue Reading.
- OPDS.
- KOReader or device handoff experiments.

### 0.4 — Metadata enrichment

- Optional ISBN/book metadata providers.
- Optional comic metadata providers.
- Improved cover discovery.
- Review queue for proposed metadata changes.

### 0.5 — Document intelligence

- Optional OCR.
- Full-text indexing.
- Magazine table-of-contents extraction.
- Article-level indexing.
- Page-level search.

## Personal top features, 2026-09-07

the maintainer's current personal top features are scoped in [Personal top features](personal-top-features.md). This list shifts the next product direction from mostly release hardening toward daily-library usefulness: finish multi-root confidence, add starring/bookmarking, record last read/opened activity, search descriptions, add custom per-publication status, and model subjects and classifications. Multi-root confidence, starring/bookmarking, Library-tracked last-opened activity, description search, Library-native workflow status and Library-native subjects/classifications have landed; the next personal-library priority returns to release polish around metadata review, discovery pages and onboarding.

Recommended order from that scope:

1. **P0 — finish multi-root confidence.** Landed: `npm run smoke:multi-root` now proves two temporary roots, shelf filters, duplicate-card absence and scoped scan isolation. Remaining polish is stronger first-run/overlap guidance.
2. **P1 — starring/bookmarking.** Landed: Library-native star state is visible, filterable and portable.
3. **P2 — last opened.** Landed for last-opened activity: Library **Open** clicks update `last_opened_at` before redirecting to `/f/{fileId}`; true page-position history stays deferred to reader integrations.
4. **P3 — search with description. Landed.** Library-native descriptions are editable on item details, included in database-backed catalogue search, and carried through corrected-metadata export/import while staying out of compact card defaults.
5. **P4 — custom status per publication. Landed.** Library-native workflow status is editable on item details, filterable with a dedicated `workflowStatus` catalogue filter, visible inside card **Details**, and carried through corrected-metadata export/import without overloading operational scan status or Nextcloud tags.
6. **P5 — subjects and classifications. Landed.** Multi-value Library-native subjects and classifications are editable on item details, filterable with dedicated catalogue filters, visible inside card **Details**, and carried through corrected-metadata export/import separate from Nextcloud tags.

Feedback: Nextcloud tags are useful as cross-app labels, but stars, Library-owned reading activity, workflow status, and subjects/classifications should become canonical Library-native fields when they affect catalogue UX, filters, export/import or external metadata-tool handoff.

## Prioritized v0.1 gap stack after the 1k real-corpus pilot

Historical pilot priorities. Current implemented behavior and remaining gates are recorded in the active 0.3 track above; complete Library export/restore is now a 0.4 target.

The 1k real-corpus pilot moved the biggest uncertainty from “can Library browse a large-ish mixed shelf?” to “can Library keep improving messy metadata without making the scanner unsafe or unmaintainable?” Real-corpus filename hardening landed after the pilot: staging prefixes and archive suffixes are stripped, conservative title/creator filename patterns are promoted, and volume labels such as `Volume 71` are kept as issue context instead of creators.

Current priority order:

1. **P0 — Keep metadata quality work safe: split the extractor seam.** `PublicationMetadataService` has become the main hotspot because it owns OPF, EPUB, PDF, CBZ and filename parsing. Before adding more real-corpus rules, split it into narrower extractor adapters behind the existing service façade while preserving behaviour and tests. This refactor is now complete for the current extractor families: filename/folder parsing lives in `FilenameMetadataExtractor`, PDF Info parsing/decoding lives in `PdfInfoMetadataExtractor`, EPUB package/standalone OPF parsing lives in `OpfEpubMetadataExtractor`, and CBZ ComicInfo parsing lives in `CbzComicInfoMetadataExtractor`.
2. **P1 — Metadata correction workflow.** Details editing works, but one user edit still protects the whole item from rescan overwrite. The P1 field-level provenance foundation is now started: scanner field sources and scanner candidate values are stored as JSON maps and displayed on the details page while preserving item-level `user_edited` protection. Manual edits preserve stored scanner candidates. Rescans refresh scanner candidates for user-edited items without overwriting user-edited fields. The single-field reset-to-scanner path has landed so individual fields can be restored from stored scanner candidates without dropping the whole user-edited item. Whole-item reset to scanner candidates has landed for applying all stored candidates at once while keeping the item row user-edited. Non-blocking edit guidance has landed for date, language and creator fields; validation guidance has landed as hints, and first hard validation for publication dates and language codes has landed. Field-level conflict visibility has landed as a details-table label when current values differ from scanner candidates. Metadata correction summary has landed as read-only counts for scanner candidates and fields differing from scanner. Conflict review filter has landed, with Review now owning five focused groups including **Suggested updates** and **Needs details**. Batch metadata reset applies stored scanner candidates only to explicitly selected visible items; arbitrary multi-field editing and richer validation remain future work.
3. **P2 — Discovery by publication structure.** Series and periodicals UX is the next common-use priority. Search/filter/pagination are implemented, and Catalogue supports filtering and sorting by series or periodical title through the existing publication field. A top series and periodicals panel lists item counts and links to the dedicated publication discovery page, with empty-state guidance when no series metadata exists. **Publication contents** provides read-only issue/date grouping, including stable order, year/month and volume buckets, conservative gap hints, and an **Unknown issue/date** bucket. The publication year filter has landed as read-only discovery, and Creator filtering supports indexed individual authors and compatible full-field saved filters. Active filter chips have landed as read-only navigation so users can remove one filter. Built-in useful views now cover daily destinations and cleanup queues, while cleanup presentation is owned by Review's five groups: **Suggested updates**, **Needs details**, **File problems**, **Cover problems**, and **Imported changes**. In-app custom collections remain named Catalogue filter combinations. Richer issue grouping polish, issue-level metadata editing, and next/previous issue routes remain future work.
4. **P3 — Scan lifecycle repair controls.** Queued per-root scans and progress/history exist, metadata-error retry works from Library settings, missing-file recheck works from the same repair surface, and **Cancel queued scan** can stop jobs before they start. Cooperative running-job cancellation has landed and stops at scan progress checkpoints. Scan jobs now summarize added, moved/renamed, unchanged, missing and metadata-error counts and Settings shows a post-scan **Changes found** panel with links to changed, missing and errored review views. Missing pieces are scheduled/resumable scans and completion/failure notifications.
5. **P4 — Cover quality path.** Preview/CBZ/placeholder covers are good enough for browsing, first EPUB cover extraction from package manifests has landed, the per-detail cover refresh affordance can retry the cover route with no-store response headers while the detail page keeps the cover-source explanation on the refresh action, uploaded manual cover override/revert can fix individual bad covers, and batch cover refresh can request fresh no-store cover previews for selected visible catalogue items. Alpha.158 makes legacy remote URL values inert and keeps rendering same-origin. Missing pieces are an app-owned cover cache and crop/rebuild workflows.
6. **P5 — Metadata portability.** Corrected metadata export exists, **Metadata import preview** landed, the first apply flow applies matched corrected metadata to existing Library items, a read-only sidecar manifest maps corrected rows to suggested `.library.json` paths, sidecar manifest restore can preview/apply those manifest metadata rows back onto matched scanned items, and a sidecar ZIP can download those proposed JSON files without touching source folders. Historical boundary: source-folder OPF/JSON sidecar write-back was deferred. The approved alpha.6 expansion adds reviewed curation restore and a separate EPUB in-file write-back workflow; adjacent sidecars remain deferred. See the current source contract above.
7. **P6 — Root/onboarding/shared-library polish.** Root lifecycle works, typed root-delete confirmation is in place for destructive app-row cleanup, recovery copy now explains export/backup/rescan consequences before deleting a root, and first-run/empty-state guidance explains the add-root → scan → browse path. Remaining release polish is richer validation and eventually admin-managed shared-root provisioning.

Tag result feedback has landed, and one-click suggested tag buttons have landed for the existing detail-page Nextcloud tag workflow: after add attempts, Library reports added, already assigned, empty and not-assignable outcomes while keeping catalogue cards browse-only and tags separate from Library-native subjects/classifications. The picker only offers currently unassigned visible/assignable tags. Batch tagging now applies or removes a Nextcloud tag from selected visible items up to the safety cap; batch tag removal reports requested/removed/not-tagged/skipped counts. Batch metadata reset has landed for selected visible scanner-conflict items. Batch cover refresh has landed as a read-only no-store retry for selected visible cover URLs. Richer batch metadata changes, app-owned batch cover cache/rebuild and bulk taxonomy workflows remain future work.

Immediate implementation stance: use the cleaner extractor boundary to support common browsing UX first. The first dedicated publication discovery page has landed for top series/periodical shortcuts, the first dedicated publication year discovery page has landed, and the first dedicated creator discovery page has landed for exact creator fields; Publication contents read-only issue/date grouping has landed on publication landing pages, and the next discovery layer is richer issue grouping polish, next/previous issue routes and saved views.

## App Store readiness track

Historical v0.1 slice descriptions below. The certificate and signed development packages now exist; 0.3 is the first planned Store release. Use [Remaining 0.3 release gates](#remaining-03-release-gates) for current acceptance.

The App Store readiness plan lives in [App Store readiness roadmap](app-store-readiness.md). This track is separate from product expansion: it prepares Library for a signed Nextcloud App Store release while preserving the current Nextcloud 33–35 compatibility claim.

Immediate slices:

1. **AS-001 — Runtime package hygiene.** Complete for beta: the unsigned archive contains the audited runtime package.
2. **AS-002 — App metadata and reviewer-facing public information.** Draft copy and metadata checks are complete; final screenshots and author/contact review remain.
3. **AS-003 — Signing certificate and signed package workflow.** The workflow and private key/CSR are ready; certificate request PR #1268 was merged on 2026-09-29. Certificate issuance and a signed package remain.
4. **AS-004 — App Store release rehearsal.** Exact unsigned beta archive installed and passed 9/9 main browser smokes across Nextcloud 33–35. Hosted CI on the beta commit, a signed-package rehearsal and a public prerelease remain.
5. **AS-005 — Stable `0.1.0` App Store submission.** The immediate submission target is signed `0.1.0-beta.1`; stable `0.1.0` follows beta feedback, manual accessibility testing and real mixed-library acceptance.

## Rough post-v0.1 roadmap

The [post-v0.1 roadmap](post-v0.1-roadmap.md#current-direction--2026-11-05) develops the release themes above: **0.4 Enrich and share**, **0.5 Read and remember**, and **0.6 Explore your knowledge**. It includes acceptance criteria, provider and AI boundaries, reader integration/fork decisions, portability and edition modelling. The first read-only sharing slice is assigned to 0.4; admin-managed roots remain later work. Earlier version allocations are retained there as historical proposals.

## Combined missing operational processes, 2026-09-06

This section combines the role-facing gaps from the [User and admin guide](user-guide.md) with the latest product review questions: deletion/update processes, Library removal, cover rescans, folder/root scoped rescans and whether cover extraction remains optional.

### Current answers

- **Item metadata update:** present. The details page owns publication metadata editing and user-edited items are preserved across rescans. Batch metadata apply now supports a preview-and-apply workflow for one selected field across selected visible items: the preview page estimates the blast radius, then the apply route writes changed rows and reports requested/applied/unchanged/skipped counts.
- **Root add/update:** first lifecycle slice landed. Users can save roots, edit label/path, enable/disable, delete roots and scan one selected root from settings.
- **Deletion:** first item-forget slice landed. Root deletion removes Library catalogue/index data for that root without deleting source files; missing files are marked `missing` on rescan; the details page can forget missing item rows. Source-file deletion remains deliberately deferred to Nextcloud Files.
- **Library removal/uninstall:** first guide/export slice landed. Original Nextcloud files remain canonical, disable/remove commands and consequences are documented, and corrected user-edited metadata can be downloaded as side-effect-free JSON before removal. Restore/import still requires DB backup or future import work.
- **Folder/root-based rescan:** partly present. The scan route can queue all enabled roots or one selected root for the current user; arbitrary folder/subtree scans are still absent.
- **Cover rescan:** not present as a separate process. Covers are requested through Nextcloud preview/CBZ/placeholder responses; bounded private thumbnails are now generated on demand and reused.
- **Cover extraction optionality:** present by behaviour. Cover failure must not block catalogue indexing or browsing; placeholders remain the safe fallback.

### Phase 3.5 — Operational lifecycle and scoped scans

Goal: make Library safe to administer before expanding metadata enrichment or reader features.

User/admin outcome:

- A user can manage roots without direct DB or test-harness help.
- A user can scan one root/folder when they change a known part of the archive instead of scanning everything.
- A maintainer can remove stale/missing catalogue entries deliberately without risking source files.
- An admin can explain what happens when Library is disabled, uninstalled or removed.
- Cover extraction remains optional, but failed/stale covers have an understandable refresh path once a cache exists.

Recommended vertical slices:

1. **Root lifecycle UI and routes.** First slice landed: per-root edit label/path, enable/disable and delete actions in `/settings/user/library`; source files are untouched, settings copy explains that delete affects Library catalogue/index data, not Nextcloud Files, and typed root-delete confirmation now blocks accidental one-click deletion. Remaining polish: validation and clearer recovery story.
2. **Per-root scan.** First slice landed: the settings page can queue a scan for one root ID as well as “scan all enabled roots”; scan job rows track scope (`all` vs `root`) and render scope in progress/history.
3. **Deletion/forget policy.** First slice landed: missing items can be forgotten from the details page, and normal source-file deletion remains deferred to Nextcloud Files.
4. **Root removal policy.** First slice landed: root deletion uses the conservative v0.1 behaviour, removing app-owned root/index/catalogue rows only, asks users to type `DELETE`, avoids deleting source files from Library, and shows clearer recovery copy before deletion.
5. **Library removal/uninstall guide.** First slice landed: exact admin commands and data implications are documented; app disable/remove leaves original files, but app DB metadata is lost unless the database is backed up or metadata is exported.
6. **Scoped folder/subtree rescan.** After per-root scan lands, consider optional folder-path scan under a configured root. This should validate the path is inside a user-owned Library root and should not mark unrelated root files missing.
7. **Metadata retry filters.** First slice landed: “retry metadata errors” and “Recheck missing files” flows can queue scoped repair jobs without requiring a full library scan.
8. **Cover lifecycle after manual override.** Keep current on-demand preview/CBZ/placeholder covers plus per-item manual cover override/revert as the v0.1 baseline. Add cover cache, crop/rebuild and per-root cover refresh only when real usage proves cover quality is a blocker.
9. **DB-backed catalogue query path.** First slice landed: text/type/format/tag/shelf/status filtering, filename and folder path search, sort modes, counts, facets and page slicing now run through database-backed catalogue queries instead of loading the full catalogue into app-layer arrays.
10. **Metadata portability.** Metadata export foundation.** First slice landed: user-edited catalogue rows can be downloaded as side-effect-free JSON with stable file identity, root/shelf labels, publication metadata and provenance; preview/apply can write matched rows back into an existing Library catalogue; sidecar manifest and ZIP exports provide external-tool handoff paths. Source-folder OPF/JSON writing and fresh-install reconstruction remain outside the app boundary.
11. **Catalogue scale follow-ups.** Count-only badges, projected catalogue DTOs, workload-led indexes, review-flag indexes, facet/typeahead indexes, materialized arbitrary-substring search grams and the conservative unchanged-file metadata fast path have landed. Ordinary trusted indexed files with existing items/current pipeline revision can skip extraction and item writes when the primary plus selected OPF fingerprint is unchanged; weak signals and all changed/error/repair cases extract. Historical alpha.153 exact-package smoke and alpha.157 exact-package smoke measured write elision on a privacy-safe 40-file root and reported zero browser console errors with `release_package_smoke_ok=true`. This does not instrument source writes or compare content bytes, and it is not throughput or latency evidence. Pipeline revision must be bumped for every output-affecting extractor, normalization, sidecar precedence, filename/folder interpretation or ItemService candidate-mapping change. Fresh database migration rehearsal, representative real-library scale gates and SQL-native scanner-conflict counting remain pending; explicit selected-item arrays remain the batch mutation boundary; no elapsed-speedup claim is made.

The import-health review/probe cut remains landed background for the release rehearsal: metadata-error review, review queue shortcuts, tag metadata-error rows, tag scanner-conflict rows, archive/container check, archive magic, cover health, cover support matrix, non-ZIP CBZ guidance, read-only archive extraction, no source files are changed, PDF/EPUB/OPF/CBZ fixture coverage and middle-initial filename authors are documented as current review/diagnostic evidence.

### Immediate next implementation slice

Current 0.3 sequence: collect human feedback on alpha.34 browsing and editing workflows using the [test handbook](human-test-handbook.md#current-03-human-cases); complete populated-library architecture checks; resolve any release-blocking defects; refresh App Store assets; build, sign and audit one exact 0.3 archive from a committed tree; and run fresh and upgraded NC33–35 package checks for that archive with the 40 English Gutenberg books before owner acceptance. The signed alpha.9 candidate passed fresh and upgraded NC33–35 checks with the 40 English Gutenberg books; the 0.2 beta.3 signature and matrix remain a separate historical baseline.

Historical alpha acceptance plan (retained for context):

Historical post-MVP hardening plan: the earlier recommended slice was release-facing metadata repair and review polish. That source-candidate work closed the known review issue and accessibility/UX batch (#32-37), added lazy high-cardinality typeaheads, indexed arbitrary substring search, neutralized metadata-error TSV formula injection, and replaced raw exception exposure with safe diagnostics. The exact unsigned package was built, deployed and live-smoked. The operative 0.3 release sequence is in the [active track](#active-03-track).

Historical minimum cuts for that earlier candidate:

1. Keep the exact `0.1.0-alpha.174` package evidence current after any further patch, then repeat the alpha checklist on real mixed files rather than only synthetic/fresh-install fixtures.
2. Run live Catalogue/Home/Shelves/Review browser smokes on the installed package, including mobile filter panel, combobox keyboard interaction, drawer arrow-key editable-field preservation, and import preview-to-apply.
3. Run the catalogue performance smoke for ordinary search, arbitrary substring search, review filters, typeahead suggestion routes and high-cardinality facets.
4. Preserve the database-backed catalogue query path under text/type/format/tag/shelf/status/review filters during every smoke.
5. Smoke on the development instance with generated scale fixtures and at least one real staged sample.
6. Keep metadata export/import as the in-app portability boundary; source-folder OPF/JSON sidecar writing and full file-neighbour restore belong to external file-first tooling, while the current import/apply flow only writes matched existing Library catalogue rows.

Non-goals for this slice:

- deleting source files from Nextcloud Files;
- cover cache or cover refresh;
- internet metadata enrichment;
- OCR/full-text search;
- shared global library administration.

The root/update/delete/scoped-rescan, missing-item forget, corrected-metadata export/import-preview, DB-backed catalogue-query and compact catalogue boundaries are now in place. The next risk is whether real users can repair, review and trust messy metadata at collection scale without a bulk/review workflow, scan repair controls or better onboarding.

### Warning recovery completed in alpha.27

- [x] Isolate oversized scalar metadata and recover ten missing PDFs without truncating proposals or changing source files.
- [x] Cache unchanged deterministic warnings, preserve Review visibility and explicit Retry, and verify developer NC34 with Chromium/Firefox and real-library measurements; see alpha.27 evidence.
- [ ] Evaluate archive repair and increased author capacity separately; existing warnings remain visible.

## Incremental scheduled scans — alpha.28

- [x] Record Nextcloud publication, OPF and folder changes in an owner-scoped coalesced journal; process only affected files/subtrees during normal scheduled runs.
- [x] Keep a first full checkpoint, weekly full reconciliation and root/scanner revision invalidation; acknowledge only generations from successfully completed jobs.
- [x] Verify changed/add/delete/sidecar and empty runs on a disposable NC34 account; see alpha.28 evidence.
- [x] Measure a successful catalogue full checkpoint and an unchanged 3 ms incremental scan on developer NC34; repeat service and Playwright checks on disposable NC33–35.

Latest author assignment implementation and developer verification: 0.3-alpha.2 report.

Author profiles, photos/biographies and paged catalogue implemented: 0.3-alpha.3 evidence. Other metadata normalization priorities are documented in the [author concept](v0.3-author-management.md#other-metadata-worth-normalising): series first, subjects/genres later; languages need consistent codes and identifiers already have dedicated storage.

Imported author conflict review is implemented and deployed: 0.3-alpha.4 verification. Per-book decisions survive unchanged rescans; stale previews are rejected.

Reviewed series moves and whole-series merges are implemented in alpha.9: account-private redirects, source-preserving manual assignments, changed-import review and conditional Undo. The [series guide](v0.3-series-management.md) describes the 500-book interactive cap and remaining multiple-series work; the focused NC33–35 and developer NC34 evidence records source-build verification. The signed candidate matrix passed fresh and upgraded installations.
