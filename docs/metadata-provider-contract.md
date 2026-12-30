# Metadata provider contract — 0.4 development

Reviewed source: 2026-11-12. DNB and Library of Congress are alpha.8 additions; this contract does not claim deployment, provider-policy approval or release certification. The [lookup ADR](adr-0.4-metadata-lookup.md) describes the current development contract.

The [provider enrichment design](provider-enrichment-design.md) proposes portable EPUB/PDF updates, per-book service history and administrator usage budgets.

## External requests and consent

Open Library, Google Books, DNB and Library of Congress are independent administrator-enabled adapters. DNB and Library of Congress use their public SRU catalogues without API keys. Google Books requires the reader’s personal Books API key under **Personal settings → Library**. The account chooses a provider and explicitly starts a one-book or selected-book lookup; a default choice does not authorize lookup during scanning, ordinary browsing, Unified Search, Dashboard or shared-library browsing.

Requests disclose the chosen ISBN or title/author search terms, the instance's network address and the configured application identity to that provider. Browsers receive normalized candidates, never the credential. Queries and keys are excluded from application diagnostics and curation archives. Curation export includes the provider preference and accepted correction evidence, not search caches or active approval tokens.

The adapters use fixed HTTPS API hosts, validated ISBN/work/edition/volume identifiers, bounded response parsing (512 KiB) and six-second request/read timeouts. Lookup caches are account-scoped. Google Books reuses a response only when it declares an explicit, unexpired `max-age` that permits storage in the server cache. Library subtracts the response age, caps the remaining lifetime at 15 minutes and separates cache entries by a hash of the configured key. Open Library, DNB and LoC cache normalized positive and empty results for 15 minutes. Cross-worker request slots pace each provider and retries respect bounded Retry-After. Google 403 quota reasons enter cooldown and remain distinguishable from empty results. Unavailable or disabled providers cannot prevent local editing.

## Adapter/result v1

Search candidates carry provider identity, source edition/volume ID and URL, title/authors, available edition facets and an explicit matching reason. Edition lookup adds a bounded normalized field map. Open Library work IDs allow an explicitly requested bounded edition page; Google Books volumes and DNB/LoC records do not pretend to be Open Library works. Cached data is user scoped.

Provider responses are untrusted input. Remote URLs do not become arbitrary server fetch destinations. Search ordering is preserved for Google results; an ISBN mismatch is shown as a warning, not silently treated as an exact match. Missing fields remain missing. Editions, languages, formats and related works are evidence for the user's choice, not an automatic identity merge.

Selected proposals are server-bound to the book, source snapshot and review revision. Save/Apply commits chosen fields and evidence together. Unchanged accepted fields receive provider provenance; edited proposals remain manual changes. Conditional Undo uses the original receipt and refuses later changes. Old imported evidence is not an executable approval or Undo token.

## Presentation, covers and retention

Google's official **Powered by Google** image is stored unmodified at `img/powered-by-google.png` and shown with Google search/results/receipts. Each candidate and accepted receipt links to its source. The image comes from the [Google Books branding materials](https://developers.google.com/books/branding). Search/result behavior follows the [Books API guide](https://developers.google.com/books/docs/v1/using). Provider-specific requirements must be rechecked before publication against the [Google Books terms](https://developers.google.com/books/terms).

Open Library source links identify its evidence. Its [licensing documentation](https://openlibrary.org/developers/licensing) distinguishes catalogue data from cover rights. A cover's availability is not a blanket copyright licence. Only Open Library cover comparison/explicit acceptance is implemented; Google Books, DNB and Library of Congress cover saving remain unsupported. Approved Open Library covers use bounded private preview storage and the existing original-cover/Undo retention contract.

Batch suggestions last 30 days. Applied-change receipts and their conditional recovery data last 90 days, separately from suggestion expiry. New shared-history projections last 180 days. Accepted user corrections remain until edited or deleted. Curation archives include corrected values and retained shared-history evidence and exclude provider Undo receipts and binary backups. The allowed retention of Google-derived suggestions and accepted values in saved jobs and receipts still requires policy review.

## Acceptance still required

Verify disabled-provider behavior, account/key cache separation, consent text and failed/empty/rate-limited responses on the installed candidate. Inspect attribution and source links in single-book, batch and receipt views. Check Open Library edition paging, Google result ordering, bounded retries and current provider terms. Use disposable books; do not run provider calls automatically as part of ordinary browsing tests.

## DNB mapping and limits

DNB queries use the fixed `https://services.dnb.de/sru/dnb` endpoint, CQL `isbn`, `tit`/`per`, and exact `idn` lookups with MARC21 XML. The [DNB SRU tool](https://github.com/deutsche-nationalbibliothek/SRUQueryTool) documents the public interface. Search returns at most eight distinct records; comparison reuses the account-scoped record cache. The shared request quota uses the existing table; no migration is needed.

The adapter validates DNB record identity, distinguishes an exact ISBN match from a mismatch, and escapes CQL literals. XML parsing rejects DTDs, entities, malformed envelopes and SRU diagnostics; external resources, redirects and MARC-linked URLs are never followed. Bounded HTTP/parse failures remain failures, not successful empty searches.

MARC 245 supplies title/subtitle; publication statement 264 (publication indicator) or legacy 260 supplies publisher/year; 020 supplies validated, non-cancelled ISBNs; 041 or fixed-field 008 supplies normalized languages; 520 supplies an available description; controlled 650/651 headings supply subjects. Only author credits are shown as candidate authors. Missing descriptions stay missing; linked blurbs, covers, classification/genre mapping, automatic author reassignment and series enrichment are outside this first adapter. User-selected fields use the same staged Save, batch Apply, stale-review checks, receipts and conditional Undo as other providers.

## Library of Congress mapping and limits

The fixed HTTPS endpoint is `https://lx2.loc.gov/sru/lcdb`, using `marcxml`, `bath.isbn`, `dc.title` and `dc.creator`. The [current LoC catalogue documentation](https://www.loc.gov/z3950/lcserver.html) describes the Folio service and supported indices. No HTTP downgrade, alternate provider or general web-search fallback is attempted.

LoC uses the shared bounded SRU/MARC parser and field set described above. Its identity is the normalized, non-cancelled LCCN from MARC `010$a`. Library checks for the DLC agency in `003`, or in `040$a` or `040$c` for Folio records that omit `003`. Exact-record retrieval uses `bath.lccn` and source links use `https://lccn.loc.gov/{lccn}`. LCCN remains source evidence. Author query words are combined with AND so both given-name-first and surname-first input work without guessing a surname. Queries retain a twelve-word bound. Textual MARC `author` roles are recognized alongside `aut`.

DNB and LoC have independent settings, caches, pacing slots, attribution and portable preferences. Live ISBN, title and author, and uncached LCCN lookups passed on the updated adapter. The [LoC verification history](https://github.com/utrost/Library/blob/aa9e1a1e502290cb869e7f3c81ae850474007f6a/docs/loc-lookup-verification.md) records the earlier fixture and transport checks.

## Comic Vine lookup for owned comics

Comic Vine lookup is opt-in and intended for private, non-commercial use. Administrators enable it under metadata providers. Each reader stores or removes their personal key in Library personal settings. Nextcloud encrypts the credential on the server. A lookup sends a series name, a volume ID with an issue number, or the selected Comic Vine issue and volume IDs. The provider also receives the instance IP and Library user agent. Each result links to its source. Library pauses uncached requests while Nextcloud HTTP profiling is active because the profiler records complete request URLs. Responses are private to the account for 15 minutes. A shared key has one rolling allowance of 200 requests per resource per hour across accounts, with a second between requests to the same resource. [API terms](https://comicvine.gamespot.com/api/) · [Original lookup scope](https://github.com/utrost/Library/issues/538#issuecomment-7763899657) · [Reviewed application](https://github.com/utrost/Library/issues/571)

The lookup suggests the series and issue from local comic metadata, with a filename or title fallback when it recognizes a comic numbering pattern. Suggestions are editable and opening the panel sends no lookup. Every search word must occur in the series name. Library compares case-insensitive words on each provider results page and shows exact names first. The issue number is used after a volume is selected. Digit-only numbers such as 02 and 2 compare as the same issue. Series results use Comic Vine’s one-based page number. Issues use the offset of the next row. If a page request fails, its controls remain available for retry.

For the 1961 *Fantastic Four* run, volume name and publisher correspond to local series and publisher. Issue 1 supplies the textual number and title *The Fantastic Four!* Its November 1961 cover date and August 8, 1961 in-store date have different meanings. Library displays each date as provided. An unnamed issue can use the series and issue number as a suggested title. Selecting an issue fetches the exact issue and its parent volume. The review shows creator roles, plain-text description, title, series, issue number, publisher, and available dates. Cover dates go to Cover date wording and in-store dates go to Publication date. Selected people become linked Library authors. The save records the issue link in Book activity and follows the ordinary metadata revision and file-sync rules. Unapproved fields stay as they were. Cover thumbnails load directly from Comic Vine’s HTTPS hosts with the Nextcloud referrer suppressed. [Issue record](https://comicvine.gamespot.com/fantastic-four-1-the-fantastic-four/4000-5558/) · [Resource fields](https://comicvine.gamespot.com/api/documentation)
