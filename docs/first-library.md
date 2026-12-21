# Your first library

Turn a folder of English Project Gutenberg books into a catalogue you can search, browse and open. The shelf and scan screenshots show **0.3.0-alpha.35** on Nextcloud **34.0.4**, with 40 EPUB files. The reading and file-sync instructions below are for **0.5.0-rc.3**. Store-stable 0.3.0 uses the installed Nextcloud viewer. You can follow the steps with just a few books.

## Before you start

You need a Nextcloud account with the **Library** app enabled. Your administrator must also have Nextcloud background jobs running so queued scans can finish.

On HTTPS installations, supported EPUB, PDF and comic book details also offer **Open in RustReader**. Install a RustReader version that handles Nextcloud file links, connect it to your personal WebDAV folder and confirm the file link. RustReader resolves the file ID using your account, including after a rename. On 0.5, **Open** starts Library’s reader for a supported edition. Choose **Open in Files** for a configured Files viewer or **Download** for a local copy.

Choose a few EPUB downloads from the [Gutenberg example books](gutenberg-example-books.md). The screenshots use all 40 books in that list. Downloading books from Gutenberg and uploading them to Nextcloud are separate steps; Library scans files already stored in Nextcloud.

## Put your books in Nextcloud Files

1. Open **Files** in Nextcloud.
2. Create a folder called **Books**, then a folder inside it called **Gutenberg English**.
3. Upload your EPUB files there and wait for the uploads to finish.

Your folder path is now `/Books/Gutenberg English`. Keep the original filenames, such as `pg30645.epub`: Library can read titles and authors from the metadata inside an EPUB. You do not need to rename the files first.

## Add the folder to Library

1. Open **Library**, then **Settings** at the bottom of its left menu.
2. Under **Shelves and sharing**, find **Add a shelf**.
3. Use **Choose folder**, or enter `/Books/Gutenberg English` in **Folder path**.
4. Enter **Gutenberg English** in **Label**, then click **Save shelf**.

A *root* is a folder Library scans, including its subfolders. Its label is the shelf name you see when browsing. Choose the folder as it appears in your Nextcloud Files, rather than a server filesystem path.

![Add a shelf with the folder path and Gutenberg English label filled in](images/first-library/01-add-folder.png)

The saved folder should appear with an **enabled** badge and a **Scan this shelf** button. Saving the folder and scanning its books are separate actions.

![The saved Gutenberg English folder and its scan button](images/first-library/02-saved-folder.png)

## Scan your first books

1. Click **Scan this shelf** beside **Gutenberg English**.
2. Follow the scan progress on the settings page. It may be queued briefly before a background worker picks it up. You can leave the page and return later.
3. Wait for **completed**, then check the totals. With the full sample, you should find 40 publications.

Scanning reads your files, extracts metadata and builds Library's catalogue. It leaves the original EPUBs in their folder.

![Completed scan of the Gutenberg example library](images/first-library/03-scan-complete.png)

If the scan stays **queued**, ask your administrator to check Nextcloud's background jobs. If some files have metadata errors, use **Review** to investigate them; you do not need to fix every record before browsing.

If you also organise books on disk or edit them in Calibre, Library offers an optional policy for each shelf. Start with **Import changes from files** on a small shelf and check **Needs attention** after the first pass. [Set up a managed shelf](managed-shelves.md)

## Browse and open a book

1. Return to **Library** and choose **All publications**.
2. Browse the covers, or search for a title such as **A Rent In A Cloud**. If you downloaded different books, search for one of their titles instead.
3. Try **Covers** and **List** to choose your preferred view. Use **Shelves** to browse a particular folder when you have more than one.
4. Click a cover or title to open **Book details**. Use **Quick view** on the card for the detail sidebar shown below.

![The catalogue populated with 40 English Gutenberg books](images/first-library/04-browse.png)

The sidebar lets you inspect **Overview**, **Metadata** and **Activity**; author chips open the author's profile. On 0.5, use **Open** to read an owned book or **Read in Library** for a supported shared book. Store-stable 0.3.0 opens the Nextcloud viewer in a new tab. Use **Download** to read with another app.

![A Gutenberg book open in the Library detail sidebar](images/first-library/05-book-details.png)

Some books have a placeholder instead of an illustrated cover. That alone does not mean scanning failed. Clear any active search or filters if you cannot find a book you expected.

## Try the candidate on your first shelf

| Files on your shelf | What to expect in Library 0.5 |
| --- | --- |
| Reflowable EPUB 2 or 3 | Read and resume on local or read-only shelves. Verified local files can be up to 2 GiB. Storage requiring a temporary copy has a 256 MiB limit. For fixed-layout or protected books, use a compatible reader. |
| PDF | Read pages and select text. Above 8 MiB the native reader needs efficient seeking on an authorized local file. If your remote PDF cannot open, choose Download. |
| CBZ, CBR or CB7 | Read local comics up to 2 GiB, or up to 256 MiB where a temporary copy is needed. RAR and 7z require the server archive helpers. |
| Editing a file | **Save book details** saves the catalogue. **Save and queue file sync** also requests a write to an eligible writable local EPUB/PDF and uniquely paired OPF. On remote, encrypted or read-only storage, keep the catalogue correction. |

**Resume and keep a quotation.** Open a reflowable EPUB, scroll to a recognizable paragraph and let the reader save the position. Reopen it in a second browser signed in to the same account. Select text, open **Reading tools → Bookmarks and notes**, and save a highlight with a note. **Quotations and export** lets you preview the quotation with attribution before copying or appending it to a linked note.

**Review a magazine run.** Put a few disposable issues such as `Journal 11-2006.pdf` and `Journal 12-2006.pdf` on the shelf. Filter the catalogue to their folder and choose **Suggest naming rules**. Compare the month/year and printed-issue interpretations against a cover, preview the rule and approve the matching records. Reopen the run under **Previous naming rules** to inspect exceptions or undo the group. To change original files, open **Sync metadata to files**, review each destination and check only the replacements you approve. A file-sync run has its own restore action.

The following RC3 screens use a synthetic EPUB on a disposable Nextcloud 34.0.4 installation. On a phone, **Open** stays beside the book actions and **View file sync** opens its pending comparison.

![Phone Book details with native Open and a file write needing review](images/rc3/book-details-phone.png)

In the desktop comparison, **Catalogue**, **In file** and **Proposed** show what will change. The checkbox approves this destination.

![One selected EPUB with existing and proposed titles visible before approval](images/rc3/file-sync-review.png)

For missing PDF covers, an administrator can test a book in the thumbnail settings. For RAR, 7z or selected-page OCR, check that the web and cron runtimes have the required helpers. [PDF covers](on-demand-covers.md) · [Reader formats](reader-compatibility.md) · [OCR setup](pdf-ocr-workflow.md)

## Keep the catalogue up to date

The personal schedule starts **Off**. For daily scans, open **Personal settings → Library → Scans and jobs → Automatic scans**, choose **Every day** and select **Save schedule**. The first scan is due after one day. Choose **Scan this shelf** or **Scan enabled shelves** to request a scan now.

In **0.6.4-rc.9**, each shelf starts at **Use personal schedule**. To scan Intake hourly while leaving other shelves on the daily schedule, open Intake’s **Shelf settings**, choose **Every hour**, and select **Save shelf schedule**.

![Automatic scans configured to run every day](images/first-library/06-automatic-scans.png)

New or updated books are picked up by later scans. Missing files are marked as missing, and your manual Library metadata corrections are preserved. Reliable automatic scanning needs Nextcloud **Cron**, configured by your administrator.

You now have a working library. Add more folders when you are comfortable with the first one.

## Optional next steps

- [Create reading lists and add notes](v0.2-personal-lists.md).
- [Extract missing metadata from filenames and folders](extracting-metadata.md).
- [Review possible duplicates](duplicate-review.md).
- [Learn how automatic scans work](automatic-scans.md).
- [Troubleshoot missing books, queued scans or sparse metadata](faq.md).
