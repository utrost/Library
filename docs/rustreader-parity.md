# Reading with Library and RustReader

## Send a quotation to a linked note

Attach a Markdown or text document to an owned Library book, and pair the same edition in RustReader. In **Personal settings → Reading apps**, register the device’s Nextcloud app password for **RustReader linked notes**. This permission is independent of passage sync. In a compatible RustReader, select EPUB or PDF text, choose **Send to Library note**, pick the linked document and review the excerpt, source and return link. **Append** writes to the selected document. A reader of the note can see the addition. Opening the link requires access to the matching Library book and edition.

## Continue on another device

In an owned book, open **Reading tools → Exchange reading place → Save reading place**. Library verifies this edition on request. The first verification reads the original once. The server may reuse the digest for that account and revision for 24 hours. Normal opening, page turns and catalogue searches do not request a digest.

Open the same book in RustReader and import the small JSON file from **More → Library reading place** on desktop or **More → Import Library reading place** on Android. To return, export a place from RustReader, select it in Library, review the page or excerpt and choose **Go to imported place**. You can move backward. Keep both files when two offline devices have reached different places. The exchange is explicit and leaves the other reader's display settings local.

With the handoff-enabled RustReader desktop or Android client and a paired owned EPUB or PDF, choose **Continue in RustReader** in the Library reader. After publishing from RustReader, **Resume from RustReader** in book details shows the incoming page or quotation. If both places moved, choose which to keep. A changed edition or ambiguous passage requires review. **Import new RustReader annotations** in book details opens the existing private import and conflict review.

For direct sync, register the device’s Nextcloud app password in **Personal settings → Reading apps → Device access → RustReader passage exchange**. In the Library reader choose **Check synced places**, then **Publish current place**. In RustReader import one reading-place file to pair the exact local book, connect the same Nextcloud account using **Open from Nextcloud**, and choose **Pull synced place** or **Publish current place**. RustReader requires a trusted HTTPS Nextcloud address for network connections. At an HTTP-only address, use the JSON file exchange. Revoking the device in Reading apps or revoking its app password stops subsequent sync requests.

Each publication is private to the account. Library keeps the latest six published places. It checks the current file and edition on every read and compares the generation on every write. After a conflict, review the saved places before publishing again. Opening the reader does not contact the exchange endpoint.

Version 1 uses the protocol name `library-passage`. The edition includes the Nextcloud file ID, revision, an opaque account and installation binding, size and SHA-256. A changed file or different account binding requires another pairing. PDF and comic locations use a one-based physical page. A reflowable EPUB uses a zero-based spine section, a hash of the archive path and a short unique excerpt. Renderers resolve whitespace and Unicode offsets locally. If text is missing or ambiguous, the reader reports the problem and keeps the current place. The file may contain a short quotation. Transfer it through a private Files folder or another destination you choose.

## Save a book for a trusted device

Use **Reading tools → Offline reading**, select your trusted device, and choose a range. Preparation checks the original Files download endpoint, reads only the selected sections or pages, and shows progress. It checks the edition again before saving. One copy per publication is stored under the signed-in account on this browser. You can replace or remove it individually. Library does not queue a catalogue scan or a download of other books.

Choose **Download offline reader** and open the resulting HTML file from the device's Downloads folder. This step makes it possible to open the book with networking disabled, including when the server uses HTTP. EPUB text and embedded raster illustrations travel with the file. PDFs and comics use page images. A single export supports up to 512 sections or pages and 128 MiB of packaged content, subject to browser quota. Select a smaller range for larger books. The offline reader remembers its place when the browser permits storage for local files and can export a reading place for the online reader.

Signing out keeps the downloaded HTML file on your trusted device. Nextcloud clears site storage on logout in supported browsers, including the copy staged in Library for download. Download it before signing out. Other signed-in Library accounts have separate browser keys. Anyone who can access a downloaded HTML file through the operating system can read it. Revoking server access prevents a fresh download. **Remove saved copy** deletes the browser copy. Delete downloaded files in the device's file manager.

## Search, speech and research

- **Search or extract a range** searches the selected pages or sections, stores up to 16 named-by-query searches per account on the device, or previews up to 1 MiB of text with page or section citations. Pattern search uses browser regular expressions in a terminable worker, with a 1.5-second limit per section. Results stop at 100. Lookaround and backreferences are unsupported.
- **Reading appearance** adds serif, sans serif and monospace fonts, three text widths, sepia and high contrast. Select **Screen by screen** to use screen-turn buttons, Page Up, Page Down, Space or a horizontal swipe. The previous screen at a chapter boundary returns to the end of the preceding chapter.
- **Offline dictionary** accepts a local UTF-8 tab-separated or StarDict ZIP dictionary up to 64 MiB. Choose English or German to install, look up a selection or word, or remove that dictionary. Text and dictionary data stay in the browser.
- **Read aloud** uses installed browser voices, offers rate, pause and resume, and follows the spoken sentence. Alt+Shift+R starts or pauses playback. A browser without an offline voice reports that state.
- For an owned PDF, **Page research** recognizes up to 16 selected pages in English, German or both. The server receives a bounded raster for each requested page. It returns selectable text, elapsed time and peak OCR memory. Find can reuse up to 32 recognized pages while the reader stays open. Cancel stops further pages. A running server process has an eight-second wall limit.
- **Capture a figure** previews a keyboard-adjustable crop with a caption and page citation. Save the PNG or use image copy where the browser supports it.
- **Save annotated PDF copy** writes personal notes and highlights into a separate PDF. The source limit is 64 MiB. The writer uses a private temporary copy and checks that the output reopens. The original book stays in Files.
- The optional OCR runtime needs Tesseract and its English and German data. The supplied comic archive Dockerfile installs them in the image used by the app and cron. OCR is requested one page at a time.

Native release packaging, device-specific WebDAV setup and Android system speech settings are described in [RustReader](https://github.com/utrost/RustReader).
