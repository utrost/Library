# EPUB reader performance at 200 and 250,000 publications

On a disposable Nextcloud 34.0.6 installation, a warm illustrated first chapter was ready within 751 ms at the 95th percentile with 250,000 publications. The chapter and illustration opened zero source-book streams on warm requests. Five independently authenticated sessions opening the same cold chapter together needed one source stream.

The catalogue-size trials below used a 26,745-byte EPUB. Separate browser measurements cover individual documents from 200 MiB to 2 GiB, including first-page rendering, distant navigation and word search in the installed PDF viewer. [Large-document results](large-document-reading.md)

## Measurement

The budget set before the run was two seconds for a usable warm page at p95, 64 render-cache slots of 512 KiB plus headers, zero shelf jobs and zero source opens on cache hits. Library checks the current account, grant and file revision on every request. It keeps only successfully rendered chapters and requested illustrations. Each worker uses the same installation-private temporary directory on its host. The 32 text and 32 image slots have independent keys and a one-day freshness limit. Further books replace existing slots. Resources over 512 KiB are rendered on demand and bypass storage. A failed or interrupted cache write can be retried.

| Personal publications | Cold first paint p50 / p95 | Cold page ready p50 / p95 | Warm first paint p50 / p95 | Warm page ready p50 / p95 |
| ---: | ---: | ---: | ---: | ---: |
| 200 | 176 / 204 ms | 744 / 783 ms | 164 / 180 ms | 631 / 648 ms |
| 250,000 | 172 / 240 ms | 759 / 837 ms | 160 / 180 ms | 631 / 751 ms |

Each row used twelve cold/warm pairs on the same host, an AMD Ryzen 5 5500 with 12 logical CPUs and 62 GiB available to the OS. Each instance ran PHP 8.5.13 and MariaDB 11.8.10 in Docker. Chromium 153 used a 390 × 844 viewport on loopback. A cold trial used a fresh browser context and empty render slots. A warm trial revisited the same page in the same context. The OS page cache remained available throughout. First paint is the browser's first contentful paint. Page ready additionally requires active reader controls, decoded illustration and two animation frames. With twelve samples p95 is the slowest observed sample.

The fixture had 32 real local EPUB files. Additional rows had unique catalogue and file identities. The same 26,745-byte illustrated edition ([fixture at measurement time](https://github.com/utrost/Library/blob/29d7cd47e5ef51ce2b098c7cc9c3754ff714044b/tests/gui/fixtures/reader-epubs.py)) opened in both catalogues. The reader requested the first chapter and its single illustration, with zero speculative chapter requests. There was one source stream per cold resource. In a separate Linux syscall trace of each resource, libzip read 30,841 source bytes in three reads, including repeated bytes. Expanded entry data was 1,305 bytes for the chapter and 932 for the image. Warm requests read zero entry bytes. The rendered chapter occupied 583 bytes including its cache header. The chapter and image used two slots.

| Request | Cold SQL statements | Warm SQL statements | Observed PHP peak |
| --- | ---: | ---: | ---: |
| Chapter | 46 | 34 | 8 MiB |
| Illustration | 36 | 24 | 6–8 MiB |

Counts include Nextcloud's authorization and Files lookups from the app boot hook. Both catalogue sizes had the same counts. MariaDB resolved the publication and file row by primary key, estimating one row for each. The position lookup uses user, item and adapter. At the time of the chapter trials, only the real EPUBs had a text-search index. The independent OPDS trials below indexed the entire catalogue.

## Reproduce

1. Generate the illustrated EPUBs with `tests/gui/fixtures/reader-epubs.py`, tar the two files at archive root, and pass the archive as `LIBRARY_BOOK_FIXTURE_ARCHIVE` to `scripts/dev-lists-instance.sh start`. Set `NC_VERSION=34.0.6` and `LIBRARY_LISTS_DATABASE=mysql`. Use a separate disposable instance and work directory for each size.
2. Copy `scripts/performance/reader-catalogue-fixture.php` to the disposable container. Run it there as `www-data` with `LIBRARY_DISPOSABLE_FIXTURE=1` and argument `200` or `250000`. The two original files must be indexed before seeding. The script adds matching rows only for this fixture.
3. From the repository run `python3 scripts/performance/reader-profile.py "$container" "$result_dir"`. Source the matching disposable environment file for Playwright. Run `node scripts/performance/reader-cache-probe.cjs "$container" "$result_dir" run1`. Each run needs a fresh label. The probe verifies the cold, warm and concurrent stream counts, recording latency, bytes, memory, normalized query shapes and plans in the result directory. Keep the profiler key private.
4. Run `scripts/smoke-reader-journey.sh` to check permissions after warming the renderer, original file checksums and job counts. Stop the disposable instances with `scripts/dev-lists-instance.sh stop` using each instance's original environment.

## Continue reading on Home, Dashboard and Book details

A phone-width Chromium session requested each surface twelve times while signed in. The two catalogues used the same hardware, software versions and synthetic EPUB described above. The selected book held a Library passage and a KOReader checkpoint. Home and Book details timings include browser navigation until the activity card is visible. The other timings include the authenticated HTTP call and decoding its JSON response. Each series includes the initial visit. At twelve observations p95 is the slowest visit.

| Surface | 200 books p50 / p95 | 250,000 books p50 / p95 |
| --- | ---: | ---: |
| Home, activity card visible | 399 / 621 ms | 427 / 648 ms |
| Book details, KOReader place visible | 361 / 423 ms | 392 / 604 ms |
| Details sidebar data | 59 / 73 ms | 63 / 95 ms |
| KOReader checkpoint history | 50 / 53 ms | 54 / 59 ms |
| Dashboard widget data | 56 / 66 ms | 61 / 71 ms |

The sidebar made 42 SQL calls and KOReader history made 26 at both sizes, including Nextcloud access checks. The widget made 43 and 44 respectively. Before narrowing the recently added query, the 250,000-book Home and widget reached 1,647 and 1,204 ms p95. Home now selects a small ordered window through the owner/file index and uses the exhaustive query if that window has too few eligible books. The widget requests only its Continue reading row. Reading activity examines at most three times the requested card count in the account’s sparse state table and rechecks access before presentation. These measurements cover a loopback installation with two saved reader places. Network latency, many grants or unavailable storage will affect a real session.

After setting up the two catalogue fixtures, copy [the activity fixture](../scripts/performance/reading-activity-fixture.php) into each labelled disposable container. Run it as `www-data` with `LIBRARY_DISPOSABLE_FIXTURE=1` and the synthetic Reader-2 item ID. Install the same HTTP profiler and run [the activity probe](../scripts/performance/reading-activity-probe.cjs) with the container, private results directory, unique label and item ID.

## Authenticated OPDS browse and search

The same host served two disposable MariaDB catalogues with every search document indexed. They contained 5,987 and 8,387,606 three-character index entries respectively. The 32 real EPUBs at the front of each catalogue allowed the server to check access and return full acquisition links. Additional publications had unique file and catalogue rows. Two readable editions contained a rare word alongside a catalogue-wide word.

| First acquisition page | Entries | 200 books p50 / p95 | 250,000 books p50 / p95 | SQL calls at both sizes |
| --- | ---: | ---: | ---: | ---: |
| Browse | 24 | 61 / 924 ms | 50 / 706 ms | 78–79 |
| Common format word | 24 | 72 / 150 ms | 60 / 111 ms | 84 |
| Common folder name | 24 | 72 / 99 ms | 64 / 72 ms | 84 |
| Fixture title word | 24 | 70 / 89 ms | 58 / 66 ms | 84 |
| Common word plus rare word | 2 | 54 / 74 ms | 43 / 78 ms | 26 |
| Absent word | 0 | 46 / 79 ms | 38 / 54 ms | 18 |
| Common word plus absent word | 0 | 46 / 88 ms | 38 / 43 ms | 18 |

Each case used twelve complete authenticated HTTP responses over loopback, including the first request after deployment. The profiler captured SQL shapes and plans on the first observation. The largest PHP peak was 20 MiB on the first browse and 8–10 MiB on searches. These figures measure discovery through receipt of the Atom feed. Device rendering, the public network and third-party storage add their own costs.

Before the change, searching for the common format word hit 3,049 ms p95 on the large fixture. The common folder name reached 8,282 ms. The SQL plan grouped matching search entries across the account and sorted them before applying the page limit. Library now evaluates the normal catalogue filters on the next 96 publication IDs for a 24-book search. If there are too few matches, it continues beyond the last examined ID. For a common word combined with a rare or absent word, a bounded index probe finds a short posting list and uses it to narrow the full search. The rare-word query fell from 1,645 to 78 ms p95. Two identifiers on the same book produce one search result.

To reproduce, use the two catalogue fixtures above. Supply `--index-search` after the target size when running `reader-catalogue-fixture.php`. Install the HTTP profiler, source that instance’s test environment and run `node scripts/performance/opds-search-probe.mjs "$container" "$result_dir"`. The probe checks the index coverage and returned entry counts, then removes its temporary device registration and app password.

The separate [transfer fixture](../scripts/performance/opds-transfer-probe.py) verifies the exact editions across dense, sparse and late-only matches in 130 real EPUB files. It also checks Unicode search, a stream of 134,218,312 bytes, byte ranges, 26 selected grants and revocation. An inactive mount, an unusually large number of grants or a filter matching few early books can have a different cost from these fixtures.
