# Release process

## 0.6.5 stable

This upgrade adds a database migration for metadata quality findings. Back up the database, configuration, installed app, Library appdata and original files together before upgrading. Restore the matching set for rollback. [Signed archive and verification record](https://github.com/utrost/Library/releases/tag/v0.6.5)

## 0.6.4 stable

This release includes database migrations. Back up the database, configuration, installed app, Library appdata and original files together before upgrading. Restore the matching set for rollback. [Signed archive and verification record](https://github.com/utrost/Library/releases/tag/v0.6.4)

## 0.6.3 stable

Upgrading from 0.6.2 adds managed shelf sync state and filing conventions. Existing shelves keep their settings. Before upgrading, back up the database, configuration, Library appdata and original files together. Restore the matching backup set for a rollback. [Signed archive and verification record](https://github.com/utrost/Library/releases/tag/v0.6.3) · [Shelf sync guide](docs/managed-shelves.md)

## 0.6.2 stable

This patch adds an index on filing rows so the catalogue can retrieve move status for the displayed books. Before upgrading, back up the database, configuration, installed app, Library appdata and original files together. Restore the matching backup to roll back. [Signed release and verification record](https://github.com/utrost/Library/releases/tag/v0.6.2)

## 0.6.1 stable

This patch adds two catalogue search index tables for phrase, title and author matching. Back up the database, configuration, installed app, Library appdata and original files together before upgrading. Restore the matching backup to roll back. [Signed release and verification record](https://github.com/utrost/Library/releases/tag/v0.6.1)

## 0.6.0 stable

This release adds curated subject topics and catalogue indexes. Readers who used the former instance Google Books key must configure a personal key in Library settings to continue using Google Books. Back up the database, configuration, installed app, Library appdata and original files together before upgrading. Rollback requires the matching backup. [Release downloads and signed-package verification](https://github.com/utrost/Library/releases/tag/v0.6.0)

## 0.5.2 stable

This release adds database fields for shelf lookups and OCR return processing. Back up the database, configuration, installed app, Library appdata and original files together before upgrading. Rollback requires the matching backup. [Release downloads and signed-package verification](https://github.com/utrost/Library/releases/tag/v0.5.2)

## 0.5.1 stable

This patch includes database migrations for recipient preferences, folder-scoped scans and Local file reconciliation. Back up the database, configuration, installed app, Library appdata and source files before upgrading. Rollback requires the matching backup. [Release downloads and signed-package verification](https://github.com/utrost/Library/releases/tag/v0.5.1)

## 0.5.0 stable

Back up the database, configuration, installed app and Library appdata together before upgrading from 0.3.0 or a release candidate. Keep your source files in the backup set. Rollback requires the matching backup. The regular GitHub release includes the signed archive, checksum, signature, SPDX inventory, provenance and exact-package verification record. [Release downloads](https://github.com/utrost/Library/releases/tag/v0.5.0)

## 0.5.0-rc.4 GitHub candidate

RC4 uses the same database migrations as RC3. Before testing an upgrade, back up the database, configuration, installed app and Library appdata together. The release includes the signed archive, checksum, detached signature, software inventory, provenance and verification record. [RC4 downloads](https://github.com/utrost/Library/releases/tag/v0.5.0-rc.4)

## Build and certify 0.5.0-rc.3

Build from a clean checkout of the merged release commit with the project Node/npm toolchain and Python test dependencies. Set the registered signing certificate and key paths as described below. Run the full release builder:

```bash
bash scripts/package-release.sh --signed
bash scripts/audit-release-package.sh 0.5.0-rc.3 --require-signature
```

Both builders install locked dependencies and check the rebuilt frontend against the commit. The archive audit verifies the embedded DOMPurify version, the runtime SHA-256, the lockfile and SPDX digests, and the archive digest recorded in provenance. If the build reports stale assets, review and commit the regenerated assets, then rebuild from that commit.

For the installed matrix, put the published 0.3.0, 0.5.0-rc.1 and 0.5.0-rc.2 archives and their adjacent checksums in one directory. Supply the newly signed archive, that directory and a fresh evidence path:

```bash
bash scripts/performance/rc3-package-matrix.sh \
  dist/library-0.5.0-rc.3.tar.gz /path/to/baselines /path/to/rc3-matrix-evidence
```

Each fresh or upgrade case uses disposable Nextcloud and database containers. Upgrade fixtures seed a real EPUB, catalogue correction and reading list, plus a reading checkpoint and naming/file-sync jobs when available on the baseline. The verifier checks the source bytes and retained state, then advances the pending sync and naming rule. Each install serves and verifies the versioned catalogue JavaScript over HTTP. The matrix records each case and its archive digest. Run the installed browser journeys with `scripts/performance/compatibility-matrix.sh` and recovery with `scripts/performance/smoke-interrupted-upgrade.sh` using the same signed candidate, a 40-book fixture and the Store baseline. The recovery rehearsal restarts after replacing the app, verifies the upgraded catalogue, restores the matching baseline code, SQLite database, configuration, appdata and original files, and checks their contents before returning to service. Attach the results to [the release checklist](https://github.com/utrost/Library/issues/406) before Store promotion.


**0.5.0-rc.2** adds magazine issue and naming-rule review, queued metadata writes, on-demand PDF covers and shelf folder browsing. Upgrading from RC1 applies three database migrations for magazine metadata, naming rules and file-sync jobs. Before upgrading, back up the database, configuration, installed app and Library appdata together. Roll back by restoring the matching backup set. The checksum, detached signature, SBOM, build provenance and exact-package verification record accompany the [signed candidate](https://github.com/utrost/Library/releases/tag/v0.5.0-rc.2).

**0.4.0-rc.2** includes the large external-shelf scan fix, on-demand cover recovery, CBR indexing and book-detail improvements. It uses the RC1 database schema. PDF previews require a configured Nextcloud provider. For RAR and 7z comic covers, use the [comic image recipe](docker/comic-archives/Dockerfile) for web and cron. Back up the database, configuration, Library appdata and installed app together before upgrading. Build from the clean release commit with the prerelease signing procedure below.

**0.4.0-rc.1** is the first 0.4 GitHub release candidate. It carries forward alpha.11 with new versioned frontend assets. Before upgrading, back up the database, configuration, Library appdata and installed app together. Use the signed archive attached to the [RC release](https://github.com/utrost/Library/releases/tag/v0.4.0-rc.1). Its verification record accompanies the archive. To reproduce the package, build the assets, check out the clean release commit and run `bash scripts/package-development.sh` with the signing variables documented below.

**0.4.0-alpha.11 development prerelease.** This signed GitHub build includes catalogue re-filing, embedded EPUB/PDF metadata extraction and reviewed provider enrichment. Its additive migration adds provider usage, book history and pending file writes, and migrates an existing Google Books key into sensitive app configuration. Back up the database, configuration, appdata and installed app together before upgrading. The [implementation record](docs/provider-enrichment-design.md) covers the focused Nextcloud 34 checks and field-level write restrictions. [Release downloads](https://github.com/utrost/Library/releases/tag/v0.4.0-alpha.11)

**0.3.0 stable release.** The accepted RC3 functionality is unchanged. The exact signed package from sanitized public main passed NC33–35 fresh-install and populated-upgrade certification across SQLite, MariaDB and PostgreSQL. It is published as a [regular GitHub release](https://github.com/utrost/Library/releases/tag/v0.3.0) and appears in the [Nextcloud App Store Stable channel](https://apps.nextcloud.com/apps/library) for NC33–35. A fresh NC34 installation through the normal Store feed passed, and RC3 was removed from the Store; see [release verification](docs/release-verification.md). RC3 evidence remains historical.

The disposable CI GUI rehearsal uses a temporary test certificate and still runs the standard signed-package audit. Only the archive signed with the registered release certificate may be published.

**0.3.0-rc.3 is the published replacement prerelease.** RC1 was withdrawn after the privacy rewrite. RC2 passed compatibility checks but failed the large-catalogue search target and was never published. RC3 includes the search fix and passed exact-package certification. See the [release verification record](docs/release-verification.md).

Earlier alpha.38 passed 79 browser journeys and introduced additive migrations for deletion markers and file worklists; see its deployment record.

**Earlier checkpoint: 0.3.0-alpha.36.** The mixed filename/path worklist supports one pattern per file and one reviewed Apply. See the alpha.36 verification record.

Earlier checkpoint: signed **0.3.0-alpha.34** was deployed on developer NC34. All eight final UX findings are addressed: readable errors, stable profile searches and Back navigation, consistent filter keyboards, clear mobile headers, shared view controls, terminology, language cleanup and page framing. Required CI passed, including **77 browser journeys**. Integrity is clean and the catalogue at that checkpoint contained **the existing catalogue books**. No database migration. See the alpha.34 verification and deployment record and human acceptance **H03-26**.

Prior checkpoint: alpha.32 introduced the first UI consistency pass. Its verification record is retained as historical evidence.

Alpha.31 introduced confirmed book-file deletion with shared-OPF protection and empty-folder cleanup, retained in alpha.32. Historical verification: alpha.31 record.

Alpha.30 adds a shared compact browser for Authors, Series and Genres, with displayed-name sorting, bounded book previews and genre pagination. One additive index supports ordering; no author identities or book values change. Alpha.30 is a historical browser checkpoint; its features are retained in alpha.32. Verification and deployment status: alpha.30 record.

Alpha.29 fixes selective content-search performance and surname searches in the **Author** filter. See the search verification record. The alpha.29 search verification is historical and remains covered by alpha.30 regression checks; that search change required no migration.

Alpha.28 added direct destination-author typeahead for merge/reassign, starting after three letters and offering creation after an empty search. See the alpha.28 verification record. That deployment is historical.

Historical editor checkpoint **0.3.0-alpha.33** consolidates book navigation on the current editor. Owned legacy bookmarks redirect with validated return context and feedback; author/series/conflict links open the editor directly. Metadata status uses the existing presenter and saved canonical authors, with normalized scanner attention in the editor. The three bottom disclosures are Metadata status, Imported metadata and scan suggestions, and File metadata. The unused legacy editor bundle remains excluded from packaging; the frontend size budget is unchanged. Alpha.30 adds the author display-name index.

The alpha.33 verification and deployment record tracks that historical checkpoint. The exact signed NC33–35 fresh/upgrade matrix is complete, and the owner accepted the RC on 2026-10-29. The owner chose 0.3 as the first App Store release; the 0.2 archive remains an upgrade baseline. Historical baselines below remain preserved.

Current publication status: `0.3.0` is public on GitHub and in the Store Stable column. The Store accepted the signed archive with `nightly: false`; after the all-apps feed refreshed, a clean NC34 `occ app:install` selected stable 0.3.0 with clean integrity. RC3 was then removed from the Store while its GitHub prerelease remains available as history. GitHub-owned pull-request refs and cached old commit views still need a [GitHub Support cleanup](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/removing-sensitive-data-from-a-repository).

## Preserved 0.2 beta release baseline

The preserved release baseline is `0.2.0-beta.3`, signed, previously deployed on developer Nextcloud 34.0.3 and [published as a GitHub prerelease](https://github.com/utrost/Library/releases/tag/v0.2.0-beta.3). All six NC33–35 fresh/upgrade cases passed, including 210 final main Playwright tests; hosted CI passed. Download and screenshot URLs were verified. The beta.3 report records exact checksums, initial timeout failures and successful reruns. Handoff instructions are in `dist/app-store-handoff-beta3/README.txt`. The beta.1 and beta.2 signed archives are preserved unchanged.

**Historical evidence below is not the current checklist.** Earlier references to pending signing, fresh installation or beta.1 publication describe those earlier checkpoints. Use the current report and [readiness checklist](docs/app-store-readiness.md) for outstanding work.

Build with `NEXTCLOUD_SIGNING_PRIVATE_KEY` and `NEXTCLOUD_SIGNING_CERTIFICATE` pointing to the existing files outside this repository:

```sh
npm run package:release -- --signed
bash scripts/sign-app-store.sh dist/library-0.2.0-beta.3.tar.gz /tmp/library-app-store-handoff
LIBRARY_TEST_ARCHIVE="$PWD/dist/library-0.2.0-beta.3.tar.gz" REQUIRE_INTEGRITY=1 \
  EVIDENCE_DIR=/tmp/library-beta1-upgrade bash scripts/performance/compatibility-matrix.sh
LIBRARY_TEST_ARCHIVE="$PWD/dist/library-0.2.0-beta.3.tar.gz" REQUIRE_INTEGRITY=1 \
  INSTALL_MODE=fresh EVIDENCE_DIR=/tmp/library-beta1-fresh bash scripts/performance/compatibility-matrix.sh
```

The matrix uses the same 40-book English Gutenberg archive for both modes. It fails on installed signature errors, service-check failures, browser failures or cleanup failures. Do not rebuild or modify the accepted archive before upload. The `.tar.gz.sig` is the detached App Store signature; the private handoff directory contains the separate registration proof and public certificate. Never upload the private key.

## Alpha.171 unsigned package candidate — deployed private test instance

The requested `0.1.0-beta.1` candidate must be built, signed and audited before App Store submission. Checksum verification is part of the package/deploy workflow.

`0.1.0-alpha.174` is an unsigned packaged alpha candidate currently deployed on the private Nextcloud 34 test instance. It adds bounded server-backed Home and Shelves payloads, lazy shelf navigation, additive catalogue facets/filters and list refinements. Its identifier spine stores display ISBN/ISSN values, supports normalized exact search and keeps catalogue rows distinct across identifier joins. OPF sidecars follow documented suppression and precedence rules. Settings operations are asynchronous; scan status includes root publication counts, cooperative cancellation, heartbeat/current-path progress, and non-destructive stale-job reporting. Metadata-error TSV exports neutralize spreadsheet formulas, and public scanner/parser/import/job diagnostics use bounded safe messages plus `libdiag-...` correlation IDs instead of raw exception text. Accessibility-tree automation is not screen-reader testing, and manual AT testing remains pending. Package identity, installation, deployment, exact-package browser evidence, and safe-diagnostic live reflection are current for the unsigned private-test package; signing/App Store submission remains pending.

## Alpha.165 legacy server-rendered localization coverage

`0.1.0-alpha.165` completes localization of personal Settings, batch metadata
preview/apply, and the full PHP item-detail/edit surface. The fail-closed inventory
now covers PHP and Vue visible copy, accessibility attributes, catalogue freshness,
placeholders, and plural form counts. Server-rendered roots carry Nextcloud-resolved
language and direction. German and Arabic terminology coverage is broader; this is
not a claim of native-speaker fluency.

Final alpha.165 verification: the full local gate passed 828 Python tests, 161
Vitest tests, translation inventory with 568 keys and 127 semantic sentinels, and
the focused runtime, production-build, module-closure, and Markdown-link gates. The
legacy keyboard gate now records complete real-CDP Tab traversal page-side with
exact sequential, settled N+1 paired dispatch and fail-closed snapshot/exit/order
evidence. A temporary empty fixed 1x1 test-only focus sentinel is inserted as the
surface's next sibling before the root snapshot and traversal. The real CDP N+1 Tab
must focus that outside-root sentinel, proving deterministic exit and trap freedom;
recorder cleanup removes it even on failure, and it is never part of the root
snapshot. The static comparison snapshot uses native `tabIndex`, rendered/ancestor
state, closed-details semantics, and native radio grouping; clipped-but-tabbable
controls remain in sequence with separate accessibility evidence, while positive
tabindex remains rejected. Browser-chrome exit is no longer accepted as controlling
evidence. Inspect-core now emits
capped, key-allowlisted numeric overflow diagnostics on every row without text,
URLs, form values, HTML, data attributes, or token contents. Hidden/no-box descendants
and intrinsic child width contained by the child's own clipping box are excluded;
actual root/viewport crossings and propagated ancestor overflow remain reported.
The fifth live result proved the expected keyboard population on every row:
Settings 42/42, detail 25/25, and batch 3/3. Its browser-chrome exit observations
are now non-controlling historical diagnostics. The former mutation observer
incorrectly failed every row after observing ordinary focus styling or the recorder's
temporary root focus setup. Collection now recomputes the native sequential snapshot
and compares connected element identities, order, and eligibility-affecting properties;
regressions prove class/focus styling is ignored while hidden, disabled, tabindex,
href, details, radio, order, and disconnection changes fail closed.

The live overflow offenders drove a narrow logical-property mobile fix: the detail
hero stacks, action/workflow/form children can shrink and wrap, cover override input
is bounded, metadata and German Settings definition lists use bounded one-column
tracks, and provenance tables are contained by their deliberate inline scroll
wrapper. No root/document overflow clipping is used. The live matrix now includes
320 and 390 CSS-pixel mobile widths for both LTR German and RTL Arabic. The gate
retains 30-second keyboard plus 35-second navigation phase timeouts and split
10-second core/form/geometry inspections. Each row still inspects before keyboard
traversal and attaches post-keyboard fatal/network events without another renderer
evaluation. The catalogue and legacy geometry gates now measure explicitly identified,
exactly translated real controls and require actual wrapping without clipping only
for row specifications whose `expectWrap` contract names that viewport. One-line
desktop fits and short German/Arabic controls remain valid when unclipped; narrow
German legacy controls and the naturally long Arabic catalogue summary retain genuine
two-line Range-rect proof. Keyboard traversal passed with 42 targets plus N+1 exit
for Settings, 3 plus N+1 for batch preview, and 25 plus N+1 for full details on every
applicable row.

Every configured legacy width is now controlling: each surface row requires its
own overflow result, with exactly six rows at 1280, six at 390, and six at 320 CSS
pixels (twelve mobile rows total). Mutation coverage proves a single otherwise-valid
320 row with overflow disabled fails its surface marker, the mobile marker, and the
final aggregate. Both legacy and catalogue long-string probes now measure the exact
visible text nodes with `Range.getClientRects()`, cluster line tops within 1.5 pixels,
cap emitted counts at 64, and require at least two rendered text lines. Containing
labels exclude nested input/select/textarea/button content. Executable DOM regressions
reject padded single-line buttons, stacked label/control layouts, absent/nontext
nodes, and accept genuine two-line text while the existing translation, association,
natural-control, white-space, and clipping contracts remain controlling.

Final controlling alpha.165 package evidence:

- The exact reproducible archive has SHA-256
  `a100044ea8e4ca1e70174f504b4052367556d65d07cb069d14fa472b9a16a0bc`, is
  377564 bytes, contains 102 entries, and carries 807361 frontend bytes. Its
  package audit reported zero dependency vulnerabilities.
- Exact-package verification, installation, enablement, and the complete release
  workflow exited 0 and ended with `release_package_smoke_ok=true`.
- All six German/Arabic Settings, batch, and details markers were true at each of
  1280, 390, and 320 CSS pixels. Desktop and mobile no-overflow, safe-form, locale
  restoration, and `browser_smoke_ok` checks were true; `browser_console_errors=0`.
- Privacy cleanup passed with `second_user_isolation=true` and
  `temp_token_remaining=0`.

Automated catalogue and legacy-surface checks prove structure, coverage,
placeholders, selected semantic sentinels, generation parity, geometry, and
interaction contracts, but cannot prove linguistic quality. Independent human
review remains advisable, and no native-speaker review or fluency claim is made.
Final independent review, commit, push, and exact-SHA CI remain pending. No
deployment is claimed. Alpha.164 native Vue/Review/sidebar behavior and the
alpha.163 startup matrix remain unchanged. Only alpha.166 mixed-direction and
dedicated assistive-technology expansion remains scheduled.

## Alpha.164 historical inclusive-quality coverage

`0.1.0-alpha.164` localizes the native Library Vue catalogue, Review destination,
read-only item sidebar, and CSP-safe startup watchdog through Nextcloud's PHP and
JavaScript translation APIs. English source, German, and Arabic catalogues are
packaged and checked fail-closed for missing, stale, malformed, copied-source and
placeholder-drift defects. The exact-package browser gate is designed to switch to
German and Arabic, use a deterministic three-card fixture, verify representative
Library/Review/sidebar/watchdog copy, and require RTL mirroring, focus, keyboard and
real-control fit at desktop/mobile widths. It retains the startup-failure matrix and
normal-path console/CSP/network gates. The post-remediation exact package was
built, audited, installed, and exercised live; the controlling alpha.164 evidence
is recorded below without embedding the archive checksum in packaged documentation.

This is deliberately not a claim that every Library screen is localized. The
legacy personal Settings page, batch metadata preview page, and remaining full
PHP detail-page labels are inventoried boundaries; only native Vue Library,
native Review, the read-only item sidebar, and startup watchdog are claimed here.
alpha.165 should complete those
legacy PHP/settings/detail surfaces and broaden reviewed translations; alpha.166
should extend assistive-technology and mixed-direction content coverage. Source
files remain private and unchanged, and locale changes in smoke are restored.

The beta candidate is `0.1.0-beta.1`. The existing public prerelease tag is `v0.1.0-alpha.1`. The local release gate and exact-package smoke matrix on Nextcloud 33–35 pass; the beta tag and signed App Store package are the remaining release steps.

## Release type

- Beta prerelease candidate for Nextcloud 33–35.
- App version in `appinfo/info.xml`: `0.1.0-beta.1`.
- License: AGPL-3.0-or-later.
- Declared compatibility: Nextcloud 33–35. The exact `0.1.0-beta.1` archive installed and passed all 9 smoke executions on Nextcloud 33.0.9, 34.0.4 and 35.0.0 with 40 English Gutenberg books. See the final compatibility assessment.

## Local release gates

Run the complete local check suite before handing the build to a tester:

```bash
npm run check
```

This runs Python contract tests, focused PHP runtime tests, frontend Vitest, frontend build, whitespace checks and Markdown link checks.

## Build the release package

Create the app archive with:

```bash
scripts/package-release.sh
```

The script runs the test/build gates, applies the intentional frontend manifest, creates a reproducible archive, audits it, then writes:

```text
dist/library-0.1.0-beta.1.tar.gz
dist/library-0.1.0-beta.1.tar.gz.sha256
```

The archive contains one `library/` directory and excludes development material. Its frontend manifest is the current versioned Vue JS/CSS plus referenced `style.css`, `library-detail.js`, `library-shell.js`, and `scan-progress-worker.js`. Historical assets, unversioned aliases, orphan chunks, and source maps are rejected. The active module closure is limited to 2,000,000 bytes/eight chunks; the complete frontend manifest is separately limited to 1,200,000 bytes. Entries are sorted and normalized to owner/group 0, directory mode 0755, file mode 0644, and one mtime. `SOURCE_DATE_EPOCH` selects it; the fallback is `946684800` (2000-01-01T00:00:00Z). Gzip name/timestamp metadata is disabled.

Audit an existing package with:

```bash
npm run audit:release-package
```

The audit must print `release_package_audit_ok=true` and `module_closure_ok=true`. It enforces archive safety, the exact frontend manifest, both budgets, and source-map rejection. Closure follows relative static imports, re-exports, and literal dynamic imports, and rejects bare, absolute, URL, or non-literal specifiers. There is currently no browser-URL allowlist. Unsigned alpha rehearsals are allowed; stable releases require `appinfo/signature.json`.

## Signed App Store package

A stable App Store package must be signed after the app directory is staged and before the tarball/checksum are written:

```bash
export NEXTCLOUD_SIGNING_PRIVATE_KEY=/path/to/private.key
export NEXTCLOUD_SIGNING_CERTIFICATE=/path/to/certificate.crt
npm run package:release -- --signed
```

The signing script copies the staged app, private key and certificate into a temporary Nextcloud container directory, runs `occ integrity:sign-app`, copies only `appinfo/signature.json` back into the staged app, removes the temporary directory, and then lets the package script create and audit the archive. Private key files must never be committed or shipped.

For a signed package, the audit runs with `--require-signature`. The same requirement is applied automatically for stable version strings without a prerelease suffix.

Nextcloud App Store developer guideline notes:

- App metadata is read from `appinfo/info.xml` and `CHANGELOG.md`.
- The app-owned database schema is declared in `appinfo/database.xml` and should validate against `https://apps.nextcloud.com/schema/apps/database.xsd` before release.
- The archive must contain one top-level folder whose name matches the app id; for this app that folder is `library/`.
- Keep certificate files outside the repository, using the documented Nextcloud convention:
  - `~/.nextcloud/certificates/library.key`
  - `~/.nextcloud/certificates/library.csr`
  - `~/.nextcloud/certificates/library.crt`
- Generate the key and certificate signing request with:

```bash
mkdir -p ~/.nextcloud/certificates
cd ~/.nextcloud/certificates
openssl req -nodes -newkey rsa:4096 -keyout library.key -out library.csr -subj "/CN=library"
```

- Register the app by pasting the public certificate and signing the app id with:

```bash
echo -n "library" | openssl dgst -sha512 -sign ~/.nextcloud/certificates/library.key | openssl base64
```

- Upload a release by providing the tarball download URL and a signature over the exact archive:

```bash
openssl dgst -sha512 -sign ~/.nextcloud/certificates/library.key dist/library-0.1.0-beta.1.tar.gz | openssl base64
```

## Generated archive install smoke

Before manual v0.1 functionality testing, install and smoke the generated archive, not only a copied checkout:

```bash
npm run smoke:release-package
```

That script verifies and installs the exact generated archive before running live smokes. Its browser gate requires a clean normal Vue path and injects disabled JavaScript, exact versioned-module 404, syntax, bootstrap, mount, separately missing/malformed/structurally-invalid initial state, a module response held beyond the 10-second watchdog, and a successful response just below the threshold through the authenticated package proxy. Expected terminal failures show only the recovery watchdog; the pending module must expose it after 10 seconds, the near-threshold response must never expose it, and completion after timeout must mount Vue and hide the prior notice. The generated `.sha256` checksum sidecar is not packaged, and no archive checksum is embedded in packaged documentation. Final-review remediation changed package inputs, so every pre-remediation alpha.164 archive, checksum, and package report is superseded and non-controlling. The release version in `package.json`, `package-lock.json`, `appinfo/info.xml`, versioned frontend asset names, and archive/checksum names remained identical for the completed post-remediation rehearsal. Automated catalogue checks prove structure, coverage, placeholders, selected semantic sentinels and generation parity, but cannot prove linguistic quality; independent human review remains advisable. No native-speaker review is claimed.

Alpha.164 controlling post-remediation verification evidence:

- `npm run check` passed 801 Python tests and 98 Vitest tests.
- Translation inventory passed with 335 keys, 79 semantic sentinels, and 3 locales.
- The package audit passed with 102 archive entries and 804224 frontend bytes.
- Installation of the exact generated archive succeeded, and the package smoke ended with `release_package_smoke_ok=true`.
- German and Arabic rendering passed with the expected `lang`/`dir` values. RTL desktop and mobile checks passed without overflow and with mirrored layout.
- Keyboard operation, the item sidebar, and the mobile drawer passed.
- The complete startup failure matrix passed. The normal path produced zero console, CSP, or asset failures.
- Cover privacy and deterministic second-user isolation passed.

The following older sections are historical evidence only and do not verify alpha.164.

Alpha.159 verification evidence:

- The full local gate passed with 727 Python tests, 9 PHP runtime programs, 26 Vitest tests, the production build and Markdown-link checks.
- `npm run package:release` built the unsigned alpha archive and passed its package audit with 120 archive entries.
- Archive `dist/library-0.1.0-alpha.159.tar.gz` has SHA-256 `4287ec3f7a798ba6e6000900ca69aee1540b163146f53262a05e49095718c5d7`.
- `npm run smoke:release-package` verified the exact package checksum, install/enable, PHP, routes, scanner, Vue/API/browser and privacy behavior, and ended with `release_package_smoke_ok=true`.
- Browser console errors and cross-origin cover requests were both zero; deterministic second-user isolation passed.
- `occ upgrade` reported `No upgrade required`. This verifies the existing database state, not a fresh-database migration; that rehearsal remains pending.

Realistic scale data gates, a signed package and App Store submission, and formal Trust-and-scale phase closure remain deferred. Alpha.159 does not close those gates.

Historical alpha.158 verification evidence:

- `npm run check` passed with 726 Python tests, 8 PHP runtime programs, 26 Vitest tests, the production build and Markdown-link checks.
- `npm run package:release` passed its audit as an allowed unsigned alpha package, staged 118 archive entries, and created the archive and SHA-256 checksum.
- The live cover-privacy gate safely seeded and restored a legacy tracker-style URL, captured catalogue and detail requests, observed zero non-Nextcloud cover requests, proved upload/render/revert, and proved temporary-second-user read/mutation isolation. Cleanup removed both temporary app passwords and the deterministic temporary user without emitting credentials or identifiers.
- Remote cover SSRF was not present because no server fetch occurred. Alpha.158 removes direct browser leakage and intentionally does not introduce server fetching; archive hardening, cover caching, and broader privacy work remain separate.
- `npm run smoke:release-package` verified the checksum, installed and enabled the exact alpha.158 package, passed PHP lint and route listing, and ended with `release_package_smoke_ok=true`.
- The privacy-safe unchanged-root smoke ran the same 40-file root twice. Both scans reported `indexed=40`, `missing=0`, `errors=0`, zero catalogue rewrites, 40 markers and `source_observation_changes=0`.
- Live Vue/API smoke passed. Browser smoke passed with zero console errors and the mutation-restoration markers.
- `occ upgrade` reported `No upgrade required`. This verifies operation against the existing database state, not a fresh database migration; a fresh migration rehearsal remains pending.

Historical alpha.153 package evidence:

- The pre-upgrade installed version was `0.1.0-alpha.152`. A 12,223,391-byte rollback SQL dump was created before migration; the release record intentionally omits its host-local path.
- Database rows were unchanged across migration: `library_items=7,120` and `library_files=7,120` both before and after. The migration registry contains `000100Date20260911130000`, and the physical `metadata_input_fingerprint` and `metadata_extractor_revision` columns are nullable `varchar(64)`.
- The checksum for the exact alpha.153 archive passed, and that archive was installed and enabled. This remains historical evidence and is separate from the alpha.158 result above.
- The privacy-safe smallest-root smoke contained 40 files. Both scans reported `roots=1`, `indexed=40`, `missing=0`, `errors=0`. The warm-up scan rewrote 40 item rows and established 40 markers; the second unchanged scan rewrote 0 item rows and retained 40 markers. Item and file row counts remained 40, and changes to the observed source path/ETag/mtime/size/MIME values remained 0.
- Vue, API and browser smoke passed against the installed exact package; browser console errors were 0.

The 40-file results verify write elision only. Alpha.154 adds measured aggregate operation boundaries, but those observations are not proof of a universal speedup. The historical alpha.158 package/install/API/browser/40-file rehearsal is complete; its fresh database migration rehearsal remains pending.

For a non-Docker disposable instance, the equivalent manual steps are:

```bash
(cd dist && sha256sum -c library-0.1.0-beta.1.tar.gz.sha256)
rm -rf /var/www/html/custom_apps/library
mkdir -p /var/www/html/custom_apps
tar -xzf dist/library-0.1.0-beta.1.tar.gz -C /var/www/html/custom_apps
chown -R www-data:www-data /var/www/html/custom_apps/library
sudo -u www-data php -l /var/www/html/custom_apps/library/appinfo/routes.php
sudo -u www-data php occ app:enable library
sudo -u www-data php occ upgrade
sudo -u www-data php occ router:list library
```

Then run the live smoke scripts from the repository against that instance if configured:

```bash
npm run smoke:vue
npm run smoke:browser
```

## Human test handoff

After automated gates and generated archive install smoke pass, use:

- [Current state and risk register](docs/current-state-and-risk-register.md)
- [Human test handbook](docs/human-test-handbook.md)
- [Public alpha test checklist](docs/alpha-test-checklist.md)
- [User and admin guide](docs/user-guide.md)

The handbook is the detailed human-executable test plan. The shorter alpha checklist is the quick smoke guide.

## Tagging

Do not retag `v0.1.0-alpha.1`. If the v0.1 test pass accepts this candidate and a new prerelease is wanted, create a new annotated tag such as:

```bash
git tag -a v0.1.0-alpha.2 -m "Library v0.1.0-alpha.2"
git push origin v0.1.0-alpha.2
```

## GitHub prerelease

Create a GitHub prerelease from the accepted annotated tag and attach:

- `dist/library-0.1.0-beta.1.tar.gz`
- `dist/library-0.1.0-beta.1.tar.gz.sha256`

Release note summary:

- Ordinary trusted unchanged indexed files with existing items and the current metadata pipeline revision skip extraction and catalogue-item writes when primary plus selected-OPF identity/path/ETag/mtime/size/type inputs match.
- Weak/unavailable storage metadata, changed root/path/content/sidecar/revision state, prior missing/metadata-error/sidecar state, missing items, retry and recheck all use normal extraction. The first successful stable post-upgrade scan warms nullable markers.
- Aggregate scan/catalogue/cover operation instrumentation and progress throttling are included; this is not external telemetry and makes no universal speedup claim.

Supporting links:

- [CHANGELOG.md](CHANGELOG.md)
- [Current state and risk register](docs/current-state-and-risk-register.md)
- [Human test handbook](docs/human-test-handbook.md)
- [Public alpha test checklist](docs/alpha-test-checklist.md)
- [User and admin guide](docs/user-guide.md)

Mark any GitHub release as a **GitHub prerelease** because important limitations remain: no app-owned cover cache/crop workflow, no scheduling/notifications, and no shared-root admin model.
