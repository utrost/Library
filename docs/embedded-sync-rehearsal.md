# Embedded sync rehearsal

## Test installation

The disposable Nextcloud 34.0.6 installation used PHP 8.5.13, MariaDB 11.8.10, Docker volumes on local ext4/NVMe storage and one historical worker. The shared host had an AMD Ryzen 5 5500, 12 logical CPUs and 62.7 GiB of RAM. Each worker invocation checkpoints after at most 500 steps and releases the worker lock between individual operations.

The test account contained 12,500 publications of each format. Original EPUBs were 898 bytes, PDFs 329 bytes, CBZs 310 bytes and CBRs 464 bytes. Within each format the original bytes were identical. Every book had an individually frozen catalogue revision and an edited publisher. Larger publications, remote storage and desktop client transfers have different costs. [Reproduction procedure](catalogue-file-sync-design.md#reproducing-the-mixed-format-workload)

## Verified milestones

| Operation | Measured result |
| --- | --- |
| Nextcloud Files discovery | 50,000 publications in 35 seconds |
| Library catalogue indexing | All 50,000 indexed; overlapping scans exposed the concurrent insert fixed in [#1019](https://github.com/utrost/Library/pull/1019). |
| Freeze IDs, changed fields and catalogue revisions | 9.257 seconds for 50,000 books |
| Interactive work during historical comparison | 1.770 seconds from an ordinary catalogue edit to verified embedded publisher; a separate folder scan indexed another book in 0.633 seconds. Both used the normal services on the same installation. |
| Read-only mount | One incident for 800 books, zero file writes while blocked, 800 verified embedded publishers after access returned. [Mount recovery](https://github.com/utrost/Library/pull/1015) |
| Worker restart | The first 4,500 worker steps used the earlier comparison implementation. Later processes resumed the original run ID and frozen selection with per-format timing enabled. |

### Release sample

The owner selected 15,000 already compared books for installation and an unchanged repeat. The original freeze covered 50,000. The test selected the first 3,750 ready items of each format in catalogue ID order. Stopping the original disposable application removed its temporary publication volume. Its database retained the frozen comparisons. All 15,000 fixture publications were reconstructed from their original inputs and matched their recorded SHA-256, path and Files revision before approval.

Four disjoint selections of 3,750 reuse those comparisons. The Library worker serializes installation on the disposable MariaDB instance with Redis file locking. The repeat freezes the same IDs and verifies the installed byte length, digest, Files ETag and modification time. The release issue records completed writes, retained bytes, elapsed time and repeat results. [Release measurements](https://github.com/utrost/Library/issues/997)

## Eight-book end-to-end control

Two books of each format completed comparison, approval, installation and the unchanged repeat. The harness read each stored file and compared its SHA-256, size, Files ETag and modification time against the installation manifest. It parsed embedded publishers once per distinct format and digest.

| Format | Books | Original bytes staged for comparison | Original bytes staged for installation | Installed bytes | Recovery bytes retained after installation |
| --- | ---: | ---: | ---: | ---: | ---: |
| EPUB | 2 | 1,796 | 1,796 | 1,866 | 1,796 |
| PDF | 2 | 658 | 658 | 2,204 | 658 |
| CBZ | 2 | 620 | 620 | 724 | 620 |
| CBR | 2 | 928 | 928 | 1,048 | 1,976 |

The unchanged repeat produced zero replacements and zero new recovery receipts. The CBR writer retained its candidate alongside its original. These are logical file bytes. The harness does not measure filesystem block traffic or client uploads.

The interactive save in this smaller control verified in 1.113 seconds and discovery took 0.300 seconds. Browser benchmarks measure a different interval, from a user action to its visible acknowledgement. [Browser benchmark program](https://github.com/utrost/Library/issues/936)
