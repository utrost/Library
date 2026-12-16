# Provider enrichment for EPUB and PDF

**Update in 0.6.0-rc.7.** Each reader now enters their own Google Books API key in **Personal settings → Library**. The instance key described below is retired.


Design and implementation record, 2026-12-02. Start with Google Books and Library of Congress (LoC). The [existing provider contract](metadata-provider-contract.md) covers edition search, review and catalogue receipts. This design extends that workflow to portable metadata, per-book processing history and instance-wide usage accounting.

## What the reader sees

From Book details or a catalogue selection, choose **Look up metadata**. Show the last outcome for the selected provider before starting. Search by an edition ISBN when available, otherwise by title and author. Show the edition evidence and a field-by-field preview. Preserve the existing catalogue save action and add **Save to catalogue and file** for eligible files. For a batch, show counts for writable, catalogue-only and skipped books before confirmation. Use the same review and writer for single and bulk requests.

Book details gains a **Metadata services** history. An example entry would read “Library of Congress · 2 Dec · Edition matched · Dewey and LC classification saved to EPUB”. Opening it shows the edition record, field changes and file receipt. Distinguish no match, ambiguous edition, reviewed without changes, applied to catalogue, file verified, and file write pending or failed. A no-match result is worth remembering. In a batch, offer **Never checked with this service**, **Changed since last check** and **Retry failed**. An explicit recheck stays available.

## One contract for both writers

A provider adapter returns proposals with a Library field, typed value, edition scope, source field, provider record ID and source URL. The user approves a subset against a particular book revision. Both writers take the same approved patch. Missing provider values leave existing fields intact. File creation and modification dates belong in file history. A print ISBN stays associated with the print edition.

| Accepted value | EPUB representation | PDF representation |
|---|---|---|
| Title, authors, publisher, language, description, publication date, subjects and edition identifiers | Package Dublin Core entries with applicable identifier and contributor refinements | Document XMP Dublin Core properties using the appropriate scalar, language alternative or collection. Keep compatible PDF Info title/author entries in agreement when those fields change. |
| Dewey and LC class codes | Merge arrays into the existing OPF `ebooksorter:bibliography` JSON | Merge the same arrays into the text of the `bibliography` XMP element in `urn:ebook-sorter:metadata:` |
| Provider edition reference | A namespaced package metadata entry with provider, public record ID and source URL | The same logical values in a namespaced XMP property; define and round-trip the portable provenance schema before enabling writes |

For example, the accepted classification payload in either file can be `{"dewey_decimal_class":["401"],"lc_classifications":["P132"]}`. Preserve the existing JSON keys, unrelated XML, ordered credits, language qualifiers, primary identifier, unknown custom columns and embedded cover. If the file contains conflicting copies or malformed bibliography JSON, show the conflict before writing. Processing timestamps, user IDs, query history, quota usage and credentials stay on the instance.

LoC can propose Dewey from MARC 082 and LC classification from 050. Preserve the distinction between the class portion and a complete shelf mark, and between an LCCN and a classification. Google Books can propose the bibliographic fields and identifiers actually returned for its volume. Its category labels can be proposed as subjects. Treat permission to embed provider descriptions or artwork as a separate provider/field capability; start with cleared bibliographic fields. [MARC Dewey field](https://www.loc.gov/marc/bibliographic/bd082.html) · [MARC LC call number](https://www.loc.gov/marc/bibliographic/bd050.html) · [Google volume fields](https://developers.google.com/books/docs/v1/reference/volumes) · [Google Books terms](https://developers.google.com/books/terms)

## Persisting a reviewed change

Extend the existing EPUB write-back and backup flow. Add a PDF writer that can update the active document XMP and targeted Info entries while preserving pages, outlines, annotations, attachments and unrelated metadata. Offer catalogue-only on read-only sources, unsupported storage, encrypted PDFs and digitally signed PDFs. Detect certification and signatures before writing.

Commit the accepted catalogue change, field provenance and a pending file operation together. A local worker verifies the source identity and revision, retains the original, stages the replacement, reopens it with the document reader, and compares accepted and preserved values before replacing the source under lock. Record the new revision. A crash after replacement is reconciled against the staged output digest. A failed file write leaves an accurate catalogue receipt; retry uses the saved patch and consumes zero provider calls. Restore uses the existing conditional undo model and checks for later edits.

## Administration and call accounting

Extend **Administration → Library**. Google Books already has a server-side key field. Migrate its existing app-config value to Nextcloud sensitive app configuration, then retain the configured/replace/remove interaction. LoC uses its existing keyless adapter. Each provider shows enabled state, **Test connection**, request pace, optional daily budget, reset time, last error, and usage today and over the last 30 days. Test connection discloses and records its outbound call. Ordinary settings and book views read local data.

Use one outbound accounting path for single lookup, bulk workers, retries, pagination and connection tests. Keep the existing pacing/cooldown. A provider budget belongs to its quota pool, shared across instance users and workers. Rotating a key for the same Google project retains the pool and its counters. Budgets cover this instance's use. Another application using the same project can consume additional quota.

1. Check the user-scoped cache first. A cache hit records a processing event and uses zero outbound calls.
2. Immediately before each outbound request, reserve capacity atomically against the provider/pool/reset window. Concurrent workers competing for the final slot can dispatch at most one call. Record the operation type and a dispatch-attempt ID. Track uncertain sends separately and conservatively retain their reservation.
3. Record success, no results, timeout, provider error or throttling against that attempt. A retry or subsequent edition fetch is another outbound attempt. Deduplicate completion updates by attempt ID. Track provider quota units separately if an operation has a documented cost.
4. When a budget is exhausted, persist the batch cursor, show the reset time and resume after reset. Honour provider throttling even when the local counter shows capacity. Queuing, review, Save, Undo and file-write retries consume no calls.

For Google, expose an editable project budget and Pacific-time daily reset with daylight-saving handling. An administrator whose project permits 1,000 daily requests could set Library's budget to 900. Show “Library used 640 of 900” and link to Google's project usage. LoC gets separate pacing and an optional local daily ceiling. [Google Books authentication](https://developers.google.com/books/docs/v1/using) · [Google quota values and usage](https://docs.cloud.google.com/docs/quotas/view-manage)

## Storage and delivery

- **Book/provider runs** are owner-scoped and keyed by stable Library item ID. Store provider, attempt time, query fingerprint derived from edition-identifying fields, adapter version, outcome, selected public record ID and links to catalogue and file receipts. Record attempts that yielded no match or made no change. Use the fingerprint to detect relevant changes across rescans and moves. Access to an owner's processing history requires separate authorization from read-only book access.
- **Request attempts and counters** serve the administration page. Keep provider, quota pool, operation, window, outcome and timestamps. Aggregate older attempts according to retention settings. Omit keys, raw queries, book paths and response bodies from usage data.
- **First delivery** adds credential migration, accounting, budget enforcement and per-book history to the existing lookup paths. Verify cache hits, no match, key rotation, concurrent workers at the final slot, quota responses and reset across daylight-saving transitions using deterministic providers.
- **Second delivery** maps LoC classifications and permitted Google fields into one patch and verifies EPUB round trips, including unrelated custom metadata and cover bytes.
- **Third delivery** adds guarded PDF embedding and bulk resume. Verify PDF content preservation, independent Info/XMP conflicts, changed sources, read-only files, interrupted writes and recovery. Seed rehearsal books with synthetic metadata and reopen each resulting file through the production scanner.

## Development verification

Tracking issue [#282](https://github.com/utrost/Library/issues/282) links the four delivery issues. The user guide describes the implemented controls and portable field set.

- A network-isolated Nextcloud 34.0.4 installation with SQLite ran the real lookup, catalogue, storage, worker and scanner services with synthetic Google Books and LoC responses. Three approved file writes completed across two books. Both originals were restored byte-for-byte. The tests also exercised interrupted completion, a later catalogue edit, a rejected stale write, a local retry, a paused bulk cursor and identifier/classification separation.
- A disposable upgrade from alpha.10 to alpha.11 preserved the configured legacy key and moved it into sensitive app configuration. An authenticated administrator submitted the new settings over HTTP and the response omitted the stored key.
- Two independent PHP workers competed for the final daily slot. One dispatched and the other received the next reset time. The March and November Pacific reset intervals measured 23 and 25 hours. A legacy credential retained its value after the sensitive-configuration migration ran twice.
- The PDF preservation fixture includes an attachment, bookmark, translated title and unrelated bibliography key. It checks a repeated incremental update, explicit encryption rejection and contradictory Info/XMP titles.
- These results use fake HTTP on a disposable installation. Live provider availability, an operator's Google project entitlement and release certification require separate checks.
