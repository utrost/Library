# Reader compatibility

See [offline reading, passage exchange and research tools](rustreader-parity.md) for trusted-device retention, privacy and resource limits.

## Built-in EPUB reader preview

Choose **Open** on an EPUB in the catalogue or on its book details page. Use **Contents** to jump to a chapter and the arrows to turn sections. Open **Reading appearance** to adjust text size, choose line spacing, or switch between light, dark and your Nextcloud theme. Your browser remembers these settings. Changing them or rotating your phone keeps the current passage in view. The left and right arrow keys also change sections. In **Reading appearance**, enter the name of a font installed on this device or choose **Two-column pages**. Narrow windows use single-column screen turns. When the publisher supplies a page list, use **Print pages** to jump to a print-edition label. **Back to results** restores the catalogue filters, page and focused book. **Book details** returns to the publication.

Library saves your place privately after you navigate or pause scrolling. Open the same book using the same Nextcloud account on another device to continue at that passage. A changed file revision starts at the beginning. An older tab warns you if a newer visit has already saved a different place.

The preview supports reflowable EPUB 2 and EPUB 3 on personal shelves, including read-only Local external Files mounts. Recipients can use **Read in Library** on a shared book. A selected-book grant gives access to just the selected files. An existing Files share also allows **Open in Files**. Each chapter, image and position request checks access again. Chapters retain headings, lists, emphasis, internal links and local JPEG, PNG, GIF or WebP illustrations. An opening page may consist entirely of an illustration. For SVG-wrapped raster art, the reader preserves the author’s SVG title or explicit accessible name for screen readers. Library supplies the typography. Embedded scripts, remote media, DRM and publisher styles fall outside the preview.

Each request verifies access to the selected book. The native reader can open a supported EPUB up to **2 GiB** when Nextcloud supplies an authorized, unencrypted local file with a matching open file descriptor. This includes supported read-only Local mounts on Linux. For books above 256 MiB it checks the actual file size and bounds the ZIP directory to 8 MiB before opening it. Sources that require a temporary copy have a **256 MiB** limit. Library removes the copy at the end of the request. The reader accepts up to 10,000 entries, 2 MiB of chapter markup and 10 MiB per illustration. Archive copying, decompression and document traversal check a ten-second processing budget between steps. [Large-document measurements](large-document-reading.md)

A cache miss reads the package and requested chapter or illustration. Warm resources reuse a bounded private cache. Browsing the catalogue queues no reader work. The reader saves positions in private account records and carries forward existing preview positions. [Measurements at 200 and 250,000 publications](reader-performance.md) · [Personal reading positions](reading-state.md)

Library displays fixed EPUB sections built from local raster images, simple SVG drawings with text and shapes, or XHTML with individually positioned text and images. XHTML positions must be declared inline in the bounded page viewport. A fixed page uses its bounded viewport or SVG view box to fit a portrait page or an illustrated spread. Use **Page zoom** to enlarge the page and the usual section controls to navigate. Mixed EPUBs can switch between reflowable chapters and fixed pages. Tables retain their caption and header scope. Footnote links retain their text order and destination.

Fixed pages that depend on publisher stylesheets, unsupported SVG features or unsupported viewport declarations show a Files fallback for that section. Adjacent supported sections remain navigable. Encrypted sections show an explanation. The reader offers the original file when access permits, and a failed open leaves the saved position intact. [EPUB 3.3 viewport behavior](https://www.w3.org/TR/epub-rs-33/#fxl-viewport) · [Engine comparison and fixture results](reader-engine-decision.md)

The keyboard, phone and screen-reader checks cover link contrast, focus order, browser zoom and right-to-left passages. [Accessibility checks and screenshots](reader-accessibility.md)

## Fixed pages

Library opens PDF, CBZ, CBR and CB7 with its built-in fixed-page reader. Shared books offer **Read in Library**. [Controls, limits and measurements](fixed-page-reader.md)

On a phone, **More** opens layout, appearance and other secondary controls. PDF and EPUB search remain available from the main toolbar. In a PDF, focus the reading area to turn pages with the arrow keys. Select **Bookmark page** to save the current page or **Bookmarks and notes** to reopen a saved passage. Follow a link inside the PDF and choose **Return to passage** to go back. For a web link, Library shows the destination before you open it in a new tab.

A PDF highlight spanning several visible pages saves the selected text and its position for each page together. **Undo** removes the whole selection. If the selection exceeds the annotation limits, the reader reports the failure and leaves your saved highlights intact.

## Reading tools

On a book you own, use **Copy reading place link** to copy the current EPUB passage or the current physical page of a PDF or comic. The link opens under the same signed-in Nextcloud account and checks the edition. If the browser blocks clipboard access, select and copy the link from the field Library opens.

Open **Reading tools** inside an EPUB, PDF or comic. **Reading workspace** lists up to six books opened in the current tab and up to eight recently read titles from the account. Switching opens one reader at a time. EPUB appearance is remembered for the 24 most recently customized books in this browser. Reading positions sync through the existing private checkpoints.

- In an EPUB, open **Find** or press Ctrl+F. Search the current section or the whole book. Select **Match case** or **Whole words** if needed. Results appear as each chapter arrives. Choose a result to see its passage, or **Return to passage** to go back. A phrase may span adjacent chapters. For PDFs, use **Find** in the PDF toolbar. Image-only comics and scanned pages have no searchable text layer.
- Select a passage and choose **Highlight** to save it privately in one action. **Undo** removes that highlight; **Add note** opens a private note for the selection. Keyboard users can move to the selection actions. **Reading tools → Bookmarks and notes** also offers **Save highlight**. Use **Add bookmark** at your current position or enter a personal note. Each entry can be reopened, edited or removed. An entry marked **Earlier edition** keeps its quotation and note. Its jump is disabled because its location could refer to a different passage. PDF highlights retain page coordinates as the page rotates.
- Under **Reading progress**, choose **Track active reading on this device** to record active time and set a daily goal. The reader pauses tracking after a minute of inactivity or when it loses focus. Time estimates appear after enough progress to calculate them. Each browser stores its own totals and goal.
- Under **Quotations and export**, choose **Preview selection** or **Preview all notes**. Include attribution to add the catalogue title, author when available, and section or page number. Copy the preview or download it as plain text. On an owned book with a linked, writable Markdown or text note, choose the destination and **Preview append**. **Confirm append** adds the reviewed text. A concurrent change requires a fresh preview. Anyone who can read the destination note can read the addition.

For an owned book, open **Reading tools → Import RustReader annotations** and choose its native `mark-*.json` files from RustReader’s per-book `.bookmarks` folder. Choose files for the book currently open in Library. RustReader’s Markdown export leaves out plain bookmarks. The native files include bookmarks, notes, highlights and locations.

Review the new entries before importing. A repeat import of the same files leaves the saved copies in place. If RustReader edits a previously imported file, Library reports a conflict and keeps the existing copy. Missing files leave saved annotations in place. Imported locations remain RustReader citations because these files do not establish an edition hash or a matching Library text position. To add one to a linked note, choose **Preview imported quotation**, review the destination and confirm the append. Curation archives preserve the imported attribution, text and location.

The private annotation collection holds up to 128 entries and 48,000 encoded bytes per book. Use a curation archive to transfer the annotations and their anchors between installations. Clearing reading positions preserves annotations. [Archive matching and retention](reading-state.md#export-restore-and-clear-positions)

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
