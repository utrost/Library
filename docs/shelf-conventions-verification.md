# Shelf filing convention verification

Epic #681 was tested locally using the development package built from `32fadd64`. Its SHA-256 was `f32cb2f846a5a777e230e6b2e1d24cf5c8b3a3ed8462dd1c1f04af85264b8b47`. The package contained 1,431,745 bytes of frontend assets. These checks used Nextcloud 34.0.4, disposable accounts and synthetic publications.

| Installed check | Observed result |
|---|---|
| Populated MariaDB upgrade from `0.6.3-rc.9` | The managed shelf retained its metadata and filename policies, book ID, source file ID, path and contents. It started with no assigned convention. Re-running the migration produced no further schema changes. The physical-schema comparison passed for all 79 tables. |
| Convention and filing services | The fiction example retained the period in `Le Guin, Ursula K.`. Tests exercised classifications, multivalued preferences, reserved names, stale edits, nested shelves, assignment changes, new arrivals, a custom location and explicit resumption. A two-way publisher edit reached the EPUB before it moved. |
| Desktop and mobile Chromium, SQLite | An administrator inserted a tag by keyboard, saw live valid and invalid previews, assigned a convention, applied it, resolved a collision and retried. A filtered catalogue move used one Move action. The checks included an ordinary account denied administrative access, a rejected request without a CSRF token, narrow layout and light/dark colour-scheme preferences. |
| Storage and recovery | An assigned read-only mount continued importing. An unavailable mount retained the exception and the source. Same-mount and writable cross-mount tests exercised companion OPFs, identity, lists, verified copies, restart, collision handling and cleanup retry. |
| Catalogue size, MariaDB | Apply returned in 100.35 ms on 100,000 synthetic catalogue rows. Two discovery calls plus idempotent request replays enrolled exactly 128 books in 112.90 ms. Removing the assignment stopped further discovery. This fixture measures queue admission and discovery only. |

## Physical rollout

The worker processed 1,024 actual EPUBs on a local MariaDB-backed shelf. Each run used 16 discovery pages. The fixture checked the final path and original Nextcloud file ID for every book.

| Run | Apply acknowledgement | Worker and outcome checks | Moved | Already filed |
|---|---:|---:|---:|---:|
| Initial rollout | 5.51 ms | 29.28 s | 32 | 992 |
| Repeat | 5.77 ms | 22.76 s | 0 | 1,024 |

Workers were invoked directly for these measurements. Normal background scheduling adds time before a worker begins.

## Shelf transfers after the original rollout

[#690](https://github.com/utrost/Library/pull/690) exercised single, selected and filtered transfers on disposable NC34, including a batch split across destination folders and a previously indexed book moved through Files. [#695](https://github.com/utrost/Library/pull/695) added the changed-file-ID case. Relinking across shelves applied the destination convention, while a same-shelf relink kept its custom path. [External-edit verification](managed-shelf-verification.md#external-edits-and-moved-books)

## Repeat the focused checks

Use a disposable instance with the packaged app installed. Set `LIBRARY_DISPOSABLE_FIXTURE=1` inside the container before invoking the PHP fixtures.

- Run `tests/integration/filing-conventions.php` for rendering, assignment and physical file assertions. Its `scale` argument uses actual EPUB files. For an upgrade, run `upgrade-seed` on the previous installation and `upgrade-check` in the same container after upgrading.
- Run `tests/integration/managed-shelf-scale.php convention` on disposable MariaDB for the 100,000-row admission check. Run this separately from concurrent rollout fixtures to measure an isolated worker.
- Copy `tests/integration/filing-conventions.php` to `/tmp/conventions.php` in the disposable container. Source its browser test environment and run `npx playwright test tests/gui/shelves/filing-conventions.spec.ts --project=desktop-chromium --project=mobile-chromium`.
- Run `scripts/smoke-filing.sh` with `LIBRARY_TEST_ARCHIVE` pointing to the package to repeat file transfer and worker recovery checks. Run `scripts/smoke-managed-shelf-storage.sh` after sourcing the disposable instance environment for read-only and outage checks.
