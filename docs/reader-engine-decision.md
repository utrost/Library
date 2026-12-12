# EPUB rendering in Library 0.5

Library renders one chapter at a time on the Nextcloud server. PHP opens the authorized Files node and reads the EPUB container, package, navigation and requested document. It rebuilds the chapter using text, structural elements and local illustration links. The browser handles layout and Library saves the passage using a spine resource, text block and character offset. Reading works on a read-only Files mount and through an explicit Library grant.

Library maintainers own the parser, navigation, accessibility and passage recovery. The server runtime supplies libzip and libxml through PHP. The browser supplies text layout and raster image decoding. Updates to the reader run the illustrated EPUB 2 and 3 journeys and the resource-access checks before deployment. An unsupported book offers its original file through the user's current permissions. The Files handoff lets a user choose another viewer.

## Comparison

| Candidate | Results on the same illustrated fixtures | Distribution and maintenance |
| --- | --- | --- |
| Library server renderer | NCX and EPUB 3 contents, relative illustration, internal chapter link and exact passage recovery on a second viewport. The browser receives a chapter and its requested images. The reader JS, return navigation JS and CSS together were 22,046 uncompressed bytes at comparison time. | Part of the existing AGPL Library app. Library maintains this code and its tests. |
| EPUB.js 0.3.93 with JSZip 3.10.1 | Both editions produced two navigation entries, decoded the illustration and opened the second chapter. The tested browser build requested 321,505 bytes of JavaScript, 92,269 bytes gzipped together. | EPUB.js is BSD-2-Clause, JSZip offers MIT or GPL-3.0-or-later. Redistributing the MIT/BSD builds requires retaining their notices. Re-evaluate the EPUB.js and JSZip releases together on upgrades. [EPUB.js](https://github.com/futurepress/epub.js) · [JSZip](https://github.com/Stuk/jszip) |
| foliate-js at 78914ae | Both editions reached the same chapters, navigation and illustration. Eight requested JS modules totalled 173,339 bytes, 49,226 bytes gzipped together. | John Factotum maintains the MIT project. Pin a commit and inspect vendored code on update. Bundling zip.js or fflate brings BSD-3-Clause or MIT notice obligations. PDF.js has separate Apache licensing. [Source and vendor licences](https://github.com/johnfactotum/foliate-js/tree/78914aef4466eb960965702401634c2cb348e9b1) |
| RustReader 0.8.0 at 3349995 | Its native metadata/front-matter command read both packages, including the illustrated opening. This experiment measured native extraction. Browser layout, Wasm size and Nextcloud file access would require a separate implementation. | Sister project under AGPL-3.0-only. A shared component would require coordinated releases, corresponding source and tests on both projects. [RustReader source](https://github.com/utrost/RustReader/tree/33499954341c952d75b2337b933cd98468f970e7) |

The two browser-engine prototypes passed on Chromium 153, Firefox 155 and WebKit 26.6 (Playwright Linux). Each prototype fetched the complete generated EPUB before rendering. These observations apply to those builds and fixtures. Retaining the Library renderer keeps server-side access checks per resource, bounded reads on large books, and one implementation of the private position contract. Publisher CSS, embedded fonts, DRM and fixed-layout reproduction remain outside the built-in renderer's supported subset.

## Reproduce

1. Generate the original books with `python3 tests/gui/fixtures/reader-epubs.py "$lab"` in an empty temporary directory.
2. Place the published `epubjs@0.3.93` and `jszip@3.10.1` distributions under `$lab/epubjs/dist` and `$lab/jszip/dist`. Check out foliate-js at the commit above under `$lab/foliate`.
3. Install the project's Playwright browsers and run `node scripts/performance/compare-epub-engines.cjs "$lab" chromium`. Repeat with `firefox` and `webkit`. The harness serves only on loopback. Byte totals exclude the EPUB and browser cache.
4. For the native comparison run `rustreader --metadata-json --front-matter "$lab/Reader-2.epub" "$lab/Reader-3.epub"`. For the authenticated Nextcloud implementation run `bash scripts/smoke-reader-journey.sh`.

See the [reader roadmap](built-in-reader-roadmap.md) and [supported formats and limits](reader-compatibility.md).
