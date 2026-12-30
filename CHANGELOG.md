# Changelog

## 0.6.7

Shelves own their metadata policy and automatic scan frequency. Upgrading preserves previous permissions and scan intervals. Administrators can activate working-data-only retention to release completed publication copies, field history and finished review evidence.

## 0.6.6

Scanned PDFs can be made searchable with the [local PDF OCR command](cli/pdf-ocr/README.md), optionally proofread in parallel. Library retires the FineReader, server and reader OCR workflows and keeps previously retained file backups.

## 0.6.5 — stable release

Build catalogue searches with nested Match all and Match any groups. Use the metadata quality dashboard to review records, replace authors across selected books, and refile a book after saving metadata changes.

## 0.6.4 — stable release

Browse curated subject hierarchies, select multiple subjects in the catalogue, and manage subject and publisher merges. Shelf sync adds per-shelf scheduling and conflict review. The book editor shows edition matches and pending edits.

## 0.6.4-rc.17

- Readers can start metadata lookups while earlier runs and Undo receipts are still retained. Normal lookup expiration and provider request budgets continue to apply.

## 0.6.4-rc.16

- Subjects and topic branches now use the same Previous and Next pager as Authors. The subject directory keeps the current page in its URL.

## 0.6.4-rc.15

- Fill empty metadata fields during Shelf sync according to the shelf's sync mode. Queue existing one-sided values for reconciliation.

## 0.6.4-rc.14

- Treat a publication timestamp and the same calendar date as equal in Shelf sync. Clear existing review entries that only differed in date formatting.

## 0.6.4-rc.13

- Keep the Shelf sync review in place after choosing conflict values. Show publication dates without timestamps and fit more reviews on screen.

## 0.6.4-rc.12

- Shelf sync groups settings, direct disk scans, filing conventions and sync activity, with a direct return to the same shelf in Settings.

## 0.6.4-rc.11

- Filing convention settings give templates room, show separate folder and filename examples, and return to the same shelf after editing.

## 0.6.4-rc.10

- Book details show retained originals for the open book. Recent file syncs lists standalone originals across the account and identifies the recorded source and filename for recovery.

## 0.6.4-rc.9

- Shelf settings show effective metadata, filing and scan choices, applicable naming rules and remembered intake destinations. Each shelf can inherit the personal schedule or set its own frequency.
- Book edits and bulk organisation show catalogue, file-write and filing outcomes before approval. Intake remembers changed genre destinations only when the owner requests this on move confirmation.


## 0.6.3 — stable release

- Choose how each shelf handles external edits, two-way metadata sync and automatic filing. Existing shelves keep their settings on upgrade.
- Apply whole-author merges directly and queue supported file updates from bulk metadata lookup. Subject editing, reader navigation and catalogue filtering also include improvements from the 0.6.3 candidates.

- Moving selected books or a filtered result applies the destination shelf’s filing and naming convention per book. Background sync also applies it after a recognised cross-shelf move in Files or a cross-shelf relink.
- Managed shelves now reconcile subtitles, series and part numbers, and multiple genres in supported EPUB, PDF and OPF metadata. An external edit to a filing field can trigger a rename.
- Owners can find moved books by content and relink a page of unique matches while keeping the original books’ reading state and lists. Same-shelf relinks preserve custom locations.
- Local external shelves have a direct-disk detection setting for administrators, a last-refresh timestamp and a **Scan now** action. [Workflow and limits](docs/managed-shelves.md)

## 0.6.3-rc.10 (development)

- Administrators can assign folder and filename conventions independently per shelf. Shelf owners can apply a convention to existing books and track moves, custom locations and exceptions.

## 0.6.3-rc.9

- Shelves can import external corrections or synchronize supported metadata in both directions. Filing is optional. Existing shelves keep their current settings.

## 0.6.3-rc.8

- Recover the Moves list or the same saved review after a maintenance interruption.
- Bulk metadata lookup queues approved EPUB and PDF updates in a single background file sync with storage-budgeted backups and batch restore.

## 0.6.3-rc.7

- Rename or remove recorded subjects from the Subjects directory, then review subject updates to supported source files.

## 0.6.3-rc.6

- Choose a one-book filename convention directly in an existing author-change move review. Preview the new path before queueing it.

## 0.6.3-rc.5

- Apply the selected subject filter when an imported subject contains a line break.

## 0.6.3-rc.4

- Preview optional filename and author-folder changes directly in Book details, choose a naming rule for one book, and queue the reviewed change when saving.

## 0.6.3-rc.3

- Review and correct ordered book and comic author credits, including new authors and same-name identities, before saving.
- Preview filing and renaming affected books in their current shelves after an author rename, merge or reassignment. A saved title or publication-year change also offers a filename-only preview.

## 0.6.3-rc.2

- Release the active lookup slot after saving reviewed book details and show comparison errors beside the selected result.

## 0.6.3-rc.1

- Merge a whole author by selecting the destination and choosing Apply. Individual book reassignments retain their review.
- Group reading destinations and clarify saved searches and owner tools.
- Apply selected filter suggestions immediately and submit typed filter values together on desktop and phone.
- Reduce first-page database work for broad title matches while preserving result order.

## 0.6.2 — stable release

- Queue moves into author folders, including shelves grouped by surname initial. Preview destination filenames and follow progress in the catalogue or Moves.
- Review comic credits by role. Write approved ComicInfo changes to supported RAR4 and RAR5 comics or review a conversion to CBZ. Retries preserve the approved operation.
- Enlarge covers from Home, the catalogue, Quick View and Book Details. Switch between fit-to-screen and actual size.
- Reduce database work for broad searches, Format options and subject counts. The PDF reader groups nearby byte-range requests, and catalogue filters cancel superseded suggestions.

## 0.6.2-rc.9

- Keep the approved CBR operation through file sync, retries and recovery, including runs queued before the upgrade.
- Cancel superseded catalogue filter suggestions when the search or shared catalogue changes.
- Verify Home cover previews, book title links, Series navigation and legacy Subjects links in the browser checks.

## 0.6.2-rc.8

- Enlarge covers from Catalogue, Home, Quick View, and Book Details. Fit the image to the screen or inspect it at actual size.

## 0.6.2-rc.7

- Use the indexed title matches for the first page of broad searches whenever they already fill that page in relevance order.

## 0.6.2-rc.6

- Load broad catalogue search results, initial Format choices and exact single-subject totals with less database work.
- Group the byte ranges requested together by the native reader when opening a large PDF.

## 0.6.2-rc.5

- Write reviewed ComicInfo edits directly to supported RAR4 and RAR5 comics, preserving page data, file identity, and a recoverable original.

## 0.6.2-rc.4

- Sync comic author credits by ComicInfo role. Review CBR conversion to CBZ and restore the original from file sync.

## 0.6.2-rc.3

- See queued and moving books in catalogue results. The catalogue refreshes when visible books finish moving.
- Optionally preview and rename files using a destination convention as part of a filing move.

## 0.6.2-rc.2

- Keep an approved author-folder route when background author linking leaves the reviewed destination unchanged.

## 0.6.2-rc.1

- File a selection into existing or new author folders, including shelves arranged by surname initial.
- Queue approved moves, continue working in the same catalogue results, and follow progress from Moves.

## 0.6.1 — stable release

- Search by title, author or across the catalogue. Exact titles rank first, quoted phrases match in order, and common accent and punctuation variants match.
- Use title suggestions, highlighted matches and language filters. Large result sets show a capped count while keeping matching books browsable.
- Review and save provider metadata from Quick View. Shared books show the location permitted for the recipient. Returning from Book Details restores the catalogue page.
- Shelf settings and removal confirmations fit narrow screens.

## 0.6.1-rc.9

- Find book details from Quick View and save reviewed provider metadata and covers without leaving the catalogue.

## 0.6.1-rc.8

- Fit shelf settings, including the removal checklist and confirmation, within the Settings panel on desktop and mobile.

## 0.6.1-rc.7

- Stop counting search results at 101 matches and describe each loading state.
- Suggest recorded languages from the current search and preserve search context when opening a suggestion or reader.

## 0.6.1-rc.6

- Show permitted file locations in Quick View and make Quick View available for shared books.
- Return from book details to the previously displayed catalogue page without loading the results again.
- Show a book’s language on results and add Language to the standard catalogue filters.

## 0.6.1-rc.5

- Run title, author, and text lookups independently so combined searches stay responsive in large catalogues.

## 0.6.1-rc.4

- Find books with common punctuation and accent variants. Prefer matching title and author credits, show highlighted excerpts, and suggest title corrections after an empty search.
- Narrow candidate lists for verified single-term searches in large catalogues.

## 0.6.1-rc.3

- Verify catalogue search text before returning results. Keep literal partial matches for single terms and require whole words in multi-word searches.

## 0.6.1-rc.2

- Choose Title, Author or Everywhere, and use keyboard-friendly title suggestions to open a matching book.
- Match complete words in titles and accelerate exact phrases with a positional index on MariaDB and MySQL.

## 0.6.1-rc.1

- Match quoted searches as phrases, put exact titles first in the relevance sort, and explain matches outside the title.

## 0.6.0 — stable release

- Search private reading notes across books and sync private EPUB annotations with KOReader. Reader controls include more navigation and layout options.
- Browse Library Statistics and follow counts into the catalogue. Discover and curate Subjects, and review bulk additions, removals or replacements.
- Compare Comic Vine results from Book Details, apply reviewed metadata to owned comics and sync supported fields into eligible CBZ files.
- Readers now configure their own Google Books and Comic Vine keys in personal Library settings. The former instance Google Books key is retired on upgrade.

## 0.6.0-rc.18

- Edit subjects in bulk with reviewed Add, Remove and Replace operations for checked or matching publications.

## 0.6.0-rc.17

- Open **Find book details** to search book providers or compare an owned comic on Comic Vine. File and reading-app commands are grouped under **More actions**.

## 0.6.0-rc.16

- Prepare and reuse the whole-library count during sustained filtered browsing. Clearing filters still loads a fresh page.

## 0.6.0-rc.15

- Return the exact catalogue total with the first page when clearing all filters.
- Reuse the selected publication IDs when loading a single-subject page.

## 0.6.0-rc.14

- List format choices in index order and request common counts while loading the results.
- Retain the grouped search plan for phrases and scoped searches.

## 0.6.0-rc.13

- Load the All publications filter options with the first page. Count common catalogue selections using covering indexes.
- Page subject matches before loading full publication records. Streamline broad search and author suggestions.

## 0.6.0-rc.12

- Page through the subject index before counting publications so Discover → Subjects opens promptly on large catalogues.

## 0.6.0-rc.11

- Browse imported subjects in Discover, combine topic filters, and curate broader topics with multiple paths.
- Add subjects to checked publications or all matching results through the catalogue review and Undo workflow.
- Retire curated Genres from discovery and editing. Existing genre assignments, saved filters and curation archives support migration.

## 0.6.0-rc.10

- Provider settings show usage and inline connection results for all five providers. The default instance limits are 1,000 Google Books requests per Pacific day and 200 Comic Vine requests per rolling hour.

## 0.6.0-rc.9

- Open Statistics from the left menu, immediately below Continue reading.

## 0.6.0-rc.7

- Readers manage their Google Books and Comic Vine keys in Personal settings → Library. Google Books lookups use the reader’s own key and share a 1,000-request daily allowance when readers use the same key. On upgrade, the former instance key is retired.

## 0.6.0-rc.6

- Load Statistics from a private snapshot and refresh it in the background. Combine catalogue totals and chart data in one query.

## 0.6.0-rc.5

- Open Statistics from Home to see book counts, catalogue composition, monthly additions and fiction genres. Follow a chart category to browse its books.



## 0.6.0-rc.4

- Sync highlights and notes both ways between the Library reader and the optional KOReader plugin for paired EPUBs. Concurrent annotation edits keep both versions.

## 0.6.0-rc.3

- Compare an owned comic with a credited Comic Vine reference from Book details. Administrators can enable personal, non-commercial lookup.

## 0.6.0-rc.2

- Search private annotations across books from Home, reopen a saved passage, and export matches as Markdown, CSV or JSON.
- Preview and apply selected ComicInfo.xml fields in eligible CBZ files, with the original retained for recovery.

## 0.6.0-rc.1

- Copy a link to the current EPUB passage or PDF and comic page.
- Read EPUBs in two columns, select a locally installed font, and navigate print page labels. Open supported fixed SVG drawings and XHTML pages with positioned text and images.
- Browse PDF page thumbnails, trim margins, and reflow selectable PDF text. Split wide comic pages, adjust facing pages and continue to the next comic in a series.
- Track active reading and a daily goal on this device, with estimated time remaining.

## 0.5.2 — stable release

- Resume from a saved reading position, highlight across PDF pages, follow PDF links and review private bookmarks, notes and highlights. Hand off a reading position to a paired RustReader client.
- Review FineReader returns as a batch, keep searchable copies or confirm in-place replacement for eligible PDFs with retained originals.
- Look up metadata for a shelf, compare provider results by field, file reviewed Incoming books and grant read-only access to several shelves in one review.

## 0.5.2-rc.6

- Save highlights spanning PDF pages, open embedded web and document links, and return to the original passage.
- Bookmark a PDF page directly and review personal bookmarks, highlights and notes together. Page-turn keys respect the reading area.
- On small screens, keep reading navigation and Find visible and group secondary controls under More.

## 0.5.2-rc.5

- Continue from private reader checkpoints in Home and the sidebar. Recently opened books have their own row.
- Highlight a selection or add a private note in EPUBs and text PDFs. Undo a highlight while preserving other notes.
- Hand off the current place to a paired RustReader client. Book details show its published page or passage and link directly to annotation import.

## 0.5.2-rc.4

- Replace eligible FineReader returns in place, individually or in a confirmed batch. Preserve catalogue metadata and retain a private original for recovery.

## 0.5.2-rc.3

- Detect FineReader returns as a batch arrives. Keep reviewed searchable copies together and open them beside the original book.
- Repeat an OCR export for eligible shelf PDFs using the last working folder and language note.

## 0.5.2-rc.2 — shelf workflows

- Start a Library of Congress and Google Books lookup for an owned shelf, review the combined results and apply approved updates across pages.
- File reviewed Incoming books using remembered genre destinations and a single move approval. Review access changes and override destinations before moving files.
- Select several shelves and named readers in Shared libraries. Review the Files access of each pair and confirm ready grants together.

## 0.5.2-rc.1

- Create a first reading list with the current book from Full details. Search the selected metadata provider directly from a book and save the compared fields with your existing file-sync preference.
- Mark a visible Incoming selection reviewed and undo the batch while the books and their decisions still match.
- Sync matching manually edited books from the results header. Retry a folder scan directly beside a failed scan or a scan that found missing files or metadata errors.

## 0.5.1 — stable release

- Browse received read-only shelves and authorized books alongside your own. Settings groups scan status, shelf management, reader setup and diagnostics by task.
- Save metadata with a remembered file-sync preference, sync previously edited books from a filtered selection, and inspect each book’s change history, write results and restore options.
- Rescan an individual folder and reconcile direct disk changes on eligible Local shelves. Recover a catalogue record when its source is restored from Deleted files.
- Queue workers when work is requested, inspect queue health, and review Incoming books without one-day deferrals.

## 0.5.1-rc.6

- Remove one-day deferrals from Incoming books. Previously deferred books return to To review.

## 0.5.1-rc.5

- Finish legacy author migration in resumable catalogue ranges. Regular queue checks use the indexed author-linking status.

## 0.5.1-rc.4

- Fill the width beside navigation in the catalogue and shelf Covers views. Columns respond to the available space.
- Check accepted Files access before offering shelves for read-only sharing and explain how to make individual shelves eligible.
- Detect same-size edits with unchanged modification times on directly reconciled Local shelves. Preserve Library records across identifiable same-shelf disk renames with a new Nextcloud file ID.
- Queue requested work and catalogue indexing as changes are saved. Separate interrupted scan recovery from maintenance and show scheduler, queue and maintenance status in Administration → Library.

## 0.5.1-rc.3

- Rescan an owned folder and its subfolders from the catalogue. Local storage refreshes the Nextcloud Files index first, and the gallery updates after the scan.
- Group catalogue maintenance in Folder, Shelf or Catalogue actions. Keep browsing controls and pagination visible.

## 0.5.1-rc.2

- Reconcile selected Local shelves with the on-disk files during scheduled scans.
- Hide confirmed missing publications from active browsing and keep their saved Library details for recovery.
- Use Nextcloud Deleted files for explicit publication deletion. Restoring a source can reactivate its original catalogue record.

## 0.5.1-rc.1

- Show received read-only shelves in Home and Shelves, and include readable shared items in Library and Nextcloud searches.
- Use the standard shelf and book views, generated covers, and personal notes, favorites, reading status and lists for shared publications.
- Organize personal settings around scan status, searchable shelves, reader setup, import and export, and diagnostics. Configure server-wide worker intervals in Administration.

## 0.5.0 — stable release

- Read EPUBs, PDFs and comics in Library, sync reading positions, and share shelves or selected books read-only.
- Review provider suggestions, organise incoming books and write approved metadata changes to eligible files with retained originals.
- Includes the German localization review and fixes for curation archive review, cleared series parts and Incoming deferrals since RC5. Supports direct upgrades from 0.3.0 on Nextcloud 33–35.

## 0.5.0-rc.5 — release candidate

- Enable Library on MySQL-backed Nextcloud Snap installations while preserving existing library roots and long Unicode folder paths.
- Find Library of Congress editions from current Folio records. Cache Google Books suggestions only when the response permits caching.
- Preserve accepted provider attribution when Library re-extracts a book’s metadata. Undo applied catalogue changes across a lookup batch while protecting books with later edits.
- Browse shared books by author, series or genre, return to filtered results, and see when a Files invitation needs acceptance. Opening a cover, reader, download or Files link checks current access.

## 0.5.0-rc.4 — release candidate

- Library Settings lists all recurring and on-demand jobs, including queued metadata writes, provider file writes and single-book write-back. Administrators can adjust each recurring worker’s minimum interval. Each account sees its own work and failures. See [Jobs and schedules](docs/user-guide.md#authors-03-development).

- Generate covers from large non-solid comics with per-image limits, read local ZIP-based books in place, and send page one first for large local PDF previews.

- Read supported fixed raster pages in mixed-layout EPUBs and review RustReader bookmarks and annotations before importing them.
- Keep Dashboard books available after a failed refresh, show descendant-aware genre counts and report incomplete OCR comparisons.

## 0.5.0-rc.3 — release candidate preparation

- Review file-write status in Book details and choose individual files when a bulk sync encounters conflicts. Declined companions keep their original bytes through apply and restore.
- Retry an unavailable inference history while retaining selected fields. Catalogue bulk selection now has a dedicated owner.
- Build frontend assets from locked dependencies and check the packaged JavaScript against the build and inventory. Release verification includes a populated Store upgrade.

## 0.5.0-rc.2 — release candidate

- Show saved shelf totals on reload and refresh them after catalogue scans. Expand shelves while counts load and retry a failed folder request in place.

- Queue writable metadata changes directly from Book details. The background file-sync worker combines compatible pending edits and sends conflicting file values for review.

- Hide disabled shelves from Shelves and the shelf list on Home. Re-enabling a shelf restores its listing with its existing indexed publications.

- Preview and sync approved catalogue fields to selected EPUBs, PDFs and uniquely paired OPFs. Completed magazine naming runs can sync their changed fields, with per-file verification, retained originals and conditional restore.

- Delete one or several selected books from Covers or List. Review the exact files before confirming, see each result, and keep skipped books selected. Quick view also offers single-book deletion.

- Generate first-page PDF covers on demand, including large local scans. Administrators can limit server rendering to one or two requests, test a specific book, and enable a bounded browser fallback for installations without a PDF preview provider.

- Open a book’s containing folder from Book details. Browse the indexed publications in that folder and its subfolders, and use the folder path to navigate up to its shelf.

- Discover suggested magazine naming rules from indexed filenames in a catalogue selection. Review examples and ambiguous names before previewing and approving a rule. Reuse approved search rules for future imports or undo their changes as a group.

- Open, edit or look up a book from the compact phone header. Edit details starts with the form and keeps View details in reach. Authors, series and genres follow the title fields.

- Search a metadata provider from a compact query preview, with Edit search available to change it. A single exact ISBN match opens the comparison automatically, and reviewed suggestions can be saved directly to the catalogue.

- Show Printed issue and Cover date options for periodicals and records with existing issue metadata. Review saved classifications as compact entries and open the scheme-aware fields when adding or editing a classification.

- Review magazine issue numbers and cover dates from filenames and folders, including month ranges and run-specific numbering conventions. Search and browse the reviewed issues while preserving collection order.

## 0.5.0-rc.1 — release candidate

- Filter PDFs by text quality, send working copies to FineReader, and compare the returned pages and metadata. Keep a searchable copy or replace an eligible original with a verified backup.

- Select a subject on a book’s details page to open the catalogue filtered to that exact subject.

- Added trusted-device offline reading, verified RustReader passage exchange, local dictionaries and speech, range search, selected-page PDF OCR, figure capture and annotated PDF export.

- Find a passage in an EPUB, keep private bookmarks, highlights and notes, copy an attributed quotation, and switch between recently read books. The reader can preview an addition to a linked Nextcloud note and detects concurrent edits. Personal curation archives include annotations from Reading tools.

- Read PDFs and ZIP, RAR or 7z comics in Library. Resume a page or spread, switch reading direction, search PDF text across pages and save private highlights and notes.

- Read and jump between chapters in local, reflowable EPUBs up to 2 GiB using the authorized open file. Remote or temporary-copy sources retain the 256 MiB limit.

- Preserve the accessible names of SVG-wrapped EPUB illustrations, including a book that opens on a single image.

- Speed up OPDS searches on large indexed libraries and return one acquisition entry per edition when its title and identifiers match the same ISBN.

- Search within a selected shared shelf, page through received shelves in OPDS and use Moon+ Reader’s search button to find and download books.

- See private Library and KOReader positions in Book details, Home and the Nextcloud Dashboard. Recover an earlier checkpoint for either reader and see when a source replacement prevents exact resume.

- Make chapter, passage and navigation links readable when following the Nextcloud theme, including under keyboard focus.

- Check the last request and successful position sync for individual reading devices. Personal settings now show which installed readers can resume a book.

- Reuse rendered EPUB chapters and illustrations after checking file access. Simultaneous requests for the same resource share the first render.

- Read shared EPUBs with current file permissions, return to the same filtered book, and see an explanation for protected or fixed-layout publications.

- Transfer personal EPUB and KOReader checkpoints with curation archives, review file identity before restore and clear your reading history from personal settings.

- Sync a book’s exact reading position between KOReader devices using a separate login per device. Enable the books you want to sync in personal settings.

- Connect a reading app to a private OPDS catalogue. Browse books, authors, series, genres, lists and shared shelves, search, download by byte range and disconnect each device from personal settings.

- Resume at the same passage across different screen widths and text sizes. Library retains prior reading checkpoints and safely retries an interrupted save. Existing preview positions carry forward on the first new save.

- Read illustrated, reflowable EPUB 2 and EPUB 3 books inside Library. Open a chapter from the contents and continue at your saved passage on another device. Reading appearance offers adjustable type size, line spacing and light or dark themes, with passage retention during reflow.
- Retry thumbnail locks after brief database contention so a completed cover can still reach the reader and the next request can use it.
- Preserve the PDF document information dictionary for Poppler readers when an approved provider edit changes only XMP, including publisher and classification updates.

## 0.4.0-rc.2 — release candidate

- Show first-page covers on demand for 7z comics stored with a CBZ or CBR extension. The comic Docker image includes 7-Zip.

- Catalogue CBR comics, read bounded ComicInfo metadata and cache first-page covers on demand. Local CBZ files read metadata directly from their ZIP directory, including on wrapped external mounts. Comic archives with exchanged CBR and CBZ suffixes use the actual container format.

- Book details now shows bibliographic facts beside the cover and offers reviewed filename corrections for ISBN-like PDF titles. Open a single-book metadata lookup from the header, compare editions and save selected fields.
- Scanner differences, reading notes and history have dedicated disclosures. Next and Previous return the catalogue to the first result on the new page.

- Recover EPUB covers referenced by an opening page and generate PDF first-page thumbnails through a configured Nextcloud preview provider. Cover requests use an owner-scoped cache and coalesce concurrent misses.

- Fixed large external shelves stopping after the first 200 files when Nextcloud refreshed a folder ETag. Root scans now verify membership before marking files missing and retain indexed publications for retry if the shelf changes.

## 0.4.0-rc.1 — release candidate

- Promote the alpha.11 feature set for release testing. Users upgrading from alpha.11 retain their catalogue, sharing grants and provider history. This version uses the same database schema and API.

## 0.4.0-alpha.11 — prerelease

- Import embedded EPUB package and PDF document metadata, including Calibre fields, Dewey and Library of Congress classifications. PDF extraction and reviewed PDF writes use the bundled reader on servers with Python 3.10+ and PHP process execution enabled.

- Review Google Books or Library of Congress suggestions and save eligible fields to EPUB or PDF. The catalogue receipt and queued file write are recorded together. Source updates retain a verified original for conditional restore.
- Look up Library of Congress and Dewey class codes, inspect per-book provider history, and select previously unchecked, changed or failed books for bulk lookup.
- Configure instance-wide daily provider budgets, test connections and view local usage in Administration → Library. Google Books credentials use sensitive Nextcloud app configuration.

## 0.4.0-alpha.10 — development

- Re-file selected books or an entire catalogue search into an existing or newly created folder. Preview collisions, exclusive OPFs and changes in shelf access. Writable cross-mount transfers verify file contents, retain Library book identity and record retry and conditional Undo.

## 0.4.0-alpha.9 — development

- Browse a book in reading mode or open it for editing from Incoming. Resume the pending queue from Home and save, mark reviewed and advance from Details.
- See scan outcomes and edition matches before making a selection. Compare proposed corrections, inspect a selection across pages and open an eligible Undo from the result.
- Preview recipient access before sharing and pin saved searches for quick access. Additional focused checks cover backup, Home health, Notes and Unified Search.

## 0.4.0-alpha.8 — development

- Add Library of Congress as a fourth metadata provider with reviewed individual/bulk lookup, administrator controls and source-labelled receipts. Share bounded SRU/MARC parsing with DNB while retaining separate identities, caches and pacing. Live LoC verification remains pending endpoint availability.

- Add DNB (German National Library) ISBN/title-author lookup without an API key, including administrator controls, batch lookup, source-labelled receipts and the existing reviewed Save/Apply/Undo workflow.
- Parse bounded MARC21 XML with safe CQL literals and shared request pacing; keep covers and linked external descriptions outside this adapter.

- Preserve the path-extraction worklist while refreshed proposals load after applying changes.

## 0.4.0-alpha.7 — development

- Preserve incoming shelf, filter, page history and checked books across reload, Details, provider lookup and path extraction.
- Add an independent shelf selector and a scoped path-extraction shortcut with return navigation.
- Skip empty filtered windows with a bounded 200-record search and an explicit continuation when older books remain.
- Keep organisation-job polling on its active tab; retain page and selection after failed navigation requests.
- Start incoming and provider workbenches without a blocking catalogue query. No database migration.
- Add focused desktop/mobile intake journeys and a real-life working handbook; document the 0.5 reader-integration roadmap.

## 0.4.0-alpha.6 — development

- Add durable incoming-book review and reviewed background organisation with per-book conflicts, progress and conditional Undo.
- Add private change history and versioned curation archives with destination-owned restore matching, bounded background work and resumable uploads.
- Add linked Files notes, Unified Search, Smart Picker and native Dashboard integration; configurable Home cards and background health counts.
- Add optional genre hierarchy/starter vocabulary and scheme-aware classifications.
- Add separately confirmed EPUB 2/3 metadata write-back with staged originals, guarded source writes, restore and recovery evidence.
- Add Open Library edition browsing and Google attribution/quota refinements.
- Update English/German strings and the schema/reference documentation. Existing Arabic remains available; new Arabic UI work is excluded.
- Fix the migration cursor name and PostgreSQL boolean predicates found by populated source-upgrade tests; add missing write-back and classification routes.
- Reduce incoming-review and Home query cost on a synthetic 100k-book catalogue; keep catalogue ownership checks and bounded result pages.
- Refuse remote/encrypted source write-back before opening writable streams; seekable temporary streams do not establish safe commit/rollback. Library-only metadata edits remain available.
- Validate staged originals before EPUB writes and rollback; retain unresolved recovery copies and reject stale or replaced source files.
- Identify the selected field when complex EPUB metadata prevents write-back; let users preserve it and preview other fields without changing the source.
- Make archive restore resumable after worker failure, preserve validated source evidence, explain conflicts, and show named relationships and cover removal before approval.
- Improve keyboard typeahead, accessible labels, independent notes/history failures, native Dashboard layout and mobile review tables.
- Require exact recovery markers and unchanged permissions before removing a legacy managed Files share; retain changed shares with manual recovery guidance.
- Check live source revisions before history Undo, isolate background-worker failures and discard late editor responses after navigating to another book.
- Preserve archive quota retries, include framing in size budgets, bound review responses and accept empty archives without errors.
- Refuse incomplete relationship exports and explain indexing-related restore pauses; escape imported titles in generated reading notes.
- Restore edition-browser keyboard focus and fall back to To-read books when Home's selected list is deleted.
- Add focused populated-upgrade, cross-database restore, concurrency, source-byte recovery and browser fixtures. Focused signed-package upgrade and rollback checks pass on NC34/MariaDB; broader release certification remains separate.

- Reuse current catalogue assets on maintenance pages and align the startup watchdog. Package audits reject stale asset references and version markers.

## 0.4.0-alpha.5 — development

- Add per-book query/provider refinement, review filters, selected-field counts and conservative missing-field selection to bulk metadata lookup.
- Bind approvals to review versions, reject stale selections and submit browser bulk applies in groups of ten with progress.
- Preserve applied-change receipts and conditional Undo for 90 days after application, independently of 30-day suggestions; allow explicit receipt deletion.
- Honor provider Retry-After cooldowns and expose normalized language suggestions in one-book and batch review.
- Add deterministic provider fault checks, SQLite/MariaDB integration, focused desktop/mobile journeys and a synthetic 100k-book scale fixture. No new migration or full release certification.

- Unify single-book and batch provider receipts, verified provenance and conditional Undo while retaining one editor Save/Discard transaction.
- Add explicit Open Library cover comparison and approval, bounded private preview storage and atomic text/cover Save with original-cover restoration. Google Books cover saving remains unsupported.

## 0.4.0-alpha.4 — development

- Add explicit background lookup for up to 50 selected owned books, with catalogue and personal-list entry points, provider selection and a missing-fields default.
- Persist edition review and field choices; support per-book and selected-book Apply, partial conflicts, source receipts and conditional Undo.
- Add bounded retries, worker leases, pause/resume/cancel, account-scoped history and 30-day retention through an additive migration.
- Add focused disposable SQLite/MariaDB and desktop/mobile browser checks. Large-catalogue acceptance and broader provider checks remain pending.

## 0.4.0-alpha.3 — development

- Add selected-book sharing for a fixed list of up to 100 books without granting folder-wide Files access. Review exact titles and paths before confirming.
- Protect downloads and covers with current grant checks, source identity checks and shared file locks. Existing Files-backed shares retain their behavior.
- Handle single-byte download ranges explicitly, including suffix ranges, unsatisfiable ranges and stale If-Range requests, without buffering large files.
- Keep sharing lock keys within Nextcloud's 64-character database limit so repeated grants and revocation work on MariaDB.
- Add populated MariaDB upgrade, large-catalogue and streaming checks; keep verification local for this development deployment.

## 0.4.0-alpha.2 — development, unreleased

- Add optional Google Books volume lookup beside Open Library in Book Details. A server-side API key is required; owners explicitly choose the provider and review selected fields and ISBN/GGKEY identifiers before Save.
- Add administrator settings for enabling metadata providers, entering or removing the Google Books API key, and following the setup steps. The stored key is never shown in the browser.
- Keep requests account-scoped, bounded, paced and separate from scans and shared-library browsing. Goodreads and Amazon remain feasibility investigations.

## 0.4.0-alpha.1 — 2026-11-05, developer instance

- Add explicit one-book Open Library lookup and comparison in Book Details. Selected suggestions enter the existing draft and require Save. ISBN edition matching, account-scoped caching and cross-worker request pacing guard the external requests.
- Add an additive grant schema and a separate read-only shared-library surface for named Nextcloud users. Owners review the recipient and Files access mode before confirming. Recipients browse/search a permission-filtered shelf, view guarded covers and open readable files; owners can revoke access.
- The signed package passed source and schema checks and was installed on developer NC34. Full multi-user release certification, provider provenance, conditional reversal and selected-book batch work remain open.

## 0.3.0 — 2026-11-04

- Publish the accepted 0.3 feature set as the first stable Library release for Nextcloud 33–35.
- Retain RC3 functionality, including bounded title/description search on large catalogues.
- Update release identity, package signatures and public documentation; no database migration.

## 0.3.0-rc.3 — replacement candidate

- Replace the first RC after removing private test evidence, local infrastructure references and real-catalogue imagery from the public Git history.
- Keep the database schema unchanged; use bounded indexed candidates for title/description search on large catalogues and update the release identity and browser asset names.
- Recheck the exact signed replacement before publishing it. The old RC must be withdrawn when the replacement is live.
- Exclude local Python virtual environments from release archives.

## 0.3.0-rc.1 — 2026-10-24

- Freeze the 0.3 catalogue, author/series/genre editor, metadata review, reading-list, and file-handling workflows for release-candidate certification.
- Show catalogue pages before exact totals and keep indexed sort orders responsive on large libraries, as introduced in alpha.42–43.
- Refresh release metadata and public screenshots for the first 0.3 App Store prerelease. No new schema migration beyond the migrations already shipped in the alpha series.
- Declare the existing reading-status sort column and index in the install schema, matching the alpha.40 migration on fresh SQLite, MariaDB and PostgreSQL installations.

## 0.3.0-alpha.43 — 2026-10-24

- Page Publication date, Series, Recently opened and Format on indexed, narrow item rows before loading full metadata. A forward migration adds three composite sort indexes and a format sort value backfilled from file extensions.
- Keep the indexed format value current when scanning a file whose extension changed. Stable ID tie breakers make paging deterministic; date and recently opened ties now follow descending title order, while Series dates follow ascending order.
- Retain alpha.42's immediate sorting feedback and separate exact count.

## 0.3.0-alpha.42 — 2026-10-24

- Show sorted catalogue pages before calculating the exact total. Next/Previous use a one-row lookahead, and a separate request fills in the count without blocking the visible results.
- Place a visible loading indicator beside Sort and catalogue status; retain results on request failure and offer Retry. Cache recent counts across sort changes and refresh after review updates.
- Render Home and Shelves before their aggregate summaries finish. Show root links and loading/retry feedback while counts and folder hierarchy load.
- Keep book-neighbor navigation working while a catalogue total is pending. No database migration.

## 0.3.0-alpha.41 — 2026-10-22

- Restore the full catalogue row after narrow status-sort pagination. Nextcloud's query-builder clone shares its selected columns; alpha.40 returned sorted IDs but omitted book metadata in those rows. This also corrects metadata loss on later pages of other sorted views.
- Keep the indexed reading-status order and its measured large-catalogue response time.

## 0.3.0-alpha.40 — 2026-10-22

- Materialize and index reading-status order, then page through narrow item IDs before loading metadata. The installed alpha.39 query took about 22 seconds for the existing catalogue books, compared with about 9 seconds for the existing title view. An additive migration backfills existing statuses.
- Update the cover-paste instructions and release verification record.

## 0.3.0-alpha.39 — 2026-10-22

- Keep Review queue in place after applying a scanner suggestion, show the outcome and advance to the next pending suggestion. Show linked covers in the workbench and result rows.
- Make Reading status visible in the catalogue toolbar and add a stable reading-status sort with a stated order.
- Make the whole book cover a clipboard-paste target, with a file-picker fallback where clipboard image access is unavailable. Reduce the cover action overlays so more artwork remains visible.
- No database migration.

## 0.3.0-alpha.38 — 2026-10-22

- Add ASIN and GGKEY identifiers, a 20-language starter picker, reordered catalogue filters and sorted Previous/Next book navigation.
- Improve path extraction with per-file Apply and Undo, subfolder and file-order controls, underscore replacement, a supplied Title - Author pattern, ISBN capture and inline placeholder help.
- Add a reversible To delete state for books on read-only mounts, while retaining confirmed source deletion where permissions allow.
- Fix title/description substring search on SQLite, reading-list availability labels and worklist history after Apply.
- Additive migrations support deletion markers and file-worklist ordering. Hosted CI passed 79 browser journeys; the signed package is deployed on developer NC34.

## 0.3.0-alpha.37 — 2026-10-21

- Add a reversible To delete state and review queue for source files on read-only mounts.

## 0.3.0-alpha.36 — 2026-10-21

- Assign saved, supplied or draft filename/path patterns per file in a bounded worklist. Bulk assignment includes only complete structural matches and selects empty fields only.
- Review fields from different patterns together, with per-file server parsing and atomic Apply/Undo. Keep pattern configuration collapsed during routine review.
- Update the extraction guide and human test case for mixed naming conventions. No database migration.
- Update the release build to Vite 7.3.7 after its security advisory.

## 0.3.0-alpha.35 — 2026-10-20

- Group sidebar destinations into Library, Discover, Your lists and Review and cleanup.
- Use matching decorative icons, section labels, separators and a clear review disclosure arrow.
- Replace the dashed new-list callout with a quieter highlighted action.
- Apply the same navigation treatment to the language and publisher/subject review pages.
- Retain existing destinations, active states, keyboard behavior and pinned catalogue Settings. No database migration.

## 0.3.0-alpha.34 — 2026-10-20

- Use readable theme foregrounds for errors and destructive controls.
- Keep profile search drafts separate from applied result and return contexts.
- Share catalogue filter keyboard selection and lookup feedback.
- Reserve mobile navigation clearance and align view switches and toolbars.
- Align Publication / periodical, Shelf and Covers terminology.
- Reuse the language picker in cleanup forms and align maintenance navigation.
- Normalize review typography, card context and directory framing.
- Verified with 77 packaged browser journeys; signed package deployed to developer NC34. No database migration.

## 0.3.0-alpha.33 — 2026-10-20

- Align picker keyboard selection and explicit subject creation; fix initial ArrowUp navigation.
- Keep directory draft queries and applied searches clear across sorting and Back navigation.
- Restore catalogue/directory scroll position and focus after opening Details.
- Reduce catalogue controls, emphasize book identity and adapt preview width to book count.
- Share Author/Series book toolbars and cards; add server-side Series title search and sorting.
- Flatten narrow settings forms and distinguish Publication from Series suggestions.



## 0.3.0-alpha.32 — UI consistency

- Restore Home covers and make cover/title links open the book editor consistently; retain an explicit Quick view action.
- Put catalogue search first, keep saved-search naming secondary, and preserve filters on sorting.
- Protect author, series and reading-list drafts; share Save/Discard controls and removal confirmations.
- Align remote suggestions with loading, retry, keyboard selection and creation only after a successful empty lookup.
- Share page typography, focus/touch styling, review comparisons and operation status; put shelf setup ahead of advanced settings.
- Show import errors in the maintenance shell with editable input and current/proposed values.
- No database migration. App Store certification and manual assistive-technology acceptance remain separate gates.

## 0.3.0-alpha.31

- Add confirmed source-file deletion from book Details, with shared-OPF retention and guarded empty-parent cleanup.
- Preserve Nextcloud trash handling, validate identities and revisions, and report partial cleanup outcomes. Remove catalogue/search/duplicate links after successful file deletion.
- Keep reading-list entries as unavailable, retain entity identities and restore the originating view after deletion. No schema migration.
- Compact final JavaScript whitespace after bundling, recovering frontend package headroom without increasing size limits.

## 0.3.0-alpha.30

- Authors directory: displayed-name A–Z by default, reverse-name and surname sorting, debounced three-letter search and restored return context.
- Shared Authors, Series and Genres browser, including paged genres.
- Compact directory rows with linked book counts and up to three lazy-loaded book-cover/title previews. Existing author typeahead remains lightweight.
- Additive `library_authors_display` ordering index; no author names or book metadata are rewritten.

## 0.3.0-alpha.29

- Resolve selective author-name candidates before catalogue joins, restoring fast content search without waiting for reindexing after author renames. Keep complete results for broad queries.
- Label the catalogue filter Author; accept partial names and surnames when no exact legacy/full-name match exists. Speed up canonical suggestions and include names occurring within display/sort names.
- Correct the language-filter SQL expression and add repeatable real-catalogue SQL/browser probes, isolated search/filter/bounds regressions and human testing steps. No database migration.

## 0.3.0-alpha.28

- Replace destination-author Search and select controls with a three-letter typeahead, direct keyboard/pointer selection and explicit creation after no matches.
- Cancel stale searches and invalidate the previous review when the destination changes. Keep reviewed confirmation and Undo. No database migration.

## 0.3.0-alpha.27

- Consolidate Authors, Series, conflict review and legacy bookmarks on one book editor, preserving Back context and redirect feedback.
- Show compact saved metadata status below Nextcloud interactions, before imported suggestions and file metadata. Use assigned authors for completeness once migration is ready.
- Omit the unused legacy editor bundle from release packages; retain compatible mutation endpoints. No database migration.
- Add browser entry-point and mobile disclosure journeys, and redirect/ownership/status runtime checks.


## [Unreleased]

- Make book-detail text links visibly underlined, link the file location to Nextcloud Files, and collapse file metadata at the bottom with indexed file size.

- Combine authors, series and genres into compact responsive rows, with linked names, accessible edit/remove icons and inline suggestions. Show the series part once and retain one Save/Discard workflow.

- Keep Save/Discard visible while editing book details, and stage a chosen author or series with one selection instead of an extra confirmation click.

- Show a compact, reduced-motion-aware spinner beside desktop and mobile catalogue search while a catalogue request is loading.

- Find books through partial preferred or sort names of their linked authors in general catalogue search. Author renames affect results immediately; source creator credits remain searchable and unchanged.

- Preserve comma-containing subjects and classifications through full-details, sidebar and legacy saves; use semicolons or newlines for scalar text entry.
- Match individual language codes inside multi-language metadata without matching regional-code prefixes, and normalize valid source code lists to the editor's delimiter convention.
- Import ComicInfo Series/Number into dedicated series fields while retaining legacy publication data; preserve commas within a CBZ creator credit.
- Add per-field rescan protection for new manual publication edits. Existing edited books retain conservative whole-item protection; scanner candidates remain available for review. Pipeline v11 refreshes unchanged files on the next full scan.
- Align sidebar identifier choices with ISBN/ISSN and remove stale metadata help and checksum feedback.

- Keep only the active versioned Vue JS/CSS bundle in the source checkout. Builds now prune obsolete bundle pairs; earlier versions remain available in Git history, and release archives continue to include only the active assets.

- Reconcile changed Nextcloud file IDs during scans when a file remains at the same exact path and its former ID is no longer live. Retain the Library file and item IDs, update reading-list guards atomically, and refresh metadata from the newly identified file. Skip path-recovery lookups on a root's first import.

- Restore publication sidebar details and author/series links for identity-linked books. An undefined URL helper caused a blank panel; the repaired alpha.9 asset has a new cache-busting filename.

- Add reviewed series moves and whole-series merges with private Undo history. Preserve imported book metadata, redirect future imports after a merge, and review changed imports before replacing manual assignments.

- Include active preferred author names in creator suggestions, matching the preferred or sort-name prefix and respecting the current catalogue filters. Keep imported source-name suggestions and exact creator filtering available.

- Queue whole-author merges and conditional undo for 501–5,000 linked books as durable background tasks. Show status and cancellation in Authors; reclaim abandoned workers, reject changed previews without partial writes, and retain account-private task history.

- Match likely duplicates using reviewed author identities while preserving conservative imported-name matching. Refresh affected duplicate indexes and discard stale decisions after author merge, reassignment, undo, or conflict resolution. Exact preferred-name creator filters now include books linked under different source credits.

- Fix seven author-pending updates to bind integer status values correctly on MariaDB, covering metadata editing, rescans, inference and scanner-candidate resets.

- Add per-book review of imported author changes: compare current assignments and incoming credits, keep assignments or use imported authors, reject stale previews, and remember reviewed source credits across rescans.

- Extend author profiles with optional private portraits and biographies, title search, covers/list views, date sorting and paged series grouping. Validate and resize uploads, reject stale edits, and remove portraits on account deletion.

- Begin 0.3 author management with additive identity/relationship storage and a resumable background migration.
- Preserve source credits, author order and existing library metadata; compare names conservatively without guessing comma conventions or expanding initials.
- Queue author changes from imports, edits and inference Apply/Undo; expose migration counts and retry through `occ library:authors:migrate`.
- Add an Authors directory with prefix search, paged books, unused-author filtering and revision-protected name editing. Preserve preferred names on rescans.
- Add reviewed author merging, selected-book reassignment, explicit homonym creation and conditional undo, with private durable history and redirects for later imports.
- Show preferred names on catalogue/Home, list entries and publication headings without rewriting source credits. Keep identity-linked sidebar navigation separate from legacy text filters.
- Bound interactive author changes to 500 books / 8 MiB of history; larger background merges, canonical search/filter/duplicate integration and the full 0.3 release verification remain pending.
- Reload Apache after disposable-instance redeploys so same-version route changes are not hidden by OPcache. Version 0.3 remains the first planned App Store submission.

## 0.2.0-beta.3

- Suppress title/author duplicate suggestions when issue, volume or stored series positions conflict.
- Treat leading-zero and equivalent decimal positions consistently while retaining shared ISBN and identical-content evidence.
- Include stored series metadata in both background duplicate scans and catalogue suggestions, preserving previously saved suggestion dismissals.
- Point App Store screenshots to the matching public release tag.

## 0.2.0-beta.2

- Update DOMPurify to 3.4.17 and source-map-js to 1.2.2 to resolve current dependency advisories.

- Import dedicated series names and positions from Calibre and EPUB 3 metadata, preserving fractional positions and leading zeros.
- Keep series positions paired with their source series when applying OPF sidecars; missing positions remain unknown.
- Refresh cached metadata after the importer revision changes while preserving manual corrections.
- Add regression and browser coverage for series extraction, sidecar precedence and corrected metadata after rescanning.

## 0.2.0-beta.1

- Fix manual duplicate-group detection on SQLite by binding aggregate thresholds as integers.

- Add private reading lists, book ordering and list-entry notes.
- Extract metadata from filenames and folders using editable suggestions, saved guided/advanced rules, live preview, per-book approval and reversible Apply/Undo.
- Review potential duplicates with optional suggestions while browsing; no automatic merging or deletion.
- Schedule scans with a change journal, incremental updates and periodic full reconciliation while preserving manual corrections.
- Improve large-library catalogue queries, indexing, metadata warning handling and cover delivery with bounded private thumbnails.
- Prepare signed release packaging for Nextcloud 33–35. This is a beta; source documents remain in Nextcloud Files and reading uses the installed file viewers.

## 0.2.0-alpha.29 — Suggested path assignments

- Suggest editable guided rules from year, author, series and language/genre filename and folder clues, with visible cautions for ambiguous interpretations.
- Preserve comma-separated surname/given-name forms as one author and retain numeric book titles such as `1984`.
- Selecting a suggestion updates the live preview immediately and folds away the detailed editor; generated rules use existing save, per-book review, Apply and Undo workflows.
- Bound detection to the selected path and current sample; suggestions make no metadata or source-file changes.

## 0.2.0-alpha.28 — Incremental scheduled scans

- Journal typed Nextcloud file changes, including before-delete folder events, by owner and target; coalesce repeated events without losing changes that arrive during a scan.
- Process changed publications and same-basename OPF sidecars directly; scan affected subtrees for folder and shared `metadata.opf` changes.
- Use a first full checkpoint, weekly full reconciliation and full fallback after root or scanner revision changes. Explicit manual scans remain full.
- Keep deletions visible as missing, protect corrections, and retain change events after cancelled or failed jobs.


## 0.2.0-alpha.27 — Metadata recovery and warning caching

- Isolate oversized extracted scalar fields, preserve valid metadata and accepted/manual values, and retain bounded rejected proposals for Review.
- Disable unsafe source-reset actions and provide hover explanations in English, German and Arabic.
- Cache unchanged deterministic warnings while keeping Review visible and explicit Retry available; persist cached-warning counters in scan history.
- Recover ten real PDFs and verify all some warning files, with browser and integration evidence.

## 0.2.0-alpha.26 — Scanner index reuse

- Reuse prepared scanner metadata and commit canonical/derived updates in short owner-scoped transactions.
- Skip derived-index rewrites when their versioned fingerprint matches; verify existing legacy contents before establishing a marker and repair stale indexes.
- Invalidate markers during explicit index repair; cover rollback, Unicode/numeric search grams, owner isolation and manual corrections.
- Add repeatable fixed-sample indexing benchmarks, integrity comparisons and measured developer NC34 evidence.

## 0.2.0-alpha.25 — Author-field scan recovery

- Isolate invalid extracted author values as safe Review diagnostics while retaining other valid metadata and previously accepted author fields. Keep manual/import author validation strict.
- Omit rejected author fields from scanner reset candidates; preserve user corrections and support recovery after source metadata is corrected.
- Advance metadata pipeline revision to v6 and add author-field regression coverage plus a repeatable full scheduled-scan acceptance monitor.

## 0.2.0-alpha.24 — Duplicate and catalogue CPU improvements

- Synchronize the schema reference with migrations, including retained legacy subject data; refresh development status, metadata storage and schema ownership documentation.

- Process duplicate work in bounded transactions, read frozen comparison groups in batches, and insert match keys together. Retain live revision checks for content hashing and review decisions.
- Reuse sanitized static Nextcloud translations in the catalogue, with bounded storage and language/locale invalidation; keep substitutions and options on the native path.
- Add repeatable catalogue CPU profiling and safe aggregate exports; update duplicate smoke selectors for the current UI.

## 0.2.0-alpha.23

- Stream PDF metadata prefixes and archive copies without buffering entire publications in PHP.
- Bind stale-worker timestamp cutoffs as integers to preserve fresh workers on SQLite.
- Enumerate registered Nextcloud publications in bounded Files search pages, resolve live nodes, check physical existence, and avoid missing sweeps when a root changes during traversal.
- Batch facet writes with database collation conflict handling; batch read-only inference snapshots and avoid redundant file-index reads. Preserve fresh locked checks for Apply/Undo.
- Load direct catalogue pages through narrow projections supported by covering indexes.
- Add administrator thumbnail storage/retention settings, rotating expired-entry cleanup, and a cache-owner registry that survives root removal.
- Add repeatable NC33–35 upgrade/browser/service checks and unprofiled scan memory measurements.

## 0.2.0-alpha.22 — Measured performance improvements

- Recover scans whose heartbeat stopped for 15 minutes, preserving history and preventing stale jobs from blocking scheduled runs.
- Deduplicate shared author/facet search keys while preserving canonical names; repair maintenance backfill failures.
- Batch search-gram INSERTs and catalogue identifier reads, and let status queries use the file-owner/status index.
- Load lightweight catalogue filter choices; retain remote publication/author/year suggestions and defer expensive summary counts.
- Use stable title/ID cursor anchors for Next/Previous catalogue navigation, retaining offset compatibility for direct page URLs and other sorts.
- Generate private thumbnails on demand, capped at 360×520 / 100 KiB; reuse source-revision caches with bounded eviction, live file access checks and account cleanup.
- Keep cover loading state inside each card and fetch covers near the visible viewport; add asynchronous image decoding.
- Add repeatable HTTP/SQL, browser, process/job/scan benchmarks and explicit opcode invalidation for developer deployments.

## 0.2.0-alpha.21 — Scheduled Library scans

- Add per-account hourly, six-hourly and daily scans, using Nextcloud background jobs and the existing scan history.
- Discover additions, source/OPF metadata changes and missing files while preserving corrections and skipping unchanged metadata extraction.
- Defer automatic scans while another scan is pending or running; cancel queued scheduled work on disable and clean up schedules on account deletion.
- Show the next due time and a Cron configuration warning, with contextual help in English, German and Arabic.
- Fix sidecar records incorrectly inflating missing-book scan totals.

## 0.2.0-alpha.20 — Duplicate suggestions while browsing

- Add an opt-in, account-scoped metadata index built in background batches and updated by catalogue edits and scans.
- Check up to 100 visible books in one asynchronous request, show possible-duplicate badges, and check individual books in the metadata sidebar.
- Provide direct comparisons and reversible review decisions, with access checks and explicit partial results for broad matches. Automatic checks never hash publication contents.
- Measure indexing, real HTTP lookups, storage and catalogue contention against a large catalogue books on developer Nextcloud 34.0.3; verify Chromium/Firefox desktop and mobile workflows.

## 0.2.0-alpha.19 — Possible duplicate books

- Add private background duplicate discovery under Review, with paged comparisons and explainable title/author, valid ISBN and optional identical-content evidence.
- Flag alternative formats and edition differences; save preferred-copy, keep-both and dismissal decisions without changing files or catalogue metadata.
- Revalidate source access and revisions, bound scan work and history, and clean up private snapshots and account data.
- Provide English, German and Arabic labels, contextual help, responsive comparisons and browser/integration evidence on developer Nextcloud 34.

## 0.2.0-alpha.18 — Whole-folder metadata analysis

- Analyse all indexed books in a chosen root/subfolder using a frozen guided/pattern/folder-rule definition, with background progress and cancellation.
- Save private results for seven days, filter outcomes, and reopen bounded 40-book pages for explicit review, Apply and conditional Undo.
- Share browser/server parser semantics, recheck live access and revisions, serialize worker retries, and bound history/result storage and cleanup.
- Keep large result/approval lists in keyboard-accessible scroll regions so review controls stay close to their content.


## 0.2.0-alpha.17 — Authors and metadata housekeeping

- Schedule bounded expiry of inference history and remove app-owned data, private list entries, preferences and queued scans on account deletion.
- Store ordered authors from structured EPUB/OPF metadata and approved path inference; preserve punctuation and exact deduplication.
- Support individual-author suggestions, landing pages and filtering while retaining existing full-field saved filters.
- Enable author review/Apply/Undo, scanner reset/protection and structured JSON round-trip; migrate legacy records in background batches.
- Preserve author punctuation in Maintenance chips and refresh indexes for bulk edits and scanner resets.


## v0.2.0-alpha.16 - development

- Review and apply selected inferred fields from the current sample, with explicit replacement approval and server-confirmed before/after values. Author inference remains preview-only pending structured author storage.
- Persist bounded review batches with source context, stale metadata/file checks, atomic Apply and conditional undo retained for seven days. Preserve unrelated fields and source files.
- Keep review history available after reload; expire unapplied reviews after 30 minutes.

## v0.2.0-alpha.15 - development

- Store series name, part in series and genre independently of the existing publication field. Preserve text numbering such as 01, 2.5 and Volume II.
- Edit these fields in the sidebar and publication maintenance form, preserve manual values on rescan, and round-trip them through corrected-metadata JSON. Partial imports retain omitted fields.
- Compare inferred values against their dedicated stored fields; add the advanced %genre% placeholder. Extraction remains preview-only.

## v0.2.0-alpha.14 - development

- Assign saved guided rules or advanced patterns to a root or subfolder, optionally including descendants. Assignments preserve a fixed definition copy and remain preview-only.
- Preview mixed folder conventions with deeper-folder precedence, ancestor fallback, rule provenance and explicit same-depth conflicts.
- Recheck assignment folder identity and read access; isolate user preferences and clear assignments when their Library root is deleted.
- Block assignment to an unsubmitted folder scope; retain compact contextual help.
- Verify folder-rule workflows, guided-rule regression and read-only inference on the existing developer Nextcloud 34 instance.

## v0.2.0-alpha.13 - development

- Save, immediately load and delete private guided metadata rules, including nested splits, transformations and author settings.
- Keep folder scope separate from reusable definitions; preserve existing advanced patterns.
- Validate saved rule structure and size on the server; retain preview-only extraction.

## v0.2.0-alpha.12 - development

- Audit contextual help across catalogue, lists, inference, Settings and publication maintenance; retain visible errors, action consequences and user content.
- Fix help accessible names, keyboard dismissal, focus scrolling and narrow-screen positioning.
- Batch list counts, membership and book metadata reads; share concurrent client reads and avoid reloading a whole list after saving a note.
- Document metadata extraction, saved patterns, author conventions and current preview-only limitations in `docs/extracting-metadata.md`.
- Add inference, help and pattern ownership/CSRF regression coverage. Compatibility evidence is recorded in `docs/release-verification.md`.

## v0.2.0-alpha.11 - development

- Unify supplied and personal patterns in one selector; selecting immediately updates the preview.
- Replace persistent inference help paragraphs with accessible label tooltips and remove duplicate pattern displays.
- Allow deleting supplied presets from the current user’s list without affecting other users.

## v0.2.0-alpha.10 - development

- Include ten advanced-pattern presets with example paths for common library layouts.
- Save private named advanced patterns to the Nextcloud account, load them into the preview and delete them with confirmation. Guided-rule persistence remains pending.

## v0.2.0-alpha.9 - development

- Add Part in series to guided assignments and `%seriesNumber%` to advanced patterns. Preserve decimal positions, leading zeros and textual labels; clearly mark the field as preview-only until catalogue storage is implemented.

## v0.2.0-alpha.8 - development

- Offer explicit author-separator presets and a custom separator, preserving names by default. Clarify that individual-author catalogue browsing remains a prerequisite for author Apply.

## v0.2.0-alpha.7 - development

- Split folder and filename parts at the first, last or every literal separator, including nested splits, with live field previews.
- Add explicit affix removal, underscore replacement and value mapping; preview genre separately from subjects.
- Preview individual authors with configurable separators, optional name-order conversion and explicit combination across parts.

## v0.2.0-alpha.6 - development

- Add a sticky live metadata preview for the selected path, including current values and conflicts. Field assignments update it immediately; switching examples preserves the active pattern.

## v0.2.0-alpha.5 - development

- Add a read-only path/filename inference prototype with folder scope, guided field assignments, literal patterns and comparison against current metadata.
- Load bounded samples with live access checks; surface ambiguous matches and conflicts without applying changes.

## v0.2.0-alpha.4 - development

- Keep book movement and removal available while editing a list's name or description. Preserve the unsaved list draft while refreshing entries and revisions.

## v0.2.0-alpha.3 - development

- Add saved list shortcuts and Create a new list beneath Lists in navigation.
- Consolidate selection into one compact toolbar; More actions reveals only the selected operation’s form.

## v0.2.0-alpha.2 - development

- Put the existing-list selector and Add to list action directly beside catalogue selection; remove the popup.
- Expose inline list creation, place saved filters under Collections, and use new frontend asset URLs to invalidate earlier cached builds.

## v0.2.0-alpha.1 - development

- Add private, manually maintained book lists with descriptions, per-entry notes, ordering and catalogue selection.
- Preserve unavailable entries and protect concurrent edits with list revisions.


## v0.1.0-beta.1 - 2026-09-25 (release candidate)

- First beta release candidate for Nextcloud 33–35, following runtime smoke runs on 33.0.9, 34.0.4 and 35.0.0 with 40 English Gutenberg books.
- Added a structured compact catalogue list with column headings, publication metadata, cover thumbnails, selection and row actions, contained in a horizontally scrollable region for narrow screens.
- Includes the current accessibility, catalogue interaction and mobile-filter updates; the local release gate and exact-package compatibility matrix pass, while beta publication awaits code signing and App Store submission.

## v0.1.0-alpha.174 - 2026-09-18 (unsigned package deployed to private test instance)

- Added automated supply-chain/security gates for the alpha release path: immutable SHA-pinned GitHub Actions with reviewed source comments, hashed Python CI requirements, production `npm audit`, Dependabot coverage for npm/actions/pip, CodeQL plus local secret/app-static gates, and SPDX/provenance sidecars for release packages.
- Hardened the personal-settings folder picker for existing saved roots by retrying from the Files root when Nextcloud rejects a stale/nonexistent start path, while preserving accessible fallback copy and manual text entry.
- Added grouped catalogue filter reset actions, Home/Shelves active-filter explanations, pending draft indicators for delayed text/typeahead inputs, and filtered-empty reset suggestions that point at the matching active chip.
- Delayed server-backed publication/series, creator, publisher, and subject typeahead requests until three trimmed characters are entered, while retaining the two-character year threshold and immediate exact-value application for selected suggestions.
- Added bounded server-backed Home and Shelves surfaces, lazy shelf-tree children, additive catalogue facets/filters, publication suggestions, and list-view and responsive shelf refinements.
- Added the ISBN/ISSN identifier spine with display-value preservation, checksum warnings, OPF extraction, normalized exact search, and distinct catalogue queries so multi-identifier joins do not duplicate publications.
- Kept OPF precedence explicit: same-basename sidecars precede folder `metadata.opf`, sidecar metadata precedes embedded candidates but not user edits, paired OPFs stay out of normal catalogue results, and user-edited standalone OPF records are preserved.
- Made Settings operations asynchronous, added per-root and total publication counts, retained cooperative cancellation, and added bounded heartbeat/current-path progress. Quiet running jobs are reported as stale without a destructive terminal transition.
- Added lazy high-cardinality facet typeaheads, indexed arbitrary-substring catalogue search, the mobile filter panel, and the review issue batch for drawer keyboard safety, import preview/apply, loading feedback, first-run defaults, cover labels and combobox keyboarding.
- Refreshed current documentation and `appinfo/database.xml` schema declarations through the current candidate; exact-package/fresh-database release rehearsal has been completed for the unsigned alpha archive.
- Hardened metadata-error TSV exports against spreadsheet formula injection by neutralizing cells that begin with `=`, `+`, `-` or `@` after separator/control-character trimming.
- Replaced raw parser/scanner/import/job exception exposure with bounded safe diagnostics (`libdiag-...` correlation IDs) while keeping detailed exception context server-only; legacy persisted SQLSTATE/exception strings are sanitized before user-facing projection.

## v0.1.0-alpha.167 - 2026-09-12 (source candidate, unpackaged)

- Removed page-local catalogue rails and made cover/title open the native sidebar; Open is the sole primary file action and secondary actions use the Nextcloud actions menu.
- Added visible-page selection-gated batch controls with explicit fail-closed item IDs, five top-level Review groups, and separate completeness, confidence, attention, and personal metadata status.
- Reorganized Settings into four sections, replaced default indexed-file enumeration with aggregate status counts, and collapsed scan history.
- Updated English, German, and Arabic catalogues and generated alpha.167 frontend assets. No package, installation, deployment, or full browser smoke was performed.

All notable changes for Library are tracked here.

## v0.1.0-alpha.166 - 2026-09-12 (source candidate, unpackaged)

- Added field-specific bidi isolation for existing Vue and PHP presentation, exact DOM/AX association gates, reduced-motion media/duration observations, forced-colors media activation observation, and viewport reflow/control-bound source-harness gates. Native browser zoom and visual forced-colors usability remain manual debt.
- Added an honest pending NVDA/VoiceOver/Orca handbook matrix. AX-tree evidence is not screen-reader testing. No ISBN schema or UI was added.

## v0.1.0-alpha.165 - 2026-09-11

- Completed Nextcloud-API localization of personal Settings, batch metadata preview/apply, and full PHP item-detail/edit surfaces, including accessibility attributes, plural result copy, and server-resolved `lang`/`dir`.
- Expanded English/German/Arabic catalogues and the fail-closed PHP/Vue inventory while retaining canonical JSON-to-JS generation.
- Added alpha.165 regression and exact-package legacy-surface browser-gate contracts. Mixed-direction and assistive-technology expansion remains scheduled only for alpha.166.

## v0.1.0-alpha.164 - 2026-09-11

- Localized the native Vue Library catalogue, Review destination, read-only item sidebar, and startup watchdog in German and Arabic through Nextcloud's translation APIs.
- Added generated runtime catalogues, fail-closed translation inventory and semantic checks, Arabic RTL shell/layout coverage, and desktop/mobile translated-control geometry gates.
- Corrected independently reviewed German and Arabic operational copy for enabled roots, refresh state, pagination, result summaries, issue ordering, and scanner-conflict tagging.

## v0.1.0-alpha.163 - 2026-09-11

- Retired the duplicate client-side catalogue renderer and its cards, filters, panels, mutation forms, and stale-data contracts; authoritative initial state continues to be delivered by the server and rendered only by Vue.
- Added an independently loaded, CSP-safe startup watchdog whose 10-second timer starts as soon as the shell executes, safely resolves its status element after parsing, detects immediate module/runtime/CSP failures, cancels after successful mount, and preserves accessible reload and personal-settings exits.
- Added exact-package browser failure injection for disabled JavaScript, module 404, syntax failure, pre-mount bootstrap failure, mount failure, missing initial state, malformed initial-state JSON, structurally invalid decoded state, a module held pending beyond 10 seconds, near-threshold successful startup without a premature notice, and successful recovery after a displayed timeout. PHP full details, Vue Library/Review/sidebar behavior, and personal settings remain available.

## v0.1.0-alpha.162 - 2026-09-11

- Replaced the inert shell sidebar with an accessible read-only item detail for catalogue and Review results, retaining Read and the PHP full-details escape hatch.
- Added canonical `item=<id>` deep links, atomic back/forward selection, fail-closed IDs, request abort/race ownership, and explicit loading/error/unavailable states.
- Added a narrow authenticated user-scoped detail projection with privacy coverage; editing, PHP fallback rendering, and alpha.160/161 release hardening remain intact.

## v0.1.0-alpha.161 - 2026-09-11

- Made Review a distinct native-shell destination while retaining the established GET query filters, catalogue service, rich scanner-conflict projection, and shareable server-rendered URLs.
- Added focused scanner-conflict, weak-metadata, metadata-error, and missing-field queue navigation; compact Review result cards; conflict comparison/actions; pagination; and explicit accessible loading, error, and clear-queue states with responsive mobile layout.
- Kept Settings on the existing safe personal-settings route and deliberately left PHP detail/fallback rendering and the inert sidebar in place for separately versioned migration work.
- Preserved alpha.160 same-origin/webroot navigation validation, request-race ownership, strict browser diagnostics, release manifest/dual budgets, source-map rejection, and reproducible packaging controls.
- Made the exact-package harness gracefully recycle Apache workers after installing normalized-mtime archives, preventing a stale OPcache controller from pointing the live page at the prior version's assets.

## v0.1.0-alpha.160 - 2026-09-11

- Added the first native Nextcloud application-shell scaffold using documented public `@nextcloud/vue` component subpaths. Library/Review navigation now uses same-origin, webroot-aware server-generated route paths, derives its active destination from review filters, and keeps the intentionally empty sidebar inert.
- Reduced the production shell to one budgeted runtime module with no hashed chunks; added fail-closed static/re-export/literal-dynamic closure checks, a separate total-package frontend budget, an exact asset manifest, source-map rejection, and reproducible archive metadata.
- Hardened release packaging to reject unsafe, non-canonical, duplicate-normalized, or unsupported archive entries before module reads; recursively reject nested orphan chunks; and exclude internal implementation reports while enforcing the public root-file allowlist.
- Exposed Library as the active destination, Review as a live link to the existing scanner-conflict catalogue filter, and Settings as a safe native footer link to the existing personal-settings route. Build-time `appName` and `appVersion` replacements satisfy the supported `@nextcloud/vue` convention. The unchanged catalogue, AJAX filters, five-panel workspace, cards, forms, discovery URLs and PHP detail route remain in place inside Library.
- Fixed the alpha.160 live-package proxy regression: the smoke proxy now normalizes raw and JSON-escaped upstream origins at the proxy boundary, while unknown runtime exceptions and every uncorrelated CSP failure remain fatal. The rebuilt exact package passed the fail-closed browser smoke with zero console errors; the package-excluded remediation record contains the authoritative command results and artifact identity.
- This is scaffold-first only: review and settings functionality have not migrated into new shell surfaces, the sidebar has no detail content and stays closed, Vue Router was not added, and the duplicate no-Vue fallback renderer remains available.

## v0.1.0-alpha.159 - 2026-09-11

- Prevented metadata-error retry and missing-file recheck from restoring a stable-ID file after it moves outside every enabled root owned by the current user.
- Repair reads node metadata, then makes one authoritative observation of the current path and the user's currently enabled roots immediately before upsert. That observation preserves the original root for overlaps, reassigns legitimate stable-ID moves between enabled roots, and fails closed when the observed path is outside the enabled repair scope.
- Added focused PHP scanner coverage with explicit metadata-read side effects for path movement and root disablement before the final authorization observation, plus static `/Books` versus `/Bookshelf`, overlap, cross-root, and per-user lookup cases. The observation and index upsert cannot be atomic across Nextcloud file/root storage and Library's database write; a storage change after that observation remains outside this physical boundary. The full local gate, unsigned package build/audit, and exact-package live smoke completed successfully; fresh-database migration, realistic scale, signing/App Store submission, and formal Trust-and-scale closure remain pending or deferred.

## v0.1.0-alpha.158 - 2026-09-11

- Removed the remote cover URL control and made validated JPEG, PNG, or WebP uploads the only manual cover override.
- Detail and catalogue covers now always use the same-origin `library.cover.show` route. Existing `cover_override_url` values remain schema-compatible but inert; upload and revert clear them.
- URL-only submissions write nothing and return a bounded, privacy-safe result. `remote cover SSRF was not present` because the server never fetched these URLs; alpha.158 removes direct browser leakage and intentionally does not introduce server fetching.
- Added production-path PHP regressions, source contracts, and an exact-package browser gate that safely seeds a tracker-style legacy value, captures catalogue/detail requests, proves upload/render/revert, and checks temporary-second-user read/mutation isolation with full restoration.

## v0.1.0-alpha.157 - 2026-09-11

- Invalidated and aborted catalogue requests at debounced user intent, preserved the newest controls, and made failure fallback submit the failed request's captured query.
- Added bounded JPEG, PNG, and WebP dimension inspection before full image decode, including defensive JPEG marker/length handling; full decoder structural and MIME validation remains authoritative afterward.
- Made valid uploaded covers clear prior remote overrides, added bounded privacy-safe rejection feedback, and precisely counted scan cancellation checks next to each runtime check.
- Added focused runtime regressions for debounce-window ownership, captured fallback queries, pre-decode image limits, upload precedence/feedback, and cancellation-check counts.

## v0.1.0-alpha.156 - 2026-09-11

- Hardened manual cover uploads with bounded reads, upload-error rejection, exact JPEG/PNG/WebP server-side detection, structural completeness checks, and explicit encoded-byte, dimension, and pixel-count limits.
- Invalid or malformed uploaded covers now leave the existing override untouched, while persisted MIME is always the canonical server-detected value rather than client metadata.
- Added dependency-free PHP runtime behavior coverage for the validator and the real controller/upload-service integration seam.

## v0.1.0-alpha.155 - 2026-09-11

- Hardened catalogue AJAX filtering with request cancellation, monotonic response ownership, rejection fallback, and unmount cleanup so stale responses cannot replace newer results.
- Serialized detail metadata autosaves with one coalesced latest snapshot, latest-request-only status ownership, and manual-submit cleanup.
- Made catalogue and detail star controls ignore rapid repeat clicks while pending, restore controls after every outcome, roll back failed optimistic updates, and show accessible failure feedback.

## v0.1.0-alpha.154 - 2026-09-11

- Added dependency-free, monotonic, aggregate operation instrumentation for scans, catalogue builds, and cover builds. Metrics stay in process or in aggregate scan-job columns; this is not external telemetry and it is not proof of a universal speedup.
- Persisted scan duration and extraction/write-elision counters, fixed exact scan-job creation IDs, and made competing terminal transitions conditional.
- Throttled scan progress and cancellation polling to the initial observation and then 100 traversal units or 1000 ms, including unsupported nodes and nested/empty folders, with an authoritative final transition. A single filesystem listing/node call or extraction/storage operation remains non-preemptive.
- Added privacy-safe structured terminal events whose fixed contexts exclude identifiers, paths, search values, metadata, URLs, SQL, and exception details.

## v0.1.0-alpha.153 - 2026-09-11

- Added a conservative unchanged-file metadata fast path: trusted indexed files with an existing catalogue item, a matching current pipeline revision and an unchanged primary/selected-OPF fingerprint skip content extraction and catalogue-item writes.
- Fingerprints cover root and file identity, path, ETag, modification time, size, MIME type and extension for the primary file and selected OPF sidecar. Missing or weak provider metadata fails open to normal extraction.
- Added nullable fingerprint/revision schema fields and migration `Version000100Date20260911130000`; the first successful stable scan after upgrade warms those markers.
- Added focused PHP runtime coverage and a privacy-preserving live two-scan smoke contract. Performance instrumentation remains next, so this release makes no measured speedup claim.

## v0.1.0-alpha.152 - 2026-09-11

- Added seven additive user-scoped B-tree indexes for measured catalogue sort/filter and file diagnostic queries without changing query result behavior.
- Existing scan-job, root and saved-collection indexes are not duplicated; no starred index was added, and redundant legacy single-user indexes are retained for compatibility.
- `LOWER(...)`, leading-wildcard text search, JSON predicates and scanner-conflict row inspection remain outside ordinary B-tree benefits.
- Unchanged-rescan optimization and performance instrumentation remain the next scale work.

## v0.1.0-alpha.151 - 2026-09-10

- Ordinary catalogue and AJAX item DTOs now omit unbounded cover override blobs, raw provenance maps, comments and detail-only mutation URLs; tags, descriptions, diagnostics and visible card actions remain available.
- Normal catalogue SQL no longer selects cover override data.
- Scanner-conflict and weak-metadata review views intentionally retain the rich provenance required for review, while detail, cover, export and import paths remain full-fidelity.
- Creator landing URL duplication, description/lazy detail loading, workload-led indexes, unchanged-rescan short-circuiting, the saved raw-tag bug and SQL-native scanner-conflict counting remain pending.

## v0.1.0-alpha.150 - 2026-09-10

- Useful-view and saved-collection count badges now use a count-only catalogue path instead of fetching paginated item rows and catalogue facets.
- Kept scanner-conflict count semantics aligned with the visible catalogue while leaving SQL-only conflict counting as a documented follow-up.

## v0.1.0-alpha.149 - 2026-09-10

- Batch operations no longer silently truncate selections at 100 items.
- Selections and filter results above the explicit 5,000-item cap are rejected with a visible message before mutation.
- Batch mutation endpoints now require Nextcloud CSRF tokens.

## v0.1.0-alpha.148 - 2026-09-09

- Added a metadata review workbench for scanner-conflict and weak-metadata catalogue views with a **Review next conflict** flow.
- The workbench compares current value, scanner candidate, path-template candidate, sidecar value and source provenance, with explicit per-field accept actions and no source-file writes.
- Polished catalogue search copy so the UI explicitly says descriptions are searchable, and protected the backend description query in smoke markers.

## v0.1.0-alpha.141 - 2026-09-09

- Added keyboard polish to the in-page details drawer: Esc closes, and arrow keys browse neighbouring catalogue items.
- Added an accessible drawer hint so keyboard controls are discoverable without leaving the browsing surface.

## v0.1.0-alpha.140 - 2026-09-09

- Added catalogue cover loading polish with a subtle shimmer while lazy covers resolve.
- Added a broken-cover fallback badge so failed cover image requests do not leave blank cards.
- Kept reduced-motion behavior for the new cover-loading animation.

## v0.1.0-alpha.139 - 2026-09-09

- Added cover-catalogue view-mode buttons.
- Gallery view enlarges covers for visual browsing; Shelf view becomes a horizontal snap-scrolling shelf.
- Kept Compact as the fast default while preserving no-navigation toggling and reduced-motion styling.

## v0.1.0-alpha.138 - 2026-09-09

- Added a browsing-first home dashboard with Continue reading, Recently added and Rediscover rails.
- Added an in-page details drawer so users can peek at title, cover and key facts without losing catalogue position.
- Added a visual issue strip on publication pages to make series and periodical browsing feel more like a shelf.
- Added subtle motion/depth styling with reduced-motion fallbacks for the new browsing surfaces.

## v0.1.0-alpha.137 - 2026-09-09

- Added a reload-safe post-scan completion summary in Library settings for completed and failed scans.
- Stored metadata-error scan counters separately from root/job failures so scan summaries match extraction behavior.
- Linked scan summary counters to filtered review views and added a metadata-error TSV export action.

## v0.1.0-alpha.136 - 2026-09-09

### Added

- Added **Publication contents** read-only issue/date grouping on publication pages, with stable issue/date order, year/month buckets, conservative volume labels, gap hints and an **Unknown issue/date** bucket so weak comics and periodicals stay visible.
- Publication discovery pages now default to issue/date ordering while keeping catalogue cards compact and non-editable.

## v0.1.0-alpha.135 - 2026-09-09

### Added

- Added a **Weak metadata cockpit** to the catalogue with count cards for missing creator, missing publication/series, missing date, filename-derived title, filename/path-derived metadata, placeholder covers, scanner conflicts, metadata extraction errors, no description and unsupported archive/container candidates.
- Added stable query filters for missing date, filename-derived titles, missing descriptions and unsupported archive/container candidates, all counted through the existing catalogue query path.

## v0.1.0-alpha.134 - 2026-09-09

### Changed

- Polished the post-scan **Changes found** panel into human-readable scan change cards for added, moved/renamed, unchanged, missing and metadata-error counts.
- Clarified scan result review actions for recently changed files, files missing from disk and metadata errors.

## v0.1.0-alpha.133 - 2026-09-09

### Added

- Added explicit scan change summaries for added, moved/renamed path updates, unchanged, missing and metadata-error counts.
- Added a post-scan **Changes found** panel in Library settings with review links for changed, missing and errored rows.
- Preserved stable Nextcloud file-ID indexing while reporting path changes so moves/renames update cached paths without duplicate catalogue rows.

## v0.1.0-alpha.132 - 2026-09-09

### Added

- Added in-app **Custom collections** so users can save the current catalogue search/filter setup under a name, reopen it from Library with a count badge, and delete stale collections without relying on browser bookmarks.
- Added a per-user `library_saved_collections` table, service and controller routes for saved collection persistence.

## v0.1.0-alpha.131 - 2026-09-09

### Added

- Expanded **Useful views** into a fuller smart-collection dashboard: added cleanup views for Needs metadata, Placeholder covers, No creator, No publication/series, Weak filename metadata and Unreviewed imports.
- Added smart-view count badges and backend catalogue filters for the new cleanup views, while preserving normal query parameters and active filter chips.

## v0.1.0-alpha.130 - 2026-09-09

### Added

- Added a compact **Useful views** strip to the catalogue with one-click links for recently opened, starred, workflow statuses, scanner conflicts and metadata errors. Links reuse normal catalogue query parameters so active filter chips still explain each view.
- Updated catalogue search copy to name descriptions explicitly alongside title, creator, filename and folder search.

## v0.1.0-alpha.129 - 2026-09-09

### Changed

- Made catalogue text search explicitly cover filename and folder path text via the indexed cached path, so sparse PDFs/comics can be found by the structure they already live in.
- Clarified catalogue search UI copy to say title, creator, filename and folder names are searchable.
- Hardened filename/folder metadata parsing for real staged EPUB/PDF names with middle-initial filename authors such as `Arthur_C_Clarke`, while preserving the existing two-author hyphen-suffix split behavior.
- Broadened archive-source suffix cleanup to strip short `z-lib.org` style source tails before filename metadata parsing.

## v0.1.0-alpha.127 - 2026-09-08

### Added

- Detail-page metadata health score with a weak-field jump list for local cleanup triage.
- Personal rating field with 0–5 star validation.
- Manual cover override from URL or upload, with revert back to extracted/preview cover.
- Creator chip editor that syncs to the existing canonical creators field.
- Dedicated creator discovery pages from the Top creators shortcut panel, using exact full-field creator matching.
- Publication landing pages now show a compact **Publication contents** issue/date context summary with item count, date coverage and year range.
- Batch metadata apply: current filter results can now preview and then write one selected metadata field, with requested/applied/unchanged/skipped feedback.
- Polished batch metadata preview page with summary cards, a real review table and an explicit apply action.

### Changed

- UI/UX polish is now the active priority: settings roots render as shelf cards with collapsed danger zones, the mobile catalogue starts with search and hides sort/filter options, discovery pages use their focused context as the hero, detail pages demote secondary actions/metadata quality, and batch-preview examples become mobile review cards.
- Moved detail-page metadata field help into hover/focus help on the field names so inline guidance no longer stretches the edit form.
- Documented the useful metadata-field audit: sub-subject stays in subject/classification values for now instead of becoming a premature schema column.

## v0.1.0-alpha.112 - 2026-09-08

Release-hardening candidate for the v0.1 manual test pass.

### Added since the first alpha tag

- Dedicated publication/series discovery pages and dedicated publication-year discovery pages around the existing compact catalogue grid.
- Details page cleanup so publication metadata is shown as one editable surface instead of duplicate read-only/edit sections.
- v0.1 detail metadata editing polish: roomier title/description controls, creators entered one per line, language/subject multi-select picklists, publisher autocomplete and autosave with a stable manual fallback button.
- Root deletion recovery checklist before typed destructive confirmation.
- Hard validation for publication date and language edit/import paths.
- Human test handbook with stable release-hardening case IDs.
- Current state and risk register for v0.1 testing.
- Generated archive install smoke script through `npm run smoke:release-package`.

### v0.1 testing limitations

- Target is Nextcloud 34 only.
- Manual cover override is basic: detail pages accept a URL/upload and can revert to extracted/preview cover, but there is still no app-owned cover-crop/cache workflow.
- Sidecar manifest and ZIP are export/download artifacts; source-folder OPF/JSON writing and full restore from sidecars are intentionally outside the app roadmap.
- No scheduled/resumable scans or completion/failure notifications.
- Publication, publication-year and creator discovery pages exist; saved views, smart collections and richer issue grouping remain future work.
- No shared global/admin-managed library roots.
- No custom reader, page-position sync, annotations, OCR/full-text search, OPDS/Kobo/Kindle integration, internet metadata lookup or AI classification.

## v0.1.0-alpha.1 - 2026-09-07

Public alpha candidate built from app version `0.1.0-alpha.82`.

### Added

- Nextcloud-native publication catalogue for files that already live in Nextcloud Files.
- User-configured Library roots with enable/disable, edit, delete and per-root scan actions.
- Background scan jobs with progress/history, metadata-error retry, missing-file recheck, queued-job cancellation and cooperative running-job cancellation.
- File-index and catalogue-item model for EPUB, PDF, CBZ and OPF inputs, with extractor failure isolation.
- General publication metadata model with editable title, subtitle, creators, publication/series, date, language, publisher, description, workflow status, subjects and classifications.
- Scanner provenance/candidates, details-page metadata correction summary, field-level differs-from-scanner markers, single-field reset, whole-item reset and scanner-conflict catalogue filter.
- Compact cover-first catalogue cards, database-backed search/filter/sort/pagination, top series/periodicals facet and active filter chips.
- Read handoff, Show in Files and Download source actions.
- Cover route with Nextcloud preview, EPUB package cover, CBZ first-image fallback, placeholder fallback, diagnostic headers and refresh affordance.
- Nextcloud tags/comments on detail pages, tag result feedback and one-click suggested tag buttons.
- Corrected-metadata JSON export, no-write import preview, apply-to-matched-existing-items, sidecar manifest export and sidecar ZIP export.
- Local release packaging script and minimal GitHub Actions CI.

### Known alpha limitations

- Target is Nextcloud 34 only.
- No app-owned cover cache or manual cover override.
- Source-folder OPF/JSON sidecar writing and fresh-install sidecar restore are intentionally outside the app roadmap.
- No scheduled/resumable scans or notifications.
- At this first alpha tag, no dedicated discovery landing pages existed yet.
- No shared global/admin-managed library roots.
- No custom reader, page-position sync, annotations, OCR/full-text search, OPDS/Kobo/Kindle integration, internet metadata lookup or AI classification.
