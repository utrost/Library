# EPUB reader accessibility checks

The reader uses the Nextcloud foreground colour for underlined links in **Follow Nextcloud**. It sets explicit link colours for its Light and Dark reading themes. The original default-theme link token was intended for text on a coloured button. On a white page it made header, chapter and passage links difficult to see. With the corrected token, the header link on the disposable light Nextcloud theme measured **15.91:1**.

## Keyboard and screen reader

The following pass used Nextcloud 34.0.6, Chromium 141.0.7390.37, Orca 46.1 and AT-SPI 2.52 on Linux. An isolated X11 display received real key events. Orca used Speech Dispatcher and eSpeak NG with a null audio device. The speech decisions and accessible roles were inspected locally. This covers the application and screen-reader software. A listening study and a physical Braille or touch device remain separate checks.

| Action | Observed result |
| --- | --- |
| Focus **Contents**, press Enter and then Tab | The EPUB contents expanded. Focus reached the “Opening” link. Orca's speech output included both labels. |
| Press Escape from the contents | The menu closed and focus returned to **Contents**. |
| Open **Reading appearance** and press Tab | Focus reached **Smaller text**. Both controls had spoken names. Escape returned focus to the appearance toggle. |
| Use browser zoom to reach 200% | With a 1,024 pixel content viewport, the layout changed to 512 CSS pixels at a device-pixel ratio of 2. The document remained 512 CSS pixels wide. |
| Choose “The river” and enter the reading area | AT-SPI exposed **Reading area** as a landmark and “The river” and “Bridge” as headings. Orca's speech decisions included the area and chapter names. |
| On the phone-width touch fixture, tap the inline link, then return using the keyboard | The link opened the target chapter, the Arabic passage retained right-to-left direction, and the previous chapter's illustration remained accessible by its alternative text. |

To repeat, use the generated titles from `tests/gui/fixtures/reader-epubs.py`. Start Orca in an isolated desktop session, open the EPUB in a signed-in test browser, and perform the actions above. Follow **Reading appearance → Theme** through each option and check the header, inline and bottom navigation links. The browser test measures their contrast against the reading background, checks visible keyboard focus and verifies the 320-pixel layout. The reflow test follows a specific character through text resizing, spacing and rotation. [Browser test](../tests/gui/integrations/reader-appearance.spec.ts)

## Recovering a reading checkpoint with a keyboard

On the disposable desktop, focus the KOReader **Reading history** summary in Book details, press Enter, then retry a failed request and restore an earlier place. The fixture injected one HTTP 503 on the initial history fetch. The second fetch and restore reached the real Nextcloud endpoints. Under Orca 46.1 with Chromium 141, the Speech Dispatcher log included “Reading history could not be loaded”, “Retry”, “Restore this place” and “Place restored. Pull progress in KOReader to use it.” The keyboard could reach Retry, return to the expanded history, and select a checkpoint. A separate 375-pixel-wide device test advanced a second device while the chooser was open and recovered the intended checkpoint. These are instrumented keyboard and screen-reader checks. Physical touch-screen reader testing remains open.

## Integrated reading journey

Run `bash scripts/smoke-reader-journey.sh` with a disposable Nextcloud image and the test browser installed. It indexes synthetic EPUB 2 and EPUB 3 fixtures on a read-only Local mount. It checks catalogue return, desktop-to-phone resume, exact passage recovery, account isolation, two share modes, revoked access, invalid editions, unchanged original files and the scan-job count. The fixture contains an original small river-and-bridge illustration. [First-open measurements](reader-performance.md) · [Supported EPUB features and size limits](reader-compatibility.md)

On Nextcloud 33.0.9, 34.0.6 and 35.0.3 with MariaDB, each installation passed thirteen browsing, reading and appearance checks followed by two revocation checks. The same journey passed on Nextcloud 34.0.6 with PostgreSQL 18.7. On each installation, the maximum displacement during reflow was 0.53125 CSS pixels for each EPUB edition. All five source checksums and the initial scan-job count stayed unchanged. The handoff test waits for the acknowledged mid-passage checkpoint before closing the desktop reader and opening the phone session.

A subsequent run added two image-only opening pages, one plain raster image in EPUB 2 and one SVG-wrapped raster in EPUB 3. On Nextcloud 33.0.9, 34.0.6 and 35.0.3 with MariaDB, all fourteen browser checks and both revocation checks passed. All seven original files retained their checksums. On the preceding build the SVG image decoded but its author-supplied title disappeared from the accessible page. With the correction, AT-SPI exposed **River illustration** as an image on both pages. Pressing **G** to move through graphics in Orca 46.1 produced a speech announcement of that name for each edition. The image-only pages also supported keyboard navigation to the next chapter and back.

An independent handoff used Chrome 134.0.6998.135 on an Android 16 emulator. After a desktop browser saved a passage and closed the book, Android resumed the EPUB 2 fixture within 0.94 CSS pixels and the EPUB 3 fixture within 2.41 CSS pixels of the top of the reading area. Rotating Android from portrait (450 × 699 CSS pixels) to landscape (800 × 349) and back kept the tracked character within 0.10 CSS pixels of its prior position in each book. Each rotation made zero chapter and position requests. A physical phone and Android TalkBack remain separate checks.

![The synthetic EPUB on the read-only shelf, showing its heading, river illustration and chapter links](screenshots/reader/desktop-epub.png)

![A recipient opens the same reading interface at phone width through an existing Files share](screenshots/reader/phone-epub.png)

## Nextcloud Dashboard widget

The Library widget exposes its refresh result as a status message and keeps keyboard focus on Refresh while the request runs. A temporary failure leaves the last successful list visible. A denied request clears it. Missing covers have a decorative placeholder so they do not add a redundant name to the book link.

Installed Chromium, Firefox and mobile Chromium tests exercised refresh, a failed request, account access loss, an empty result and successful recovery. On an isolated X11 display with Firefox 155 and Orca 46.1, the speech log recorded “Refresh push button” and “Could not load books. Use Refresh to try again.” A second keyboard activation recovered the list. The check used Speech Dispatcher and eSpeak NG with null audio output.
