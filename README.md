# Library

Browse, organise and improve the books, comics, magazines and papers you already keep in Nextcloud Files.

Library is an open-source Nextcloud app ([AGPL-3.0-or-later](LICENSE)) with a searchable cover gallery, author/series/genre browsing, private reading lists and tools for reviewing messy metadata. Nextcloud Files remains the canonical storage: a file-ID-based index connects your existing files to the catalogue.

![A shelf of photography manuals in Covers view, with a folder filter, search and sorting controls](docs/screenshots/0.5.0-rc.5/catalogue.png)

## Library 0.5.0 release preview

Library 0.5.0 is in release preparation for Nextcloud 33–35. The screenshots on this page show **0.5.0-rc.5**. The stable App Store version is **0.3.0**. [Stable download](https://github.com/utrost/Library/releases/tag/v0.3.0) · [GitHub releases and candidates](https://github.com/utrost/Library/releases)

- **Read in Library.** Open supported EPUBs, PDFs and comics in the browser. Reopen an EPUB to continue at your saved passage. For external readers, use the private OPDS catalogue, optional KOReader progress sync or RustReader integration. [Reader guide](docs/reader-compatibility.md)
- **Review and apply metadata.** Search providers by title, author or ISBN. Review suggestions before applying them to the catalogue. A separate file-sync preview lets you choose which fields to write to eligible EPUBs and PDFs on writable local storage. [User and admin guide](docs/user-guide.md)
- **Share a shelf or selected books.** Recipients can browse the shared catalogue by author, series or genre and read books while they have access through Nextcloud Files.

[Changelog](CHANGELOG.md) · [Release verification](docs/release-verification.md) · [Tested reading apps](docs/reader-device-compatibility.md)

## What it does

- scan folders already visible in Nextcloud Files; browse covers or a list with shelves and saved filter collections;
- search and filter titles, linked author names, series, descriptions, identifiers, file names and folders;
- filter by type, format, year, author, publisher, subject, classification, tag, scan state, workflow state and review flags;
- use typeahead for authors, publishers, series, genres, languages, subjects and other catalogue facets;
- maintain private reading lists with ordered books and notes;
- browse authors, series and genres with sorting and linked book previews; edit author profiles and review reassignment, merges and imported relationship changes;
- infer metadata from paths and filenames with a pattern per file, bulk matching, one reviewed Apply and Undo;
- schedule scans, review optional potential-duplicate suggestions and reopen saved filter collections;
- open supported books in the built-in reader on 0.5 or use the installed Nextcloud viewer on 0.3, show them in Files or use **Download**;
- edit book details with a single Save/Discard workflow, preserve corrected fields during scans, and manage favorites, ratings, reading status and file comments;
- review weak metadata, scanner conflicts, missing files and metadata extraction errors;
- export corrected metadata and preview imports before applying them;
- delete a book file after confirmation, retaining shared OPF metadata and other companion files and removing its immediate parent only when safely empty and unprotected.

The app has safe user-facing diagnostics for scan and metadata problems. Server logs keep the technical detail.
## A look inside

**Authors.** Each directory entry shows its book count and linked cover previews. Select an author to browse their books, or open a title directly.

![Authors directory with counts and linked books beside each author](docs/screenshots/0.5.0-rc.5/authors.png)

**Book details.** Check the edition, publisher, language and format before opening a book. Use **Edit details** to correct its catalogue record or **Find book details** to look up an edition.

![Book details for The Sufferings of Young Werther with edition information, metadata lookup and reader actions](docs/screenshots/0.5.0-rc.5/book-details.png)

**EPUB reader.** Open **Contents** to jump to a section or use the arrows to turn to the next one. **Reading appearance** lets you adjust the text, and **Back to results** returns you to the catalogue.

![The translator’s introduction in the EPUB reader, with contents, section navigation and reading appearance controls](docs/screenshots/0.5.0-rc.5/epub-reader.png)

## Your first library

1. Upload a few EPUB, PDF or CBZ files to a folder in Nextcloud Files.
2. Open **Library → Settings → Folders and scanning**, choose **Add a shelf**, select the folder and click **Save shelf**.
3. Click **Scan this shelf** and wait for the background scan to finish.
4. Open **All publications**. Click a cover/title for Book details or **Quick view** for the sidebar; **Open** starts the built-in reader for supported publications on 0.5. On Store-stable 0.3.0 it opens the installed Nextcloud viewer.

Follow [Your first library](docs/first-library.md) for a screenshot walkthrough. The walkthrough covers reader and storage limits, magazine naming rules and returning to a saved passage.

## Your files and backups

Library keeps source files in place. Scans and edits write to Library-owned tables and metadata records. Metadata import has a preview step before anything is applied.

The explicit **Delete book** action removes the selected source file through Nextcloud; normal scanning and metadata editing do not rewrite it. Corrected-metadata export is a **partial export**, not a backup of lists, author profiles or all relationships. Use the [backup and recovery guide](docs/recovery.md) to preserve the complete Library state.

In 0.5, you can separately approve a metadata write to an eligible source file. Review the file-sync preview and retain a backup before applying bulk edits. [File-sync and recovery guidance](docs/user-guide.md)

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

## More documentation

- [Your first library](docs/first-library.md) — configure a folder, scan Gutenberg books and browse your first catalogue.
- [User and admin guide](docs/user-guide.md), [FAQ and troubleshooting](docs/faq.md), [Playwright journey coverage](docs/playwright-journeys.md), [Human test handbook](docs/human-test-handbook.md), [Public alpha test checklist](docs/alpha-test-checklist.md)
- [Current state and risk register](docs/current-state-and-risk-register.md), [Active roadmap](docs/roadmap.md), [Post-v0.1 roadmap](docs/post-v0.1-roadmap.md), [Personal top features scope](docs/personal-top-features.md)
- [Product concept](docs/product-concept.md), [UX concept](docs/ux-concept.md), [Usefulness and UX feature list](docs/usefulness-and-ux-feature-list.md)
- [Reusable Nextcloud UI starter](docs/nextcloud-ui-starter.md) and [app architecture guidelines](docs/nextcloud-app-guidelines.md) — lessons for new apps.
- [Release process](RELEASE.md), [Changelog](CHANGELOG.md), [App Store listing](docs/app-store-listing.md), [App Store readiness roadmap](docs/app-store-readiness.md)
- [Database schema reference](docs/database-schema.md), [Metadata storage and Nextcloud integration](docs/metadata-storage.md), [Human architecture review notes](docs/architecture-review.md)
