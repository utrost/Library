# Reading PDFs and comics

Use **Open** on a PDF, CBZ, CBR or CB7, or **Read in Library** on a book shared with you. The reader opens at the saved page. Choose a page number, use the arrows, swipe horizontally, or use Page Up and Page Down. In a magnified view, the wheel scrolls the current page before turning it at the edge. Choose **Continuous scroll** for vertical reading or **Facing pages** for spreads with a standalone cover. Right-to-left direction reverses the spreads and horizontal navigation. Layout, zoom, rotation and the reading position are private to the account and book edition.

**Contents** shows the PDF outline and up to three nearby thumbnails. **Find** searches selectable text, including phrases that cross a page boundary. Press Enter or F3 for the next match and Shift+Enter or Shift+F3 for the previous one. Closing Find stops the search. It reads pages as needed and keeps up to 1,000 matches. A scanned page can be read visually. Searching its image requires OCR.

Select PDF text and choose **Highlight** or **Add note**. A selection across two visible pages saves both parts together, and **Undo** removes both. Use **Bookmark page** to save your current page. Open **Bookmarks and notes** to jump to a saved entry. Internal PDF links support **Return to passage**. For a web link, review the destination and select it to open it in a new tab. The reader stores the text and rectangles in PDF page coordinates and redraws them at the current zoom and rotation. Annotations belong to the signed-in reader and source revision. Shared readers have their own annotations. Passwords are used only for the open PDF. Downloading the source returns the original publication.

## Transfer and storage

- PDF.js requests explicit ranges. Each HTTP response contains at most 512 KiB. Large files require efficient seeking on an authorized local descriptor. Other storage supports PDFs up to 8 MiB. A failed open leaves the previous position available. **Download source** is also available on the reader page.
- PDF.js parses the page tree and cross-reference data before it can draw a page. A flat tree can require many small requests. A whole-document search can read many pages. PDF.js reserves address space for the document even with range transport. For a browser allocation error, try Firefox or download the original.
- The comic reader identifies ZIP, RAR4, RAR5 and 7z by content, including a comic with an exchanged suffix. Use a comic extension for an image archive. Generic archives keep their existing catalogue policy. Nested page paths sort naturally by directory and name, so page 2 precedes page 10. Supported images are JPEG, PNG and WebP. Ambiguous duplicate names, links and non-image entries are excluded.
- Verified local comics can be up to 2 GiB. Storage that requires a temporary copy has a 256 MiB ceiling. Per archive the reader allows 10,000 entries, 2 MiB of index data, and up to 4 GiB declared expansion at a maximum of 200 times source size. A page may contain up to 10 MiB of image data, 40 million pixels and 10,000 pixels per dimension. For a solid 7z block or a solid RAR, the reader skips pages requiring more than 32 MiB of solid decompression. Readers can continue past a damaged or oversized page.
- Single-page mode requests one page. Continuous mode keeps the current page and at most one neighbor on each side mounted. Each comic request checks current access before consulting a private cache of eight indexes and sixteen page images. A scan, catalogue-wide index or background job is unnecessary for reading. RAR and 7z use the runtime described in the [user guide](user-guide.md).

## Disposable measurements

These are individual measurements on a read-only Local mount with Nextcloud 34.0.6. Timings include opening the reader from an authenticated Library Open URL. Byte counts cover document or page responses and exclude the application shell.

| Fixture and browser | First readable page | Distant page | Data for open and jump |
| --- | ---: | ---: | --- |
| 270.6 MiB CBZ, 502 page entries, Chromium | 0.61 s | 0.20 s to page 501 | Two 1,138-byte images plus a 46-byte index response |
| 200 MiB illustrated text PDF, Chromium | 12.48 s | 0.04 s to page 231 | 257 ranges, 16.06 MiB |
| 2 GiB illustrated text PDF, Firefox | 4.52 s | 0.06 s to page 231 | 257 ranges, 16.06 MiB |
| Same 2 GiB PDF, Chromium | Browser allocation failed | Unavailable | Failure before first page |

The PDF fixture has 256 children in a flat page tree. PDF.js validates its last page during opening. These timings depend on the document structure and network latency. For the large ZIP, tracing the archive helper on a cold index counted 32,227 source bytes read and 14,244 KiB peak RSS. Extracting page 501 counted 36,323 source bytes and 13,928 KiB peak RSS. Those are helper measurements, excluding PHP, browser decoding and the separate ZIP-directory preflight.

The browser journey covers single and facing pages, RTL keys, continuous scrolling, phone-width resize, reopening, an outline, thumbnails, cross-page Find, selection, annotation save and removal, a scanned page, and incorrect and correct PDF passwords. After zoom and a 90° rotation the synthetic highlight differed from its selected text by 0.52 CSS pixels. A revoked selected-book share returned HTTP 404 for previously accessible ranges, annotations, comic pages and the comic index.

Run `bash scripts/performance/fixed-reader-browser.sh` with `LIBRARY_LISTS_IMAGE` pointing to a Nextcloud 34.0.6 build of `docker/comic-archives`. The script provisions a disposable instance on loopback, generates original fixtures, opens the normal Library routes in Playwright and checks the source hashes. Install the project’s Node dependencies and Playwright Chromium first. The large-PDF probe also accepts the text fixtures from `scripts/performance/large-reader-fixtures.py` and an optional `LIBRARY_BENCH_BROWSER=firefox`.

## PDF engine provenance

The reader ships the display module, worker and local font, CMap, color profile and decoder assets from Mozilla’s PDF.js 6.5.438 distribution. The upstream archive SHA-256 is `fcbe9ba21d9911843e3502adc178a7f549a524a4055f887bedc942e5490c6ba1`. Library builds the two modules with the project’s pinned esbuild to remove unused display, scripting and print helpers. Identifiers remain readable. Library also applies one downstream change to the worker. Its FileSpec display-name parser normalizes an escaped separator in one pass. Preserve that change, or verify its upstream replacement, during an update. The catalogue loads none of these assets. On a version update, verify the upstream release digest, update the pin and run `node scripts/update-pdfjs.mjs <distribution.zip>` to regenerate the modules and copy the resources with their licenses, update the release SBOM version, then rerun the range, password, annotation and large-document browser tests. [Upstream release](https://github.com/mozilla/pdf.js/releases/tag/v6.5.438)
