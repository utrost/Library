# Library

Browse, organise and improve the books, comics, magazines and papers you already keep in Nextcloud Files.

Library is an open-source Nextcloud app ([AGPL-3.0-or-later](LICENSE)) with a searchable cover gallery, author, series and subject browsing, private reading lists and tools for reviewing messy metadata. Nextcloud Files remains the canonical storage: a file-ID-based index connects your existing files to the catalogue.

![Library catalogue with the approved sample books](docs/images/store-0.5.0/catalogue.png)

Current release: [`0.6.5`](https://github.com/utrost/Library/releases/tag/v0.6.5). Library supports Nextcloud 33–35. Browse the [stable listing](https://apps.nextcloud.com/apps/library) or download the signed archive and its verification record from GitHub.

In 0.6.3, managed shelves can import Calibre edits, sync supported fields both ways, and apply the destination shelf’s naming rules when a book moves. If an external move changes its file ID, you can relink the original catalogue entry and keep its reading position and lists. [Shelf sync and external moves](docs/managed-shelves.md)

Library **0.6.4** adds per-shelf scan schedules and shows how a book edit can affect the catalogue, its files and its path. New and upgraded shelves inherit the personal schedule. [Decisions, approvals and defaults](docs/decisions-and-defaults.md)

## Release highlights

The stable App Store release is **0.6.5**. Build catalogue searches with nested Match all and Match any groups. Use the metadata quality dashboard to review records, replace authors across selected books, and refile a book after saving metadata changes.

Library includes built-in EPUB, PDF and comic readers. Choose **Open** on an owned EPUB or **Read in Library** on a shared EPUB, then **Reading appearance** to adjust type, spacing or theme. Reopen the book with the same account to continue at your saved passage. Personal settings include OPDS access for external readers and optional KOReader progress sync. [Reader guide](docs/reader-compatibility.md) · [Tested reading apps](docs/reader-device-compatibility.md)

See the [implementation and acceptance ledger](docs/0.4-implementation-status.md), [feature limits and recovery contract](docs/curation-alpha6.md), and [human test handbook](docs/human-test-handbook.md). Release screenshots describe their tagged package; development screenshots use disposable data.

## What it does

- scan folders already visible in Nextcloud Files; browse covers or a list with shelves and saved filter collections;
- search and filter titles, linked author names, series, descriptions, identifiers, file names and folders;
- filter by type, format, year, author, publisher, subject, classification, tag, scan state, workflow state and review flags;
- use typeahead for authors, publishers, series, languages, subjects and other catalogue facets;
- maintain private reading lists with ordered books and notes;
- browse authors and series with sorting and linked book previews, and browse subjects with combined filters and broader topics;
- infer metadata from paths and filenames with a pattern per file, bulk matching, one reviewed Apply and Undo;
- schedule scans, review optional potential-duplicate suggestions and reopen saved filter collections;
- open supported books in the built-in reader on 0.5 or use the installed Nextcloud viewer on 0.3, show them in Files or use **Download**;
- edit book details with a single Save/Discard workflow, preserve corrected fields during scans, and manage favorites, ratings, reading status and file comments;
- review weak metadata, scanner conflicts, missing files and metadata extraction errors;
- export corrected metadata and preview imports before applying them;
- delete a book file after confirmation, retaining shared OPF metadata and other companion files and removing its immediate parent only when safely empty and unprotected.

The app has safe user-facing diagnostics for scan and metadata problems. Server logs keep the technical detail.
## A look inside

**Book details:** title, metadata, cover actions and linked authors in one editor. Changes to book metadata remain a draft until saved.

![Current Book details editor for a Gutenberg publication](docs/images/appstore-details.png)

**Authors:** browse names and their books, sort the directory and open a profile or book directly.

![Author directory with linked Gutenberg book previews](docs/images/appstore-authors.png)

**Extract metadata:** assign a pattern to each file or matching group, then preview and approve selected fields together. See the [extraction guide](docs/extracting-metadata.md).

![Per-file filename metadata extraction worklist](docs/images/appstore-inference-worklist.png)

Screenshots were captured on an isolated Nextcloud 34 instance, using the [English Gutenberg examples](docs/gutenberg-example-books.md) and a synthetic filename-extraction example. [Capture details and reproduction](docs/images/first-library/README.md).

## Your first library

1. Upload a few EPUB, PDF or CBZ files to a folder in Nextcloud Files.
2. Open **Library → Settings → Folders and scanning**, choose **Add a shelf** to configure your library roots, select the folder and click **Save shelf**.
3. Click **Scan this shelf** and wait for the background scan to finish.
4. Open **All publications**. Click a cover/title for Book details or **Quick view** for the sidebar; **Open** starts the built-in reader for supported publications in 0.5.

Follow [Your first library](docs/first-library.md) for a screenshot walkthrough. The walkthrough covers reader and storage limits, magazine naming rules and returning to a saved passage.

## Stable 0.5 scope

Library keeps source files in place. Scans and edits write to Library-owned tables and metadata records. Metadata import has a preview step before anything is applied.

The explicit **Delete book** action removes the selected source file through Nextcloud; normal scanning and metadata editing do not rewrite it. Corrected-metadata export is a **partial export**, not a backup of lists, author profiles or all relationships. Use the [backup and recovery guide](docs/recovery.md) to preserve the complete Library state.

New shelves store supported metadata in local EPUB, PDF, CBZ and CBR files. Normal saves follow the shelf direction. Inherited shelves keep the existing permissions for each workflow. Use File updates to compare past catalogue edits before writing them. Existing sidecar-era shelves can be switched with the [OPF migration procedure](docs/catalogue-file-sync-design.md#switching-an-existing-shelf-to-embedded-destinations). The development build also previews CBZ title, publisher, series, series number, summary and single-language changes in ComicInfo.xml. Home → My reading notes searches private bookmarks, highlights and notes across accessible books and exports the matching passages.

## Install

As a Nextcloud administrator:

```bash
tar -xzf library-<version>.tar.gz -C /var/www/html/custom_apps
chown -R www-data:www-data /var/www/html/custom_apps/library
sudo -u www-data php /var/www/html/occ app:enable library
```

The archive must contain one top-level `library/` directory. Adjust paths and the web-server user for your installation; containers can use `docker exec`. Nextcloud background jobs must run for queued scans; Cron is recommended for scheduled scans.

## Try it

From a source checkout with Node 24/npm 11:

```bash
npm ci
scripts/package-release.sh
```

Install `dist/library-<version>.tar.gz` with the archive commands above. Verify a packaged candidate with its adjacent `.sha256` artifact; detailed release evidence stays in the excluded `RELEASE.md`.

Checks: `npm run check` and `npm run smoke:release-package`. For GUI workflows, install the pinned browsers with `npx playwright install chromium firefox`, then run `npm run test:gui` against a configured disposable instance. [Browser setup and coverage](docs/playwright-journeys.md). For workstation checks, packaging and test deployment, use the [local CI/CD workflow](docs/local-ci-cd.md).

`bin/nextcloud-background-worker.sh` runs the general Nextcloud background worker for a bounded development pass.

## What's next

Library’s development reader includes EPUB, PDF and comics, trusted-device offline reading and opt-in reading-place exchange with RustReader. [Usage and limits](docs/rustreader-parity.md) Each phase has its own acceptance issues. [Reader roadmap](docs/built-in-reader-roadmap.md) · [Project roadmap](docs/roadmap.md)

### Multiple formats of one edition

Open an owned publication’s **Book details → Edition formats**. Search by title or file path and link another copy of the same edition. Each format keeps its own reading position, annotations and sharing permissions. Apply a title or publisher correction to all linked formats, or unlink one to manage it separately.

## More documentation

- [Your first library](docs/first-library.md) — configure a folder, scan Gutenberg books and browse your first catalogue.
- [User and admin guide](docs/user-guide.md), [FAQ and troubleshooting](docs/faq.md), [Playwright journey coverage](docs/playwright-journeys.md), [Human test handbook](docs/human-test-handbook.md), [Public alpha test checklist](docs/alpha-test-checklist.md)
- [Current state and risk register](docs/current-state-and-risk-register.md), [Active roadmap](docs/roadmap.md), [Post-v0.1 roadmap](docs/post-v0.1-roadmap.md), [Personal top features scope](docs/personal-top-features.md)
- [Product concept](docs/product-concept.md), [UX concept](docs/ux-concept.md), [Usefulness and UX feature list](docs/usefulness-and-ux-feature-list.md)
- [Reusable Nextcloud UI starter](docs/nextcloud-ui-starter.md) and [app architecture guidelines](docs/nextcloud-app-guidelines.md) — lessons for new apps.
- [Release process](RELEASE.md), [Changelog](CHANGELOG.md), [App Store listing](docs/app-store-listing.md), [App Store readiness roadmap](docs/app-store-readiness.md)
- [Database schema reference](docs/database-schema.md), [Metadata storage and Nextcloud integration](docs/metadata-storage.md), [Human architecture review notes](docs/architecture-review.md)
- [Full ER diagram and model](docs/library-data-model.md), [Field and index dictionary](docs/library-data-dictionary.md), [Process specification](docs/library-processes.md), [Relationship lifecycles](docs/relationship-lifecycles.md)
