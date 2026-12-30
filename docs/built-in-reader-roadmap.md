# Built-in Library reader

Library’s first reader milestone is **Read in Library** for reflowable EPUBs. A reader opens a book from the catalogue on desktop, closes it mid-chapter and continues at the same passage on a phone. An existing Library publication and current Nextcloud access are sufficient. This journey must work with all companion reader apps disabled, with zero extra folder configuration and zero catalogue-wide jobs.

The [delivery tracker](https://github.com/utrost/Library/issues/307) owns this roadmap. The EPUB work belongs to the existing 0.5 milestone. The later stages describe the full-featured reader in delivery order; their release numbers depend on the acceptance results.

The development build now serves owned and shared reflowable EPUBs and saves the reader’s private place. An Android browser resumed both EPUB fixtures from desktop. The release evidence includes application versions, scope, source checksums, accessibility and performance on a 250,000-book catalogue. [Integrated reading journey](https://github.com/utrost/Library/blob/aa9e1a1e502290cb869e7f3c81ae850474007f6a/docs/reader-accessibility.md#integrated-reading-journey) · [Performance measurements](https://github.com/utrost/Library/blob/aa9e1a1e502290cb869e7f3c81ae850474007f6a/docs/reader-performance.md)

## Delivery sequence

| Stage | What readers gain | Exit evidence |
| --- | --- | --- |
| 0.5 foundation | Read and Resume from catalogue or details, an understandable error when opening fails, and a return to the same results. [Foundation epic](https://github.com/utrost/Library/issues/308) | The first-party route resolves one authorized file. Revoking access stops subsequent reads. Cold and warm measurements cover both a small and a 250,000-book catalogue. |
| 0.5 EPUB | Reflow, illustrations, internal links, contents, type controls, keyboard and touch navigation, and private cross-device resume. [EPUB epic](https://github.com/utrost/Library/issues/309) | Pass the [end-to-end gate](https://github.com/utrost/Library/issues/332) on desktop and phone with EPUB 2 and EPUB 3 fixtures. Record browser and Nextcloud versions and manual accessibility results. |
| Reading tools | Find in the open book, bookmarks, highlights, notes, quotations with citations, and switching between recent books. [Reading tools epic](https://github.com/utrost/Library/issues/310) | Find and mark a passage, close the book, reopen the annotation and export a reviewed quotation. Verify a changed edition produces a recoverable result. |
| Fixed pages | PDF outlines, zoom and text selection; CBZ, CBR and 7z page reading; single page, facing pages, continuous and right-to-left modes. [Fixed-page epic](https://github.com/utrost/Library/issues/311) | Implemented and exercised in disposable Nextcloud. [PDF and comic browser measurements](fixed-page-reader.md#disposable-measurements) |
| Later extensions | Opt-in offline downloads, RustReader position exchange, OCR and figure capture, read-aloud, dictionary lookup and fixed-layout EPUB. [Extensions epic](https://github.com/utrost/Library/issues/312) | Trusted downloads, paired passage exchange and research tools have disposable browser and native fixture coverage. Desktop and mobile Chromium checks cover single-image fixed EPUB pages and mixed layouts. More complex fixed pages and encrypted content use the Files fallback. [PR #435](https://github.com/utrost/Library/pull/435) · [EPUB compatibility](reader-compatibility.md) · [Behavior and limits](rustreader-parity.md) |

Reading tools and fixed pages can proceed in parallel once their individual dependencies land. Each tracker lists its child issues and their prerequisites.

## Opening a book

The browser loads the reader bundle when someone chooses **Read**. Library resolves the publication to a Nextcloud file, then opens the requested chapter or page. Keep **Open in Files** and **Download source** available according to permissions. The gallery and ordinary catalogue queries should incur no reader parsing, content-stream opens or renderer downloads.

Serve publication resources under the current account and recheck access on content requests, including thumbnails, ranges and cached pages. The [access issue](https://github.com/utrost/Library/issues/314) covers owned files, native Files shares and selected-book Library grants, which have different authorization paths. Isolate publication markup from Library and block embedded scripts and external resource loads by default. Keep originals read-only during reading. Password protection, DRM, corrupt archives and unavailable mounts need distinct, actionable outcomes where detectable.

Measure first readable paint, memory, input bytes, database queries, cache growth and cancellation. Compare identical opens with 200 and at least 250,000 publications; reading cost should follow the requested book and nearby pages. Measure the effect of archive layout and storage seek support separately from catalogue size. Record p50/p95 and outliers on a documented fixture before setting release budgets. [Scale and cache issue](https://github.com/utrost/Library/issues/331)

## Keeping your place

Store the position for the account and file revision. An EPUB position needs a spine resource and a passage anchor that survives reflow. A PDF or comic position needs a page and, where useful, a viewport position. Save device and format information sufficient to interpret the position. Preserve intentional backward reading and handle competing writes from two devices. If a replacement edition cannot be matched confidently, offer a recovery choice. Opening a title alone should never mark it finished. [Personal state #236](https://github.com/utrost/Library/issues/236) · [Built-in resume](https://github.com/utrost/Library/issues/318) · [Continue reading #243](https://github.com/utrost/Library/issues/243)

Bookmarks, notes and progress are personal even when the underlying book is shared. Reuse the existing export, restore and deletion work. Agree the offline revocation policy before caching downloadable books on a device: previously downloaded bytes cannot be recalled remotely. [Activity portability #244](https://github.com/utrost/Library/issues/244) · [Imported annotations #245](https://github.com/utrost/Library/issues/245) · [Offline reading](https://github.com/utrost/Library/issues/327)

## RustReader parity and interoperability

Use RustReader 0.8’s observable behavior as the comparison: return to the same passage after reflow, step through a facing spread, find text across chapters or pages, and revisit a saved quotation. Share redistributable fixtures and expected results where practical. The [renderer decision](https://github.com/utrost/Library/issues/313) compares browser engines and any reusable Rust component against the same examples, including licensing and maintenance. Desktop and Android development builds can exchange versioned reading places with Library. [RustReader reference](https://github.com/utrost/RustReader/tree/9e267343e6c3dcad80f311a46ba676fb637baa0a) · [RustReader exchange issue](https://github.com/utrost/Library/issues/328)

The [external integration tracker #235](https://github.com/utrost/Library/issues/235) continues to own OPDS, device connections, KOReader and other adapters. EPUB Viewer opens files through Nextcloud Files and keeps its cursor separately. For parity reporting, distinguish built-in reading, external file acquisition and verified position exchange per client and format. The [client compatibility matrix](reader-device-compatibility.md) records the verified acquisition and resume paths for each application.

## First release demonstration

1. On a disposable Nextcloud, enable Library alone and index an illustrated EPUB on a read-only mount. Give a second account a separate copy or an explicit grant.
2. Open the book from filtered catalogue results. Verify the illustration, contents and internal navigation. Change the type size, stop mid-passage and close the reader.
3. Sign in as the same person on a phone. Choose **Continue reading** and verify the same passage. Move backwards, reopen on desktop and verify the intentional move was retained.
4. Verify the second account has independent state. Revoke its book access and confirm subsequent protected reads fail.
5. Compare the source checksum, scan-job count and resource measurements before and after the opens. Publish only synthetic fixture evidence.
