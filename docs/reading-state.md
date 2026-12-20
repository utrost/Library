# Personal reading positions

Library stores the current position and the twelve preceding checkpoints for each account, catalogue publication and reader adapter. The EPUB reader saves after a chapter turn or a pause in scrolling. Opening a link, downloading a book, changing typography and rotating the screen do not create reading activity. Manual reading status, last-opened time and reading position have separate meanings. Checkpoints do not establish reading duration, completion or a furthest point.

## Identity and location

The version 1 envelope records the Nextcloud file ID, a revision derived from its file ID and ETag, a reader-native locator, a random event ID and an opaque browser identifier. The server records receipt time. Optional client time describes when the device observed the event. The server orders changes by accepted generation, so changing a device clock cannot win a conflict. An account with two copies of a title can have two independent positions.

| Adapter | Example location | Interpretation |
| --- | --- | --- |
| Built-in EPUB | Section 3 of 10, resource digest, paragraph 7, UTF-16 offset 121 | The digest identifies a spine document. A text offset and line inset survive reflow. A block index and fraction support illustrations and older bookmarks. |
| PDF adapter design example | Page 12, vertical fraction 0.4 | This position would require an adapter for the same PDF revision. The Files handoff supplies no such checkpoint. |
| KOReader v1 | A native XPointer or page string plus a percentage and reporting device | Exact resume in stock KOReader on byte-identical copies. Library keeps this separate from its built-in EPUB position. |

A position only has meaning for a particular resource. Library's native locator uses a digest of the package-relative resource path and stores no passage text. Readium documents a related resource-and-location model. [Readium locators](https://readium.org/architecture/models/locators/)

On every read or save, Library resolves the publication in the signed-in account and checks the live file. A rename can retain the position when the publication, file ID and revision remain stable. An ETag change starts a new reading view at the beginning. Earlier checkpoints retain their original revision. Filename, ISBN, external protocol hashes and title alone cannot authorize or relocate a position. A recipient can save a private position when reading through an active Files share or selected-book grant. Opening a separate Files viewer records no Library checkpoint.

## Conflicts and recovery

Each write supplies the generation observed when the tab opened or last saved. A successful write replaces the generation with a fresh random value. Two writers starting from the same generation can advance it only once. An exact retry of the latest event receives its original success response. A changed replay, a delayed update or an older tab gets a conflict. Reopen the book to load the latest state. A deliberate backward move from the current generation is accepted like a forward move.

The additive migration creates an empty, indexed table. A reader opening an older preview position reads it directly from private app data. Its first successful save carries the previous locator into history without inventing timestamps or device information. Catalogue-wide backfill is unnecessary. Account deletion removes both stores. Back up Nextcloud's database and app data together to retain the complete history including legacy positions. The 0.4 curation export predates this state.

## Continue reading and recover a previous place

Home and the sidebar’s **Continue reading** show saved places first, with the reporting reader and time. **Resume in Library** opens the current edition. **Recently opened** lists books you inspected separately. An OCR derivative opens as a separate file. Earlier notes remain available under Reading tools on the original book. Book details can show both the Library and KOReader places. The Dashboard widget shows the reporting reader, its section or percentage, device when supplied and the time Library received that checkpoint. The separate device activity screen records successful transport requests too. A device can pull a place without reporting any new reading.

**Resume reading** opens a Library EPUB at its current passage. KOReader reports its own percentage and, for paged PDFs, its page number. On a paired edition, open that book on the device and pull progress in KOReader. The ordinary **Open** action remains available. Books opened without a checkpoint have no inferred percentage.

In Book details, expand **Reading history** for the reader you want. Choose **Restore this place**, then resume in Library or pull progress in KOReader. Restoring adds a checkpoint to that reader’s history, with the previous place still available. If another device reported a change while the chooser was open, the list refreshes and asks you to choose again. A revoked grant removes access to the book and its history through that grant.

The disposable identity test moves and renames a real EPUB, creates a byte-identical copy, edits its embedded metadata, then deletes and replaces the source at the same path. The moved file kept both readers’ positions. The copy had its own Library history and KOReader declined the ambiguous pairing. Metadata write-back invalidated only the changed edition. A new file at the same path receives a separate publication unless Library can verify the earlier file identity. Its reading history starts empty. The original last-opened time, manual reading status and list membership survived. The PDF fixture also retained a KOReader page and percentage. [File identity integration test](../scripts/smoke-reading-identity.sh)

## Export, restore and clear positions

Prepare a **Curation archive** to include the current place and up to twelve previous checkpoints for each supported reader and book. A version 3 manifest lists the adapters and exclusions. Existing version 2 archives still restore their curation data and contain no reader checkpoints. When an old preview has only a private app-data position, the exporter includes it for the corresponding owned catalogue book.

At export, Library reads the accessible edition and records its SHA-256. It hashes only books with reading activity, one record at a time, with a 1 GiB limit per source. A missing, inaccessible or larger file produces an unavailable reading record. For owned files, restore requires a unique destination catalogue match by path and size, current read access and the exact content hash. For a selected shared book, the recipient first pairs the destination copy under its active sharing grant. A reviewed record is rechecked when applied. The destination assigns its own book ID, file ID and revision. Earlier-edition checkpoints retain their earlier revision. A different existing history is shown as a conflict. Importing identical history again keeps a single copy.

Device passwords, verifiers, grants and sync associations are excluded. The archive retains reader-native locations and reported device names, which are personal data. It cannot export annotations or reading activity stored only by an external app. After an import, open the book normally to resume a Library EPUB place. To send a restored KOReader place to devices, pair the book in **Reading apps**, choose **Review archived place**, confirm the percentage and pull from the device. An archive import alone sends nothing to a device.

**Reading apps → Manage personal reading history → Clear my reading history** removes your current positions, earlier checkpoints and book sync pairings, including old preview positions. Device registrations, manual reading status, files and previously prepared archives have independent lifetimes. Delete unwanted archive jobs in the curation workbench and remove exported copies wherever you saved them.

The disposable transfer test exported two copies of an illustrated EPUB on MariaDB and restored them into separate accounts on SQLite and PostgreSQL 18.7. It checks legacy positions, a backward move with its earlier location, repeat import, different file bytes, unknown schema, unavailable sharing, explicit KOReader publication and user-controlled clearing. Run the two-instance harness with the same container variables as the curation transfer test. [Reading archive transfer test](../scripts/smoke-reading-archive.sh)

Reading tools annotations use the private `library-annotations` adapter. Current EPUB text offsets and PDF rectangles are rebound to a verified destination edition. Older-edition anchors remain identifiable. An unavailable source produces an unavailable record with the reader’s own annotation text for manual recovery. A missing or ambiguous destination is reported during review. A repeated restore preserves the original entries and a differing destination collection requires review. Existing PDF preview highlights become portable on their first explicit edit in the current reader.
