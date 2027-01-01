# Extracting metadata from filenames and folders

Library can preview metadata suggested by your folder and filename conventions. Open **Extract metadata** in the left menu.

## Review a folder

1. Under **Choose a folder**, select the shelf and open the folder you want. Its indexed files load automatically, up to 40 per page. **Folder options** lets you search subfolder names, change the sort order, or exclude subfolders.
2. Under **Review suggestions**, read the proposed fields beside each filename. For example, `english_science_fiction/First Light by Ada Quill (2020).epub` can supply the title, author, year, language and genre. For numbered comics, `DC/2005 Jack Cross/Jack Cross 03 (2005-11).cbr` can supply the series, printed issue **03**, cover date **2005-11**, and publisher **DC**. Detected conventions can use folders above the open folder within the same shelf.
3. Choose **Select empty fields**, or tick individual fields. Replacements show the current value and need individual selection. **Review selected changes** opens the batch. Check it, then choose **Apply reviewed changes**. The batch receipt includes **Undo this batch**.
4. If a suggestion looks wrong or a file needs a pattern, choose **Change patterns** or the row’s **Choose a pattern** button. You can try another definition on one file or assign a definition to matching files. **Configure patterns** lets you teach a new rule. From its live preview, **Review matching files** brings the matches back into the same field review.

## Magazine issues and cover dates

In **Shelf settings → Browse shelf as**, choose **Periodicals** to group issues by their recorded publication name. A file without that name uses the first folder below the shelf, including when issues are nested in year folders. Unnamed files directly under the shelf are available through **All publications**. **Mixed** and **Comics** shelves contribute items recorded as magazines or journals with a publication name. On a **Comics** shelf, a comic with a **Publication / periodical** name and a **Printed issue** also appears in Periodicals. Library keeps it typed as Comic. A series position or ComicInfo Number alone can identify a collected volume and does not qualify it. **Books** and **Comics** shelves open by title and publication respectively. Changing this preference affects catalogue browsing only. Series assignments, item metadata and file synchronization are independent.

Select a shelf and issue folder, load the sample, then expand **Magazine issues and dates**. The preview uses catalogue paths and reads no book contents. A printed issue such as `No. 064` stays separate from a collection's series position. A cover date can be a year, month, day or range. The original wording remains available alongside the normalized dates.

For a monthly run, select **Month/year** to interpret `11-2006` as November 2006. A weekly run may use the same label for issue 11 of 2006. Choose **Issue/year** for that run. Review the paths and select the fields to apply on each page. Ambiguous or unmatched records remain visible. Applied batches appear in recent metadata history with Undo. An existing date can only be replaced through a reviewed change.

To apply a convention across a filtered catalogue or reuse it for later imports, see [Approve a magazine naming rule for a search](user-guide.md#approve-a-magazine-naming-rule-for-a-search).

Search by printed issue, month name or ISO month. Publication contents show the reviewed issue wording in date order. Publication pages use cached covers or manual cover images. Opening individual details uses the normal on-demand cover path.

## Manual pattern selection

1. Choose a **Shelf**, then choose a subfolder or remain at the shelf root. **Parent folder** moves up one level. Choose whether to include subfolders and sort by name, oldest/newest file modification date, or file type. Sorting happens before paging. **Load sample** shows up to 40 already-indexed, accessible files per page. File dates are from Nextcloud Files, not Library's last metadata edit.
2. Under **Review suggestions**, open **Change patterns** and inspect the suggested pattern for each file. A suggested pattern means that the path structure parses; check the proposed values before selecting them. Use the pattern picker in a row to change just that file.
3. To handle a group, choose **Pattern for matching files**, then **Assign to matching files**. Only files whose entire relative path matches and whose captured values validate receive that pattern. Files whose patterns you already chose individually keep those choices. The table switches to **Matching files**; change **Show files** to see everything again. Empty fields from the matching files are selected; replacements remain unchecked.
4. Check the proposed fields. Use **Apply now** for one row or **Apply** for the selected rows. The file-write checkbox starts with your personal preference. The worker writes eligible formats and records exceptions. Other selections stay available.
5. Open **Recent metadata batches** after reloading to inspect a saved review or undo an applied batch.

Open **Configure patterns** to select an **Example path**, inspect its live preview, edit a guided rule or advanced pattern, and save definitions. That section is collapsed during routine file-by-file review. The current unsaved draft is available in the file and bulk pickers while the page remains open.

Hover over a label or focus/tap its **?** button for help. Escape dismisses help. Errors and unmatched results stay visible.

## Suggested assignments (alpha.29)

Choose an **Example path**, then select a suggestion under **Suggest fields**. The live preview updates immediately and the detailed editor collapses. Open **Edit pattern** to adjust assignments, split authors explicitly, or save the generated rule under **Rule name**. Generated suggestions use the same saved guided-rule format as manual assignments; they work with the existing per-book field selection, reviewed Apply, Undo and whole-folder analysis.

The fixed detectors look for a trailing year in parentheses (1800–2099), a possible bare trailing year, `Title by Author`, `Title - Author`, a corroborated `Author - Title`, a `Surname, Given name` author folder, series numbers and recognized language/genre folders. A repeated author name in a folder provides extra supporting evidence. `english_science_fiction` can propose language `en` and genre `science fiction`. A comma name remains one author; multiple comma-separated names are not split automatically.

These are suggestions of naming conventions. A number alone, such as `1984.epub`, remains a title. Bare trailing years, possible author names and numbered series folders carry visible cautions. **Title from filename** is always available as a conservative alternative. The match count covers at most the current 40-book page and measures compatible structure, not metadata accuracy. Other books can have a different convention even when their separators match. Selecting a different example does not silently replace the active rule; select a suggestion again to change it.

Detection runs locally on bounded paths and never starts a scan, writes metadata or saves a rule automatically. Review still lets you select an individual book or field, and existing values require explicit selection. General rule matching retains its usual validation; the year detector's 1800–2099 range is a clue used to create a rule, not a permanent restriction on that saved rule.

## Guided assignments

Each folder and the filename (without its extension) is a part. Assign a metadata field or **Ignore this part**.

**Split this part** divides it at a literal separator. Choose the first, last or every occurrence. Parts can be split further, up to six levels. If another record has a different folder depth or number of pieces, it is marked unmatched rather than silently changing your rule. **Reset assignments from this example** starts a new set of assignments for a different structure; it discards the previous guided draft.

### Folder containing language and genre

For `english_science_fiction/Book.epub`:

1. Split the folder at the **first** `_`.
2. Assign `english` to **Language**. The preview normalizes it to `en`.
3. Assign `science_fiction` to **Genre**.
4. Under **Transform this value**, enable underscore replacement. Optionally map the exact value `science fiction` to `Science fiction`.

Splitting at every underscore would create three parts, which is usually wrong for this convention.

### Folder containing author and series

For `Sanderson - mistborn series/Book.epub`, split at ` - `, assign the pieces to **Creators** and **Series / periodical**, then remove the literal suffix ` series` from the series value. The result is `Sanderson` and `mistborn`; Library does not invent an author's first name.

### Transformations

Transformations run in this order: trim surrounding whitespace; remove required literal prefix and suffix; replace underscores if enabled; trim again; apply an exact value mapping; normalize language; split and optionally format authors. A required prefix or suffix that is absent makes the record unmatched. Empty or invalid resulting values are flagged rather than applied.

## Multiple authors

An Author/Creators assignment preserves the captured name by default. Choose **Separate authors by**: none, semicolon, `&`, the English word `and` surrounded by spaces, or a custom literal separator. Each resulting author appears as a chip.

- `Abercrombie, Joe` remains one name. Commas do not automatically split names.
- `Gaiman, Neil; Pratchett, Terry` with the semicolon separator becomes two people.
- Opt into **Convert Surname, Given name to Given name Surname** to get `Neil Gaiman` and `Terry Pratchett`. The conversion requires exactly two nonempty comma-separated name parts.
- Enable **Combine authors from multiple parts** when different folders/filename pieces contain different authors. Order is preserved and exact duplicates are removed. Without this option, differing repeated Author assignments are ambiguous.

Approved names are stored individually. Catalogue suggestions, author chips in the details drawer and creator pages support browsing each person.

## Advanced patterns

Choose any entry in **Pattern** to immediately load it into the preview. Supplied and personal patterns appear together. Editing the text changes the preview immediately; the selector shows an unsaved draft when no stored definition matches. Choose **New saved pattern…** in the same selector to name and save the current definition. **Replace underscores with spaces in extracted values** affects captures only and is saved with the pattern; literal separators in the pattern still match exactly. Guided transformations remain separate.

Patterns match the **entire path relative to the selected scope**, with no leading slash. Separators, spaces, capitalization and fixed folder names must match literally. No regular expressions are executed.

| Placeholder | Meaning |
| --- | --- |
| `%title%`, `%subtitle%` | Book title and subtitle |
| `%author%` | Creator text; advanced patterns do not split author names |
| `%series%` | Book series name, separate from the legacy Publication field |
| `%seriesNumber%` | Part in series, preserving `01`, `2.5`, `IV` and other labels |
| `%language%` | Language code; common names such as English and German normalize to `en` and `de` |
| `%subject%` | Subject text |
| `%genre%` | Separate genre label, such as Science fiction |
| `%year%` | Four-digit publication year |
| `%publisher%` | Publisher |
| `%isbn%` | ISBN-10 or ISBN-13, with checksum validation; stored as an identifier after review |
| `%folder%/` | Ignore exactly one folder |
| `%folders%/` | Ignore zero or more folders |
| `%ignore%` | Capture a nonempty piece without assigning metadata |
| `%extension%` | File extension without its dot |

Repeated metadata placeholders must capture the same value; otherwise the advanced pattern is ambiguous. Adjacent placeholders require a literal separator. A pattern is limited to 1,000 characters and 16 placeholders.

### Examples

| Path | Pattern |
| --- | --- |
| `A Magic Deep and Drowning by Hester Fox.epub` | `%title% by %author%.%extension%` |
| `Adrian Tchaikovsky/Children of Time - Adrian Tchaikovsky (2016).epub` | `%folder%/%title% - %author% (%year%).%extension%` |
| `Arthur C. Clarke/Space Odyssey/01. 2001 A Space Odyssey - Arthur C. Clarke (1968).epub` | `%folder%/%series%/%seriesNumber%. %title% - %author% (%year%).%extension%` |
| `Orchard Notes/2.5_Autumn Appendix_Ada Quill.epub` | `%series%/%seriesNumber%_%title%_%author%.%extension%` |
| `Fiction/The Left Hand of Darkness - Ursula K. Le Guin.epub` | `%folders%/%title% - %author%.%extension%` (supplied **Title - Author** preset) |
| `An Example Book_ A Guide -- Jane Example -- 1_ Edition, Sample City, 2022 -- Example Press -- 9781234567897 -- archive-id -- source.epub` | `%title%_ %subtitle% -- %author% -- %ignore%, %ignore%, %year% -- %publisher% -- %isbn% -- %ignore% -- %ignore%.%extension%` |

For the path:

```text
books/english_fiction/20 Little People/Little People - 20 Little People (2011).epub
```

use:

```text
books/%language%_%subject%/%folder%/%title% (%year%).%extension%
```

This gives language `en`, subject `fiction`, title `Little People - 20 Little People`, year `2011`. If you scope the sample inside `books/english_fiction`, those two folders disappear from the relative path: change the pattern accordingly.

## Folder rules for mixed conventions

Use **Rule editor → Folder rules** to combine saved definitions across a Library root.

For a folder with several unrelated naming conventions, the file worklist is simpler: choose different patterns in its rows and approve one mixed batch. Folder rules remain useful when a convention consistently belongs to a particular folder and should be reused for later samples.

1. Create and save a guided rule or advanced pattern using paths relative to the folder it should govern. To use a supplied pattern, save it with a name first.
2. Choose the root and subfolder in step 1, then **Load sample**. The **Assignment folder** shows the actual loaded folder; `/` means the Library root. A changed folder input must be loaded before assigning.
3. Select **Saved rule or pattern**, choose whether to **Use in subfolders**, and click **Assign to this folder**.
4. Load the whole root or another subfolder. The live preview and sample results evaluate all applicable assignments. **Rule evaluation** shows the rules tried, their folders and outcomes; each proposed field identifies its matching rule.

For example, assign a general filename-title pattern at the root, an `Author - Title` pattern to `01 Author - Title`, and a guided series/number/title/author rule to `04 Series`. The root preview then handles all three conventions together. The teaching sample remains limited to 40 indexed records per page. Use **Analyse whole folder** for complete indexed-folder analysis.

### Matching and conflicts

- Paths are interpreted relative to each assignment's folder, even when you preview a higher or lower folder.
- The deepest folder with a successful rule match takes precedence for that record. An unmatched or invalid rule can fall back to a matching ancestor; an ambiguous interpretation stops fallback and remains visible.
- Rules at the same depth are combined: equal field proposals retain all their sources, and different fields are kept. Different values for the same field appear under **Conflicting rules**, with no single proposed value for that field. Other uncontested fields remain visible. Ancestor values are not merged into a successful deeper match.
- Turning off **Use in subfolders** restricts the assignment to files directly in that folder. Folder names match at boundaries: a rule for `Fiction` does not govern `Fictional`.
- Folder identity and read access are checked again when assignments load. A replaced, missing or inaccessible folder cannot contribute a rule to the preview. Source files are independently checked when samples load.

### Managing assignments

**Rules for this root** lists assignments in folder order, independently of the selected sample folder. **Remove assignment** requires confirmation. Reload the rules to pick up changes made in another browser tab.

Each assignment stores a fixed copy of the saved definition. Editing a draft, saving another version or deleting the original definition does not alter that copy. To replace it, assign the new saved definition, review the result and remove the old assignment. Temporary conflicts between two versions remain visible. Deleting a Library root removes its assignments but keeps reusable saved definitions. Removing an assignment does not delete the definition or modify books.

Assignments are private and limited to 100 per account, separately from the 100-definition limit. They generate previews only: they do not activate automatic inference during scans, change metadata, create sidecars or move files.

## Saving and deleting rules and patterns

Choose **New saved pattern…** in **Pattern**, enter a name and choose **Save new pattern**. It saves the current advanced pattern and underscore option to your Nextcloud account, available on other devices after sign-in. Names must be distinct. You can save up to 100 personal rules and patterns combined, each with a name up to 120 characters.

Loading and editing an existing pattern does not overwrite it. Save under another name to keep the revision, then delete the obsolete version if needed.

Select a pattern, choose **Delete pattern**, and confirm. Personal patterns are removed; deleting a supplied pattern hides it for your account. Other users and your books are unaffected. The active text remains in the preview. Supplied patterns currently have no dedicated restore button; save a copy of the active text before leaving if you want to retain it.

**Guided assignments:** choose **New saved rule…** in **Rule**, enter a name and choose **Save new rule**. This saves every assignment, nested split (separator and occurrence), transformation, author separator, name-formatting option and the combine-authors setting. Select a saved rule to restore it immediately and refresh the live preview. Editing creates a draft; save under a new name to keep changes. **Delete rule** requires confirmation and leaves the current draft intact.

Folder scope and the selected example are never saved or changed when loading a reusable definition. Folder assignments store scope separately, as described above. Choose a suitable example before loading; a different folder depth is flagged as unmatched. Unsaved drafts are discarded on page reload. Saved definitions are private to your account, shared across devices, and appear in the selector for their editor mode.

## Understanding the preview

| Result | Meaning / next action |
| --- | --- |
| Empty field suggestions | Extracted values would fill currently empty fields. Nothing is written. |
| Existing values need review | A proposal differs from current metadata. Compare both values. |
| No changes | The extracted value already matches. |
| Unmatched paths | Folder depth, literal text, separator count or required affixes do not match. |
| Ambiguous matches | More than one interpretation is possible, or repeated fields disagree. Use a more specific rule. |
| Invalid pattern or value | Unsupported placeholder, missing separator, invalid language/year or invalid transformation. |

A title such as `A - B - C` is ambiguous with `%title% - %author%`. Use guided splitting at the first or last delimiter if that convention is known. Promotional wording and vague titles such as `A Novel` are not automatically removed or repaired. Mixed conventions normally need several patterns and narrower folder scopes.

**Series, part in series and genre have dedicated catalogue storage.** You can edit them in the publication sidebar or maintenance form and export/import them through corrected-metadata JSON. The live preview compares against these stored values. Reviewed suggestions can be applied to chosen fields. Series and genre allow 255 characters; part in series allows 64. Rescans retain manually edited values, including explicitly cleared values. Existing Publication values are preserved; they are not automatically copied into Series. The importer reads series names and positions from Calibre and EPUB 3 metadata; a sidecar that names a different series cannot inherit the old embedded position. See [embedded ebook metadata](metadata-storage.md#embedded-ebook-metadata). The 0.3 [Series page](v0.3-series-management.md) provides identity-based browsing, moves and merges; embedded genre import and natural sorting of nonnumeric series parts remain future work. Full-folder background analysis is available; sidecar writing and filing remain future work. Sample counts are not whole-library totals, and alphabetical samples are not representative of every convention.

## Review, Apply and Undo

Apply supports title, subtitle, authors, series, part in series, genre, language, publisher, subject and year. A subject capture becomes one subject label; it does not guess delimiters. A year capture replaces the publication-date field with that year: the server review shows the complete existing date before you confirm. Language region codes normalize to forms such as `en-US`.

Selections cover only the currently loaded sample, at most 40 books. Invalid, ambiguous and unmatched records cannot be selected. Each row has its own chosen pattern and field checkboxes; a structural match is not a guarantee that a captured name is semantically correct. No replacement checkbox is selected by default. Bulk assignment selects empty fields only from full matches. Changing a row's pattern clears that row's selected fields. A new sample or changed selections invalidate the displayed approval.

**Review selected changes** stores a fixed server-side review, valid for 30 minutes. For mixed batches, the server parses each live file with its assigned rule and rejects any proposed field that differs from the parser result. Saving this review does not modify metadata. Its confirmed Before/After values are the exact values used by Apply, independent of later rule edits. An unused review can be discarded. A saved review can be reopened from **Recent metadata batches** after reload; drafts and unsubmitted selections remain temporary.

Apply rechecks ownership, current file identity/path/content markers and read access, and compares a metadata snapshot under a database lock. A stale or unavailable book blocks the whole batch; there are no partially applied batches. Changes and derived search/facet indexes commit together. Retrying the same Apply request is safe. Source files are not written. Accepted values use the same item-level rescan protection as manual edits; no rescan is needed to make them searchable where existing catalogue indexes support the field.

Applied batches offer **Undo this batch** and a confirmation, for seven days. Undo restores the selected values and previous provenance/protection state. It refuses if any publication metadata or scanner provenance in an affected record has changed since Apply, or if a file moved, changed or became inaccessible. This deliberately conservative check also blocks undo after an unrelated metadata edit in the same book. Stars, reading state and ratings are outside the metadata snapshot and are preserved. Undo is not a file-operation rollback.

History is private and capped at 100 unexpired batches per account. Unapplied reviews expire after 30 minutes; applied/undone history expires after seven days from its last transition. Expired rows are removed on history/review requests and in bounded runs of the registered maintenance job. Each prepared batch is limited to 256 KiB, including provenance and snapshots; unusually large selections may need smaller batches. Whole-folder analysis jobs only produce suggestions. Saving rules and scanning files never automatically apply inferred metadata.

## Apply and browse individual authors (alpha.17)

Assign a path part to **Author**, then choose **Separate authors by** only when that part uses a known separator. **None** remains the default. `Abercrombie, Joe` stays one name; `Abercrombie, Joe & Elizabeth Bear` produces two chips when `&` is selected. Combining author parts preserves their order and removes exact duplicates. Name formatting stays unchanged unless you explicitly choose conversion. Advanced `%author%` captures one name; use guided assignments for author splitting.

Select **Creators** in step 4, review the names, and apply. The server receives an ordered array, so punctuation within a name is preserved. Apply and Undo update creator text, ordered names, provenance and browsing indexes together. Authors are limited to 32 names, 255 Unicode characters per name and 1,024 characters in their combined display.

In a book's details drawer, click an author chip to open that person's catalogue page. Creator suggestions and counts use individual names. Existing saved filters containing a complete creator string continue to match that string.

The Maintenance creator editor uses one chip per person and preserves commas and semicolons inside each chip. Bulk creator edits retain the existing explicit semicolon convention. JSON exports include `authors`; imports preserve their order and punctuation. Omitted author data stays unchanged. Scanner resets restore the structured names from EPUB/OPF candidates.

New scans retain separate EPUB/OPF creator entries. Existing books migrate gradually through Nextcloud background jobs, at most 200 per run. Trusted untouched EPUB/OPF/ComicInfo imports use their known semicolon convention; unknown or manually edited legacy text stays one name for review. Backfill preserves original creator text and provenance.

Expired review history is removed by the registered maintenance job, at most 500 rows per run, scheduled every five minutes through Nextcloud's configured background runner. Expired approvals are rejected immediately even if cleanup is delayed. Deleting a Nextcloud account removes its Library records, private list notes, preferences and queued scans.


## Analyse the whole folder (alpha.18)

1. Load a root/subfolder and check the selected-record live preview. Choose guided assignments, an advanced pattern, or saved folder rules.
2. Open **5. Analyse the whole folder** and select **Analyse whole folder**. The server saves the current rule definition, folder identity and include-subfolders choice. Editing the rule later does not change an existing analysis.
3. Watch the progress or leave the page. Nextcloud's configured background runner continues the analysis. While this page is open, bounded requests also advance the job so you need not wait for cron. **Cancel analysis** stops further work; already-produced results remain available and no metadata has been written.
4. Select the job under **Saved analyses** to reopen it. Filter empty-field suggestions, existing-value conflicts, ambiguous/unmatched/invalid paths, unchanged records or initially unavailable books. Summary counts describe the analysis snapshot. A book changed since analysis is disabled on its displayed page; start a fresh analysis for its new values.
5. Review one page at a time, up to 40 books. **Select empty fields** selects only empty fields on that page. Select replacements individually, choose **Review selected changes**, inspect Before/After, and select **Apply reviewed changes**. Each page approval is a separate atomic batch. Use **Next page** to reach further books; selecting a field never selects it on other pages.
6. **Recent metadata batches** retains conditional Undo even after the analysis is discarded. Discarding an analysis removes its suggestions, not applied metadata or approval history.

Analysis uses only already-indexed publications. It freezes the highest item ID at startup, so books added later require another analysis. Deleted/moved/inaccessible books are skipped or marked unavailable. The initial count can therefore exceed the processed count when the scope changes during a run. Deeper folder assignments keep their precedence and fixed definitions; ambiguous rules never become selectable proposals. The server checks live folder/file identity and permissions, and Apply rechecks the full metadata revision.

An analysis is retained for seven days. At most five unexpired analyses can be saved per account. Choose smaller subfolders if a scope exceeds 100,000 indexed books, 512 KiB of saved rule definitions, 64 KiB for one result or 64 MiB of total result storage. A stopped/limited analysis visibly reports partial results; it is never presented as complete. Expired analyses cannot be reopened and are removed in bounded maintenance runs. Account deletion clears analysis data and queued workers.

The background runner must be configured by the Nextcloud administrator, as for scans. Analysis does not scan source contents, create sidecars, move files or apply metadata automatically. Runtime for a large mixed library has not been measured; alpha.18 was verified with 83 temporary EPUBs on developer Nextcloud 34.0.3/MariaDB. See the test evidence.
