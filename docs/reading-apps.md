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
| KOReader progress sync | Use OPDS or copy the book separately | Exact KOReader location on another KOReader device with the same file | Managed by KOReader |
| Built-in Library reader | Open a supported EPUB directly from Library | Private cross-device resume on the same edition | See the built-in reader roadmap |

A first request to the catalogue can prompt for credentials. If authentication fails, check the catalogue URL, Files permission, device registration and password. If one title disappears, check whether you can still access that file or grant. A disconnected device can be linked again with a valid app password.

### Disconnect a device

**Disconnect device** removes its Library OPDS registration. Nextcloud app passwords retain the permissions Nextcloud grants them. To disconnect the device from Nextcloud as well, revoke its app password in **Security**. Revoking the Nextcloud token also stops OPDS requests. Library stores the association with the token ID. Its device table contains neither the password nor a reusable OPDS secret. Deleting the account removes these registrations.

### Compatibility evidence

KOReader 2026.07.1 for Linux browsed the navigation feed and downloaded an illustrated EPUB byte-for-byte on disposable Nextcloud 34.0.6. The test used the stock OPDS plugin and a dedicated app password. The Library browser integration separately exercised credential registration, an empty search result, first-page artwork, partial download and revocation. [KOReader release](https://github.com/koreader/koreader/releases/tag/v2026.07.1)

### Search inside a shared shelf

Open **Shared with me** and select a shelf. A client that discovers search on that shelf searches only the books the owner shared. The same applies inside a selected author, series, genre or personal list. The catalogue advertises both an OpenSearch description and a direct Atom search link. The direct link makes the search control available in older Moon+ Reader clients. Shared shelves are paged in groups of up to 24 and access is checked again on acquisition.

### Moon+ Reader Free

In the tested 4.5.2 Android release, choose **Net Library → menu → Add new catalog**. Enter the private OPDS URL shown in Library. Enter your Nextcloud username and the registered app password in the app’s login prompt. **Books** browses the catalogue and the magnifying glass searches it. Tap a result, then **Download** or **Read**. This client can prompt again for a download. It showed a generic book icon when its background thumbnail request omitted authentication.

Moon+ Reader Free browsed the six catalogue directories, searched for the synthetic Reader titles, reported no occurrences for an absent title, and downloaded the original 26,745-byte EPUB with the same SHA-256. This test ran the publisher’s signed 4.5.2 application on an Android 9 emulator with access to one disposable Nextcloud 34.0.6 installation. Current Google Play releases and physical devices are separate checks. [Android search results](screenshots/reader/moon-reader-free-opds.png) · [Publisher’s Android page](https://www.moondownload.com/chinese.html)

### Large-catalogue and shared-file checks

On a disposable MariaDB catalogue of 250,000 publications, a page selected up to 24 item IDs before resolving individual files. Twelve requests returned usable acquisition feeds in 42 ms at the median and 140 ms at the 95th percentile on a Ryzen 5 5500 host. The fixture had 32 real, indexed EPUBs at the front of the catalogue and synthetic metadata rows behind them. A selective search for a fixture title took 43 ms at the median and 55 ms at the 95th percentile. Synthetic rows had no search-gram backfill. These figures describe a local test with Files stored on the same host.

A separate recipient test exposed exactly one selected EPUB. The OPDS file matched the source bytes. Its cover was accessible, while the other EPUB and owner-only route returned 404. Revoking the grant made the selected file and cover return 404 on their next requests.

See the [reader compatibility matrix](reader-device-compatibility.md) for the Foliate test and optional readers. **Check device activity** reports the last authenticated request and, for KOReader, the last successful book exchange.

The transfer fixture indexed 26 coverless EPUBs and a PDF of 134,218,312 bytes. It also supplied an unrelated text file and standalone OPF. Two acquisition pages contained 27 unique downloadable books. A Unicode title containing an ampersand, angle brackets and Chinese text survived the feed and search, and its missing cover produced an SVG placeholder. The same test created 26 real selected-book grants, followed their two directory pages, searched within one selected scope and verified that revocation denied the feed, descriptor and original download.

A full PDF download matched the source SHA-256 with 6–8 MiB peak PHP memory across the local runs. A suffix request returned exactly the last 4,096 source bytes with HTTP 206. A request starting beyond the file returned HTTP 416 and an empty body. Run the transfer probe with Python 3.11 or later, Requests, Node and the labelled disposable service. First install the reader HTTP profiler, then pass the container, loopback origin and private profiler directory to the probe. It creates temporary users and removes them after the run. [Transfer and pagination probe](../scripts/performance/opds-transfer-probe.py) · [Profiler setup](reader-performance.md)

## Sync a place between two KOReader devices

1. Under **Personal settings → Library → Reading apps**, enter a KOReader device name. Choose **Create sync login** and copy the username and password before choosing **Done**.
2. In KOReader, open **Progress sync**, enter the **Custom sync server** URL shown by Library and choose **Log in**. Set document matching to **Binary**. Use HTTPS for connections across the internet. Repeat with a separate login on the second device.
3. In Library, open **Books to sync with KOReader**. Enter the publication number from the book details URL. For a shared book, the two numbers before `/file` in its OPDS acquisition URL are the grant and the publication, in that order. Choose **Enable progress sync for this book**.
4. Open identical copies on the two devices. Push from the first device and pull on the second. **Last successful request** in Library confirms the device has reached the server. An offline device can retry when connectivity returns. If another device has advanced, pull first, check the passage and then push your chosen position.

Pairing reads up to twelve 1 KiB slices of that single file using KOReader’s binary digest. Sync requests check the current grant, file ID and revision. A second publication with the same digest requires an explicit choice. With a revised edition, disconnect the old book and pair the revised file. Filename matching cannot identify an edition. A partial digest cannot distinguish a modified local copy when all sampled bytes still match. Use byte-identical copies, especially after writing annotations into a PDF.

Library retains the current position and up to twelve earlier checkpoints per book and adapter. Positions can move backward. The server records when it received a push. Stock clients send a native location, percentage and device identity but no event sequence or client timestamp. A competing write after another device advanced is rejected until the sender pulls. Offline changes from a single device with no intervening writer arrive in transport order. The server cannot reconstruct their original chronology.

**Disconnect device** revokes its individual sync key. **Stop syncing this book** revokes that pairing for all of your devices. Re-pairing starts a fresh sync association. Disconnecting preserves the personal history already saved. An account deletion removes its sync registrations, pairings and private history. Library accepts the protocol's login, pull and push operations. Device registration goes through the signed-in Nextcloud settings. It stores a one-way verifier of the generated device secret. Administrators should keep authentication headers out of proxy logs.

### Implementation and verification

KOReader Companion provides a separate catalogue and sync service. Library uses its own small protocol adapter so that a sync request can check the same current Files permissions and selected-book grants as a download, and store the result in Library's personal history. Configure one sync server per device. [KOReader Companion](https://apps.nextcloud.com/apps/koreader_companion/releases) · [KOReader sync server](https://github.com/koreader/koreader-sync-server)

Two fresh profiles of the stock KOReader 2026.07.1 Linux binary opened identical synthetic EPUBs against Nextcloud 34.0.6. The first pushed from the middle of the book. The second resolved the same native XPointer, navigated there via the shipped progress plugin and displayed page 14. The test hook in `tests/gui/fixtures/koreader-sync.lua` drives the installed reader and its original HTTP client. A Playwright test exercises the settings forms and authenticated protocol, including duplicate pushes, two-device conflicts, intentional backward movement, malformed positions, unpairing and individual credential revocation.
