# Bulk lookup refinements: focused verification

Date: 2026-11-07. This record captures the source checks performed after alpha.4.
These refinements are now delivered in alpha.5; see the
[installed checkpoint](lookup-editor-covers-alpha5.md#installed-checkpoint).
No App Store publication or full release gate is represented by this record. All modified books and provider evidence were
synthetic and disposable. Public-provider requests: zero.

## Changes and checks

- Per-row query/provider refinement clears obsolete candidates and approvals.
  Row versions reject stale single/bulk approvals and late worker responses.
- Status filters, whole-run book/field counts, conservative exact-ISBN missing-field
  selection and responsive inline search preserve the review workflow.
- Browser bulk Apply sends ten explicitly approved/versioned rows per request,
  retaining partial outcomes and showing progress between requests.
- Suggestions expire after 30 days. Applied receipts survive deletion/expiry for
  90 days after application. Separate receipt deletion is explicit; Undo still
  checks saved revisions and source identities. Expiry prunes bounded indexed jobs.
- Both adapters normalize recognized language evidence through the existing
  language normalizer. Unknown codes remain non-applicable evidence. Batch Apply
  and Undo use the existing metadata writer and preserve existing language sets.
- 429 and 503 Retry-After values extend shared cooldowns. Tests cover seconds,
  HTTP dates, malformed/bounded delays, account isolation, disabled providers,
  malformed/oversized responses, redirect rejection and Google credential handling.

Backend integration passed on disposable **NC34.0.4 with SQLite and MariaDB**;
provider fault fixtures passed on both. SQLite additionally exercises atomic
rollback when receipt persistence fails. Extended fixtures cover corrected-query
races, stale approvals, provider-specific attribution, archived receipt Undo,
expiry, exact-ISBN selection, language aliases/regions/multiple/unknown values.

Playwright passed in desktop Chromium, desktop Firefox and mobile Chromium.
Journeys cover persisted selections, query form cancellation/submission, filter
changes, Apply/Undo, keyboard focus, Skip, Back, catalogue/list entry, stale-tab
rejection, retained receipts, private-job rejection, and eleven-book application
as ten plus one requests. No page errors or horizontal overflow were detected.
Desktop dark and mobile light/refinement screenshots were visually inspected;
artifacts remain local. A routing-parameter collision found by the first browser
run was fixed before the passing reruns.

## Synthetic scale measurement

Disposable NC34/MariaDB, one account with **100,000 catalogue records**: 50 real
synthetic source files plus 99,950 metadata-only background records. Each measured
run selects 50 real files. Eight long candidate records per book and 5,000-character
descriptions produce a **1,249,622-byte** review response. These are service timings,
not browser/network/cold-database or real-provider measurements.

| Operation | Median | Range | Samples |
| --- | ---: | ---: | ---: |
| Create 50-book run | 197 ms | 188–265 ms | 6 |
| Read 50-row status | 5.3 ms | 4.5–5.8 ms | 6 |
| History | 0.9 ms | 0.8–1.2 ms | 6 |
| Save field selection | 24.5 ms | 22.6–26.3 ms | 6 |
| Apply ten approved books | 494 ms | 454–537 ms | 30 |
| Undo fifty sequentially (fixture loop) | 2,150 ms | 2,078–2,204 ms | 6 |

An initial unchunked fifty-book Apply took approximately 2.4 seconds. Browser
requests now use ten-book chunks; total work still takes several seconds, with
progress after every chunk. Peak PHP allocation in the measured process was
46,612,480 bytes. The test covers large bounded responses but does not claim
maximum concurrent load or a production download-time bound.

## Reproduction and limits

- `tests/php/metadata_batch_integration.php`: disposable integration and browser
  fixture; reseed for every browser project. Exposes `jobId`, `bulkJobId`, `listId`
  in a local fixture file. Set `PW_LOOKUP_JOB`, `PW_LOOKUP_BULK_JOB`, `PW_LOOKUP_LIST`
  with the usual disposable browser credentials.
- `tests/php/metadata_provider_faults.php`: injected HTTP failures, no public calls.
- `tests/php/metadata_batch_scale.php`: run after integration on disposable MariaDB;
  adds metadata-only background rows. Do not rerun the 50-book fixture against the
  expanded catalogue. Destroy the disposable environment after measurement.
- `tests/gui/metadata/bulk-lookup.spec.ts`: three browser projects, reseeded.
- `src/components/MetadataLookup.test.js`: normalized language comparison, explicit
  staging and unknown evidence in the one-book UI.

Build/module closure, translation validation and whitespace checks pass. The
frontend is 1,105,203 bytes against the existing 1,320,000-byte package limit. No GitHub Actions
or full CI was run. At this historical checkpoint, remaining work included provider policy, single-book provenance, covers,
concurrency, cross-version/database and manual accessibility acceptance remains
open in the linked issues; this is not a claim that the bulk epic is complete.

Current status: alpha.5 now includes single-book provenance/Undo and Open Library covers; see [the installed checkpoint](lookup-editor-covers-alpha5.md). Google cover persistence and provider-policy acceptance remain open.

## Signed RC5 acceptance

On 2026-12-13, the published RC5 archive passed SHA-256 verification and
Nextcloud’s app integrity check.

Archive SHA-256 `7592205f8cbf1c524071f8996829d4414a09c130662e7fc6f1d9a3fe7d19ada7`.
[Signed RC5 release](https://github.com/utrost/Library/releases/tag/v0.5.0-rc.5).

On Bob, the
50-book integration, provider fault checks and separate-process worker test
passed on disposable Nextcloud 34.0.4 with MariaDB. The worker test confirmed
that a second process respects an active lease, a third process reclaims an
expired lease and the first process’s late response cannot overwrite its result.

Apply reported conflicts for a replacement at the same path and a deleted EPUB,
while another approved book applied successfully. The scanner reused the
catalogue record for the replacement, and the old approval remained invalid.
The unselected book and remaining source bytes were unchanged. On the SQLite
sharing instance, a read-only Library recipient could download the shared book.
One-book lookup, receipt access and batch creation returned private `404`
responses to that recipient in Chromium, Firefox and mobile Chromium. The
tests used synthetic data and made zero public provider requests.

In the same three browser projects, setup restored the saved provider, showed
provider-specific fields and sent no batch request before **Find matches**.
The intercepted request contained the exact selected book ID and approved
field choice. The review journeys exercised catalogue, shelf, collection and
list entry, Back navigation, edition paging and grouped Apply and Undo.

Six instrumented service runs on disposable MariaDB selected 50 synthetic EPUBs
in a 100,000-book catalogue. The first run starts after Nextcloud boots and the
catalogue is seeded. The measurements cover time in the service, with SQL
profiling enabled. Cold database start, HTTP transport and external provider
latency remain outside this measurement.

| Operation | First run maximum | Repeat median | Overall maximum | Max SQL queries |
| --- | ---: | ---: | ---: | ---: |
| Create 50-book run | 259.53 ms | 188.09 ms | 259.53 ms | 464 |
| Read 50-row status | 5.45 ms | 5.51 ms | 5.74 ms | 2 |
| History | 0.89 ms | 0.92 ms | 1.01 ms | 2 |
| Save field selection | 27.34 ms | 28.06 ms | 52.14 ms | 5 |
| Apply ten approved books | 641.14 ms | 590.19 ms | 663.60 ms | 534 |
| Undo ten applied books | 569.85 ms | 521.82 ms | 569.85 ms | 463 |

The largest status response was 1,257,658 bytes. Peak PHP allocation was
52,908,032 bytes. Grouped Apply and Undo each took five service calls for
50 rows. The browser test sent ten rows and then one to process eleven books. The [lookup handbook](bulk-metadata-lookup.md#local-verification)
lists the disposable repro steps. Full release acceptance is tracked in
[#187](https://github.com/utrost/Library/issues/187).

## Worker, batch and editor closure verification

The following checks passed on four disposable Nextcloud 34.0.6 installations. Each build ran on MariaDB 11.8.10 and SQLite with generated EPUBs and deterministic provider responses.

| Installed build | Archive SHA-256 |
| --- | --- |
| Published signed 0.5.1, tag commit `a703f70` | `40cd50eed461c30931d613f6fe36481fc29ca5b8bee269ce094eceaca3261e9d` |
| Private 0.5.2-rc.6, package source `5f7cf8d`, identical tree to merged `8c3f97e` | `68a6335cc833f60a03977a1617da281e20d722c7ba467ec91ae39cfcc51f1f64` |

The stable download matched its published checksum, its detached signature verified, and Nextcloud's installed-app integrity check passed. The fixtures ran with network access limited to loopback.

- **Workers (#207).** Separate PHP processes respected an active lease, reclaimed an expired one and discarded the late response. Provider faults, pause/resume, cancellation, bounded retries and retention passed. Deleting a generated account removed its 18 lookup jobs. The other account retained all 17 jobs with identical payload hashes. The 100,000-book service measurements above remain the performance evidence. Cold HTTP and slow-network acceptance continue in #211.
- **Batch Apply and Undo (#209).** The 50-book fixture accepted eligible rows independently of stale, replaced and deleted books. Replaying Apply returned the identical single receipt. Another account could not retrieve it. Rescan preserved attribution and source bytes, and grouped Undo protected later edits. Archived receipts survived suggestion expiry and disappeared at their own expiry.
- **Single-book editing (#185).** Publisher, identifier, cover and manual-field checks passed. SQLite's injected receipt failure rolled back both metadata and cover changes. Invalid relationship approvals were rejected. Exact owner-assigned author, series, series part and genre survived Save, forced re-extraction and Undo. After a later reassignment, Undo restored the publisher while all three catalogue filters continued to reflect the newer assignments.

To repeat, use the disposable 50-book fixture setup in the [lookup handbook](bulk-metadata-lookup.md#local-verification). Run `tests/php/metadata_provider_faults.php` with its XML fixtures, then `tests/php/lookup_editor_relationships_integration.php` alongside the batch and editor/cover fixtures it includes. Run `tests/php/metadata_lookup_worker_race.php` against the seeded account and idle queue. Use SQLite for the receipt-failure injection.
