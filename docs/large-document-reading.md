# Reading books from 200 MiB to 2 GiB

The native reader can now open a 2 GiB reflowable EPUB on a supported read-only Local mount. In Chromium, its first illustrated chapter was readable in **1.42 s**, and chapter 231 in **0.79 s** on a local connection. A cold jump read **266,368 bytes** from the archive, including the requested illustration. A cached jump opened **zero source streams**. The first page of a text PDF of the same size failed in Chromium after the Files viewer downloaded the document. Firefox could display that same PDF.

This benchmark used the Nextcloud Files PDF viewer. Library now has a native fixed-page reader with separate PDF range and memory measurements. [Native PDF results](fixed-page-reader.md#disposable-measurements)

## Browser results

Each cell gives the baseline followed by the candidate, in seconds. These are cold medians over three independent local opens and jumps unless indicated. Find starts after the first page is readable. “Size limit” means the native EPUB reader returned HTTP 422.

| Document | Size | First readable page | Readable page or chapter 231 | Find the word on page 231 |
| --- | ---: | ---: | ---: | --- |
| EPUB | 200 MiB | 0.75 → 0.96 | 0.47 → 0.53 | Current chapter only |
| EPUB | 512 MiB | Size limit → 0.89 | Unavailable → 0.56 | Current chapter only |
| EPUB | 1 GiB | Size limit → 1.40 | Unavailable → 0.68 | Current chapter only |
| EPUB | 2 GiB | Size limit → 1.42 | Unavailable → 0.79 | Current chapter only |
| Text PDF | 200 MiB | 3.64 → 3.76 | 0.17 → 0.21 | 0.87 → 0.89 |
| Text PDF | 512 MiB | 6.32 → 5.28 | 0.13 → 0.19 | 0.94 → 0.87 |
| Text PDF | 1 GiB | 8.07 → 7.92 | 0.23 → 0.20 | 0.94 → 0.88 |
| Text PDF | 2 GiB | Viewer error → viewer error | Unavailable | Unavailable |

Both builds used the same Files PDF Viewer 7.0.1. PDF timing differences reflect run-to-run variation on a shared host. Baseline size rejections at 512 MiB and 1 GiB have two trials each. Text PDF Find has two trials per size and build, except the three baseline 200 MiB trials. The early 2 GiB Chromium baseline hit the 60 s display timeout even after PDF.js had logged its error. A repeat with explicit error detection recorded the failure in 14.05 s (two trials). The candidate reported it in 12.27 s (three jump trials). The browser never displayed a first page in these cases. The CSV includes individual timings, outcomes, partial bytes on timeouts, memory and HTTP counters. [Browser samples](benchmarks/large-reader-samples.csv)

| EPUB size | Warm first chapter, local | Warm chapter 231, local | Cold chapter 231, 20 Mbit/s and 40 ms |
| --- | ---: | ---: | ---: |
| 200 MiB | 1.06 s | 0.61 s | 0.50 s |
| 512 MiB | 1.06 s | 0.61 s | 0.62 s |
| 1 GiB | 1.30 s | 0.66 s | 0.73 s |
| 2 GiB | 0.81 s | 0.48 s | 0.50 s |

Local warm medians use three paired revisits. The throttled medians use two fresh sessions at each size. Text and the decoded reference illustration were visible within two seconds in all 12 cold local first-page trials and all 12 cold local distant jumps. Illustration size still matters. Chapter 230 of the 2 GiB fixture includes an 8.05 MiB image. On the limited connection it took **3.93 s** to display cold and **3.91 s** warm. Images above the 512 KiB render-cache limit are served on demand.

## Cold source storage

A second local run evicted just the synthetic source file from Linux’s page cache and verified zero resident pages before each cold catalogue click. This isolates what happens when the source bytes have to come from storage. Each row gives the median of three independent cold/warm pairs. Residency was measured again after the warm revisit and distant jump.

| Source | Cold open | Cold jump to 231 | Warm reopen | Source resident after the pair |
| --- | ---: | ---: | ---: | ---: |
| 200 MiB EPUB | 0.78 s | 0.48 s | 0.76 s | 212 KiB |
| 2 GiB EPUB | 0.77 s | 0.48 s | 0.75 s | 208 KiB |
| 200 MiB text PDF | 3.88 s | 0.20 s | 3.70 s | 200 MiB |
| 1 GiB text PDF | 8.09 s | 0.23 s | 7.63 s | 1 GiB |

Resident pages include kernel readahead and count each page once. The syscall measurements below separately include repeated reads. [Individual cold-storage samples](benchmarks/large-reader-storage-cold.csv)

## What happens near the PDF size boundary

| Browser and text PDF | First readable page | Jump to page 231 | Find and highlight | Cold samples |
| --- | ---: | ---: | ---: | --- |
| Chromium 153, 2,000,000,000 bytes | 15.96 s | 0.34 s | Unmeasured | 2 jumps |
| Chromium 153, 2,147,483,647 bytes | Allocation error after 10.97 s | Unavailable | Unavailable | 2 opens |
| Chromium 153, 2,147,483,648 bytes | Allocation error after 12.27 s | Unavailable | Unavailable | 3 opens |
| Firefox 155, 2,147,483,648 bytes | 11.27 s | 0.18 s | 0.49 s | 2 jumps, 2 searches |

Firefox read the full 2,147,483,648 source bytes on each cold open. Jump and Find each read zero additional DAV bytes. The browser and document structure matter when estimating whether a particular large PDF will open. The Chromium boundary trials establish the behavior of these files and browser versions. [Individual timings and server counters](benchmarks/large-reader-samples.csv)

## Which bytes move

**EPUB.** The server seeks within the authorized archive. On the 2 GiB fixture, a cold request for chapter 231 read 139,328 bytes, and its illustration read 127,040 bytes. That pair used about 18 KiB of browser traffic. The equivalent pair at chapter one read 139,328 and 122,944 bytes. The separately traced PHP processes peaked at 26 MiB for each reference resource and 38 MiB when serving the 8.05 MiB illustration. The browser does not download the archive to jump. Reopening cached chapters still verifies the account, file and revision. [Source bytes and read counts for every size](benchmarks/large-reader-source-reads.csv)

Across all four EPUB sizes and both link speeds, 20 cold opens and 20 cold jumps each opened the archive twice, once for the chapter and once for the illustration. All 40 paired warm operations opened zero source streams. The server recorded zero source-copy bytes. A separate 100 ms sampler ran during a 2 GiB EPUB and 1 GiB PDF open, jump and reopen. Across 413 samples it found zero bytes in Library source staging and Nextcloud temporary files matching `oc_tmp*`. Library’s rendered chapter and image cache reached 14,626 bytes.

**Remote EPUB control.** A second disposable Nextcloud served the same sources through a read-only WebDAV path to the reader. The authorized 2 GiB file triggered two metadata requests and zero content GETs before the reader returned its size refusal. On a 200 MiB file the reader could stage the source. Reading chapter one and chapter 231 in separate uncached server calls took 1.16 s each on the local container network. Each call made one full DAV GET, staged 209,715,200 bytes and removed the temporary file when it returned. These timings exclude the browser and the chapter illustrations.

**PDF.** Library redirects the catalogue Open action to the file ID. Nextcloud Files opens its PDF Viewer iframe, which issues an authenticated WebDAV GET. Without an advertised range capability, Chromium received a full HTTP 200 response every time it successfully opened the reference PDF, including warm revisits. Moving to page 231 then needed zero additional PDF bytes. On a 20 Mbit/s connection with 40 ms latency, all four sizes timed out before the first page at 60 s, after receiving 133–138 million PDF response bytes per candidate trial. The browser therefore never reached the jump. Chromium’s largest individual renderer peaked around 2.7 GiB during a 1 GiB cold or warm PDF read.

On the tested server, an explicit request for the final 32 bytes returned a correct HTTP 206 response. The ordinary DAV response omitted `Accept-Ranges: bytes`. PDF.js checks that header before enabling range requests. A disposable control advertised it only for tagged synthetic PDFs. Chromium then rendered the 200 MiB, 512 MiB and 1 GiB reference PDFs in 15–16 s on the limited link and jumped in 0.21–0.29 s (two cold trials each). The 200 MiB open issued a median of 256 partial requests. The exact 2 GiB document still hit the Chromium allocation error. These are diagnostic results. The deployment changes only Library’s EPUB reader. [PDF.js range negotiation](https://github.com/mozilla/pdf.js/blob/v5.7.284/src/display/network_utils.js)

A second disposable control also disabled streaming and automatic prefetch in PDF.js. At 200 MiB its cold open fetched about 17.2 million PDF bytes in 16.34 s. At 1 GiB it fetched about 17.1 million in 17.09 s (two trials each). One 200 MiB warm open timed out after 60 s. Chromium still rejected the 2 GiB document before rendering. With those same on-demand options, the first page was available to start Find on the limited link. All four searches for the distant word timed out after 60 s. During Find alone, the viewer fetched 108–126 million additional PDF response bytes at 200 MiB and 140–141 million at 1 GiB. Fast page jumps on a range-capable connection do not imply fast whole-document search.

**Search.** Browser Find in the native EPUB reader operates on the open chapter. A word present only in chapter 231 is absent from the first chapter and becomes findable after jumping. PDF Find highlights that word on text PDFs once the viewer is open. From the catalogue click through the highlighted match, Chromium’s cold medians were **4.57 s** at 200 MiB, **5.93 s** at 512 MiB and **8.19 s** at 1 GiB. Each search used zero additional PDF bytes after opening. Firefox required **11.77 s** from click through highlight at 2 GiB (two cold searches per size and browser). A 200 MiB image-only PDF completed Find with no match. Firefox also completed Find with no match on the 2 GiB image-only PDF (two cold and two warm searches). The viewer has no text to search in these fixtures. Whole-book EPUB search and OCR have no latency figure here.

## Measurement method

The disposable environment used Nextcloud 34.0.6, MariaDB and a read-only Local external mount. The fixtures have 256 illustrated chapters or pages. Page 231 is near 90% and contains a unique searchable word in the text fixtures. The opening and target illustrations have the same size at every document size. Other pages contain real raster data interleaved with the text. The PDFs have a conventional cross-reference table at the end. PDF layout, artwork, client memory and storage can change these results.

Playwright starts from a rendered catalogue row and activates its real Open link. EPUB readiness requires the expected heading, a decoded visible illustration and two animation frames. PDF readiness requires the requested page number, its rendered canvas and two frames. Search requires the selected highlight on the distant page. Each operation has a 60 s budget. A fresh browser context and cleared Library render cache define a cold pair. A second page in the same context defines a warm revisit. The host filesystem cache was shared. Runs included other workload on the same host, and small sample counts support medians rather than percentiles.

Chromium DevTools supplies per-operation encoded HTTP bytes, including bytes received before a timeout. The PDF subset includes protocol overhead. Server stream filters count logical DAV source bytes in timed windows, and syscall tracing counts native EPUB reads against just the authorized fixture. These measurements do not measure physical disk-cache misses. PHP peaks come from tagged requests, and browser RSS samples the largest individual Chromium renderer every 250 ms. A blank sample means the counter was unavailable. The browser harness never records book contents or credentials in the shareable CSV.

## Reproduce

From a Library checkout with its ordinary development dependencies and Playwright installed, use an empty fixture directory with at least 16 GiB free. The generator creates the source documents before timing. Use a distinct instance prefix and work directory for each build.

```bash
export NC_VERSION=34.0.6 LIBRARY_LISTS_DATABASE=mysql
export LIBRARY_LISTS_PREFIX=library-bigread
export LIBRARY_LISTS_WORK_DIR="$(mktemp -d)"
export LIBRARY_READER_FIXTURE_DIR="$(mktemp -d)"
chmod 0755 "$LIBRARY_READER_FIXTURE_DIR"
python3 scripts/performance/large-reader-fixtures.py "$LIBRARY_READER_FIXTURE_DIR" 200 512 1024 2048 --boundary-pdfs
chmod 0644 "$LIBRARY_READER_FIXTURE_DIR"/*
bash scripts/dev-lists-instance.sh start
source "$LIBRARY_LISTS_WORK_DIR/$NC_VERSION.env"
rt="$LIBRARY_LISTS_CONTAINER"
bash scripts/performance/large-reader-site.sh "$rt"
python3 scripts/performance/large-reader-profile.py "$rt"
node scripts/performance/large-reader-probe.cjs "$rt" "$LIBRARY_LISTS_WORK_DIR/samples.jsonl" measured Atlas-2048 jump local 3
node scripts/performance/large-reader-probe.cjs "$rt" "$LIBRARY_LISTS_WORK_DIR/samples.jsonl" measured Text-200 find local 2
node scripts/performance/large-reader-probe.cjs "$rt" "$LIBRARY_LISTS_WORK_DIR/samples.jsonl" measured Text-2048 jump limited 1
docker exec "$rt" cat /tmp/library-large-reader.jsonl > "$LIBRARY_LISTS_WORK_DIR/server.jsonl"
python3 scripts/performance/large-reader-report.py "$LIBRARY_LISTS_WORK_DIR/results.csv" --run candidate "$LIBRARY_LISTS_WORK_DIR/samples.jsonl" "$LIBRARY_LISTS_WORK_DIR/server.jsonl"
```

Install or enable Files PDF Viewer 7.0.1 in the disposable site before PDF trials. Use the same viewer and fixture checksums for both builds. Set `LIBRARY_BENCH_BROWSER=firefox` for the local Firefox PDF comparison. For the diagnostic response-header experiment, run the disposable profiler with `--advertise-fixture-ranges` and give the browser probe a label starting with `rangeab-`. Add `LIBRARY_BENCH_PDF_DEMAND=1` to test PDF.js with streaming and background prefetch disabled as well. Those settings apply only to the fixture browser context.

The probe stops a cold/warm pair when the book cannot open. No jump or search time is imputed to a failed open.

For the cold-storage control on Linux, run `python3 scripts/performance/large-reader-residency.py "$LIBRARY_READER_FIXTURE_DIR/Atlas-2048.epub" --evict` before each single-pair trial. It must report zero. Repeat without `--evict` immediately after the pair to count resident bytes. Use separate fixture files or run these controls sequentially so other readers cannot repopulate the same file during a trial.

For raw EPUB source I/O, install `strace` in the disposable container, then run the following for the desired size, chapter and resource. Sum successful read return values on the fixture file. Stop the disposable site after measuring.

```bash
docker cp scripts/performance/large-reader-io.php "$rt:/tmp/large-reader-io.php"
docker exec "$rt" chmod 0644 /tmp/large-reader-io.php
docker exec -u www-data -e LIBRARY_DISPOSABLE_FIXTURE=1 "$rt" strace -qq -yy -s 0 \
  -e trace=read,pread64,readv,preadv,lseek -P /mnt/library-reader-fixtures/Atlas-2048.epub \
  php /tmp/large-reader-io.php 2048 231 chapter
bash scripts/dev-lists-instance.sh stop
```
