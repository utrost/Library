# Personal reading positions

Library stores the current position and the twelve preceding checkpoints for each account, catalogue publication and reader adapter. The EPUB reader saves after a chapter turn or a pause in scrolling. Opening a link, downloading a book, changing typography and rotating the screen do not create reading activity. Manual reading status, last-opened time and reading position have separate meanings. Checkpoints do not establish reading duration, completion or a furthest point.

## Identity and location

The version 1 envelope records the Nextcloud file ID, a revision derived from its file ID and ETag, a reader-native locator, a random event ID and an opaque browser identifier. The server records receipt time. Optional client time describes when the device observed the event. The server orders changes by accepted generation, so changing a device clock cannot win a conflict. An account with two copies of a title can have two independent positions.

| Adapter | Example location | Interpretation |
| --- | --- | --- |
| Built-in EPUB | Section 3 of 10, resource digest, paragraph 7, UTF-16 offset 121 | The digest identifies a spine document. A text offset and line inset survive reflow. A block index and fraction support illustrations and older bookmarks. |
| PDF adapter design example | Page 12, vertical fraction 0.4 | This position would require an adapter for the same PDF revision. The Files handoff supplies no such checkpoint. |
| External reflowable reader design example | A reader-native document pointer with its adapter version | Retain the original value in its adapter namespace. Conversion to a built-in EPUB offset requires a verified mapping. |

A position only has meaning for a particular resource. Library's native locator uses a digest of the package-relative resource path and stores no passage text. Readium documents a related resource-and-location model. [Readium locators](https://readium.org/architecture/models/locators/)

On every read or save, Library resolves the publication in the signed-in account and checks the live file. A rename can retain the position when the publication, file ID and revision remain stable. An ETag change starts a new reading view at the beginning. Earlier checkpoints retain their original revision. Filename, ISBN, external protocol hashes and title alone cannot authorize or relocate a position. Shared publications that use the Files handoff do not produce built-in reader positions.

## Conflicts and recovery

Each write supplies the generation observed when the tab opened or last saved. A successful write replaces the generation with a fresh random value. Two writers starting from the same generation can advance it only once. An exact retry of the latest event receives its original success response. A changed replay, a delayed update or an older tab gets a conflict. Reopen the book to load the latest state. A deliberate backward move from the current generation is accepted like a forward move.

The additive migration creates an empty, indexed table. A reader opening an older preview position reads it directly from private app data. Its first successful save carries the previous locator into history without inventing timestamps or device information. Catalogue-wide backfill is unnecessary. Account deletion removes both stores. Back up Nextcloud's database and app data together to retain the complete history including legacy positions. The 0.4 curation export predates this state.

## Continue reading and recover a previous place

Home shows books with saved positions first. **Resume reading** opens that exact edition in the built-in reader. Recently opened books without a checkpoint retain their **Open** action. The native Dashboard includes the saved section on its Library widget.

In Book details, **Reading history** lists the section, block, available character offset, device identifier and the server's receipt time. Choose **Restore this place**, then **Resume reading**. Restoring adds a checkpoint and keeps the previous place in the bounded history. A concurrent change refreshes the list so you can choose again. A changed file revision leaves older places visible for reference.
