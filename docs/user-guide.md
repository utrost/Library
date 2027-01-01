# Library user and admin guide

Use **Home** or **Continue reading** to return to a book. **Shelves** browse the configured folders. **Lists** contain books you choose individually. Under **Your collections**, **Saved searches** reopen a set of filters and show matching books as your catalogue changes. Use **Save this search** in the catalogue to create one. Open **Your collections → Saved searches** to reopen, pin to Home, or delete it. Owners can find **Moves**, **Organise books** and **Books needing review** under **Review and cleanup**.


For duplicate discovery and private preferred-copy decisions, see [Finding possible duplicate books](duplicate-review.md).
For curated genre labels and reviewed scan suggestions, see [Genre management](v0.3-genre-management.md).
For source-language normalization and uncertain-value review, see [Language review](v0.3-language-review.md).
Browse qualified classification headings and their publications under **Discover → Classifications**. [LCC outline and coverage](lcc-outline.md)

For reversible spelling groups and the reviewed publisher merge workflow, see [Value mappings](metadata-value-mappings.md).

Start with [Your first library](first-library.md) for a short illustrated walkthrough using English Gutenberg books.

Status: reference guide with historical v0.1 development notes. Navigation and the current details overview were refreshed for 0.3.0-alpha.34; the later historical development notes are not a current acceptance checklist. Use the first-library walkthrough for onboarding and the current author/series sections below for identity workflows.

Audience: early users, household admins, Nextcloud admins and product reviewers
Scope: detailed workflows, administrative reference and historical product-review notes

Library is a Nextcloud-native catalogue for publication-like files that already live in Nextcloud Files. Nextcloud Files remains the canonical storage layer for the originals. Library indexes them for browsing and search. The development preview can also open a reflowable EPUB from a personal shelf in the built-in reader.

For the current release status, see the [roadmap](roadmap.md). The historical review sections preserve earlier design discussions.

## Start with a personal bookshelf

1. On **Home**, choose **Add books**, select **Book** or **Folder**, then use **Choose from Files** or enter the path. Small flat folders appear immediately. Larger or nested folders show scan progress. For a book outside your shelves, review the containing folder before adding it as a shelf for future scans.
2. Select **Open** on a cover to read. After the reader saves your place, **Continue reading** on Home opens that passage. **Read next** uses your To-read status by default. If you have chosen an ordered list under **Customise Home → Up next from**, the same action appends the book to that list.
3. For an incorrect title or author, open **Quick view → Find book details** and review the proposed fields. **Preview filename metadata for other books in this folder** opens the extraction review for the book’s immediate neighbours. Review the suggestions before applying them.

## Correct author credits and refile a book

In **Find book details**, compare **Local record** and **Provider credits**. Choose a provider credit and its Library author, or select **Create author**. Use **Assignment** to add the person or replace one credit, then choose **Update preview**. **Credits after saving** shows the final order. Remove a credit there if needed. Comic Vine lists each creator’s supplied roles.

After changing the author, title or publication year in the editor or lookup comparison, choose **Save metadata**. The saved book shows the proposed filename and folder. Choose **Refile now** to apply that move, or leave the page when you only want the metadata correction. **Also write approved metadata to eligible files** controls whether to update the metadata inside the file. The refile action checks the destination again and shows the result on the book screen. **Review undo** is available after a move. The separate refile action also applies on shelves with an automatic filing convention.

## Sync a shelf after external edits or moves

In **0.6.4-rc.9**, open **Personal settings → Library → Shelves and sharing** and expand your shelf. The row shows the effective scan frequency, metadata policy, assigned filing convention and applicable remembered rules. Choose **Shelf sync** to change the metadata policy or review conflicts. The Library shelf browser links to that row through **Shelf actions → Shelf settings**. In 0.6.3, open **Shelves → shelf actions → Shelf sync**. Choose **Import changes from files** if you maintain the books in an external editor, or **Sync supported fields both ways** to edit from either side. The first pass establishes a baseline. Later changes can update Details and refile the book when a naming tag changes. [Setup, field coverage and conflict handling](managed-shelves.md)

## Three shelf workflows

- **Find book details for this shelf** appears in an owned shelf’s actions. Confirm the shelf path and book count, then choose Library of Congress first with Google Books filling gaps, or compare the providers. Each run covers up to 1,000 books. Both providers must be enabled and Google Books requires the reader’s personal key. Strong matches can fill missing fields after approval. Open a result to inspect editions, competing values and the provider source. Return to the combined queue to apply the selected fields. File writes are optional and have separate status. Reopen the run from **Book detail lookups**.
- In **Incoming books**, choose **Done** and the Intake shelf. Use **File reviewed books shown** or check individual books. Set a destination for each genre or change an individual book or an entire group. In rc.9, preview the paths and access changes. Leave **Remember these genre destinations** unchecked for a one-time choice, or check it to reuse the changed genre suggestions. **Queue move** confirms the ready moves and saves any requested preferences. Leaving the preview keeps your previous preferences. Unassigned books stay in Intake.
- In **Shared libraries**, expand **Share multiple shelves and people**, choose shelf folders and named users, then review the combinations. The owner arranges read-only folder access in Files and the reader accepts the invitation where necessary. One confirmation grants the ready combinations. **Recheck Files access** refreshes their status. Remove individual Library grants from **People with access**. Existing Files shares have their own removal controls.


In catalogue results, select books and choose **Selection actions → Move to shelf or folder…**. Choose the shelf or subfolder, then enable **File into author folders**. **Author name** uses one folder per first author under the selected folder. **Initial / Surname, Given name** uses the first author’s sort name or the surname from their display name and places the author folder under an existing letter folder. Preview each destination and choose **Queue move**. Library shows how many books you queued and returns you to the same catalogue results. Open **Moves** in the sidebar for completed counts, progress, and items to review. The move reuses existing author folders, creates missing author folders, and lists books without usable authors or an available letter folder under **Needs attention**.

For a saved author-change move marked **Needs attention** because a shelf rule is missing, choose **Preview Surname, Given name - Title (Year)** on the affected book. Check the proposed path and choose **Queue move**.

Enable **Rename files when filing** to preview a new filename in the same move. Library can reuse a saved destination filename pattern or a guided filename rule if it can reconstruct the name from metadata. The default **Surname, Given name - Title (Year)** format uses the first author, title and publication year. The preview explains when Library will retain the original name and flags collisions. An approved rename also follows an exclusive OPF companion. **Review undo** restores the original filename and folder.

In covers and list views, **Move queued** and **Moving** link to the batch in **Moves**. Library excludes those books from new filing batches and refreshes the current results as they move. **Move needs attention** links to the details when a book still needs a decision or cleanup.

## Library statistics

Open **Statistics** from Library Home to see a snapshot of books in your own catalogue. Opening the dashboard queues a refresh when the snapshot is over 15 minutes old. The dashboard shows when its counts were calculated. **Opened books** counts each book with a recorded open once. **Marked finished** uses the explicit reading status on the book.

The format chart combines CBZ, CBR and CB7 under **Comics**. A book with several recorded languages counts once under **Multilingual**. Blank language metadata stays visible under **Unknown language**. The charts group smaller shelf and language categories under **Other shelves** or **Other languages**.

**Books added over time** uses the date Library first indexed a file, grouped by UTC month. The earliest recorded month in the current catalogue is marked when it falls in the selected range. **Fiction by genre** groups books by the direct subgenres of **Fiction**, including their descendants. Select a count, chart entry or month to open its matching books in the catalogue.


## Move books to another shelf or folder

From a catalogue search, choose **Move to shelf or folder…**. To move only certain books, check them first, including on other pages. Choose **All books matching this search** to review the entire result. Books indexed after the selection was collected are excluded.

In 0.6.3, choosing a shelf with an assigned convention shows a **Move** action. The rule determines each book’s destination using its own metadata. [Destination rules and moves made outside Library](managed-shelves.md#what-happens-when-a-book-moves)

For the preview workflow, choose the destination shelf. You can use its top level, open an existing subfolder or select **New folder** and enter a name. Choose **Preview move**, inspect the paths, OPFs and shelf-access changes, and use **Exclude** for exceptions. A read-only source, shared OPF or conflicting filename is flagged for review. Cancelling the preview leaves the files and folders untouched.

**Move N books** approves the ready rows. Nextcloud's background worker processes them and creates the requested folder. Return to the catalogue while it works. Open **Move to shelf or folder… → Recent moves** to check progress later. The book keeps its Library ID, edits and list memberships across writable mounts. Nextcloud file IDs, direct Files links and progress in external readers can change on a storage transfer.

A **Source cleanup pending** result means the destination was verified and linked. Inspect the paths before choosing **Retry**. **Review undo** prepares a move back to the original folder for a completed book and checks for later changes or collisions. Removing a book from the move or undoing it leaves its folder in place.

## Restore curation into another account or installation

1. On the source account, finish author and series linking. In **Personal settings → Library → Import and export → Curation archives**, choose **Prepare curation archive**, then **Download archive**. Pause edits during export if you need the records to describe the same point in time.
2. On the destination, back up Nextcloud before applying changes. Copy the books and linked note documents into Files, recreate the shelf paths and scan them. Library matches books against the destination catalogue using path and file size. Missing or ambiguous matches appear as conflicts.
3. Choose **Review an archive to restore** and select the downloaded file. An interrupted upload can resume with the same file. Inspect the proposed changes, including covers and assignments. Skip any ready rows you want to keep as they are.
4. Choose **Restore reviewed records** and confirm. Check the applied, skipped and conflicting rows. To retry a missing book, add it to Files, scan its shelf and review a new restore. For an indexing pause, finish linking in **Library Settings → Background jobs**, then resume the existing job.

The archive carries corrected metadata, author profiles and portraits, ordered lists, saved searches, covered preferences and retained change history. Version 3 also includes supported reading checkpoints. The manifest lists its coverage and exclusions. Keep a full Nextcloud backup for disaster recovery, including publication and note files, sharing configuration and original Undo history. Deleting a restore job removes its staging data; changes already applied remain. [Archive coverage](curation-alpha6.md#portable-curation-archives) · [Reading checkpoints](reading-state.md)

## Fresh install and first scan

Library currently supports Nextcloud 33–35. Runtime smoke coverage used versions 33.0.9, 34.0.4 and 35.0.0. A Nextcloud administrator installs the packaged archive into the server's `custom_apps` directory and enables it with `occ app:enable library`; the [README install section](../README.md#install) contains the command-line example. Confirm that **Library** appears in the app navigation before asking users to configure folders.

For the first catalogue:

1. Upload or synchronize publication files into Nextcloud Files. Supported primary formats are PDF, EPUB, CBZ, CBR and standalone OPF.
2. Open **Library settings** from the Library catalogue.
3. Add a root using the same path shown in Nextcloud Files, give it a useful label, and leave it enabled.
4. Select **Scan this shelf**. The request is queued; a working background-job runner must execute the scan.
5. Watch the latest scan status. A completed scan reports indexed, missing and metadata-error counts without changing the source files.
6. Return to **Library** and check the item count. Open a few PDF, EPUB, CBZ and OPF records, then try search, filters and the detail sidebar.

Start with one bounded folder rather than an entire storage mount. After the result looks correct, add further roots or scan all enabled roots. Rescanning refreshes Library-owned index and metadata candidates while preserving manual Library edits and the original files.

Administrators should ensure Nextcloud background jobs use **Cron**, not AJAX, for larger collections. Keep a consistent Nextcloud database, configuration, custom-app and data-directory backup, including appdata. This is the recovery path for all Library data. Corrected-metadata export is useful for selected book corrections but is [not a full backup](recovery.md).

See [FAQ and troubleshooting](faq.md) when the app is absent, a scan stays queued, counts differ from the number of files, metadata is sparse, or the catalogue feels slow.

## Who this guide is for

- **Reader / collector:** wants to browse and open books, scans, manuals, comics, magazines or catalogues already stored in Nextcloud.
- **Collection maintainer:** corrects titles, publication type, authors/creators, dates, tags and notes after scanning.
- **Household / small-team admin:** prepares folders, installs/enables the app, asks users to configure roots, and watches scan health.
- **Nextcloud administrator:** owns app deployment, background job execution, preview provider health, backups and server-level permissions.

## Product boundary

Library owns:

- a per-user list of Library roots;
- a scan/index of supported files under those roots;
- one catalogue item per indexed primary publication file;
- editable publication metadata;
- field-level scanner candidates and provenance for reset/review workflows;
- provenance and scan diagnostics;
- internet metadata lookup with edition review and catalogue save;
- a database-backed item query for catalogue search, filters, sorting, facets and pagination;
- bounded server-backed Home and Shelves summaries with lazy shelf-tree children;
- same-origin cover routes with preview/CBZ/placeholder diagnostics;
- handoff links to open files, show them in Nextcloud Files and download the original source file;
- exposure and editing of Nextcloud system tags on the backing file;
- exposure and adding of Nextcloud file comments;
- read-only corrected-metadata JSON export for user-edited catalogue rows;
- reviewable corrected-metadata import preview/apply for matched existing rows;
- read-only sidecar manifest export that maps corrected rows to suggested `.library.json` sidecar paths.


Library does **not** own:

- the binary files themselves;
- folder permissions, shares or WebDAV storage;
- built-in PDF or comic reading;
- named passage bookmarks or annotations;
- a built-in OCR engine or full-text document search;
- OPDS, Kobo or Kindle sync;
- AI classification;
- a shared global collection manager;
- a complete fresh-install restore or source-folder write-back workflow for corrected metadata.

## Current app surfaces

### Library catalogue

Open the **Library** app from Nextcloud navigation. The catalogue is the reader-facing entry point. Search is immediately visible; `/` focuses it without opening **Filter** and does nothing while an editable field is active. Desktop uses visible Search/Filter/Sort/View controls; narrow mobile layouts expose filters through a grouped **Filters** panel with active-filter count, result count, **Clear all**, and a primary “show results” action. Selecting a cover or title opens **Book details**. **Quick view** opens the contextual sidebar; **Full details** there opens the same editor. **Open** opens the file in a new tab. Sidebar URLs can be copied and browser Back/Forward restores selection.

Current catalogue capabilities:

- browse publication cards in a paginated cover gallery;
- view the first page of a PDF as its cover when a server preview is available or the administrator enables browser PDF covers. Scroll a missing cover into view to request it. Open book details for a rendering failure reason or to upload a manual cover. See [on-demand covers](on-demand-covers.md);
- see title, creator, publication type, file format, shelf/root and Nextcloud tags;
- open the publication through **Open**;
- open the original file context through **Show in Files**;
- fetch the original file through **Download**;
- open contextual details with **Quick view** and use **Full details** for editing;
- search title, subtitle, creators, publication, description, exact normalized ISBN/ISSN and file path, plus publisher and subjects from the compact quick-filter row; identifier display punctuation is preserved; filename and folder names remain searchable for sparse PDFs/comics, and arbitrary substrings use the indexed search-gram path instead of broad row scans;
- use the visible toolbar for Search, Sort and View, desktop filters, and the mobile **Filters** panel for grouped facets; press `/` to focus search and `Escape` to clear it;
- filter by an individual author and open an author landing page; existing full-field saved filters remain compatible;
- use server-backed **Starred** and **Recently opened** browse destinations;
- enter through server-backed **Home**, browse root/folder counts in **Shelves**, and move into the paginated **Catalogue** without preloading full result sets;
- use active filter chips to see current filters, remove one filter without disturbing the others, or **Clear all** selection filters at once; clear-all resets pagination while preserving the chosen Sort and View mode;
- select visible publications to reveal batch controls; every batch request carries only the canonical non-empty explicit selection and remains ownership-checked and capped;
- use Review’s five groups: **Suggested updates**, **Needs details**, **File problems**, **Cover problems**, and **Imported changes**, with filter-change loading feedback outside Review as well;
- compare current and suggested values and explicitly use a suggested value without changing source files;
- see first-run guidance when no Library root exists, disabled-root guidance when roots are saved but disabled, and filter-specific recovery actions when a search returns no matches;
- browse compact cover-first cards on mobile and desktop with a contextual sidebar; Escape closes it, arrow keys browse neighbours, and focus returns to the opener;
- filter by series or periodical title for magazines, journals and recurring publications;
- filter by publication year as read-only discovery for dated books, magazines, journals and comics;
- use the **Top series and periodicals** panel to open the first dedicated publication discovery page for a recurring publication, with item counts, a visual issue strip and the compact cover gallery in that named context;
- use the **Top publication years** panel to open a dedicated publication year discovery page for dated books, magazines, journals and comics;
- use the **Top creators** panel to open a dedicated creator landing page for the exact full creator field;
- see **No series or periodicals found yet** when the shortcut panel has no publication metadata yet; this is only guidance, with no new series schema;
- filter by publication type, file format, scan status, workflow status, exact Nextcloud tag, shelf, starred state and review-needed flags;
- sort by title, recently added, recently opened, publication date, series/periodical or format;
- choose page size up to the current 500-item clamp;
- see page counts and previous/next links;
- see scan diagnostics on unhealthy catalogue cards only;
- use Settings for scanning, exports, diagnostics, and repair ownership.

The catalogue cards are intentionally browse-only. Editing happens on the detail page so the grid stays fast to scan. Vue is the sole catalogue renderer; startup failure shows an honest recovery notice rather than a second, potentially stale catalogue.

Implementation note for reviewers: the catalogue is no longer an app-layer filter over a fully loaded item list. The DB-backed catalogue query path is implemented in `ItemService::queryCatalogue()`, including total counts, facets, filters, sort modes and page slicing. Exact Nextcloud tag filtering is implemented by resolving visible tag names to file IDs, then applying the database query to those file IDs.

### Item details page

Select a cover or title to open **Book details** directly. **Quick view** opens the contextual sidebar, where **Full details** opens the same editor. This is the item workbench.

Beside the cover, you can open the book, edit its details, add it to a list or start **Find book details**. Publisher, year, language, format and classification appear when available. Select a subject to see books with that subject across your library. **Show all** reveals the remaining subjects. In **More actions**, **Files** contains **Download source** and **Show in Files**. **Reading apps** contains available RustReader and KOReader actions. Deletion controls are also in this menu, along with cover controls on phones. Choose **Add tag** or **Add comment** to expand the corresponding form. **Book notes** opens linked notes. **Change history** includes provider receipts and eligible Undo actions.

Open **Full details → Change history** to see a book’s retained changes, newest first. Expand an entry to see its source, affected fields and recorded values. File entries identify the EPUB, PDF or paired OPF separately. A difference found during comparison still needs approval. **File write verified** means Library checked the bytes after writing that destination.

**Compare current file** starts a read-only comparison for the selected book. **Review file difference** opens the affected book and destination in the sync run. If that run also contains other books, choose **Review entire batch** before approving or restoring files. **Undo catalogue edit** uses the saved revision. **Restore original file** checks the live file against the retained backup receipt. Older changes can have no retained file-write record. History is kept for 180 days and a restored curation archive carries evidence only.


Select the **Folder** link to browse publications stored alongside the book and in its subfolders. The folder path above the results links to parent folders and to the expandable tree under **Shelves**. You can expand a shelf while its book count is loading. When the count arrives, the open folder stays expanded. An empty folder shows **No subfolders**.

In an owned folder, choose **Rescan this folder** beside the folder path after adding, moving or removing files. The background job checks the folder and subfolders, refreshes the Nextcloud Files index for Local external storage, and updates the gallery after finishing. Confirmed missing books leave the gallery and can be found through **Review files missing from disk**.

The results toolbar shows **Result actions** for all matching editable publications across pages. Check one or more books to see **Selection actions** for precisely those books. Expand the selection count to review checked books from other pages. Choose **Add to list…** to add the checked books to an existing personal list or create a list with those books. Use **Lists → New list** to start with an empty list.

In **Shelves**, open the action menu beside an owned shelf to find book details for the entire shelf. File write and deletion tools show the affected publications or files before you confirm.

A PDF can carry an ISBN as its embedded document title even after the file has been renamed. Library imports the embedded title in preference to the filename. **Review title** compares that saved value with the current cached filename. **Apply** saves the proposed catalogue correction. **Edit** opens the fields for a manual correction. The original scanner value remains available in **Imported metadata and scan suggestions**. Field coverage counts populated fields. A fully populated book can still need a title correction.

**Edit details** opens the fields below a compact book heading. Use **View details** to return to the reading summary. **Authors** and **Series** follow the title and subtitle. Choose **Add classification** to open the scheme-aware fields or use **Edit raw values** for imported classifications. **Printed issue** and **Cover date options** appear for magazines, journals and records with saved issue metadata. Expand **Cover date options** to store the words printed on the cover and the end of a date range. For a March–April 2017 issue, use `2017-03` as the publication date and `2017-04` as the cover date end.

Choose **Find book details** in the header. Select a provider, edit the prefilled ISBN or title and author, then select **Search**. For an owned comic, choose **Comic Vine**, select the correct series run, and find the issue. Choose the fields and creator credits to include. Library links the selected creators as authors and records the issue link in **Book activity**. Choose **Save metadata** to accept the selection. The shelf’s sync settings determine whether Library also queues a file update. Title, series, issue number, publisher, description and creator credits can go into ComicInfo.xml. Dates can be written to a paired OPF. A credit with an ambiguous role needs review in file sync. Closing the panel keeps your book draft. A single exact ISBN match opens the comparison automatically. For other results, choose **Compare edition**. Missing details are preselected for review. Choose **Save metadata** in the comparison. On shelves using personal settings, the file-write checkbox lets you change your preference for this save when eligible fields are selected. For a book edition, choose **Add fields to draft** (the button includes the selected count) in Full details to adjust the values or combine them with your draft.

For up to 50 selected books, choose **Find book details** and review the suggestions as the background job completes. You can leave and return to the job, retry a failed book or explicitly choose another provider. Applying changes is final for new lookups. Earlier lookups with retained receipts still offer **Undo catalogue changes in N books** when the saved book and file match. **Delete lookup** clears suggestions, and **Delete receipts** removes eligible older Undo history. See [bulk metadata lookup](bulk-metadata-lookup.md) for limits and [provider disclosure](metadata-provider-contract.md#external-requests-and-consent) for what a search sends.

In both Covers and List, **Next** and **Previous** show the first row of the newly loaded page. Keyboard navigation continues from its results bar.


When you open full details from a filtered catalogue, search, review result, or reading list, **Back to results** returns to that view with its query, sort, page, and display mode. In All publications, it also restores your scroll position. A direct link without a source view returns to **All publications**.

**Quick view** shows **Location** when you can see the file in Nextcloud Files. Select the path to show the file in its folder.

Book fields and linked authors, series and genres share **Save metadata** / **Discard changes**. Imported credits remain available in the bottom disclosures.

Current details capabilities:

- view cover, title, creator, type, format and shelf;
- use **Favorite** to change Library-native personal catalogue state;
- set a Library-native workflow status such as `to-read`, `reading`, `finished`, `reference`, `paused`, `abandoned` or `needs-action`; this is separate from operational scan status and Nextcloud tags;
- see and edit a Library-native description that also participates in catalogue search;
- see the last time Library opened the item through the Library **Open** action;
- use **Open**, **Show in Files** and **Download** actions;
- inspect publication metadata;
- edit ISBN/ISSN identifiers; invalid checksums remain visible with an Attention warning rather than being silently rewritten;
- inspect separate **Completeness**, **Confidence**, **Attention**, and **Personal** metadata status; rating never changes bibliographic completeness;
- inspect a metadata correction summary with scanner-candidate and differing-field counts;
- compare current field values with stored scanner candidates, using **Current** and **Scanner candidate** values when they disagree;
- reset one field, all fields on one item, or reset scanner candidates for an explicit catalogue selection;
- edit publication metadata fields:
  - title;
  - subtitle;
  - publication type;
  - linked authors through the compact Authors row;
  - publication / periodical name; linked series and its part through the Series row;
  - publication date;
  - publisher: enter a name or choose a suggestion from publishers already in your library; the source value remains free text, while account-private mappings can group spelling variants for browsing;
  - language: search the pick-list by name or code and add more than one language; clear imported names and codes are normalized, while uncertain values keep their source text and enter language review;
  - personal rating: choose one to five stars in the full details editor, or clear the private rating; the choice is staged with other book changes until **Save metadata**, or reverted with **Discard changes**;
  - subjects: add several values as chips; suggestions come from subjects already indexed in your library, while new values remain allowed. Subjects are per-book values; account-private mappings can group spelling variants without rewriting them;
  - classifications, where sub-subject remains a subject/classification value until a real taxonomy proves it needs a separate field;
- inspect backing file metadata:
  - Nextcloud file ID;
  - file size and clickable location in Nextcloud Files;
  - shelf;
  - format and MIME type;
  - scan status and scan error;
- inspect provenance:
  - metadata source;
  - whether the item has user-edited metadata;
  - scanner field sources and scanner candidate values;
- add or remove assignable visible Nextcloud system tags on the backing file;
- choose from tag suggestions for visible/assignable Nextcloud tags while still allowing a new tag name;
- see recent Nextcloud comments for the backing file;
- add a new Nextcloud file comment;
- forget a missing item when the backing file row has already been marked `missing`.

Bare eight-digit values in EPUB or PDF metadata are not automatically treated as ISSNs. The source must label them as ISSN. A full scan after the parser update rechecks previously imported ISSNs while reusing unchanged books without imported ISSNs. If you have edited a book's metadata, Library preserves its existing identifier choices; remove any old, wrongly inferred ISSN in that book's **Identifiers** field.

Manual Library metadata edits set provenance to `user` and are preserved across rescans. Stored scanner candidates continue to refresh in the background on later scans, so a user can compare or reset fields without losing current manual values. Tag and comment changes are Nextcloud file-level changes; they do not mutate Library publication metadata.

Library-native workflow status is implemented as an app-owned per-publication field. It is edited in the full editor, filtered in the catalogue with the separate `workflowStatus` filter, shown inside the contextual sidebar, and carried through corrected-metadata export/import. It is separate from operational scan status (`indexed`, `metadata_error`, `missing`) and separate from Nextcloud tags, which remain useful as extra ad-hoc labels.

### Personal Library settings

Open **Library settings** from the catalogue page or directly at `/settings/user/library`.

Current settings capabilities:

- add/update a per-user root path and label;
- edit, enable/disable or delete a configured Library root without deleting source files from Nextcloud Files;
- queue a scan for one selected root through **Scan this shelf**;
- queue a scan for all enabled roots through **Scan enabled shelves**;
- list configured roots with enabled state and last scan timestamp;
- inspect latest scan progress and recent scan history;
- see scan scope as `all` or a specific root ID;
- open **Shelves and sharing** for individual shelves, **Scans and jobs** for the personal schedule and history, or **Metadata and covers** for the personal file-write preference;
- inspect bounded aggregate file counts and collapsed recent scan history;
- open metadata exports and honest metadata-error diagnostics.

Under **Shelves and sharing**, expand the shelf and choose **Disable shelf** to pause scans of that shelf and hide it from **Shelves** and the shelf list on **Home**. Library keeps its indexed publications and metadata. Choose **Enable shelf** to show the shelf again.

To remove a shelf, open its **Danger zone**, review the recovery checklist and type `DELETE` to confirm **Remove shelf**. This removes that shelf’s catalogue data and grants. Its source files stay in Nextcloud Files.

## Supported file and metadata behaviour

### Supported primary formats

The scanner currently considers these publication files:

- PDF;
- EPUB;
- CBZ and CBR comics;
- standalone OPF.

CBR files appear as comics and can be filtered by format. With the optional RAR reader installed, Library reads ComicInfo.xml and generates a cover from the first naturally sorted JPEG, PNG or WebP when requested. A manual cover takes priority. Open uses Nextcloud Files. Library checks the archive signature when a CBR contains ZIP data or a CBZ contains RAR data. RAR archives exceeding the 256 MiB source limit retain filename metadata and a scan warning. Large non-solid RARs within that limit can still provide a cover when the first image fits the cover budget. Library can read ZIP-based comics and EPUBs up to 2 GiB in place on supported local storage. The original remains available through Files. See [on-demand cover limits](on-demand-covers.md).

For Docker, build the image from `docker/comic-archives` with `NEXTCLOUD_IMAGE` set to the digest of the installed Debian Nextcloud image, then use that image for both the web service and cron. The image includes Python rarfile, UnRAR and 7-Zip. For a CBZ or CBR that contains 7z data, a cover request reads the first naturally sorted JPEG, PNG or WebP under the archive limits. Results use the thumbnail cache. A 7z comic can show its cover while carrying a warning about embedded metadata. A local shelf can be bind-mounted read-only in both services using long bind syntax with `create_host_path: false`. Restrict the Local external storage to its intended user, populate the file cache for that mount, and scan that Library shelf.

Paired OPF sidecars are treated specially: a same-basename `.opf` or folder-level `metadata.opf` can provide metadata for a primary PDF/EPUB/CBZ and is suppressed as a separate catalogue item when paired. Scanner-created sidecar items can be removed on rescan. Manually edited OPF sidecar items stay visible as standalone records until a deliberate merge/migration workflow exists. In normal catalogue browsing, sidecar OPFs are hidden from the catalogue query by `scan_status = sidecar` filtering.

### Metadata sources

Library creates initial catalogue metadata from these local sources:

- EPUB package OPF metadata;
- same-basename or folder-level OPF sidecars;
- standalone OPF files;
- PDF Info dictionary fields;
- CBZ `ComicInfo.xml` fields;
- conservative filename/folder patterns for magazines, dated issues and numbered comics;
- filename fallback when no richer source is available.

Current PDF Info hardening includes:

- `/Title` mapped to title;
- `/Author` mapped to creators;
- `/Subject` mapped as PDF Subject-as-subtitle;
- PDF creation and modification dates appear in file history. Embedded bibliographic dates can populate the publication date;
- UTF-16 BOM strings;
- PDF hex Info strings;
- PDF literal octal escapes;
- PDF literal line continuations;
- nested PDF literal parentheses, such as `Camera (Special Issue)`;
- plain PDF Info dates such as `20240131` from malformed real files;
- non-BOM single-byte strings that need conversion before MariaDB insert.

PDF `/Creator`, `/Producer` and `/Keywords` are not promoted into canonical publication metadata yet. Creator/Producer usually describe generating software, and keywords need a reviewable keyword/tag model before they become catalogue truth.

Publication type is deliberately separate from file format. A PDF stays conservative and defaults to `other` unless metadata or a user edit gives it a better type. A CBZ can default to `comic`.

### Scan states

The file index can expose these important scan states:

- `indexed`: the file was seen and indexed normally.
- `metadata_error`: the file was seen, but metadata extraction failed. The scan continues and the error is attached to the file row.
- `missing`: the file was indexed before but was not seen during a later scan of that root.
- `sidecar`: an OPF was retained in the file index as a sidecar rather than shown as a normal catalogue item.

The catalogue exposes `indexed`, `metadata_error` and `missing` as scan-status filters. Sidecar rows are implementation diagnostics and are hidden from normal catalogue results.

### Covers

Library serves covers through its own item cover route:

- uses Nextcloud preview generation where available;
- uses an EPUB package-manifest cover image as a fallback cover;
- uses the first image in a CBZ as a fallback cover;
- offers **Refresh cover preview** on item details as a no-store retry of the cover route when the browser or preview looks stale, with the cover-quality explanation on the refresh action instead of a permanent body panel;
- returns a stable SVG placeholder when no cover provider succeeds, while the catalogue itself shows cover loading shimmer and a broken-cover fallback if an image request fails;
- includes diagnostic response headers so smokes can distinguish preview, CBZ first-image and placeholder outcomes.

Private, bounded cover thumbnails are generated on demand and reused. See [EPUB cover discovery and PDF preview setup](on-demand-covers.md). **Refresh cover preview** retries a cover request; it is not a crop or rebuild editor. **Manual cover override** is available on item details for upload fixes, with revert back to extracted or preview covers. Uploaded covers must be structurally complete JPEG, PNG, or WebP files no larger than 10 MiB, 10,000 pixels on either side, or 40 megapixels; the server-detected MIME type is authoritative and invalid uploads leave the current override untouched.

### Reader and source-file actions

- **Open** starts the built-in reader for EPUBs on supported personal shelves in the development preview. Other formats and incoming shares use Nextcloud’s Files viewer.
- **Show in Files** opens the containing folder.
- **Download** retrieves the original file.

In the EPUB reader, use **Contents** to jump to a chapter. **Reading appearance** controls text size, line spacing and theme for this browser. Library saves your reading position for your account, so you can continue on another device. [Reader controls and supported formats](reader-compatibility.md)

## Everyday user processes

### First-time setup as a user

1. Put publication files in ordinary Nextcloud folders.
2. Open **Library settings**.
3. Add a root path such as `/Books`, `/Manuals` or `/Shared/Photography Library`.
4. Give the root a human label if the folder name is not the shelf name you want.
5. Click **Scan enabled shelves** or **Scan this shelf**.
6. Wait for scan progress/history to show completion.
7. Return to the **Library** app catalogue.
8. Use filters/search to inspect the first scan result.
9. Select a cover or title to open **Book details** and correct metadata that matters. Use **Quick view** for the contextual sidebar.

### Browsing and opening publications

1. Open **Library**.
2. Search or filter by shelf, type, format, exact Nextcloud tag or scan status.
3. Select **Open** to read the publication. For reader controls and format support, see [Reader and source-file actions](#reader-and-source-file-actions).
4. Use **Show in Files** when you need the source folder context, sharing UI, file actions or ordinary Nextcloud metadata.
5. Use **Download** when you need the original file bytes.
6. When visible card metadata is wrong or incomplete, select its cover or title to open **Book details**. Use **Quick view** for the contextual sidebar.

### Correcting a bad catalogue item

1. Open the item's **Details** page.
2. Edit **Book details** and use the compact **Authors**, **Series** and **Genres** rows to select existing records or explicitly create a new one. Author and series searches start after three letters.
3. Press **Save metadata** once to apply the staged book edits, or **Discard changes** to restore saved values. The action bar stays visible while scrolling.
4. Expand **Metadata status** at the bottom to inspect completeness, confidence and attention for saved values.
5. Expand **Imported metadata and scan suggestions** to compare scanner values and review differences. Apply a scanner suggestion only when it is preferable.
6. Manually edited fields remain protected during rescans; untouched fields can refresh automatically.
7. **File metadata** is collapsed at the bottom, with indexed size and a clickable location in Nextcloud Files. Old book bookmarks open this same editor.

### Using Nextcloud tags from Library

1. Open an item's **Details** page.
2. Add a visible/assignable Nextcloud tag such as `photography`, `project-library`, `manuals` or `to-review`; the input offers tag suggestions from assignable visible tags, and one-click suggested tag buttons let you apply unassigned suggestions without typing.
3. Review tag result feedback on the detail page. Library reports when a tag was added, when it was already assigned, when an empty tag was ignored, and when a tag is not assignable.
4. Remove a tag from the details page when needed.
5. Return to the catalogue.
6. Filter by the exact tag name.

Tags remain Nextcloud file-level metadata. They are useful for cross-archive classification across Files and Library, not just Library-only categories.

### Using comments from Library

1. Open an item's **Details** page.
2. Add a short Nextcloud comment as a file-level note.
3. Use comments for discussion, review notes or provenance hints.
4. Do not use comments as structured catalogue fields; use the publication metadata form for that.

Library can add comments but does not yet provide a Library-specific comment management surface such as edit/delete controls.

### Investigating scan problems

1. Open **Library settings**.
2. Check latest scan status, scan scope, indexed count and error count.
3. Open **Review** and use **File problems** for extraction failures or files no longer seen under a root.
4. Use the five Review groups—**Suggested updates**, **Needs details**, **File problems**, **Cover problems**, and **Imported changes**—to keep cleanup separate from ordinary Catalogue browsing.
5. Open **Show in Files** for a problem item to inspect the underlying file.
6. If a root-specific problem is suspected, use **Scan this shelf** rather than scanning every enabled root.

### Forgetting missing catalogue entries

If you moved the book and want to keep its reading state, first check whether the original shelf can relink it. In 0.6.3, **Find moved books on this page** matches eligible files by content. [Recover a missing book](managed-shelves.md#recover-a-missing-book-after-an-external-move)

The **Forget missing item** action only appears for missing catalogue entries on the item details page.

Use it when:

- a file was deliberately removed, renamed or moved outside the configured root;
- a rescan already marked the backing file as `missing`;
- you want to remove the stale Library catalogue row instead of keeping it as a diagnostic.

Forgetting a missing item removes this Library catalogue entry and its app-owned file-index row. It does not delete source files from Nextcloud Files.

### Deleting a present book

In **Covers** or **List**, check one or more books and choose **Selection actions → Delete source files…**. Quick view also offers **Delete book**. Review the listed source paths, sidecars and any permission messages. The confirmation button counts only the books eligible for deletion. After confirming, review the result for each book and choose **Close**. Successfully deleted books leave the selection. Skipped and failed books stay selected for review.

Choose **More actions → Delete book** on its details page to preview the exact source file and any exclusive OPF sidecar, then confirm. Library sends the files to Nextcloud Deleted files where supported and keeps the catalogue record under **File problems**. Restoring to the same shelf path and scanning can recover its saved Library details and list entries. The confirmation discards unsaved edits. A shared OPF, another book format, cover image or nonempty folder stays in place. If Nextcloud cannot send the source to Deleted files, Library leaves it on the shelf.

In the next candidate, if Nextcloud denies deletion, for example on a read-only external mount, choose **Mark for deletion** instead. The book moves to **Review and cleanup → To delete** and disappears from ordinary catalogue search, Home, shelf browsing, author/series/genre book views and duplicate suggestions. The source file, companion files, Library edits and reading-list entry remain. The reading-list entry shows the mark. Open the book from **To delete** and choose **Undo mark** to restore it to browsing. A rescan preserves the mark while the same catalogue row remains. Marking never schedules or performs a file deletion; **Delete book** still requires a separate confirmation and Nextcloud delete permission. Unsaved book edits remain staged when the mark changes.

Nextcloud must grant **delete** permission for the source file. Read or download access alone is insufficient. If the preview says deletion is not permitted, check whether **Delete** is available for the file in Nextcloud Files and ask the storage or share administrator to adjust permissions if appropriate. An external mount that denies deletion cannot be bypassed from Library. Transactional file locking must also be enabled on the server.

### Export corrected metadata

Use **Export corrected metadata** from the catalogue or Library settings to download a side-effect-free JSON file of selected edited catalogue rows. It is a **partial export** for preview/apply, not a full Library backup. It omits reading lists and notes, author and series identities and assignments, biographies, portraits, operation history, preferences and thumbnail appdata. Use a consistent [Nextcloud backup](recovery.md) for full recovery.

The read-only corrected-metadata JSON export is implemented. It includes stable file identity and Library metadata needed for a first recovery/import story:

- schema version and export kind;
- export timestamp;
- item count;
- Library item ID and library file row ID;
- Nextcloud file ID;
- cached file path;
- root path and shelf label;
- publication title, subtitle, type, creators, publication, publication date, publisher and language;
- metadata provenance and user-edited flags;
- scan status and scan diagnostics.

The export itself is read-only. **Export sidecar manifest** is also read-only: it lists each corrected row with its source path and suggested `.library.json` sidecar path so a future writer or external script has a reviewable target map. **Export sidecar ZIP** downloads the same corrected metadata as a downloadable ZIP of proposed `.library.json` files plus the manifest. It does not write sidecar files into source folders.

Settings also provide **Preview metadata import** and **Apply metadata import**. Preview reports matches, missing items and differing fields without writing. Apply writes matched corrected metadata to existing Library items, skips missing/unchanged rows, and still does not write OPF files, JSON sidecars or any other source-folder files. Sidecar manifest imports are accepted as the same preview/apply source, and individual `.library.json` sidecar files can be pasted into the import form, so a downloaded `library-metadata-sidecar-manifest.json` or one proposed sidecar can restore matched scanned items without writing source folders.

Corrected metadata import reviews up to 200 rows per page. The comparison and Apply use that page's fields and targets. Live Library IDs, Nextcloud IDs and paths must agree. A stable ID can identify a renamed file when its old path is unused. Conflicting identities, ambiguous paths and changes after review require a new preview.

## Admin processes

### Installing or enabling the app

The current development target is a conventional Nextcloud app with id `library`, declared compatible with Nextcloud 33–35.

A Nextcloud administrator should:

1. place the app under `custom_apps/library`;
2. enable it through normal Nextcloud app management or `occ app:enable library`;
3. run or allow app database migrations through the normal Nextcloud upgrade flow;
4. make sure Nextcloud background jobs execute regularly, because Library scan requests are queued as background jobs;
5. verify that the Library navigation entry appears;
6. verify that `/settings/user/library` opens for a normal user;
7. verify that the catalogue loads through Vue without browser console errors; separately verify that injected startup failures show only the watchdog recovery notice and never catalogue data.

### Preparing folders and permissions

Library scans what the current user can access through Nextcloud Files. Admins should therefore prepare permissions in Nextcloud first:

- create or share folders in Nextcloud Files;
- ensure users can access the folders they should scan;
- avoid treating Library roots as a separate permission model;
- prefer meaningful top-level or shared-folder names because root labels become shelves.

Each user configures their own Library roots. There is no polished global root provisioning UI yet.

### Running and monitoring scans

The completion summary counts new books, files moved or reconnected, files missing from the shelf, books with metadata errors, and unsupported archives. Open **Job details** to see how many files the worker indexed, how often it extracted metadata, and how many files it skipped because their fingerprints still matched. Queue time measures the wait for a worker. Worker time measures the scan after it starts. Older jobs show **Not recorded** for unavailable measurements.

1. Ask the user to open **Library settings** and click **Scan enabled shelves** or **Scan this shelf**.
2. Ensure background jobs are actually running on the server.
3. Watch scan progress/history in the settings page.
4. Use **Review → File problems** for visible metadata errors and missing files; use **Settings → Diagnostics** for bounded technical evidence. Unsupported files do not enter the catalogue, and OPF sidecar rows can support another item while staying out of normal Catalogue browsing.

After saving a shelf, Library confirms the saved shelf and links to its card; run **Scan this shelf** there to index its books. The scan card shows the current state and key counts, with paths and timing under **Job details**. **Download diagnostics** exports a small TSV summary of current file statuses, including zero counts. The separate **Export metadata-error TSV** contains individual error rows and is offered only when metadata errors exist.

Library scan jobs currently expose progress/history, status, scope, indexed counts, error counts, duration and summary. **Cancel queued scan** is available before a job starts, and **Cancel scan** is available for running jobs; running-job cancellation is cooperative and stops at the next scan progress checkpoint. Scheduled scan UI and notification flow remain future work.

Use Nextcloud cron to process queued Library jobs. A queued scan warning means a worker has yet to start the job.

**Retry metadata errors** and **Recheck missing files** follow current enabled-root scope. Their reported root total is the number of enabled roots when the repair operation starts, rather than the historical roots attached to queued rows. A stable-ID file moved within an enabled root, or into another enabled root, can be repaired without losing identity. A file observed outside every enabled root stays missing and is not restored to the active catalogue; disabled roots do not qualify.

Full and incremental scans can reconnect a file whose Nextcloud ID changed at the same exact path, provided the former ID no longer points to a live file. Library keeps the file and publication record IDs, including metadata edits, author/series assignments and list membership; it updates stored list-entry file IDs in the same transaction. The scan's **Moved, renamed or reconnected** count includes these recoveries. A changed ID with an ambiguous path is left for repair rather than silently attached to a possibly unrelated book. Previously created duplicate catalogue rows are not merged automatically. This scan-time behavior is implemented locally and awaits disposable mount-recovery verification.

### Import health

After a real-library scan, the catalogue exposes an **Import health → Metadata overview** section inside the **Actions** menu when maintainers need collection-scale diagnostics. The overview opens from a cached snapshot instead of recomputing during normal catalogue requests, so paging, search and filters keep using the fast catalogue query path. Use **Refresh metadata overview** only when you deliberately want to recompute the heavier archive/cover diagnostics from current files.

Current import health checks include:

- **metadata-error review** — counts files with `metadata_error` or `scanError`, groups them by extension/error, links to `?status=metadata_error`, exposes `/apps/library/health/metadata-errors` for paginated JSON review, and offers `/apps/library/health/metadata-errors.tsv` for a full TSV export;
- **archive/container check** — reads lightweight file magic for EPUB/CBZ rows and highlights archive magic mismatches such as a `.cbz` file that is really 7z/RAR or an EPUB that is not a readable ZIP container;
- **cover health** — separates Nextcloud preview generation expectations from Library cover-route fallback expectations, because Nextcloud may not preview CBZ while Library can still use a valid ZIP CBZ first-image fallback;
- **cover support matrix** — shows Nextcloud/plugin preview and Library extraction as separate actors, then reports available extraction tools (`ZipArchive`, 7z/7za/7zr, RAR/unrar, bsdtar) so the operator knows whether a cover failure belongs to Nextcloud, Library's built-in ZIP/EPUB path, or missing optional archive tooling;
- **bounded cover probing** — `/apps/library/health/covers/probe` inspects a limited set of EPUB/CBZ rows and reports `nextcloudPreview`, `nextcloudPreviewProvider`, `libraryExtraction`, `libraryExtractionActor`, `libraryExtractionReason`, and manual-cover override status without modifying files;
- **non-ZIP CBZ** guidance — reports 7z/RAR archives in place and explains that 7z/RAR files are left as-is. Library can use read-only archive extraction for covers only when an optional external extractor is available; otherwise diagnostics clearly report `blocked-missing-archive-extractor` rather than implying Nextcloud preview failed.

Use this panel after large imports to decide whether to repair source archives, add parser fixtures, or tag/filter affected rows for manual cleanup.

### Preview and reader dependencies

Library depends on existing Nextcloud capabilities for two visible behaviours:

- **Open:** hands off through Nextcloud file/viewer routes rather than rendering directly.
- **Covers:** asks Nextcloud's preview system first, then falls back for CBZ or placeholder.

If reading or covers look wrong, verify the relevant Nextcloud viewer/preview apps and server preview configuration before assuming Library corrupted metadata.

### Backup and removal expectations

Library stores app-owned database rows for roots, indexed files, catalogue items and scan jobs. The original files stay in Nextcloud Files.

Removing Library should not delete publication files. It will, however, remove the catalogue layer unless the app tables are backed up/restored with the Nextcloud database.

Current uninstall/removal boundaries:

1. **Disable the app** with `occ app:disable library` when you want to stop Library without deleting app code or source files.
2. **Remove the app** through normal Nextcloud app management or by deleting `custom_apps/library` only after disabling it. This removes the app code, not the original publications in Nextcloud Files.
3. Keep a Nextcloud database backup if you need to preserve Library roots, scan history, file index rows and corrected catalogue metadata.
4. Use **Export corrected metadata** to keep a JSON snapshot of user-edited catalogue rows before removal, **Export sidecar manifest** to review suggested file-neighbour `.library.json` paths for those rows, and **Export sidecar ZIP** when you want a portable archive of those proposed sidecar JSON files without writing them into the source folders.
5. Use **Preview metadata import** and **Apply metadata import** only against an existing Library catalogue where rows can be matched by Library/file identity or path.
6. Treat full restore/write-back as not yet implemented: there is currently no OPF/JSON writer that can reconstruct user-corrected Library metadata after app removal without an existing catalogue to match.

## User stories for judging v0.1 usefulness

### Story 1: Personal mixed archive

As a user with PDFs, EPUBs and CBZs already in Nextcloud, I want to point Library at one or more folders and get a browsable catalogue without moving files.

Current support: mostly present.

Acceptance checks:

- I can save a root path.
- A scan discovers supported files.
- The catalogue shows cards with titles, formats and shelves.
- I can open items through Nextcloud.
- I can download the source file when viewer handoff is not what I need.

Visible gaps:

- root deletion now requires users to Type DELETE to confirm, and root deletion recovery guidance has landed so users know to export corrected metadata, keep a database backup for exact rollback, and re-add/scan the same source folder when rebuilding catalogue rows;
- first-run empty state could guide non-technical users more explicitly;
- no bulk rescan scheduling or completion notifications.

### Story 2: Correcting messy scanner metadata

As a collection maintainer, I want to fix incorrect titles, types, creators and dates without those edits being lost on rescan.

Current support: present for the current fields.

Acceptance checks:

- Details page exposes publication metadata editing in a single editable field surface rather than duplicating the same values as read-only metadata and edit fields.
- Saved edits set provenance to user-edited.
- Rescan does not overwrite user-edited metadata.
- Scanner candidates refresh on rescan, while current user-edited values stay untouched.
- PDF Info extraction handles current hardened cases including PDF Subject-as-subtitle, file history for PDF CreationDate/ModDate, hex strings, octal escapes, literal line continuations and nested PDF literal parentheses.

Implemented correction helpers:

- field-level scanner candidates are stored, and a manual edit keeps scanner candidates available for later reset;
- Reset to scanner remains available after editing when a stored scanner candidate differs from the current value;
- whole-item reset to scanner candidates can apply all stored scanner values at once;
- The edit form keeps short field-shape hints as hover/focus help on the field names for dates, language codes and creator separators; hard validation for publication dates and language codes now blocks clearly invalid values while creator separators remain guidance;
- catalogue batch actions accept only the explicitly selected items; pasted or free-form item-ID text is not accepted;
- the catalogue **Batch actions** panel includes a metadata reset that applies scanner candidates only to selected visible scanner-conflict items;
- rows where the current value differs from the scanner candidate show a **Differs from scanner** label;
- the details page includes a read-only metadata correction summary with a scanner candidate count and differing-field count;
- **Preview metadata import** accepts a Library corrected metadata JSON export and reports matches/field changes; **No changes are written during preview**.

Visible gaps:

- no bulk edit undo/history or multi-field apply workflow yet: one-field batch metadata editing has a preview-and-apply path across selected visible items, but multi-field edits, undo/history and richer cross-field validation remain future work;
- bulk editing remains future work for multi-field edits, undo/history, and richer cross-field validation rules;
- scanner-conflict filtering is the first review view for scanner/sidecar/user metadata conflicts; Review now has five implemented cleanup groups, and deeper queue automation and bulk review decisions remain future work.

### Story 3: Classifying across projects

As a user, I want to tag publications with existing Nextcloud concepts like `photography`, `manuals`, `simiono` or `to-review` and filter the catalogue by those tags.

Current support: basic present.

Acceptance checks:

- visible assignable Nextcloud tags appear on cards/details;
- details can add/remove assignable tags;
- detail pages show tag result feedback for added, already-assigned, empty and not-assignable tag outcomes;
- one-click suggested tag buttons can add unassigned visible/assignable Nextcloud tags without typing;
- catalogue can filter by exact tag;
- tag/comment operations do not change Library publication metadata.

Visible gaps:

- batch tagging exists for selected visible catalogue items, including applying or removing one Nextcloud tag from the selection; richer taxonomy batch workflows remain future work;

### Story 4: Shared household library

As a household admin, I want family members to browse publications they are allowed to see while keeping ordinary Nextcloud permissions as the authority.

Current support: partial.

Acceptance checks:

- The owner enables a shelf in Library settings. For selected books, create a personal list with 1–100 available books from that shelf. Open the list and choose **Share books from this list**. Library opens the sharing form with the list and shelf selected. Expand **Review selected books** to check the exact titles and paths, then confirm the list and recipient. Later list edits do not change the shared selection; revoke and grant again to change it.
- Alternatively, share the shelf folder read-only in Nextcloud Files, have the recipient accept it, and choose **Existing read-only Files share**.
- In **Shared libraries**, the owner selects a shelf and a user, reviews the access summary, and grants Library browsing. Accepted shelves appear in the recipient’s **Shelves**, **Home**, and **Shared with me**. **All publications** and the **Library books** provider in Nextcloud search both include accessible shares. Select a shelf to search it alone and use **Covers** or **List**. Files-backed shelves show readable subfolders. A selected-book share exposes the publications selected at grant time.
- Shared Book details show the shelf, owner, and available publication metadata. Follow authors, series and subjects within that shelf. Use **Back to results** to return to the same search, sort, folder, and page. Files-backed shares also offer **Show in Files** and **Open in Nextcloud** where supported.
- Favorites, reading status, notes, lists and reading checkpoints belong to the recipient. The shared source and bibliographic metadata are read-only. When access ends, affected items disappear from searches, Favorites, and Continue reading. Existing list entries retain the recipient’s notes and mark the book unavailable.
- Library rechecks the grant and source identity for every book, cover and download. Selected-book grants also require the owner’s current read/share permission and permitted Nextcloud sharing policy; Files-backed grants require the recipient’s current read-only Files access. The recipient cannot edit the owner's Library metadata, lists or reading state through this view.
- **Remove access** revokes Library browsing. It leaves a pre-existing Files share in place; remove that separately in Nextcloud Files when Files access should end too.

Visible gaps:

- no admin-managed shared library root provisioning;
- sharing is limited to a named user and one owner shelf; groups and public links remain future work;
- selected-book sharing is a fixed list snapshot of at most 100 books. Supported formats can be read in Library. Downloading requires Nextcloud transactional file locking.
- shared shelves display up to 80 readable publications per page. Each owner’s grant has its own search and navigation.

### Story 5: Finding a document in a large archive

As a user with hundreds or thousands of documents, I want catalogue browsing to stay responsive and searchable.

Current support: useful first pass.

Acceptance checks:

- paginated catalogue renders with bounded page sizes;
- filters combine across text, type, format, tag, shelf and scan status;
- sorting options cover title, recently added, publication date and format;
- database-backed item queries provide filtered totals and page slices;
- generated 10k stress and staged real-pilot evidence have verified the basic shape, but real pilots should be rerun after parser changes such as middle-initial filename authors before treating them as release evidence.

Visible gaps:

- no full-text search inside documents;
- publication/series, publication-year and creator landing pages exist so far, and publication pages show **Publication contents** read-only issue/date grouping with stable issue/date order, year/month and volume buckets, conservative gap hints, and an **Unknown issue/date** bucket that keeps weak comics and periodicals visible; individual authors are supported; editable issue management remains future work;
- built-in **Useful views** and in-app **Saved searches** provide saved smart-collection navigation without leaving Library;
- no user-facing explanation of query performance limits for very large libraries.

### Story 6: Trusting scan health

As an admin or maintainer, I want to know whether scans are progressing, completed, failed, or produced per-file metadata errors.

Current support: good development baseline.

Acceptance checks:

- scans are queued as background jobs;
- settings page shows progress and history;
- file rows retain scan status and error text;
- one bad metadata file does not abort the whole root scan;
- one selected root can be scanned without scanning every enabled root.

Visible gaps:

- **Retry metadata errors** / metadata-error retry works from Library settings;
- **Recheck missing files** / missing-file recheck works from Library settings;
- **Cancel queued scan** works for queued scan jobs that have not started yet;
- **Cancel scan** works for running scan jobs cooperatively at progress checkpoints;
- no notification when a long scan completes or fails;
- no per-root progress percentage or estimated remaining time;
- no scheduled/resumable incremental scan policy;
- running-job cancellation stops only at scanner progress checkpoints, not inside one long metadata extraction call.

### Story 7: Covers make the library feel browsable

As a reader, I want recognizable covers so the catalogue feels like a media library, not a file table.

Current support: first pass.

Acceptance checks:

- cover route returns an image for every item;
- Nextcloud preview covers appear when available;
- CBZ first-image covers work when generic previews do not;
- placeholder covers keep unsupported items usable;
- item details keep the cover-quality explanation on the refresh action so placeholders and fallback sources are understandable without adding a permanent diagnostic body panel;
- item details can upload a validated manual cover image and revert back to extracted/preview covers; legacy remote cover URL values are inert;
- diagnostic headers explain whether a response came from preview, EPUB package cover, CBZ first image or placeholder.

Visible gaps:

- no persistent app-owned cover cache yet;
- no crop/rebuild workflow for an app-owned cached cover store.

### Story 8: Keeping sidecars and metadata files sane

As a collector, I want OPF sidecars to enrich publications without cluttering the catalogue.

Current support: basic present.

Acceptance checks:

- same-basename and folder-level OPF sidecars can override extracted metadata;
- paired sidecar OPFs are hidden as separate catalogue items;
- scanner-created stale sidecar items can be cleaned on rescan;
- manually edited OPF sidecar records are preserved as visible standalone records until a merge workflow exists.
- corrected Library metadata can be exported as JSON, mapped to suggested `.library.json` paths with **Export sidecar manifest**, and downloaded as proposed sidecar files with **Export sidecar ZIP**.

Visible gaps:

- no user-facing explanation of sidecar precedence in the UI;
- no source-folder writer that creates OPF/JSON sidecars in place;
- conflict visibility exists for scanner/user candidates, but there is no richer dedicated conflict UI for scanner/sidecar/user precedence disagreements.

### Story 9: Removing or migrating Library safely

As an admin, I want to disable or remove Library without risking source files and with at least a portable snapshot of important corrections.

Current support: partial but much safer than the early prototype.

Acceptance checks:

- source files remain ordinary Nextcloud files;
- root deletion and missing-item forgetting delete app rows, not source files;
- read-only corrected-metadata JSON export is implemented for user-edited rows;
- docs explain that a full restore still needs the Nextcloud database or future importer.

Visible gaps:

- import from the corrected-metadata JSON export exists for matched existing catalogue rows, but not for rebuilding a fresh catalogue from files alone;
- no app-owned write-back to OPF or JSON sidecars in source folders;
- no guided uninstall/export checklist inside the UI;
- no automated validation that an export can recreate a catalogue in a fresh install.

## Historical prioritized gaps after the 1k real-corpus pilot

This dated v0.1 review is retained for context. Scheduled scans and bounded private thumbnails subsequently landed; use the current sections below for those workflows. The 1k real-corpus pilot proved that the catalogue could handle a realistic staged shelf, but it also showed where work needed to concentrate. The gap order at that time was:

1. Keep metadata-quality work safe by splitting the extractor seam. `PublicationMetadataService` should remain the façade, but filename, PDF, OPF/EPUB and CBZ parsing should move into narrower adapters before more real-corpus rules accumulate. This refactor is now complete for the current extractor families: filename/folder parsing lives in `FilenameMetadataExtractor`, PDF Info parsing/decoding lives in `PdfInfoMetadataExtractor`, EPUB package/standalone OPF parsing lives in `OpfEpubMetadataExtractor`, and CBZ ComicInfo parsing lives in `CbzComicInfoMetadataExtractor`.
2. Improve the metadata correction workflow. Details editing exists, field-level scanner candidates are recorded and shown on item details, manual edit keeps scanner candidates available for later reset, and rescans refresh scanner candidates while current user-edited values stay untouched. Individual fields can show a **Reset to scanner** action when a stored scanner candidate differs from the current value, and whole-item reset to scanner candidates can apply all stored candidates at once. The edit form shows hints for dates, language codes and creator separators; first hard validation now blocks invalid publication date and language values while creator separators remain guidance. Rows where the current value differs from the scanner candidate show a **Differs from scanner** label. The details page includes a read-only metadata correction summary with scanner candidate count and differing-field count. Scanner conflicts filter is available from the catalogue as the first review workflow, and review queue shortcuts can tag scanner-conflict rows for follow-up without changing Library metadata; bulk editing and richer validation remain future work.
3. Make corrected metadata portable back into a fresh install or files. Read-only export, no-write import preview, apply-to-matched-existing-items, sidecar manifest export, sidecar manifest imports, and sidecar ZIP export exist; source-folder JSON/OPF sidecar writing is intentionally left to external file-first tooling.
4. Add repair-oriented scan lifecycle controls. Queued scans, progress, added, moved/renamed, unchanged, missing and metadata-error counts, a reload-safe post-scan completion summary, post-scan **Changes found** review links, human-readable scan change cards, metadata-error retry, metadata-error TSV export, **Recheck missing files**, **Cancel queued scan** and cooperative running-job cancellation work; scheduled scans do not.
5. Improve the cover quality path. Preview, EPUB package cover, CBZ first image, placeholders, a refresh-cover retry affordance, and manual cover override/revert work; app-owned cover cache and crop/rebuild workflows do not.
6. Add discovery by publication structure. Search/filter/pagination, Catalogue discovery links, Review's five focused groups, in-app **Saved searches** for named saved filter combinations, the dedicated publication discovery page with **Publication contents** read-only issue/date grouping, stable issue/date order, year/month and volume buckets, conservative gap hints, an **Unknown issue/date** bucket, the first dedicated publication year discovery page and the first dedicated creator discovery page exist; richer grouping/reordering polish does not.
7. Polish root/onboarding/shared-library workflows. Root lifecycle exists with typed root-delete confirmation, root deletion recovery guidance and first-run guidance; richer validation and admin-managed shared roots remain future work.

## Historical v0.1 missing-feature candidates exposed by the guide

This historical list predates 0.2. Scheduled scans, private lists and filename/path metadata extraction are now available; see the [current roadmap](roadmap.md). The original review notes below are retained for context:

1. **Root management polish beyond the first lifecycle slice** — users can edit, enable/disable, delete and scan one root, and root deletion asks users to Type DELETE to confirm; the workflow still needs clearer recovery consequences and richer validation before release.
2. **Scan lifecycle controls** — queued scans, metadata-error retry, missing-file recheck, queued-job cancellation and cooperative running-job cancellation work. Settings now keeps a post-scan completion summary after reload with added, moved/renamed, unchanged, missing and metadata-error counts, links counters to review smart views, and offers metadata-error TSV export; scheduled scans remain absent.
3. **Metadata correction workflow** — details editing, field-level scanner candidates, single-field reset-to-scanner, whole-item reset to scanner candidates, non-blocking edit guidance, first hard validation for publication dates and language codes, field-level **Differs from scanner** labels, a read-only metadata correction summary and the first scanner-conflict review filter exist. Bulk edit remains future work. Richer validation remains future work.
4. **Tag UX** — tag add/remove, tag suggestions, one-click suggested tag buttons, tag result feedback, and bulk tagging apply/remove for explicitly selected visible items work. Review queue shortcuts can **Tag metadata-error rows** or **Tag scanner-conflict rows**; richer taxonomy batch workflows remain future work.
5. **Cover quality path** — preview/CBZ/EPUB/placeholder covers, a refresh-cover retry affordance, and manual cover override/revert work, but app-owned cover cache and crop/rebuild workflows remain missing.
6. **Shared-library administration** — Library respects Nextcloud permissions, but does not yet have an admin-managed shared root/catalogue story.
7. **Discovery by publication structure** — search/filter, creator/publication/year filters, active chips, top-series shortcuts, Catalogue discovery links, Review's five focused groups, in-app **Saved searches** for named saved filter combinations, the first dedicated publication discovery page, the first dedicated publication year discovery page and the first dedicated creator discovery page exist; individual authors are supported; richer publication grouping remains future work.
8. **User-facing onboarding and empty states** — first-run root guidance, disabled-root guidance and filtered-empty recovery actions exist; richer guided tours and sample/demo fixtures remain future work.
9. **Metadata portability beyond export/preview/apply** — corrected Library metadata can be exported as JSON, previewed for restore matches/field changes, applied to matched existing Library items, mapped to suggested `.library.json` paths with a read-only sidecar manifest and downloaded as a sidecar ZIP, while source-folder OPF/JSON sidecar writing and fresh-install sidecar restore are intentionally left to external file-first tooling.
10. **Real-collection metadata hardening** — PDF hardening has improved, but more real EPUB/OPF/CBZ/PDF samples are needed to find weak metadata, cover and sidecar cases before release.

DB-backed catalogue query path is implemented and is no longer a missing-feature candidate. Corrected-metadata JSON export, no-write import preview and apply-to-matched-items are implemented, but OPF/JSON write-back remains missing.

## Practical review script

Use this script when deciding what to build next. Subject and classification filters are Library-native catalogue filters, separate from Nextcloud tags, and are preserved in corrected-metadata export/import:

1. Install/enable Library on a Nextcloud 34 sandbox.
2. Add one small root with 20-100 mixed real files.
3. Run **Scan this shelf** and wait for completion.
4. Browse the catalogue without touching settings.
5. Find one PDF, one EPUB and one CBZ if available.
6. Open each with **Open**, **Show in Files** and **Download**.
7. Correct metadata on three items, including Library-native subjects/classifications where useful.
8. Add one Nextcloud tag and one comment; keep it separate from Subject and classification filters.
9. Export corrected metadata and inspect the JSON; preview/apply it only after reviewing matched rows.
10. Rescan.
11. Confirm edits survived and diagnostics are understandable.
12. Try to remove or temporarily disable a root.
13. Try to answer: “what should I fix next if I had 5,000 files?”

If step 12 feels unsafe or unclear, continue root lifecycle polish. If step 13 feels blocked by organization rather than performance, prioritize grouping/saved views. If metadata looks weak across real files, continue real-collection metadata hardening.

## Detailed implementation status anchors

This guide keeps detailed status anchors that are intentionally more specific than the public README. Current implementation terms include: queued background scan, cancel queued scan, running-job cancellation, catalogue-first, Vue/Vite-backed catalogue page, paginated catalogue, live-ish scan progress, auto-refreshing scan progress, recent scan history, absolute Nextcloud URLs, scan status filters, built-in useful views, in-app custom collections, metadata review workbench, scanner-conflict review filter, explicit selected-item scanner reset, catalogue cards are browse-only, details page owns publication metadata, tag and comment editing, preview-backed covers, EPUB cover extraction, Refresh cover preview, cover-quality explanation, CBZ ComicInfo.xml metadata, CBZ first-image covers, Library-native subjects and classifications, Library-native workflow status, preview corrected metadata imports, clean up stale sidecar OPF catalogue rows, filename/folder metadata patterns, middle-initial filename authors, PDF hex Info strings, PDF literal octal escapes, nested PDF literal parentheses, plain PDF Info dates, PDF literal line continuations, Recheck missing files, forget missing item, dedicated publication discovery page, dedicated publication year discovery page, dedicated creator discovery page, Publication contents and read-only issue/date grouping.

## Extract metadata from paths

See [Extracting metadata from filenames and folders](extracting-metadata.md) for the guided editor, patterns, multiple authors, examples, saved templates, selected-field Apply, conditional Undo and current limitations.

### Series, part in series and genre

In the publication sidebar, open **Metadata** to edit these fields. They are also available in the maintenance form and bulk metadata editor. Series and genre accept up to 255 characters; part in series accepts 64 and preserves `01`, `2.5` or `Volume II`. Clearing a value is saved and protected on rescan. The older Publication field remains separate. From beta.2, normal EPUB/OPF scans populate Series and Part in series from Calibre or EPUB 3 metadata when available; manual corrections remain protected. See [embedded ebook metadata](metadata-storage.md#embedded-ebook-metadata). Corrected-metadata JSON includes these values, and a partial import preserves fields it omits. They do not yet have dedicated catalogue filters. Filename extraction compares against these fields and can apply explicitly reviewed selections. Authors can also be explicitly reviewed and applied as ordered names, with conditional Undo; see the extraction guide.

## Keep the catalogue updated automatically

Personal Library settings open with links to **Scans and jobs**, **Shelves and sharing**, **Reading apps**, **Import and export**, and **Diagnostics**. Filter shelves by name or path, then open a row’s **Actions** to edit, scan, share, enable, disable, or remove that shelf. **Scan progress** shows the current job. Expand **Scan history** for counts and details from earlier runs. **Diagnostics** shows the current catalogue health and links to missing-file and metadata-error review.

Under **Reading apps**, copy the OPDS or KOReader URL next to its setup controls. Under **Import and export**, download corrected metadata or sidecars, or paste a metadata export and review a preview before applying it. Administrators can use **Administration → Library** to set server-wide worker intervals.

In **Personal → Library → Scans and jobs → Automatic scans**, choose hourly, every six hours or daily. Scans discover additions, file/OPF changes and missing books while preserving your corrections. A successful manual scan or completed automatic scan refreshes the saved totals in **Shelves**. Library shows those totals when you reopen Shelves and refreshes an older snapshot in the background. You can expand a shelf while its count loads or select **Retry** if its subfolders fail to load. The personal default is **Off**. In rc.9, choose **Shelf settings → Scan frequency** to override it for one shelf. For example, choose **Every hour** for Intake and **Manual only** for Archive. Reliable unattended runs need Nextcloud Cron. [Automatic scans](automatic-scans.md)


## Covers and scan recovery (alpha.22)

Library generates private thumbnails when covers are first viewed and reuses them. Large originals are resized to at most 360×520; generated covers are limited to 100 KiB. The source publication and its embedded artwork stay intact. Replacing a manual cover changes its cache revision. Malformed or excessively large raster images use a placeholder. Only cards near the viewport load their covers initially.

On a publication's **Full details** page, activate the cover image to use a copied JPEG, PNG or WebP image from the clipboard. You can also focus the cover and press Ctrl+V (or ⌘V on a Mac). If the browser cannot read clipboard images, activating the cover opens a file chooser. **Replace cover** always opens the file chooser. The small controls at the top refresh the preview or revert a manual replacement; Revert appears only when a manual cover exists.

If a running scan stops reporting progress for 15 minutes, background maintenance marks it failed with its last counters retained. You can scan again; abandoned jobs no longer keep automatic schedules blocked. Queued scans still need Nextcloud Cron to run.

### Administrator thumbnail cache controls

Since alpha.23, **Administration settings → Library** provides a per-account cache budget (128 MiB by default, 0 disables disk caching) and retention (168 hours by default). Data is split into 256 shards with byte and entry limits; filesystem overhead is additional. Expired entries are regenerated on demand and removed gradually by maintenance, including accounts whose Library roots were removed. Reducing the budget trims old entries gradually. Original publications remain intact.


### Author metadata needs review

If extracted author metadata exceeds the supported limits or contains invalid values, Library flags that book for metadata review and retains its other usable fields. Existing accepted authors and your corrections stay intact. Names are not silently truncated or split on commas. You can correct the catalogue author field; correcting the source metadata and rescanning also clears the source warning. Source warnings remain while unsupported source values persist.

### Repeated scan warnings

Unchanged archive or invalid-metadata warnings remain in Review, but subsequent scans can reuse their previous result. Use the explicit metadata Retry action to re-extract them. Changed source files or sidecars are checked again automatically. If a source value exceeds a field limit, edit that field instead of resetting to the invalid proposal; hover over the disabled control for an explanation.

## Authors (0.3 development)

Open **Authors** in the left navigation. Enter any part of a preferred name, surname or sort name and press Enter or choose **Search**. Authors, Series, Subjects and publisher management accept a single character, a number, or punctuation such as `%` and `_`. A new search or sort starts on page one. The URL keeps the applied search, order and page for your return. Open a name to see its linked books, or use **Directory entries** to choose **With books**, **Unused** or **All**. **Unused** shows authors without any book assignments. Lists are paged in groups of 50.

Choose **Edit author** to set the preferred name, sort name and optional given/family names. A sort name such as “Doe, John” controls directory ordering; it does not automatically change the preferred name. Help is available from the label's help control. Save updates the shared identity; original credits and ebook files are preserved. If another tab changed the author, your draft stays available while you reload the latest revision.

Library links credits on each book to author profiles in the background. The Authors directory and author pages show how many books are pending, failed, or waiting for review. While linking is pending or failed you can edit biographies and portraits. Name changes, merges and reassignments become available when pending and failed counts reach zero. Review imported author changes separately. An administrator can retry failures with `occ library:authors:migrate USER_ID --retry-failed --run`. [Author maintenance commands](v0.3-author-management.md#storage-slice--030-alpha1)

**Administration → Library → Background work** shows the Nextcloud scheduler, ready work, the oldest ready entry, running workers, scan recovery, and the last maintenance run. Open **Advanced worker status and intervals** for individual workers and the minimum intervals for automatic scan checks, queue recovery, and maintenance. These intervals control eligibility. System cron determines when Nextcloud actually picks up the work. On a five-minute cron, ready work is normally eligible on the next pass.

Requested jobs and catalogue indexing wake when Library saves changes. A recovery sweep checks for missed wake-ups every 15 minutes by default. Nextcloud checks interrupted scan heartbeats on normal background passes. Cleanup is eligible every six hours by default and follows the configured Nextcloud maintenance window in cron mode. **Personal settings → Library → Scans and jobs** controls how often your shelves are due for an automatic scan.

Library records the elapsed time, processed count and outcome of background batches. An administrator can use the oldest ready timestamp to investigate waiting work. The queue delay in a worker sample measures from the oldest dated ready entry at the start of a productive batch. Maintenance steps and worker samples contain counts and times.

**Write metadata to files** shows queued edits and batch file sync runs, including paused runs, reviews and failed book entries. **Metadata lookup and provider file writes** shows writes requested when accepting provider metadata. **Single-book write-back** shows retained previews, writes and recovery records for actions started from a book. Each account sees its own records.

**Library Settings → Background jobs** also shows detailed progress for shelf scans, author linking and series linking. **Last worker run** records when Nextcloud invoked the worker. **Last progress for your account** records when it advanced your library. A run can process zero books for your account, including when it served another account. Scan totals can be unknown while folders are being discovered. The section updates while visible and offers a manual refresh. Linking workers are eligible every minute and take about five seconds per invocation. Actual start times depend on the Nextcloud background runner.

Preferred names appear on catalogue cards, Home, list entries, publication headings and creator suggestions. Author chips in the publication sidebar open the corresponding identity. Original credits remain in the metadata editor and are not written back to ebook files. Identity-aware creator matching and duplicate suggestions are available; source credits remain stored and can still matter to text search and metadata review. A changed source credit for a manually corrected author is flagged for review instead of silently replacing that identity.

On a publication's **Full details** page, edit its visible fields in **Book details**. A Save/Discard bar appears while the book has unsaved changes and stays visible as you scroll. Author, series, genre, rating, and publication fields are saved together. Authors, Series and Genres share one compact panel. Author and series names remain links; use the labelled pencil icon to change an assignment or the remove icon to clear it. In **Authors**, choose the pencil icon and type at least three letters to see matching identities; choosing a result stages it directly. Series results work the same way, as do genre chips. Choose **Save metadata** to commit the draft, or **Discard changes** to restore the last saved book values. A stale book or relationship change is rejected and leaves your draft visible. In rc.9, read the outcome summary before saving. It identifies eligible writes to the source or a companion OPF and any filing effect. A catalogue-only edit can still change a path under an assigned convention. [Applying metadata changes](applying-metadata.md) Expand **Imported metadata and scan suggestions** to compare original creator credits, series, and genre with the curated values and review scanner candidates. Text links are underlined so they are recognizable before hover. **File metadata** is collapsed at the bottom of the page; expand it for the source location, file size and scan information. Click the location to show the file in Nextcloud Files. Size is the value recorded by the latest scan; hover it for exact bytes. Creating a new author, series, or genre creates the reusable identity immediately, but assigning it to this book still requires **Save metadata**. When author or series migration is pending, finish that migration before editing its links.

#### Comic author credits

With **Also write my edits to supported book files** enabled, an author edit can update a CBZ automatically when its existing credits identify a single role and agree with the previous catalogue authors. For other cases, open **View file sync**, assign names to their ComicInfo roles, preview the changes, and approve the file write. A contributor can hold several roles. Use a semicolon between different names.

For a RAR comic, choose **Book details → More actions → Update original archive** to review its embedded ComicInfo fields. With personal file sync enabled, an unambiguous edit can update the original automatically. The filename, Files shares and catalogue entry stay attached to the same file. Use **Restore original files** in the sync run to recover the original bytes. Library recognizes a generic .rar as a comic by its comic MIME type or embedded ComicInfo.

Direct writes support ordinary single-volume, non-solid RAR4 and RAR5. The worker copies compressed page records and writes the small XML member uncompressed. It checks every page against the source before installation. It refuses protected, split, solid and unsupported service records in preview. An optional RAR5 quick-open index is discarded and readers use the normal file headers. To enable the included Library writer, provide Python 3.11+, python3-rarfile 4.2+ and UnRAR on the web, cron and worker runtimes, as in docker/comic-archives. The app distributes its writer under the project license. Install the system reader separately under its distribution license.

During metadata sync, Library keeps a recovery copy while it writes and verifies the publication. After verification it releases the original and staged files. A write with an uncertain outcome retains its recovery files. Successful bulk edits reuse the recovery allowance book by book. Earlier retained originals remain available under their original terms.

For a reviewed format conversion on an owned CBR, open **Book details → More actions → Review conversion to CBZ**. Check the destination name and credits before approving. Library retains the original CBR as a recovery backup. **Restore original files** returns the original bytes and filename to the same catalogue entry during the file-sync recovery period. Conversion requires a writable local file and a free destination name. A direct Files share can retain its original filename for recipients and therefore requires review outside this conversion flow.

## Merge duplicate author names or separate different people

1. Open the source author and choose **Merge or reassign**.
2. Choose **Reassign selected books** and check the books to move, or choose **Merge entire author**. Checked author books stay selected across result pages. Clearing the last checkbox disables review.
3. Type at least three letters into **Destination author**. Suggestions appear automatically; click a name or use the arrow keys and Enter. When no eligible author matches, choose **Create new author** to create and select one explicitly. Search failures never offer creation. Changing the text clears the previous selection and review.
4. For either operation, choose **Review change**, check the titles and original credits, then choose **Confirm author change**. Creating an author alone does not move books. Cancel leaves any newly created unused author available for later use.

Checked catalogue books form an explicit selection across pages. Naming, file comparison and filing use those IDs even after the visible filter changes. Without checked books, matching tools resolve the current filters when preparing the operation. Ordinary organisation edits require selected books. The reviewed inbox files only the checked reviewed books on this page, or all reviewed books shown here when none are checked. Filtered subject editing also offers all matching publications across pages.

The destination retains its preferred name. A merge retires the source identity and routes later imports of that spelling to the destination. A reassignment keeps both identities. When a book credits both merged names, the earliest position is retained and the original book metadata remains intact.

**Recent changes** shows the latest 20 operations across your account and offers **Undo**. Undo restores affected relationships only if those books/assignments still match the recorded state. It preserves later imports and unrelated books. A changed or deleted affected book causes a conflict instead of overwriting newer work. Changes are transactional, account-private and protected against stale previews.

Interactive operations are limited to 500 books and an 8 MiB undo payload. A whole-author merge with 501–5,000 linked books runs as a durable queued task; check its status in the author workflow. Larger operations need separate planning. Operation history is retained until account deletion; there is no automatic expiry in this alpha.

### Remove an unused author

From **Authors**, **Series** or **Metadata quality**, open **Review imported author credits** or **Review imported series names**. The review groups your available books by the original imported credit and its current directory entry. An entry drops out when its preferred name no longer matches either check. Manually reassigned books are excluded. It flags names such as `#01` or `()` that contain no letters, and names ending in a publication file extension, such as `Band 3.cbz`. Open a book to inspect its metadata, or open the author or series to correct its preferred name or reassign books. **Keep as is** accepts that credit for this directory entry. Viewing or accepting a finding leaves the credit and the files intact.

To remove a profile, open **All authors**, choose **Unused** under **Directory entries**, and choose **Remove unused author**. This only removes the author profile. Library protects profiles with book links, merge redirects, or active undo records.

### Author profiles: photo, biography and books

Open **Authors**, then select an author. The page shows books linked to that identity in your library, including records whose source file is currently missing. It is not a complete external bibliography.

- **Edit author** lets you add a plain-text biography and upload an optional JPEG, PNG or WebP portrait (up to 10 MiB). Save applies all profile changes together. Without a photo, initials are shown.
- The portrait is centre-cropped to a small square; the original upload is discarded. **Remove photo** restores initials. Biographies over 320 characters initially collapse behind **Show more**.
- **Search titles** narrows this author's books. Choose title order, newest publication date, or **Series, then title**. Unknown dates/series sort last.
- Switch between **Covers** and **List**. Pages contain up to 50 books. Series headings group the current page; a series may continue onto the next page. Series positions are displayed, but this view sorts titles within each series.
- Open a cover or title for the book. Choose **Merge or reassign** on the author profile to change assignments. The destination keeps its biography and photo when authors merge.

Profiles are private to your account. Photos and biographies are entered manually; Library does not fetch them from external services. An outdated edit is rejected with the draft retained, so another update is not silently overwritten.

### Review imported author changes

If imported author credits change after you edited or reassigned an author, open **Authors → Review imported author changes**. The link appears when changes need review.

1. Choose **Review change** for a book. Compare its current author assignments and original credits with the incoming credits.
2. Choose **Keep current assignments** to preserve the linked people, or **Use imported authors** to replace those links using the importer's conservative identity matching. An empty incoming list means removing this book's author links.
3. The resolved book leaves the queue. An unchanged rescan keeps the decision; different imported credits return it to review.

These choices change author relationships and the review checkpoint only. They do not rewrite ebook files or the book's source metadata. Profile names, photos and biographies are preserved. There is no automatic Undo for this decision in alpha.4; the screen warns before applying it. A stale preview is rejected: reload, inspect the updated comparison, then choose again. Each book is resolved separately.

Review pages contain at most 50 books. Books never manually protected or explicitly reviewed continue using the normal automatic import behavior. Failed migrations still use the existing administrator CLI retry; they are not silently treated as reviewable conflicts.

## Series (0.3 development)

Open **Series** in the left navigation to browse private series identities. A book currently has one linked series and one part label. The linked identity controls catalogue grouping; the imported series name and part remain available as source metadata. Editing a series name changes its preferred display name without rewriting an EPUB or OPF.

The **All series** page shows series with available books by default. Under **Directory entries**, choose **Unused** to see series without assignments. **All** also includes series whose only books are unavailable. Choose **Remove unused series** beside a series with no assignments and confirm. Merge redirects and active undo records also protect a series from removal.

To reorganize books, open a source series and choose **Merge or reassign**. Choose **Reassign selected books** and check the books to move, or explicitly choose **Merge entire series**. An empty reassignment cannot be submitted. Review the exact book count before confirming. A whole merge retires the source identity and redirects later imports of its old name to the destination; a selected-book move leaves both series active. **Recent changes → Undo** is conditional on the affected assignments still matching the applied operation.

If a later scan imports a different series name or part for a manually organized book, open **Review imported series changes**. Choose **Keep assignment** or **Use imported series** for that book. An unchanged rescan keeps the decision; another source change returns it to review. Interactive operations are capped at 500 books and 8 MiB of history. For a larger series, move books in batches, then merge the empty source to establish its redirect. See the [series workflow and limits](v0.3-series-management.md).

### Search by author or surname

Choose **Everywhere**, **Title**, or **Author** next to **Search books**. **Title** requires all the words in one title or subtitle. **Author** checks the imported credits and preferred author names. **Everywhere** also searches descriptions, filenames and folders. An unquoted single term can match part of a word. When you enter several words, each whole word must appear, and the words may be in different fields. As you type a title, use the arrow keys to select a suggestion and Enter to open it. Enter with no suggestion selected runs the search. Put a phrase in double quotes to require those words together in one field, including short words. If a phrase or a scoped search finds nothing, **Broaden search** uses Everywhere and keeps the catalogue filters. Unquoted searches also account for accents, apostrophes and hyphens in titles and author credits. **Relevance** places exact titles and titles containing the phrase first, followed by matches across title and author and then matches elsewhere. Choose **Title** for alphabetical order. Results can show highlighted text from a matching description or another visible field. Use **Language** in the left Filters panel to narrow results by the languages shown on the cards. The picker suggests languages recorded in the search results. Searches with over 100 matches show **More than 100 results**. Use **Next** to see additional pages. After an empty unquoted search, Library may offer **Did you mean?** with a title to try.

### Build a catalogue filter

Choose **Add filter** in the catalogue sidebar, or open **Filters** on a phone. Open **Field** to browse the available fields or type to narrow the list. Use the arrow keys and Enter to choose a field, then set the operator. Type a value and press Enter or **Apply filter**. A short author name such as `Li` works with **Is exactly**. Author suggestions show directory identities when available. Choose the intended identity if two authors have the same name.

**Match all** requires every row to match. For example, combine Subject **Starts with** `(BIC` and Language **Is exactly** `en`. **Match any** requires one row to match. To find books with incomplete metadata, add **Is blank** for Author, Publication year and Subject, then select **Match any**. Choose **Save this search** to reuse the rules as records change.

Choose **Add group** to combine **Match all** and **Match any**. For example, set the outer group to **Match all** and add Language **Is exactly** `de`. Inside a **Match any** group add Author **Is blank** and Subject **Is blank**. Only German-language books missing either field will appear. You can nest groups up to four levels deep. Empty groups have no effect. Removing a group removes its rules together. Saved searches and catalogue links keep the grouping.

Use **Is not blank** to require a value. For text and names, **Does not contain** excludes a book if any value contains the text, ignoring case. For example, Subject **Does not contain** `history` includes books with no subjects. Add Subject **Is not blank** under **Match all** to limit the results to books with subjects.

Use **Does not start with** to exclude a matching prefix from any value, **Ends with** for a literal suffix, or **Is not exactly** for a whole-value exclusion. For example, Publisher **Is not exactly** `Unknown` keeps `Unknown Press` and books with no publisher. For year, date and file size, **At least** and **At most** include the specified boundary.

Within a Subject row, **Includes all of** requires every selected subject. **Includes any of** accepts any selected subject. **Includes none of** excludes a publication if it has even one of them. Choose **Includes topic and narrower subjects** to follow a subject hierarchy. Select an applied row to edit it or use its remove button to drop just that condition.

### Embedded EPUB and PDF metadata

Library reads the package inside an EPUB. It also reads the active PDF Info dictionary and document XMP packet on hosts with Python 3.10+ and PHP process execution enabled. The PDF reader dependency ships with Library. Each scan runs locally. If the structured PDF reader is unavailable, the scanner retains its basic PDF text extraction. Files larger than 256 MiB also use that fallback.

The importer recognizes the embedded `ebooksorter:bibliography` JSON field in both formats. Its `dewey_decimal_class` and `lc_classifications` arrays become values such as `DDC: 005.133` and `LCC: QA76.73`. Search for them using the catalogue **Classification** filter. Ordinary EPUB subjects stay in **Subjects**. A PDF file modification date can differ from an edition date. Only bibliographic dates populate the publication date from PDF metadata. Rescanning uses the updated extractor revision and retains Library's existing protections for manual edits.

For a detailed, private inspection, run the following command from the source checkout. It writes one JSON record per file, with zero-based occurrence references and separate normalized candidates. The catalogue stores the mapped fields. Full evidence reports are generated on demand.

```sh
python3 -I -B lib/Metadata/reader/document.py book.epub book.pdf > records.jsonl
```

Add `--front-matter` for a separate review of likely EPUB title and copyright members and the first eight physical PDF pages. PDF front-matter inspection uses Poppler to read the text layer. Scanned pages need a text layer for this inspection. Review the cited page before accepting an edition, contributor role or ISBN. Routine catalogue scans use embedded metadata only.

### Saving a provider result to the book file

Open **Find book details**, choose Google Books or Library of Congress, check the query and search for an edition. After comparing the edition, choose **Save metadata** to accept the selected details. Explicit shelf settings govern file updates. On shelves using personal settings, the checkbox starts with your file-write preference and applies to this save. Choose **Add fields to draft** to combine suggestions with an open draft.

Title, publisher, publication date, language, subjects and newly approved edition identifiers can travel with the file. LoC can also supply Dewey and LC classification codes. The writers merge these into the same embedded bibliography used by import. Existing unrelated bibliography keys and the primary identifier are preserved. Provider descriptions, subtitles and cover art remain catalogue-only in this workflow. Book history and credentials stay on the server.

In **Book activity → Lookup change history**, inspect search outcomes, cache hits, edition IDs, catalogue receipts and file results. A failed file operation can be retried after resolving its cause. A changed book requires a fresh review. For a verified standalone write, open **File writes and backups** in the book editor (on EPUB, **Write metadata to EPUB**) to find that book’s retained originals. You can review the change, download the original, or restore it while the file still matches. Catalogue Undo and file restore are separate actions.

Open **Recent file syncs** from this panel or from **Personal settings → Library → Metadata and covers** to find standalone originals across your account. Each row shows the recorded filename and the write source when available. Restore and delete confirmations repeat the filename. For writes made as part of a file sync, open its run from the same history page.

In bulk lookup, use **Previous lookups with this provider** to select unchecked books, changed books or failed searches. Review and select fields before enabling **Also write approved metadata to eligible files**. The counts show how many books will receive each operation. Protected documents, complex conflicting metadata and unsupported storage can still prevent a file update after catalogue approval. Bulk approval queues one background file sync for the approved books and portable fields. Open **View file sync** from the lookup to see progress and any available recovery actions. A book that changed after approval is marked **Changed since preview**; open its details and review the current metadata. The file write uses the sync storage budget and does not change OPF sidecars or consume additional provider calls.

### Sync a reviewed catalogue selection to its files

Filter the catalogue or check individual books, then choose **Sync metadata to files**. Select the fields and choose **Prepare file comparison**. From a completed magazine naming run, the same action selects only the fields that run changed on each item. The selection freezes at preview time. A later import or catalogue edit needs its own review.

Open each destination to compare the catalogue value, embedded value and proposed write. On embedded shelves the publication is the destination. On unmigrated legacy shelves the document and a uniquely paired OPF can appear separately. **Ready** fills empty fields. For a book with conflicts, expand each destination you want to change and check **Approve changes to** that file. Your choices persist when paging and filtering. The confirmation shows ready books and selected files in conflicting books. Unchecked conflicting destinations keep their original bytes. **Already in sync** means the worker can skip the file. Shared or ambiguous OPFs, read-only storage, protected documents and complex metadata appear with a reason.

The preview shows estimated original backup bytes for the selection and the largest staging requirement. The worker processes one book at a time. If space runs short, the run pauses and can resume after space is available. You can leave the page and reopen the run from **Recent file syncs**. If another application edits a source, access changes or the catalogue changes, choose **Review changed files** to prepare a new comparison for those items. If a pair was interrupted, use the per-destination state and backup link to see which write finished.

When a run retains an original, **Restore original files** can restore it while the written revision still matches. Normal completed metadata sync releases its working copies. A retained legacy receipt can also restore its original paired OPF. Catalogue undo is a separate action. Only opt-in post-success undo, older restore receipts and explicit format conversions keep originals after success. Unresolved writes retain their recovery material. This workflow has a default 16 GiB account budget and a 1 GiB free-space reserve. The five-backup cap still applies to the older single-book write-back and single-book provider workflows.

On a shelf using personal settings, open **Settings → Library → Metadata and covers** and enable **Also write my edits to supported book files** and save the preference. It starts off. Both the catalogue sidebar and full details editor save your corrections immediately. When this preference is on, saving also queues eligible changed fields. Check **File write status** on the book or **Write metadata to files** in Background jobs.

For earlier corrections, choose **Manually edited** in **All publications**. Narrow the result by shelf or format, or check individual books. Choose **Compare edited metadata with book files…**, then **Review edited metadata sync**. The all-matching scope includes every result page. Library freezes each selected book's fields and catalogue revision. If the edit predates field history, the run asks which fields to compare.

This comparison reads embedded metadata in EPUB, PDF, CBZ and CBR. External OPFs stay untouched. **Already in sync** books require no replacement or new recovery copy. Review the estimated original backup bytes and largest staging requirement. Expand a conflicting book to see the file value and proposed value. Choose the destinations to update, then **Approve writing original files**. For CBR, the comparison uses the original archive format and reports a limitation if the worker cannot update it. Fields listed under **Catalogue only** retain their catalogue values.

Reopen the run under **Recent file syncs** if you leave the page. A changed catalogue revision needs a fresh comparison. Restore access to an inaccessible file and use **Review changed files** after the run finishes. **Download original** retrieves a retained recovery copy. **Restore original files** verifies that the written revision still matches before replacing it. The **Manually edited** filter remains available after successful writes.


In **Administration → Library → Book metadata lookup**, enable the desired providers. Each reader stores, replaces or removes their own Google Books key in **Personal settings → Library**. Upgrading retires the shared key. The administrator can delete it in provider settings. Library allows 1,000 outgoing Google Books requests per key per Pacific calendar day, including calls by readers using the same key. Google Cloud can enforce project quotas across multiple keys. LoC uses its public catalogue without an API key. Set the instance limit for each provider. Google Books defaults to 1,000 per day and Comic Vine to 200 per rolling hour across all accounts and resources. Zero means unlimited at the instance level. Per-key provider limits still apply. Use the test button beside each provider to see its connection result and updated usage. Google Books resets on Pacific calendar days and the other local budgets reset at midnight UTC. The values shown cover this instance's outgoing requests. A cached result, local review, save, restore or file retry consumes zero calls. A connection test sends a public fixture query and counts toward the budget. A batch that reaches its cap retains its cursor for the next window.

### Approve a magazine naming rule for a search

Filter the catalogue to the issues you want to organise. Open **Magazine naming rules** and optionally narrow the results with **Filename contains**. This tests the filename itself, case-insensitively. You can also limit a one-time run to the checked books. Choose printed issue, cover date, or both. For names such as 11-2006, choose the interpretation used by that selection.

**Preview matching books** freezes the matching IDs. Review the counts, page through proposals or select a status to see just the exceptions. Exclude individual proposals before approval. Dates and issues already in the catalogue are preserved. To replace a known placeholder, enter its exact date in the rule. Manually edited records stay protected.

**Approve naming rule** applies the ready proposals. Select **Also apply to future imports matching this search** to reuse the same filters and convention after a scanner refresh. Checked-book selections are one-time only. When saved rules propose different values for a field, the book appears under **Rules disagree**. The rule uses filenames and folder names without opening document contents or running OCR.

Reopen a run under **Previous naming rules** to inspect exceptions, stop future matches or undo the group. Undo includes changes made by that rule to later imports and skips records changed since application. Preview, apply and undo progress in bounded batches through Nextcloud background jobs or while you have the run open.

Choose **Suggest naming rules** to group an entire catalogue selection by its indexed filenames and folders. The report ranks groups by how many records have fillable fields, shows examples and matched text, and gives separate counts for manual edits, differing values and ambiguous names. Expand a number/year group to compare interpretations. Previewing a group carries its naming pattern and the original search into the approval screen. A remembered rule uses both criteria for future files.

Discovery only reads catalogue data. Counts are estimates until Library verifies the live files during preview and checks for later edits or competing rules during application. Annuals, supplements, conflicting names and unmatched files stay visible for review. A placeholder date affects the report only when you enter its exact value.

### Browse and edit subjects

Open **Discover → Subjects** to browse the subjects Library has already indexed. Open it from a catalogue, shelf or folder view to keep that scope. Choose **Filter** on multiple subjects to require each of them, or select a subject to open its publications. Remove subjects individually from the active filters on the results page. Choose **Group spellings and translations** on **Subjects** to reach the subject mappings. Approved spelling and language mappings group equivalent labels.

To consolidate assignments, choose **Select subjects to merge** in **Subjects**. Search and check two to eight recorded labels, choose **Merge subjects**, then pick the **Subject to keep**. The preview covers your catalogue across all shelves and shows the affected publications and overlapping assignments. Confirm **Merge subjects** to keep one assignment per publication. Book details, filters, suggestions, and metadata exports use the updated assignments. The merge only writes catalogue metadata. Use **Undo** in the job receipt to restore assignments on unchanged books. Books or files that changed later are listed as conflicts.

Existing spelling and translation mappings, broader-topic links, and saved searches keep their definitions. A saved search for a merged label still follows its existing mappings and broader-topic relationships. With neither, it matches only books that still carry that recorded label and may return zero results. To keep the chosen label visible in suggestions, choose one that is not itself mapped to a different label.


When an owner has subjects but no relationships, **Add a broader topic** opens the relationship form and **Review a subject draft** opens the draft picker. In the catalogue, use **Browse subjects** beside the Subject filter to explore the current scope. Choosing a broader subject includes publications assigned to its narrower subjects.

In **Quick view**, choose a subject to open its branch. Browser Back returns to the selected book. In **Full details**, the subject chips open matching publications. **Subject paths** shows where a book’s direct assignments sit in the hierarchy, including alternate parents. Only direct assignments are editable on the book.

Choose **Manage broader topics** to link a narrower subject to one or more broader subjects. The relationship is explicit and applies within your Library. Broader subjects include their descendants and count each publication once. Subject counts in received libraries use the books you can currently read. Use **Previous** and **Next** to browse the subject pages. On a shared shelf, use **Continue counting** when more publications are available to check.

On the **Subjects** list, use **Rename subject** or **Remove subject** on a recorded label. The review uses your current shelf, folder and filters. A broader topic can show matching publications even if they only have narrower labels. The edit only changes books that carry the recorded label.

After applying the catalogue review, choose **Review subject changes in files** to compare the Subjects field for the books updated by that job. Approve writable EPUBs, PDFs and uniquely paired OPF sidecars in the file review. For CBZ and CBR comics, the subject comparison uses the paired OPF. File sync reports when it cannot write a destination and retains its usual conflict checks and backups.

To give several books the same author, check them and choose **Selection actions → Replace all authors…**. Type the author’s name, then select an existing author or choose **Create** to add a new one. **Preview credit changes** shows each book’s current credits and the single author it will have after applying. You can skip individual books and undo the completed job. To update a filtered result set across pages, use **Result actions → Replace all authors…**.

To add or edit subjects from a results page, search first and open **Result actions → Edit subjects…** for all matching editable publications across result pages, or check specific books and open **Selection actions → Edit subjects…**. **Add** appends missing subjects, **Remove** deletes the selected labels, and **Replace** changes one label to another. If the replacement already exists, the publication keeps a single copy. Remove and Replace match the recorded subject label. They leave its mapped variants and narrower subjects alone.

Prepare a review of up to 5,000 publications. Check the before and after values and skip any rows you want to leave out before applying. Library records the edit in Change history and offers Undo for publications and files without later changes. Use **Sync metadata to files** to approve a separate write to supported publication files.

A former Genres bookmark opens Subjects and provides a link to **Curation archives**. Saved genre filters still find their original assignments, including when a reader opens an older scoped shared link. To use Subjects for that collection, review the legacy filter, add your chosen subjects in bulk, and save a search using those subjects. Export a curation archive to retain the old genre assignments, hierarchy and saved collection definitions. Imported source genre metadata is available with the other file metadata.

### Browse and curate subjects

Open **Discover → Subjects**. Expand a top-level subject to follow its narrower topics. **Show publications** opens the distinct books in that branch and keeps your catalogue filters. A breadcrumb records the path you took. Broader subjects show the other paths into the same topic. In a shared library, counts cover accessible books checked so far. Use **Continue counting** when another page is available.

Owners can open **Manage broader topics** and enter a narrower and broader subject. Leave the broader subject empty to create a standalone topic or change its display name. Enter the original subject label when changing the display name. The topic keeps its identity, relationships, and label-based links. A publication can reach Fiction through several branches and counts once. Recorded subject renames, merges and their Undo operate on the selected books. Use **Group spellings and translations** for equivalent labels. A grouping can collapse paths, and its preview in a subject draft shows the affected links.

A supported subject write includes all parents of the assigned subjects. For example, a book assigned **Hard science fiction** can carry **Hard science fiction**, **Science fiction** and **Fiction** in the file. Library remembers which labels it added as parents. On rescan those labels stay separate from the book’s direct assignments. A subject already present in the file keeps its independent status.

Renaming a topic or changing its parents takes effect in Discover immediately. Existing books keep their file metadata until a subject sync. To refresh older files, filter the catalogue or check individual books, then choose **Sync metadata to files → Preview inherited subjects in files**. Review the counts and file comparisons, then choose **Approve writing original files**. Cancel leaves every source untouched.

**Review a subject draft** opens an offline JSON file. This example starts a Fiction branch and an Art branch.

```json
{
  "version": 1,
  "proposals": [
    {"kind":"broader","source":"Science fiction","target":"Fiction"},
    {"kind":"broader","source":"Hard science fiction","target":"Science fiction"},
    {"kind":"broader","source":"Romance","target":"Fiction"},
    {"kind":"broader","source":"Science fiction romance","target":"Romance"},
    {"kind":"broader","source":"Science fiction romance","target":"Science fiction"},
    {"kind":"equivalent","source":"Sci-Fi","target":"Science fiction"},
    {"kind":"broader","source":"Photography","target":"Art"},
    {"kind":"broader","source":"Photographic composition","target":"Photography"},
    {"kind":"review","source":"Bildkomposition","target":"Photographic composition"}
  ]
}
```

Preview the counts and sample titles, then approve or reject individual rows. Reopening the same draft restores your decisions and offers Undo. For an individual review, open the matching publications and edit each book where appropriate. **Mark reviewed** records that you have finished that review. The draft stays on your instance. A curation archive carries topic identities by label, display names and relationships to another library.
