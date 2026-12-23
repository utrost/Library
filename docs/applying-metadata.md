# Applying metadata changes

For shelves using personal settings, the file-write choice in Book Details, Quick view, Organise books, path extraction and metadata lookup starts with your preference. Change it beside Save or Apply. In 0.6.3, bulk edits can also inherit each book’s shelf policy. Choose **Catalogue only** to keep the selected edits local or **Write eligible files** to request a write. [Managed shelf policies and supported fields](managed-shelves.md#choose-how-a-shelf-handles-edits)

| Starting point | What Apply changes |
| --- | --- |
| Subjects or Edit subjects | Add, remove or replace the chosen recorded label on the checked books or the frozen matching result. A file write preserves unrelated embedded subjects. Aliases and broader topics remain discovery settings. |
| Organise books and the bulk editor | Apply the specified field or relationship. Assigning a known author changes the linked identity. Editing an imported credit changes the source text. Eligible fields can also be written to files. |
| Extract metadata from paths | Apply checked proposals for one row or several. A book changed since the proposal is skipped. |
| Provider lookup | Choose an edition and fields. Google Books and Library of Congress can queue the approved portable patch for the selected source. Bulk Apply queues the selected row versions in one request. The worker continues after you leave, and the receipt retains the edition evidence. |
| Manual EPUB write | Choose the fields to copy from the catalogue. The background worker compares the EPUB and saves the changed fields. |

The file worker retains original bytes within the configured storage budget. A full storage budget can pause the worker. A read-only or changed source can leave a successful catalogue correction with a separate file exception.

For a single book, choose **Save metadata**, then **Refile now** to apply the displayed destination directly from the editor or lookup comparison. For this edit, a managed shelf keeps the saved book at its current path until you choose to refile it. When a save also queues a file write, the move waits for that book's verified file revision. A destination collision leaves the successful metadata write intact.

Reopen organisation jobs or **File write status** to check progress after leaving the page. **Needs attention** filters the file results. Retry a failed row after its cause is resolved. A changed source or an ambiguous choice needs a fresh decision. File restoration and move reversal remain available from their respective histories.

## Read the outcome before Save or Apply in rc.9

In **Book details**, change a field and read **Catalogue changes** beside Save. For a title edit on a writable two-way EPUB shelf, the summary identifies the catalogue change, the publication and any eligible companion OPF to compare, and the expected path if the assigned convention uses the title. Clearing the write checkbox for this save keeps the embedded title. The convention can still refile the book. File comparison or a destination conflict can still require review.

In **Organise books**, leave **File updates** at **Use shelf or personal settings** to see counts by shelf, format and outcome. For example, an EPUB on a writable two-way shelf may be eligible for a write while an EPUB on an import-only shelf stays catalogue-only. Changing the choice updates the summary for this batch. If a reviewed book or its policy changes before application, inspect that row’s result. Other eligible rows can finish. Check **File write status** for file results and **Moves** for filing. [Decision precedence and queue behavior](decisions-and-defaults.md#which-setting-decides-whether-an-edit-reaches-a-file)

## Focused verification

On disposable Nextcloud 34.0.4 with MariaDB, a single recorded-subject replacement updated 800 catalogue records. The worker wrote 788 EPUBs, preserved an unrelated embedded subject in every writable file, and left the 12 read-only originals byte-identical. The persistent result listed those 12 exceptions. The queue acknowledged the request in 0.105 seconds. Draining both workers took 239 seconds including acknowledgement. These measurements exclude fixture creation and the final byte-by-byte inspection. Production completion time also depends on cron scheduling, file sizes and storage speed.

Across five smaller Chromium interactions, the interval from clicking Apply to the updating status appearing in the DOM was 0.8–2.7 milliseconds. This measures the browser status update separately from database acceptance and file completion.

The installed filing test also introduced a destination collision and an external file change after successful writes. In both cases the write remained successful and the move appeared under **Needs attention**. Provider tests used deterministic Google Books and Library of Congress responses, exercised a storage-budget pause and resume, and checked that a queued approval applied after the requesting client stopped, without a second provider call.
