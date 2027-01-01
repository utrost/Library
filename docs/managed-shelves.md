# Sync a shelf with Nextcloud Files

Shelf sync is available in [Library 0.6.3](https://github.com/utrost/Library/releases/tag/v0.6.3). Existing shelves keep their settings until you choose a policy.

## Choose how a shelf handles edits

In **0.6.4-rc.9**, open **Personal settings → Library → Shelves and sharing** and expand the shelf. The row shows the effective scan frequency and which metadata policy applies. With **Use personal settings**, it also shows the current personal file-write preference. Choose **Shelf sync** to change the metadata policy. From the Library shelf browser, **Shelf actions → Shelf settings** opens that same row. In stable 0.6.3, use **Shelf actions → Shelf sync**. Choose the metadata policy and select **Save**.

| What you want | Metadata setting |
|---|---|
| Continue using personal and per-action file-write choices | **Use personal settings** (default) |
| Keep edits in Library and inspect differences from the book | **Catalogue only** |
| Write future catalogue edits to embedded publication metadata | **Write catalogue changes to book files** on a writable shelf |
| Use an external editor such as Calibre as the source for changes | **Import changes from files**. This also works for a readable, read-only shelf. |
| Edit eligible books either in Library or in their source files | **Sync supported fields both ways** on a writable shelf |

All four explicit directions read embedded metadata in EPUB, PDF, CBZ and CBR. They ignore external OPFs when indexing, writing and filing. New books start with their embedded values. Selecting the outbound direction leaves historical differences for review. A normal save publishes the fields you change. **Save to catalogue** makes an exception for that save. If another tool edits a field in the book, Library records the difference. A later catalogue edit to that same field uses the shelf’s conflict rule.

Existing inherited shelves keep their current workflow, format and field permissions. Existing import and two-way shelves display **EPUB, PDF, OPF** until migration or an explicit direction change. Migration preserves the old workflows and the EPUB/PDF scope. Selecting the embedded **EPUB, PDF, CBZ, CBR** direction explicitly enables its wider scope. The embedded option compares historical differences before applying them. An explicit import direction keeps ordinary catalogue saves local, including comic edits.

Filing is a separate choice. **Keep my layout** preserves the folder and filename when no administrator convention is assigned. In rc.9, administrators can choose **Filing convention → Assign convention** directly in the shelf row. **Manage shelf conventions** opens the reusable template editor and **Shelf settings** returns to the same shelf. Other owners can see the assigned name. In stable 0.6.3, assignments are under **Administration settings → Library → Manage shelf conventions**. Folder and filename templates can be set independently. Assignment leaves existing books in place. The shelf owner can choose **Apply convention to existing books** for a rollout.

Shelf sync compares ISBNs across hyphenation and URN spelling and compares descriptions by their visible text. Equivalent values preserve the existing formatting on each side. When Library can identify the last edit to a field, that edit wins within the shelf’s sync policy. It observes the source version at catalogue edit time, using the book alone on embedded shelves, and compares field values with the last observation. Different values with unknown edit order still appear for review. A failed file write shows the field, its values and the available alternatives under **Needs attention**.

On first activation, Library records both values. Embedded shelves compare existing values, including blanks. A historical difference without a verified baseline needs a choice. On subsequent scans the field history distinguishes a new edit from an existing difference. Look under **Needs attention** for conflicting values and writes that need intervention. After that, independent edits can converge in the background. For example, change a book’s publisher in Library and its subtitle in Calibre. On a two-way shelf, both changes can be retained. If the same field changes in both places, the shelf’s conflict policy decides whether the owner needs to choose.

### Resolving a field under Needs attention

Suppose a two-way shelf uses **Ask me to choose**. The catalogue publisher is **Nord Verlag** and the book file says **Atlas Verlag**. Each choice applies to the displayed field on that book.

| Choice | Result |
| --- | --- |
| **Use file value** | Import **Atlas Verlag** into the catalogue. An empty file value can clear an optional catalogue field. |
| **Use catalogue value** | Queue **Nord Verlag** for the file. The worker rechecks the revision and verifies the stored value. This choice requires a writable destination and a shelf direction that publishes edits. |
| **Keep both values** | Keep **Nord Verlag** in the catalogue and **Atlas Verlag** in the file. The next unchanged scan preserves both. If the file publisher later becomes **West Verlag**, the field returns to review under this conflict policy. |

On a **catalogue → file** shelf, clearing a supported optional field is an edit. For example, clearing the publisher queues a clear in the book when the edit is eligible. A catalogue save confirms the catalogue change immediately. The file result becomes verified after the worker checks the stored destination.

On a writable two-way shelf, **Catalogue wins** resolves uncertain field conflicts using the current catalogue value, including an empty value. A later edit to one file field can still update the catalogue. An embedded shelf compares each file independently and uses its verified field history. The default rule is **Ask me to choose**. Changing the rule preserves sync progress.

In **Sync activity**, **Needs a decision** means a field needs a choice, **Waiting to retry** means Library will try again (for example after space becomes available), and **Blocked** means a source or write needs intervention. A conflict rule cannot repair a missing file or make protected metadata writable.

**Queued or syncing** counts books waiting for a check or being processed. **In sync** means the check is complete under the shelf’s settings, including when you chose to keep a difference. **Verified file writes** counts confirmed metadata writes. A matching book can move to **In sync** with zero writes. The filing panel shows outcomes for the current filing batch, while **Moves confirmed by sync** counts acknowledgements during the current sync period.

Open any counter for its explanation. While the page is visible, counters refresh every 30 seconds. You can pause updates and use **Refresh book list** to reload the selected review list.


The legacy import and two-way modes shown on unmigrated shelves cover EPUBs, PDFs and standalone OPFs, plus eligible companion OPFs. The fields are title, subtitle, credited authors, series and part number, genres, publisher, publication date, language, description, subjects, identifiers (ISBN, ISSN, ASIN and GGKEY), and classifications including Dewey and Library of Congress. For example, changing a Calibre series position from 2 to 3 updates Details and can rename a book under a `%series_number%` convention. In legacy two-way mode, an exclusive OPF can be updated alongside its book. Shared sidecars, conflicting representations and unsupported writes appear for attention. Lists, favourites and reading positions stay in Library.

### Catch up earlier catalogue edits

Use this workflow for edits saved before enabling catalogue-to-file sync. A recorded clear can remove a value from the book, so review the affected fields before approving the write.

1. In the catalogue, select the books and open **Selection actions**. To compare all books matching the **Manually edited** filter, apply that filter, clear any selection and open **Result actions**.
2. Under **Files**, choose **Compare edited metadata with book files…**, then **Preview catalogue replacements and clears**.
3. Review the proposed changes and the ready-book count. Choose **Approve writing original files** to queue the reviewed writes.
4. Check the result for each book. **Already in sync** means the file already held the requested values. If a file is marked **Changed since preview**, compare it again. A successful write means the worker verified the approved fields in the destination.

An explicit embedded shelf writes the book itself. On an unmigrated legacy two-way shelf, a write can also include an eligible companion OPF. A receipt from before migration still identifies the destinations approved at the time.

## Read the rules shown on a shelf

The shelf row shows an example destination for its assigned convention. When a book’s metadata changes, any field used in the convention can affect its folder or filename.

A **Magazine naming rule** link opens the original rule and its search. An enabled rule can apply catalogue changes to future matching imports across its saved scope. A remembered genre destination comes from **Incoming books** and prefills a later move preview. Each move still needs confirmation. [Decisions, approvals and defaults](decisions-and-defaults.md)

## Start with a filing convention

In rc.9, the **Filing convention** selector includes three ready-to-assign samples. Paths start inside the destination shelf.

| Convention | Example path |
|---|---|
| Author initial - Author and title | `H/Frank Herbert - Dune (1965).epub` |
| Author folders - Series and volume | `Le Guin, Ursula K./Earthsea/01 - A Wizard of Earthsea.epub` |
| Language and Dewey - Title | `en/912/Maps of the World.pdf` |

The first sample’s folder template is `%author_last_initial%` and its filename template is `%author_given_family% - %title%[ (%year%)]`. It uses the first credited author. It takes the initial from the recorded family name, then from an inverted credit or sort name. With an unstructured name such as “Frank Herbert”, it uses the last word. Set the family name on the author profile to file a compound surname accurately. A missing year drops the parentheses. Every sample preserves the source extension, including PDF and EPUB.

To adapt a sample, open it in **Manage shelf conventions**, choose **Use as new convention**, enter a name and save. Assign the copy to the desired shelf. Existing shelves keep their current assignments.

## What happens when a book moves

| Action | What to expect |
|---|---|
| Move selected books or a filtered result in Library | The destination shelf’s assigned rule determines each book’s folder and filename. Books in one batch can end up in different folders. |
| Rename or move a known book within its shelf in Files | When Library recognises the source, it updates the path and respects **Custom location**. Choose **Use shelf layout** to resume automatic filing. A rename alone does not change the embedded title. |
| Move a known book between shelves in Files | When the scan recognises the original file, Library keeps the catalogue entry and applies the destination convention during background sync. |
| Move files directly on storage | Nextcloud must discover the new paths. For a Local external mount, use the disk-refresh controls below. A cross-mount copy followed by deletion can create a new Nextcloud file ID. After a complete scan of all enabled shelves, Library checks up to 32 missing managed entries. It can reconnect an unused same-format replacement when the size identifies just one missing record and one candidate, and the live bytes match the verified original. A Local external mount needs a disk refresh in that scan. Additional candidates, shares and inaccessible storage keep the original entry available for manual recovery. |
| Move a file outside all enabled shelves | After a scan confirms absence, the original entry appears as missing. Bring the file back into an eligible shelf to relink it. |

An occupied destination can block a move after metadata has already been saved. Check the move result and **Needs attention** before retrying. When one shelf is nested inside another, the more specific enabled shelf controls the book.

## Recover a missing book after an external move

A complete discovery must confirm the absence before Library asks you to locate a book for a pending file update. For example, changing a catalogue subject on a missing CBZ stays local. A pending publisher change can request the source, and reverting that change withdraws the request.

1. Make sure the original storage is online and both locations have been scanned. Open **Shelf sync** on the **original** managed shelf.
2. Choose **Find moved books on this page**. Compare the old and new paths, uncheck any exceptions, and select **Relink selected books**. The result gives separate relinked and unresolved counts. Repeat on the next page if needed.
3. Open the original book to check its path, reading position and list memberships. A same-shelf relink keeps the chosen path. Across shelves, the destination’s assigned convention applies.

Batch matching uses the previously recorded content of each missing book. It needs one missing record and one newly indexed, unused replacement with the same bytes and file extension. A book with the same ISBN can be a different edition. Library rechecks the live replacement on Apply. If a new file is awaiting relink, act from the original shelf, or choose **Use shelf layout** on the destination to file it independently.

**Why no match?** The action covers up to 50 missing entries on the current page. Eligible files up to 2 GiB get a full SHA-256 fingerprint during managed sync. Without a current fingerprint, or with more than 64 catalogue files of the same size, batch matching skips that size group. An indexed replacement must be at most 24 hours old and unused. Identical copies, sharing, or independent reading or editing activity can also prevent relinking. If you know the replacement, enter its path under **New file path in Files**, choose **Check replacement source**, verify both paths, then **Relink source**. This individual workflow still checks ownership, storage, identity and usage.

## Detect edits made directly on disk

On an eligible Local external mount, an administrator can enable **Detect changes made directly on disk** in the owned shelf’s sync page and save it. Enable automatic scans for unattended discovery. The shelf owner can also choose **Scan now** to queue a refresh. **Last disk refresh** records a successful Nextcloud Files cache refresh. Metadata reconciliation and any resulting file move run separately in the background. [Scan schedules, command-line configuration and troubleshooting](automatic-scans.md#shelves-edited-directly-on-disk)

On an embedded two-way shelf, **Use catalogue value** applies the displayed field to the book after rechecking its revision. External OPFs are outside the comparison. A previously approved legacy write can have both a publication and an OPF in its receipt. Migration rechecks unfinished work and preserves the original restoration information. [Migration and recovery](catalogue-file-sync-design.md#switching-an-existing-shelf-to-embedded-destinations)

## Retire a standalone external OPF

On an embedded-only shelf, the operator can move an identified standalone OPF to Nextcloud trash. First run the read-only inventory with the standalone revision tokens enabled.

```sh
php occ library:opf:inventory OWNER --root SHELF_ID --freeze-standalone
```

For a row marked `standalone` with a token, use its exact path and token in the retirement command.

```sh
php occ library:opf:retire-standalone OWNER SHELF_ID '/Books/example.opf' TOKEN
```

Library verifies the package type, file identity, live contents, containing shelf and neighbouring publications again under lock. A retained recovery copy or outstanding file plan can defer retirement. A successful command records its receipt and removes the matching legacy catalogue entry. Repeating the same command returns the receipt. An interrupted command can resume with that same token. A changed file needs a fresh inventory. Paired and shared OPFs require a migration of their publications before retirement.
