# App Store listing

## Draft for Library 0.5.0

This draft targets Nextcloud 33–35. The current [stable Store listing](https://apps.nextcloud.com/apps/library) is for 0.3.0.

## Short description

Catalogue, read and organise publications stored in Nextcloud Files.

## Full description

Build a searchable catalogue from the folders where you already keep your books, comics, magazines and papers. Browse covers, switch to a list, follow an author or series, and save filters and private reading lists. Share a shelf or selected books with another Nextcloud user for read-only access.

Read supported EPUBs, PDFs and comics in your browser and return to your saved place. Connect an external reader through private OPDS, opt in to KOReader progress sync or open supported books in RustReader.

Review metadata from the file, its name or a provider lookup. Apply the fields you choose to the catalogue. A separate preview lets you write selected fields to eligible EPUBs and PDFs on writable local storage, with retained originals and guarded recovery. Administrators can monitor scanning and other background jobs. [Reader and storage limits](reader-compatibility.md) · [User and admin guide](user-guide.md)

## Privacy statement

Library runs inside the user's Nextcloud instance. Source publication files remain in Nextcloud Files. The app stores catalogue indexes, extracted metadata, user edits, scan state and saved collection settings in app-owned Nextcloud database tables.

When a user runs a metadata lookup, Library sends the search terms to the selected provider. With PDF OCR configured, a user can send a working copy to the configured FineReader workflow. Access to shared publications follows the corresponding Nextcloud permissions.

## Support URL

Use the public issue tracker for reproducible bugs and release questions:

https://github.com/utrost/Library/issues

Bug reports are most useful when they include the app version, Nextcloud version, file type, expected behavior, actual behavior and any visible scan or browser-console error.

## Approved 0.5.0 screenshots

These English-language captures use six original sample EPUBs on a disposable Nextcloud 34.0.4 instance. The installed signed archive was `library-0.5.0-rc.5.tar.gz` (SHA-256 `7592205f8cbf1c524071f8996829d4414a09c130662e7fc6f1d9a3fe7d19ada7`).

| Screenshot | What it shows |
|---|---|
| [Catalogue](images/store-0.5.0/catalogue.png) | Cover gallery, active EPUB filter, search and sorting |
| [Book details](images/store-0.5.0/details.png) | Publication metadata, edit action and reading actions |
| [Authors](images/store-0.5.0/authors.png) | Author directory with linked book previews |
| [Settings](images/store-0.5.0/settings.png) | Configured shelf and scan controls |
| [Mobile filters](images/store-0.5.0/mobile-filters.png) | Expanded filter panel at phone width |

The [README gallery](../README.md#a-look-inside) shows four additional screenshots supplied by the reporter. The reporter approved all five Store images on 13 December 2026 for [issue #44](https://github.com/utrost/Library/issues/44). During final packaging, pin the screenshot URLs in `appinfo/info.xml` to the final tag. The published 0.3.0 listing uses its [historical capture set](images/first-library/README.md).
