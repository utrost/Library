# Connect an OPDS reading app

1. Open your Nextcloud personal **Security** settings and create an app password for this device. Enable Files access and keep the password available until setup is complete.
2. Open **Personal settings → Library → Reading apps**. Enter a recognizable device name and the app password, then choose **Connect reader**.
3. In the reader, add a catalogue using the displayed **OPDS catalogue URL**, your Nextcloud login name and the same app password. Use HTTPS over the internet.
4. Open **Books** and select a title. Return to Reading apps to see the last successful request. This time is rounded by up to one minute.

Library serves OPDS 1.2 Atom navigation, acquisition and OpenSearch. You can browse books, authors, series, genres, lists and currently shared shelves. A shared shelf exposes the books allowed by its current grant. Cover and download requests check access again. Downloads support byte ranges and preserve the original file bytes. Downloading leaves reading progress unchanged. [OPDS 1.2](https://specs.opds.io/opds-1.2)

### What the connection can do

| Connection | Catalogue and downloads | Saved place | Annotations |
| --- | --- | --- | --- |
| OPDS | Browse, search and download supported EPUB, PDF, CBZ and CBR files | The external reader manages its own place | Managed by the external reader |
| Built-in Library reader | Open a supported EPUB directly from Library | Private cross-device resume on the same edition | See the built-in reader roadmap |

A first request to the catalogue can prompt for credentials. If authentication fails, check the catalogue URL, Files permission, device registration and password. If one title disappears, check whether you can still access that file or grant. A disconnected device can be linked again with a valid app password.

### Disconnect a device

**Disconnect device** removes its Library OPDS registration. Nextcloud app passwords retain the permissions Nextcloud grants them. To disconnect the device from Nextcloud as well, revoke its app password in **Security**. Revoking the Nextcloud token also stops OPDS requests. Library stores the association with the token ID. Its device table contains neither the password nor a reusable OPDS secret. Deleting the account removes these registrations.

### Compatibility evidence

KOReader 2026.07.1 for Linux browsed the navigation feed and downloaded an illustrated EPUB byte-for-byte on disposable Nextcloud 34.0.6. The test used the stock OPDS plugin and a dedicated app password. The Library browser integration separately exercised credential registration, an empty search result, first-page artwork, partial download and revocation. [KOReader release](https://github.com/koreader/koreader/releases/tag/v2026.07.1)

### Large-catalogue and shared-file checks

On a disposable MariaDB catalogue of 250,000 publications, a page selected up to 24 item IDs before resolving individual files. Twelve requests returned usable acquisition feeds in 42 ms at the median and 140 ms at the 95th percentile on a Ryzen 5 5500 host. The fixture had 32 real, indexed EPUBs at the front of the catalogue and synthetic metadata rows behind them. A selective search for a fixture title took 43 ms at the median and 55 ms at the 95th percentile. Synthetic rows had no search-gram backfill. These figures describe a local test with Files stored on the same host.

A separate recipient test exposed exactly one selected EPUB. The OPDS file matched the source bytes. Its cover was accessible, while the other EPUB and owner-only route returned 404. Revoking the grant made the selected file and cover return 404 on their next requests.
