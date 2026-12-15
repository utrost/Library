# Review PDFs with FineReader for Mac

## Find books that need OCR

1. In **All publications**, open **PDF OCR**. Choose selected books or all matching PDFs, then **Review selection**. For a large collection, narrow by shelf, language or author. Each operation accepts up to 2,000 books.
2. Choose **Check PDF text quality**. Nextcloud background jobs examine up to nine evenly spaced pages per PDF. You can leave the page, reopen a batch, or cancel its pending books. The catalogue reads the saved assessment.
3. Filter by **OCR status** and **FineReader batch**. For a first batch, choose **Needs OCR** and **Not awaiting review**. In Book Details, expand **PDF OCR** to see page numbers, explanations and text samples. Use the manual decision if you see text that is selectable but wrong.

| OCR status | What it tells you |
| --- | --- |
| Unchecked | This revision has no completed assessment. A failed operation has a reason in batch history. |
| Needs OCR | Sampled pages show damaged extraction or images with lines resembling printed text. |
| Needs review | Evidence is mixed or inconclusive. Photograph albums and sparse dividers often belong here. |
| Looks usable | The sampled text appears readable. Check a representative passage for spelling, accents and reading order. |

A dispatch changes the batch status independently of text quality. Manual decisions survive rechecking the same file revision. A changed source needs a new assessment. The reader processes files up to 256 MiB and reports failures for encrypted, unreadable or over-budget inputs.

## Process a batch on the Mac

1. Create a writable Nextcloud Files folder outside the scanned shelves and sync it to the Mac. In **PDF OCR**, review your selection, enter this working folder and optionally record the recognition languages. Choose **Send copies to FineReader**. Check the batch counts before opening the input folder.
2. Open the batch’s `To process` folder. Choose the PDFs in FineReader and leave the JSON manifests in place. Each PDF has a unique filename. Its matching JSON records the original filename, book ID, source file ID, revision and checksum. This allows identically named books on different shelves to travel together.
3. In **ABBYY FineReader PDF for Mac**, choose the languages actually present. For a damaged existing text layer, explicitly run recognition again and check a body page. Export as **Searchable PDF**, using **Text under the page image** to preserve the appearance of the scan. Select **Create a separate file for each source file**. [ABBYY batch instructions](https://support.abbyy.com/hc/en-us/articles/4412452976403-Batch-processing-in-FineReader-PDF-for-Mac) · [Searchable PDF settings](https://help.abbyy.com/en-us/finereader/15mac/user_guide/advconv_exportset_searchpdf/)
4. Export to the batch’s `Results` folder with the input PDF filenames unchanged. FineReader may create a named folder there. Library also checks one folder level underneath `Results`. Wait for Nextcloud to finish syncing the files. If two files have the same expected name, move the extra one outside `Results` and compare again.

For repeat batches, filter the catalogue to your shelf and choose **Shelf actions → Send shelf PDFs needing OCR**. Review the count and choose **Send N PDFs needing OCR**. This uses the current catalogue filters and excludes pending exports and revisions already sent or kept. Library remembers your last working folder and language note. Select the actual recognition languages in FineReader. **Open To process** and **Open Results** go directly to the batch folders in Files.

## Review and accept

Library checks for returned PDFs in the background, including when you close the page. A missing return is eligible for another check after five minutes. The scheduler determines the actual time. The batch shows how many are waiting for FineReader, ready to keep, or need review. You can finish the available books while the rest are still on the Mac.

Choose **Keep N searchable copies** to queue the ready books shown in the count, across all pages. The worker rechecks the reviewed files before saving each copy under **Accepted**. A changed file goes back to individual review. Original PDFs stay in place. For a spot check or an exception, choose **Compare returned PDF**. Read the original and returned snippets on the same physical pages. Check the page count, changed fields and missing document features. In FineReader or a PDF viewer, also check a paragraph in the middle, any footnotes, accented names and the reading order of columns. A new text layer can improve search while stripping catalogue identifiers or annotations.

- **Keep searchable copy** saves the reviewed bytes in the working batch’s `Accepted` folder and links the copy from batch history in Details. This works with a readable source on a read-only shelf and a separate writable working folder. Keep the accepted file if you want to use that link.
- **Replace original** requires a separate confirmation and an eligible writable local source. Source identity, revision and contents and the reviewed result are checked again. A different page count, signature, form or incomplete comparison blocks replacement. A verified backup supports **Restore** while the replacement still matches. After a later change, inspect the current file before deciding how to recover.
- **Reject** dismisses a return. You can also leave it pending and resume later. Neither action updates the book’s text-quality assessment.

## Check an accepted copy

Choose **Open searchable copy** beside **Open** in the sidebar or full book details. The link appears for a readable accepted copy of the current original revision. The **Copy kept** entry in batch history also links to the accepted file. Search for a phrase from a middle page. When the Mac finishes syncing again, the same PDF should appear under `Accepted`. To verify the transfer byte for byte, compare the SHA-256 of that file with the download from Nextcloud Files.

## Installed sync verification

On 10 December 2026, the signed development build at commit `8a8b3058` was verified on Nextcloud 34.0.3 with MariaDB. Its package version was `0.4.0-rc.2` and its archive SHA-256 was `9619ba2ecbf102addd55f9374f83c9303fcd6ebd6acfcf09bf55500a3bdb9546`. The rehearsal caught an OCR worker lock key longer than Nextcloud’s 64-character database column. After the fix, the populated upgrade from alpha.9 preserved a manually edited book and passed the OCR workflow checks. On deployment, app integrity passed, catalogue and list fingerprints matched their pre-upgrade values, maintenance mode was off and cron was running. [OCR implementation](https://github.com/utrost/Library/pull/376) · [MariaDB lock fix](https://github.com/utrost/Library/pull/377)

The Nextcloud client on macOS downloaded the three inputs. FineReader exported separate searchable PDFs, and the client uploaded all three with their batch filenames intact. The returned files retained all 200 physical pages.

| Pilot input | Comparison in Library | Decision |
| --- | --- | --- |
| Three-page image-only excerpt | **Needs OCR → Looks usable**. A phrase from the middle page was searchable. | Kept the searchable copy. |
| Three-page excerpt with a deliberately damaged text layer | **Needs OCR → Looks usable**. The new layer recovered middle-page prose. | Left pending for review. |
| Unmodified 194-page annotated PDF | **Needs review → Looks usable**. The return lost bookmarks, annotations and the PDF Info title and author. | Left pending for review. |

The accepted copy opened from Book Details. Its authenticated download and the copy synced back to the Mac matched the reviewed bytes, and the source checksum stayed unchanged. **Replace original → Restore** was exercised separately on a disposable duplicate and restored the original bytes.

## Ten-file Mac pilot

Ten synthetic three-page PDFs went through ABBYY FineReader PDF 15.2 on macOS, with English and German recognition and separate searchable outputs. All ten returned with three physical pages. Elapsed time from downloading the batch through receipt of the final result was 4 min 16 s, including transfer and operator interaction.

| Source fixture | Before OCR | After OCR |
| --- | --- | --- |
| English scan, German scan, bilingual scan | Needs OCR (3) | Looks usable (3) |
| Damaged text layer, two-column page with footnote, enriched scan | Needs OCR (3) | Looks usable (3) |
| Digital control | Looks usable | Looks usable |
| Mixed digital and scanned pages | Needs review | Looks usable |
| Illustrations, sparse dividers | Needs review (2) | Needs review (2) |

All six intentionally scan-like or damaged fixtures were flagged, and neither nonprose fixture was automatically flagged. The small synthetic sample gives no accuracy estimate for a personal collection. The returned pages yielded English prose, German umlauts and the two-column footnote. The enriched return lost its bookmark, annotation, ISBN, Dewey value and Library of Congress classification. The review therefore needs both page samples and a document-feature comparison.

Recreate the source fixtures with `/usr/bin/python3 scripts/generate-ocr-pilot.py /tmp/LibraryOCRPilot` (PyCairo, Pillow and DejaVu Sans). The destination must be new. For the installed integration test, run `tests/php/ocr_workflow_integration.php` on a disposable Nextcloud with the input directory and, optionally, the real returned directory. Set `LIBRARY_DISPOSABLE_FIXTURE=1`; set `LIBRARY_OCR_BROWSER_FIXTURE=1` to prepare the dedicated desktop and mobile Playwright journey in `tests/gui/details/ocr-workflow.spec.ts`. Use the OCR fixture account created by that test. Run `tests/ocr_pilot.py` with the same two directories to check classification, extracted passages, reading order, the footnote and encrypted-input handling.

Add `--review-fixtures` to the generator to include synthetic cases for the installed PHP test. These cover a shorter return, independent PDF Info and XMP changes, and unreadable XMP. If extraction is incomplete, Library reports the comparison as incomplete and omits unconfirmed losses from the list of missing fields.
