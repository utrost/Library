# Connect a reading app

## Browse with OPDS

1. Open your Nextcloud personal **Security** settings and create an app password for this device. Enable Files access and keep the password available until setup is complete.
2. Open **Personal settings → Library → Reading apps**. Enter a recognizable device name and the app password, then choose **Connect reader**.
3. In the reader, add a catalogue using the displayed **OPDS catalogue URL**, your Nextcloud login name and the same app password. Use HTTPS over the internet.
4. Open **Books** and select a title. Return to Reading apps to see the last successful request. This time is rounded by up to one minute.

Library serves OPDS 1.2 Atom navigation, acquisition and OpenSearch. You can browse books, authors, series, genres, lists and currently shared shelves. A shared shelf exposes the books allowed by its current grant. Cover and download requests check access again. Downloads support byte ranges and preserve the original file bytes. Downloading leaves reading progress unchanged. [OPDS 1.2](https://specs.opds.io/opds-1.2)

### What the connection can do

| Connection | Catalogue and downloads | Saved place | Annotations |
| --- | --- | --- | --- |
| OPDS | Browse, search and download supported EPUB, PDF, CBZ and CBR files | The external reader manages its own place | Managed by the external reader |
| KOReader progress sync | Use OPDS or copy the book separately | Exact KOReader location on another KOReader device with the same file | Sync paired EPUB highlights and notes with the Library plugin |
| Built-in Library reader | Open a supported EPUB directly from Library | Private cross-device resume on the same edition | Private annotations, with optional KOReader sync for paired EPUBs |

A first request to the catalogue can prompt for credentials. If authentication fails, check the catalogue URL, Files permission, device registration and password. If one title disappears, check whether you can still access that file or grant. A disconnected device can be linked again with a valid app password.

### Disconnect a device

**Disconnect device** removes its Library OPDS registration. Nextcloud app passwords retain the permissions Nextcloud grants them. To disconnect the device from Nextcloud as well, revoke its app password in **Security**. Revoking the Nextcloud token also stops OPDS requests. Library stores the association with the token ID. Its device table contains neither the password nor a reusable OPDS secret. Deleting the account removes these registrations.

### Search inside a shared shelf

Open **Shared with me** and select a shelf. A client that discovers search on that shelf searches only the books the owner shared. The same applies inside a selected author, series, genre or personal list. The catalogue advertises both an OpenSearch description and a direct Atom search link. The direct link makes the search control available in older Moon+ Reader clients. Shared shelves are paged in groups of up to 24 and access is checked again on acquisition.

### Moon+ Reader Free

In the tested 4.5.2 Android release, choose **Net Library → menu → Add new catalog**. Enter the private OPDS URL shown in Library. Enter your Nextcloud username and the registered app password in the app’s login prompt. **Books** browses the catalogue and the magnifying glass searches it. Tap a result, then **Download** or **Read**. This client can prompt again for a download. It showed a generic book icon when its background thumbnail request omitted authentication.

Moon+ Reader Free browsed the six catalogue directories, searched for the synthetic Reader titles, reported no occurrences for an absent title, and downloaded the original 26,745-byte EPUB with the same SHA-256. This test ran the publisher’s signed 4.5.2 application on an Android 9 emulator with access to one disposable Nextcloud 34.0.6 installation. Current Google Play releases and physical devices are separate checks. [Android search results](screenshots/reader/moon-reader-free-opds.png) · [Publisher’s Android page](https://www.moondownload.com/chinese.html)

## Sync a place between two KOReader devices

1. Under **Personal settings → Library → Reading apps**, enter a KOReader device name. Choose **Create sync login** and copy the username and password before choosing **Done**.
2. In KOReader, open **Progress sync**, enter the **Custom sync server** URL shown by Library and choose **Log in**. Set document matching to **Binary**. Use HTTPS for connections across the internet. Repeat with a separate login on the second device.
3. Open the owned or shared publication in Library and choose **KOReader progress sync → Enable progress sync for this book**. Push or pull in KOReader and reload the pairing page to confirm that this edition has synced. The **Reading apps** link opens device setup and pairing management.
4. Open identical copies on the two devices. Push from the first device and pull on the second. **Last successful request** in Library confirms the device has reached the server. An offline device can retry when connectivity returns. If another device has advanced, pull first, check the passage and then push your chosen position.

Pairing reads up to twelve 1 KiB slices of that single file using KOReader’s binary digest. Sync requests check the current grant, file ID and revision. A second publication with the same digest requires an explicit choice. With a revised edition, disconnect the old book and pair the revised file. Filename matching cannot identify an edition. A partial digest cannot distinguish a modified local copy when all sampled bytes still match. Use byte-identical copies, especially after writing annotations into a PDF.

Library retains the current position and up to twelve earlier checkpoints per book and adapter. Positions can move backward. The server records when it received a push. Stock clients send a native location, percentage and device identity but no event sequence or client timestamp. A competing write after another device advanced is rejected until the sender pulls. Offline changes from a single device with no intervening writer arrive in transport order. The server cannot reconstruct their original chronology.

**Disconnect device** revokes its individual sync key. **Stop syncing this book** revokes that pairing for all of your devices. Re-pairing starts a fresh sync association. Disconnecting preserves the personal history already saved. An account deletion removes its sync registrations, pairings and private history. Library accepts the protocol's login, pull and push operations. Device registration goes through the signed-in Nextcloud settings. It stores a one-way verifier of the generated device secret. Administrators should keep authentication headers out of proxy logs.

### Sync highlights and notes with KOReader

Download the annotation plugin from **Personal settings → Library → Reading apps → KOReader progress sync**. Extract the `library-annotations.koplugin` folder into KOReader’s `plugins` directory and restart KOReader. Install it separately on each device. It uses that device’s existing Library server URL and login from **Progress sync**.

Pair the publication through **KOReader progress sync** in Library. Open the identical EPUB in KOReader. Choose **Sync Library highlights and notes** from the reader menu after making changes or when you want to get updates from another reader. Synced entries appear in each reader’s ordinary annotation list. The plugin also sends edits and removals. When two offline edits are based on the same older note, the second exchange keeps a separate copy that you can open, edit or remove in either reader.

Passage matching uses the EPUB member and the occurrence of the selected text. This first version handles reflowable EPUB highlights and notes where both readers can match the passage. If either reader cannot verify a passage, the plugin shows it as pending and keeps the original annotation. Sync uses the exact EPUB bytes verified by SHA-256. Use a server with a trusted HTTPS certificate when connecting over the internet.
