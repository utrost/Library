# Reader compatibility

## Built-in EPUB reader preview

Choose **Open** on an EPUB in the catalogue or on its book details page. Use **Contents** to jump to a chapter and the arrows to turn sections. Open **Reading appearance** to adjust text size, choose line spacing, or switch between light, dark and your Nextcloud theme. Your browser remembers these settings. Changing them or rotating your phone keeps the current passage in view. The left and right arrow keys also change sections. **Book details** returns to the publication.

Library saves your place privately after you navigate or pause scrolling. Open the same book using the same Nextcloud account on another device to continue at that passage. A changed file revision starts at the beginning. An older tab warns you if a newer visit has already saved a different place.

The preview supports reflowable EPUB 2 and EPUB 3 on personal shelves, including supported external Files mounts. Chapters retain headings, lists, emphasis, internal links and local JPEG, PNG, GIF or WebP illustrations. Library supplies the typography. Embedded scripts, remote media, DRM, fixed-layout reproduction and publisher styles fall outside the preview.

A request opens one authorized book and reads the package and requested chapter or illustration. Local files can use the open file descriptor directly. Other storage can require a temporary copy per request. The archive limit is 256 MiB and 10,000 entries. The reader limits chapter markup to 2 MiB and individual illustrations to 10 MiB. Browsing the catalogue queues no reader work. The reader stores positions in private account records. Older preview positions remain available. [Personal reading positions](reading-state.md)

## Nextcloud Files handoff

For other formats, incoming shares and **Open in Files**, Library uses Nextcloud's stable file route, `/f/{fileId}`. Nextcloud Files then selects an installed viewer.

The reader-relevant apps in a typical setup are `files`, `viewer`, `files_pdfviewer` and, for EPUB or CBZ, an optional reader such as `epubviewer`. The default provider is `DefaultNextcloudFileProvider`. This reader-provider boundary keeps handoff behavior in one place.

The generic handoff is:

```text
/f/{fileId} -> /apps/files/files/{fileId}?dir={encodedDirectory}&openfile=true
```

Direct reader routes may need a user-relative path and full MIME type. They should be used only if the normal Files handoff cannot serve a format. This document contains no instance-specific file IDs or paths.

If a direct reader route is required, use a user-relative path, not WebDAV URL.

## Planned 0.5 integrations (not current capabilities)

The [0.5 tracking epic](https://github.com/utrost/Library/issues/235) and [roadmap](post-v0.1-roadmap.md#05--read-and-remember) define authenticated OPDS, an EPUB Viewer bridge, KOReader synchronization and bounded Moon+ Reader/NeoReader investigations. The existing handoff above remains the fallback.

Compatibility will be recorded per tested reader version for catalogue access, download, progress import, exact resume and annotations. A reader's own cloud/WebDAV synchronization does not establish cross-reader compatibility. Exact positions remain reader/file/revision-specific until a mapping is verified; the built-in reader's saved place is specific to Library.
