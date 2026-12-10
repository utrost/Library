# Reader compatibility

## Built-in EPUB reader preview

Choose **Open** on an EPUB in the catalogue or on its book details page. Use **Contents** to jump to a chapter and the arrows to turn sections. Open **Reading appearance** to adjust text size, choose line spacing, or switch between light, dark and your Nextcloud theme. Your browser remembers these settings. Changing them or rotating your phone keeps the current passage in view. The left and right arrow keys also change sections. **Back to results** restores the catalogue filters, page and focused book. **Book details** returns to the publication.

Library saves your place privately after you navigate or pause scrolling. Open the same book using the same Nextcloud account on another device to continue at that passage. A changed file revision starts at the beginning. An older tab warns you if a newer visit has already saved a different place.

The preview supports reflowable EPUB 2 and EPUB 3 on personal shelves, including read-only Local external Files mounts. Recipients can use **Read in Library** on a shared book. A selected-book grant gives access to just the selected files. An existing Files share also allows **Open in Files**. Each chapter, image and position request checks access again. Chapters retain headings, lists, emphasis, internal links and local JPEG, PNG, GIF or WebP illustrations. An opening page may consist entirely of an illustration. For SVG-wrapped raster art, the reader preserves the author’s SVG title or explicit accessible name for screen readers. Library supplies the typography. Embedded scripts, remote media, DRM, fixed-layout reproduction and publisher styles fall outside the preview.

Each request verifies access to the selected book. The native reader can open a reflowable EPUB up to **2 GiB** when Nextcloud supplies an authorized, unencrypted local file with a matching open file descriptor. This includes supported read-only Local mounts on Linux. For books above 256 MiB it checks the actual file size and bounds the ZIP directory to 8 MiB before opening it. Sources that require a temporary copy have a **256 MiB** limit. Library removes the copy at the end of the request. The reader accepts up to 10,000 entries, 2 MiB of chapter markup and 10 MiB per illustration. Archive copying, decompression and document traversal check a ten-second processing budget between steps. [Large-document measurements](large-document-reading.md)

A cache miss reads the package and requested chapter or illustration. Warm resources reuse a bounded private cache. Browsing the catalogue queues no reader work. The reader saves positions in private account records and carries forward existing preview positions. [Measurements at 200 and 250,000 publications](reader-performance.md) · [Personal reading positions](reading-state.md)

Fixed-layout publications and encrypted sections show a reason and a link to the original when permitted. A failed open leaves the saved position intact. [Engine comparison and fixture results](reader-engine-decision.md)

The keyboard, phone and screen-reader checks cover link contrast, focus order, browser zoom and right-to-left passages. [Accessibility checks and screenshots](reader-accessibility.md)

## Fixed pages

Library opens PDF, CBZ, CBR and CB7 with its built-in fixed-page reader. Shared books offer **Read in Library**. [Controls, limits and measurements](fixed-page-reader.md)

## Nextcloud Files handoff

For other formats and **Open in Files**, Library uses Nextcloud's stable file route, `/f/{fileId}`. Nextcloud Files then selects an installed viewer.

The reader-relevant apps in a typical setup are `files`, `viewer`, `files_pdfviewer` and, for EPUB or CBZ, an optional reader such as `epubviewer`. The default provider is `DefaultNextcloudFileProvider`. This reader-provider boundary keeps handoff behavior in one place.

The generic handoff is:

```text
/f/{fileId} -> /apps/files/files/{fileId}?dir={encodedDirectory}&openfile=true
```

Direct reader routes may need a user-relative path and full MIME type. They should be used only if the normal Files handoff cannot serve a format. This document contains no instance-specific file IDs or paths.

If a direct reader route is required, use a user-relative path, not WebDAV URL.

## External reading apps

Connect an OPDS reader to browse and download books with a dedicated Nextcloud app password. [Reading apps setup and tested clients](reading-apps.md)

Library saves exact places in its built-in EPUB reader and between paired KOReader devices. See the [device compatibility matrix](reader-device-compatibility.md) for tested versions, setup, and the Moon+ and BOOX investigations.
