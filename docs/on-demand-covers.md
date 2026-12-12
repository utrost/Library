# On-demand book covers

Opening a catalogue page requests covers for cards near the viewport. Scrolling brings more cards into range. Each request resolves the owner's publication and checks access to its live file. A cached thumbnail can then be returned without opening the book. Concurrent misses for one book share a build lock. A file ETag change or a manual-cover edit invalidates that book's cached result on its next request.

Manual uploads take precedence. For EPUBs without a Nextcloud preview, Library checks the declared EPUB 2 or EPUB 3 cover image, the guide cover, the EPUB 3 cover landmark and finally the first spine document. A page wrapper can identify a single raster through HTML or SVG. Reading text, competing illustrations, malformed documents or entries beyond the archive and image limits can leave the book with an initials placeholder.

## Comic and EPUB covers on large archives

Library reads the selected ZIP member for CBZ and the package metadata and requested cover resources for EPUB. Seekable, authorized local ZIP files up to 2 GiB can be read in place. If storage requires a temporary copy, the source must fit the 256 MiB staging limit. ZIP directory and entry counts are checked before opening cover resources.

A non-solid RAR comic can supply a cover even if its entries declare more than 100 MiB of combined uncompressed data. The RAR reader caps entry count and listing bytes and extracts only the first naturally sorted supported image. The 100 MiB aggregate budget still applies to solid RAR covers, where extracting one page can require decoding earlier data, and to RAR metadata extraction. RAR and 7z retain their 256 MiB source limit. Archive covers have a separate 10 MiB image limit and decoded-dimension checks. Refreshing a book's cover reruns extraction on demand.

## PDF previews on Nextcloud 34

Nextcloud's ImaginaryPDF provider sends a PDF to an internal renderer when it needs a preview. The first page may be a title page. The provider respects the server's existing image preview file-size limit (50 MiB by default in 34.0.6). For readable, unencrypted local PDFs of 32 MiB and larger, Library first tries to extract page one from the already-authorized file handle and send just that page to the same configured renderer. Smaller or unsupported sources use Nextcloud’s normal preview path. When that path fails on a smaller local PDF, Library can still attempt page extraction. The original stays in place. The fallback handles sources up to 2 GiB and limits extraction to 48 MiB of source reads, 12 seconds and a 16 MiB single-page PDF (also subject to the server preview limit). An encrypted, malformed or over-budget page can keep its placeholder. Manual covers take priority and repeat requests reuse the regular Library thumbnail cache. Cold PDF requests share two render slots across Library users. Warm thumbnails and manual covers bypass the queue. A full queue or a transient renderer outage returns a retryable response without caching a missing cover. The renderer memory limit applies to decoded images and simultaneous requests, independently of the size of the PDF on disk. No backfill is required. The thumbnail budget in Library settings applies to Library's private copies. Nextcloud stores its own preview derivatives separately.

For Docker Compose, add the following service and network to the existing project. Append the network to the Nextcloud web and cron services' existing networks. The renderer needs no published ports or book-volume mounts.

~~~yaml
services:
  imaginary:
    image: ghcr.io/nextcloud-releases/aio-imaginary@sha256:b8aac484efe1542ef1312f1eb00e313ac36117329c4dfb56d8734c63f92a1620
    command: ["-concurrency", "2"]
    restart: unless-stopped
    mem_limit: 1536m
    memswap_limit: 1536m
    cpus: 2
    networks: [previews]

networks:
  previews:
    internal: true
~~~

The example reserves a 1.5 GiB ceiling for high-resolution scans and disables container swap. Size the renderer for the peak resident memory of representative concurrent cover requests. A compressed first-page file can be under 2 MiB while the renderer needs hundreds of MiB to decode it. Imaginary's `-concurrency` flag throttles request arrivals. Library's two render slots bound simultaneous cold PDF cover requests from Library. Other Nextcloud clients can also use the renderer.

1. Save the current preview settings and Compose configuration. Start the renderer and ensure the Nextcloud runtimes have joined its network.
2. Set `preview_imaginary_url` to `http://imaginary:9000`. Append `OC\Preview\ImaginaryPDF` to `enabledPreviewProviders`. If that setting was absent, explicitly retain the effective defaults for the installed server version. In stock 34.0.6 these are `MarkDown`, `TXT`, `OpenDocument`, `PNG`, `JPEG`, `GIF`, `BMP`, `XBitmap`, `Krita` and `WebP`, all under `OC\Preview`. Preserve any custom provider list and check the defaults again on server upgrades.
3. Open an in-limit PDF in the gallery. The first response should report `X-Library-Cover-Status: preview`. With the browser cache disabled, a second request should report `X-Library-Thumbnail-Cache: hit`. Only the cold render should reach the renderer's pipeline endpoint.
4. To roll back, restore the previous provider list and URL, including whether each was originally unset. Then detach the preview network and remove the renderer service from the project.

See the [Nextcloud server tuning guide](https://docs.nextcloud.com/server/stable/admin_manual/installation/server_tuning.html) and [Imaginary runtime options](https://github.com/h2non/imaginary#command-line-usage).

## PDF covers without a server renderer

In **Administration settings → Library**, enable **Generate missing PDF covers in the browser**, keep the thumbnail cache enabled and save. This works with the PDF.js already bundled with Library. It requires a signed-in browser with JavaScript, an accessible PDF and previews allowed by both Nextcloud and the file's mount.

Open a gallery and scroll to a PDF. Manual covers and successful server previews appear first. When neither supplies a cover, Library reads page one on demand for a visible card. Each tab handles one browser render at a time. Scrolling the card out of view or leaving the page cancels that work. Library stores the resulting JPEG in the owner's thumbnail cache. Later visits, including from another browser on the same account, reuse it after a file access and revision check. Source files and reading positions stay intact.

The browser requests at most 8 MiB of PDF ranges per attempt and has an 18-second rendering budget. Up to 64 MiB, the browser uses the reader's range endpoint. Above 64 MiB, PDF.js can require excessive memory even with range requests. For local PDFs up to 2 GiB, Library uses Python 3 and its bundled PDF parser on the Nextcloud host to extract a temporary single-page PDF. Only that page is sent to the browser. The extractor shares the server render slots and the 48 MiB source-read limit. Hosts without usable local extraction can retain a placeholder on large files. Storage that requires copying the source is eligible only up to 8 MiB. A small PDF with a complex first page can exceed the rendering budget. Encrypted, damaged or over-budget files can retain their initials. Open the book details to see the reason after a browser attempt, or upload a manual cover.

### Check an installation

Open an accessible PDF's detail page and copy the number after `details=`. In **Administration settings → Library**, enter that number and select **Test PDF covers**. This tests that one book, shows which rendering path supplied its thumbnail, and can populate its normal cache entry. For server rendering, start with one simultaneous render on a memory-constrained host and test representative scans before selecting two. The setting controls Library's PDF requests across users. A gallery visit and the admin test both leave catalogue jobs untouched.
