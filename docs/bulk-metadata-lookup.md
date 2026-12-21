# Selected-book metadata lookup

The selected-book workflow ships in [Library 0.5.0-rc.5](https://github.com/utrost/Library/releases/tag/v0.5.0-rc.5).
Focused acceptance is tracked in [#211](https://github.com/utrost/Library/issues/211).

## Workflow

1. Select up to **50 books** on a catalogue page (including shelf and collection filters), or select available books on a personal-list page.
2. Choose **Find book details**. Select an enabled provider, fields and an update policy. **Fill missing fields** is the default. The last provider chosen for a batch is remembered for that account.
3. Choose **Find matches** to send each selected book’s ISBN, or its title and author, to the chosen provider. Opening the screen sends no provider request.
4. Leave the page if desired. **Review and cleanup → Book detail lookups** reopens saved runs. Background processing uses Nextcloud background jobs; completion depends on the server's cron schedule.
5. Review edition evidence, then choose **Review this edition**. Select individual before/after fields and choose **Apply now**, or **Apply selected fields** across the reviewed books. Neither searching nor selecting fields writes book metadata.
6. Use **Refine search** to correct ISBN/title/author or explicitly switch an enabled provider for one book. Submitting clears only that row’s old matches and approvals; typing alone sends nothing. A late old response cannot overwrite the new query.
7. Filter by review status; selected-book and field counts always cover the whole run. **Select missing fields from strong matches** only selects empty fields after an edition was chosen and exact ISBN/title/author evidence agrees. It never applies changes.
8. Applied rows stay in the queue. **Undo** restores the changed values only while the saved book revision and source identity still match the receipt. A later edit causes a conflict, rather than being overwritten.

Supported fields are title, subtitle, publisher, publication date, description,
subjects, normalized languages and valid ISBNs. Google Books also offers GGKEY,
and the Library of Congress offers classifications. Existing identifiers are
retained when additional ones are approved. Open Library cover suggestions can
be compared and approved separately. They update the Library cover. Unknown
language codes remain evidence, and the missing-field policy protects existing
language sets. Replacing a language set requires explicit review.

**Review replacements too** makes existing values available for explicit review;
it does not preselect or automatically replace them. An ISBN match is evidence,
not a guarantee of the correct edition. No match is automatically applied.

Pause stops new work until Resume. Cancel stops queued work permanently; an
already authorized provider request may finish and its result is retained.
Completed, reviewed suggestions can still be applied. Skip persists a decision.
Retry is available for failed, unmatched and skipped rows. A book changed since
lookup started needs a fresh review. If the file was moved, replaced or
deleted, rescan and start a fresh run for any current book you want to update.
For a queue that stays pending, check Nextcloud’s background job status.
If a provider is unavailable, check its settings or use **Refine search** to
choose another enabled provider for that book.

Single-book and bulk provider writes share the same background file worker and byte budget. See [Applying metadata changes](applying-metadata.md) for field scope, outcomes and retries.

## Storage, permissions and failure handling

- `library_lookup_jobs` holds an immutable selection of owned book IDs, saved
  revisions and file identities, query inputs, provider, field policy, per-row
  results/decisions and versioned Apply receipts. It is private account data.
- Authentication, CSRF and account ownership protect every API operation.
  Shared recipients cannot use another owner's catalogue IDs for lookup.
- A selected-book lookup accepts up to 50 IDs, and a shelf lookup accepts up to
  1,000 books. You can start another lookup while previous results, receipts,
  and queued work are still present. Creation checks readable source files
  before queuing.
- Workers claim one row with a five-minute lease. Provider I/O runs outside
  database transactions. Completion checks the lease token and row review version; a late worker cannot
  overwrite a reclaimed claim or a user's Skip decision.
- Existing provider adapters enforce provider configuration, fixed endpoints,
  bounded responses, account-scoped caching and cross-worker request pacing.
  A row has at most four attempts per explicit Retry. Transient failures use
  bounded exponential delays and honor bounded Retry-After seconds/HTTP dates from 429 or 503 responses. Shared provider cooldowns prevent another account from immediately retrying the same provider. No automatic provider fallback occurs.
- Apply locks the run and publication, checks the original file identity and
  revision, and rechecks the missing-field policy. It invokes the existing
  metadata writer, which updates manual protection and derived indexes.
  Book changes, source attribution and the receipt commit together.
- Bulk Apply sends the selected row IDs and review versions in one request. Once the queue acknowledges them, you can leave the page. The background worker applies one book per transaction and records each outcome. A changed book needs a fresh decision.
- **Undo catalogue changes in N books** reviews the applied receipts for the current batch in groups of up to ten. The result names restored, skipped, conflicted and failed books. Review a file write and its original separately from catalogue Undo.
- Apply/Undo retries are idempotent. Undo retains manual-edit protection, while
  restoring the selected values and recorded field sources. It conservatively
  refuses reversal after any later metadata revision.
- Suggestions expire **30 days after creation**. Explicit
  Delete lookup removes suggestions immediately but retains applied-change
  receipts and conditional Undo for **90 days after application**. Receipt-only
  runs provide a separate **Delete receipts** action. Applied book values remain.
  Account deletion also removes the jobs. Requests and
  provider errors are not logged with book titles, file paths or credentials.
- Catalogue Apply leaves source files unchanged by default. Eligible Google
  Books and Library of Congress results can queue a separate file sync only
  when you explicitly enable it. [Saving a provider result to the book file](user-guide.md#saving-a-provider-result-to-the-book-file).
- Deleting a run retains previously applied metadata.

## Local verification

Use a labelled disposable instance created by `scripts/dev-lists-instance.sh`.
Set `LIBRARY_TEST_ARCHIVE` to install a downloaded release archive. Set
`LIBRARY_LISTS_DATABASE=mariadb` for the MariaDB scale run.

`tests/php/metadata_batch_integration.php` requires
`LIBRARY_DISPOSABLE_FIXTURE=1`. It creates 50 synthetic EPUBs, uses seeded provider
responses without external calls, and exercises ownership, limits, durable
results, pause/cancel, bounded retries, crash recovery, decisions during I/O,
selective and partial Apply, source provenance, idempotency and conditional Undo.
It also replaces and deletes files after approval, checks source bytes and
verifies the stale approval again after the scanner relinks the replacement.
On SQLite it injects a receipt-write failure to verify rollback of the book
changes. It leaves synthetic runs for browser tests.

`tests/gui/metadata/bulk-lookup.spec.ts` uses `PW_BASE_URL`, `PW_USER`,
`PW_PASSWORD`, and `PW_LOOKUP_JOB` from that fixture. Set
`PW_LOOKUP_SETUP_FIXTURE=1` for `tests/gui/metadata/bulk-setup-focused.spec.ts`.
Reseed between browser projects because the review journey applies, undoes and
skips disposable rows. Screenshots and environment files belong in ignored/local artifact paths.

After the 50-book seed, run `tests/php/metadata_lookup_worker_race.php` with
`LIBRARY_DISPOSABLE_FIXTURE=1` on an idle queue. It runs separate workers against
one database and expires a fixture lease to exercise takeover and late-result
rejection. The provider response is synthetic.

Run `tests/php/metadata_batch_scale.php` last on MariaDB. For per-operation
query counts and SQL time, copy `scripts/performance/sql-profiler.php` into the
container as `/tmp/library-performance-sql-profiler.php`, then set
`LIBRARY_LOOKUP_PROFILE_SQL=1` for the run. `scripts/smoke-shared-lifecycle.sh`
checks read-only recipient access through the browser and the lookup API.

See [signed RC5 results](bulk-metadata-lookup-refinements.md#signed-rc5-acceptance)
and [first implementation verification](bulk-metadata-lookup-verification.md).

## Remaining acceptance work

Track the remaining work under #181–#186 and #206–#212:

- Provider-policy and attribution acceptance (#181); Open Library cover
  comparison/application (#210) and single-book provenance/Undo parity (#185)
  are installed in alpha.5. Google cover persistence remains unsupported.
- Broader matching/conflict explanations, Google-specific 403 quota responses,
  provider policy review and real external-service acceptance.
- Sustained concurrent load and cold-start HTTP timings.
- Additive migration interruption and rollback. Package compatibility is
  tracked in [#187](https://github.com/utrost/Library/issues/187).
- Manual screen-reader review, slow networks and full dark/RTL visual inspection.

Normalized language suggestions and single-book provenance are implemented in
alpha.5; broader acceptance remains tracked in #212/#185. Do not represent
focused local verification as release certification.

## Alpha.6 alternative editions

Explicit **Other editions** browsing is described in [the edition contract](lookup-edition-browsing.md). The original matches remain available, while each bounded work-edition page runs through the background queue. Browsing clears that row's prior edition/cover approvals; other books are unchanged. This is installed in developer alpha.6; broader provider acceptance remains open.
