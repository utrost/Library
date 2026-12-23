# Library data model

In Library, one catalogue item describes one indexed file in one account. A shelf contains files, and a file can exist in the index before it has a catalogue item. Two copies of a publication can therefore have independent corrections, list memberships and reading histories.

This model covers the 83 app-owned tables in the 0.6.4-rc.9 checkout through `Version000604Date20261221100000`. Open the full diagram to zoom or use the individual views below. [Field and index dictionary](library-data-dictionary.md) · [Process description](library-processes.md) · [Full ER diagram (SVG)](images/library-er.svg)

## Reading the diagram

Each line gives the reference on the dependent row. A bar pair means exactly one, a circle with a bar means zero or one, and a circle with a crow’s foot means zero or many. These are logical relationships while the referenced records exist. The migrations define keys and indexes. Services enforce ownership, resolve live Files access, and perform cleanup. A retained job receipt can outlive its source.

Table names below omit the common `library_` prefix. `account` and `node` represent Nextcloud identities. `provider` denotes a shared code namespace. In owner-scoped joins, match the account as well as the displayed key. In recipient and reader tables, `user_id` identifies the acting account, which may differ from the publication owner. Account edges are shown selectively to keep the joins legible.

| Identity | Meaning |
| --- | --- |
| `roots.id` | Library shelf. The live Nextcloud folder identity on a grant is `root_file_id`. |
| `files.id` | Library index row. Join from `items.library_file_id`, `filing_paths.library_file_id` or `naming_events.file_id`. |
| `files.file_id` | Nextcloud node ID observed for this owner. Resolve it in the authorized Files namespace. `cached_path` may change. |
| `items.id` | Catalogue publication. Assignments, reviews, lists and reading state usually refer to this ID. |
| Revision, digest or signature | Evidence used for a particular comparison. Its meaning depends on the workflow that produced it. |

## Diagram views

- [Shelves, files and scans](#shelves-files-and-scans)
- [Credits and series](#credits-and-series)
- [Subjects, classifications and search](#subjects-classifications-and-search)
- [Curated genres](#curated-genres)
- [Lists, sharing and private notes](#lists-sharing-and-private-notes)
- [Inference and magazine naming](#inference-and-magazine-naming)
- [Duplicate review](#duplicate-review)
- [Provider lookup and usage](#provider-lookup-and-usage)
- [Curation, history and transfer](#curation-history-and-transfer)
- [File operations and OCR](#file-operations-and-ocr)
- [Readers and devices](#readers-and-devices)

## Shelves, files and scans

A shelf is a root in one account. Its file rows record observations, including missing files and sidecars. The unique item link permits at most one catalogue publication per indexed file. A scan can cover all enabled roots, one root or a folder. Journal targets belong to the matching shelves. The scheduler partitions older account-level events before a selective scan.

```mermaid
erDiagram
    account ||..o{ editions : "user_id"
    editions |o..o{ items : "edition_id"
    filing_rules |o..o{ roots : "filing_rule"
    roots ||..o{ shelf_sync : "root_id"
    items ||..o| quality_filing : "item_id"
    roots ||..o{ quality_filing : "root_id"
    items ||..o| shelf_sync : "item_id"
    account ||..o{ roots : "user_id"
    roots ||..o{ files : "root_id"
    node ||..o{ files : "file_id"
    files ||..o| items : "library_file_id"
    roots |o..o{ scan_jobs : "root_id"
    account ||..o| scan_schedule : "user_id"
    scan_jobs |o..o| scan_schedule : "last_job_id"
    roots |o..o{ scan_changes : "root_id"
    account ||..o{ scan_changes : "user_id"
    account ||..o| thumbnail_users : "user_id"
```

Table definitions · [`editions`](library-data-dictionary.md#library_editions) · [`files`](library-data-dictionary.md#library_files) · [`filing_rules`](library-data-dictionary.md#library_filing_rules) · [`items`](library-data-dictionary.md#library_items) · [`roots`](library-data-dictionary.md#library_roots) · [`scan_changes`](library-data-dictionary.md#library_scan_changes) · [`scan_jobs`](library-data-dictionary.md#library_scan_jobs) · [`scan_schedule`](library-data-dictionary.md#library_scan_schedule) · [`shelf_sync`](library-data-dictionary.md#library_shelf_sync) · [`thumbnail_users`](library-data-dictionary.md#library_thumbnail_users)

## Credits and series

Author position and series slot belong to the book assignment. Two authors can share a comparison key. Merge redirects preserve retired identities. Operations keep the affected identities, assignments and before/after evidence in their payloads. The account state rows serialize identity updates.

```mermaid
erDiagram
    items ||..o{ item_authors : "item_id"
    authors ||..o{ item_authors : "author_id"
    authors |o..o{ authors : "merged_into"
    authors |o..o{ author_tasks : "source_id"
    authors |o..o{ author_tasks : "target_id"
    author_operations |o..o{ author_tasks : "operation_id"
    account ||..o| author_state : "user_id"
    account ||..o{ author_operations : "user_id"
    items ||..o{ item_series : "item_id"
    series ||..o{ item_series : "series_id"
    series |o..o{ series : "merged_into"
    account ||..o| series_state : "user_id"
    account ||..o{ series_operations : "user_id"
```

Table definitions · [`author_operations`](library-data-dictionary.md#library_author_operations) · [`author_state`](library-data-dictionary.md#library_author_state) · [`author_tasks`](library-data-dictionary.md#library_author_tasks) · [`authors`](library-data-dictionary.md#library_authors) · [`item_authors`](library-data-dictionary.md#library_item_authors) · [`item_series`](library-data-dictionary.md#library_item_series) · [`items`](library-data-dictionary.md#library_items) · [`series`](library-data-dictionary.md#library_series) · [`series_operations`](library-data-dictionary.md#library_series_operations) · [`series_state`](library-data-dictionary.md#library_series_state)

## Subjects, classifications and search

Identifiers carry a scheme, observed spelling, normalized value and validity. Facets support filtering and suggestions, and grams support substring search. Topic nodes have stable owner-scoped identities and optional captions. Links allow multiple broader topics. The legacy JSON graph remains readable until verified migration. Topic expansion resolves aliases from value mappings and includes descendants. Each selected topic adds an independent filter. Language mappings reuse a decision across books with the same source key.

```mermaid
erDiagram
    items ||..o{ item_identifiers : "item_id"
    items ||..o{ item_facets : "item_id"
    items ||..o{ item_search_grams : "item_id"
    items ||..o| name_search : "item_id"
    items ||..o| phrase_docs : "item_id"
    account ||..o{ topic_nodes : "user_id"
    topic_nodes ||..o{ topic_links : "parent_id"
    topic_nodes ||..o{ topic_links : "child_id"
    account ||..o{ topic_decisions : "user_id"
    account ||..o| subject_topics : "user_id"
    account ||..o{ value_mappings : "user_id"
    items ||..o| language_candidates : "item_id"
    language_mappings |o..o{ language_candidates : "source_key"
```

Table definitions · [`item_facets`](library-data-dictionary.md#library_item_facets) · [`item_identifiers`](library-data-dictionary.md#library_item_identifiers) · [`item_search_grams`](library-data-dictionary.md#library_item_search_grams) · [`items`](library-data-dictionary.md#library_items) · [`language_candidates`](library-data-dictionary.md#library_language_candidates) · [`language_mappings`](library-data-dictionary.md#library_language_mappings) · [`name_search`](library-data-dictionary.md#library_name_search) · [`phrase_docs`](library-data-dictionary.md#library_phrase_docs) · [`subject_topics`](library-data-dictionary.md#library_subject_topics) · [`topic_decisions`](library-data-dictionary.md#library_topic_decisions) · [`topic_links`](library-data-dictionary.md#library_topic_links) · [`topic_nodes`](library-data-dictionary.md#library_topic_nodes) · [`value_mappings`](library-data-dictionary.md#library_value_mappings)

## Curated genres

These tables retain curated assignments and historical discovery data. The parent column describes an immediate parent. The closure table records each ancestor–descendant pair and its depth. A null mapped genre means ignore. In the 0.6 branch, subject browsing uses subject facets and topics. The topic migration removes the scheduled genre discovery job.

```mermaid
erDiagram
    items ||..o{ item_genres : "item_id"
    genres ||..o{ item_genres : "genre_id"
    genres |o..o{ genres : "parent_id"
    genres ||..o{ genre_tree : "ancestor_id"
    genres ||..o{ genre_tree : "descendant_id"
    account ||..o| genre_tree_state : "user_id"
    items ||..o{ genre_candidates : "item_id"
    genre_mappings |o..o{ genre_candidates : "candidate_key"
    genres |o..o{ genre_mappings : "genre_id"
```

Table definitions · [`genre_candidates`](library-data-dictionary.md#library_genre_candidates) · [`genre_mappings`](library-data-dictionary.md#library_genre_mappings) · [`genre_tree`](library-data-dictionary.md#library_genre_tree) · [`genre_tree_state`](library-data-dictionary.md#library_genre_tree_state) · [`genres`](library-data-dictionary.md#library_genres) · [`item_genres`](library-data-dictionary.md#library_item_genres) · [`items`](library-data-dictionary.md#library_items)

## Lists, sharing and private notes

Lists preserve membership and order. A restored unavailable entry can have null item and file IDs. Saved collections store a filter expression whose results change with the catalogue. A selected-book grant freezes the item and its source file. Each recipient has independent preferences. For a linked note, file_id identifies the note document.

```mermaid
erDiagram
    account ||..o{ lists : "user_id"
    lists ||..o{ list_entries : "list_id"
    items |o..o{ list_entries : "item_id"
    node |o..o{ list_entries : "file_id"
    account ||..o{ saved_collections : "user_id"
    account ||..o{ root_shares : "owner_user_id"
    account ||..o{ root_shares : "recipient_user_id"
    roots ||..o{ root_shares : "root_id"
    node ||..o{ root_shares : "root_file_id"
    root_shares ||..o{ share_books : "grant_id"
    items ||..o{ share_books : "item_id"
    node ||..o{ share_books : "file_id"
    items ||..o{ shared_preferences : "item_id"
    account ||..o{ shared_preferences : "user_id"
    items ||..o{ book_notes : "item_id"
    node ||..o{ book_notes : "file_id"
```

Table definitions · [`book_notes`](library-data-dictionary.md#library_book_notes) · [`items`](library-data-dictionary.md#library_items) · [`list_entries`](library-data-dictionary.md#library_list_entries) · [`lists`](library-data-dictionary.md#library_lists) · [`root_shares`](library-data-dictionary.md#library_root_shares) · [`roots`](library-data-dictionary.md#library_roots) · [`saved_collections`](library-data-dictionary.md#library_saved_collections) · [`share_books`](library-data-dictionary.md#library_share_books) · [`shared_preferences`](library-data-dictionary.md#library_shared_preferences)

## Inference and magazine naming

Folder analysis stores one proposal per job and book. Prepared apply/undo batches carry the selected item identities in their payload. A magazine run initially uses negative item IDs for seed chunks. Each positive row is a book proposal. An enabled rule consumes scan events keyed by the Library file row.

```mermaid
erDiagram
    roots ||..o{ infer_jobs : "root_id"
    infer_jobs ||..o{ infer_results : "job_id"
    items ||..o{ infer_results : "item_id"
    account ||..o{ inference_batches : "user_id"
    account ||..o{ naming_runs : "user_id"
    naming_runs ||..o{ naming_rows : "run_id"
    items |o..o{ naming_rows : "positive item_id"
    naming_runs ||..o{ naming_events : "run_id"
    files ||..o{ naming_events : "file_id"
```

Table definitions · [`files`](library-data-dictionary.md#library_files) · [`infer_jobs`](library-data-dictionary.md#library_infer_jobs) · [`infer_results`](library-data-dictionary.md#library_infer_results) · [`inference_batches`](library-data-dictionary.md#library_inference_batches) · [`items`](library-data-dictionary.md#library_items) · [`naming_events`](library-data-dictionary.md#library_naming_events) · [`naming_rows`](library-data-dictionary.md#library_naming_rows) · [`naming_runs`](library-data-dictionary.md#library_naming_runs) · [`roots`](library-data-dictionary.md#library_roots)

## Duplicate review

A manual job snapshots candidate books, indexes matching keys and materializes pair evidence. A pair payload identifies the two books. Saved choices use the account and comparison signature. The optional browsing index stores reusable per-book terms and lightweight pair hints. A preferred ID has meaning when a decision names a preferred book.

```mermaid
erDiagram
    account ||..o{ dup_jobs : "user_id"
    dup_jobs ||..o{ dup_books : "job_id"
    items ||..o{ dup_books : "item_id"
    dup_books ||..o{ dup_keys : "job_id and item_id"
    dup_jobs ||..o{ dup_pairs : "job_id"
    dup_choices |o..o{ dup_pairs : "signature"
    items |o..o{ dup_choices : "preferred_id"
    account ||..o| dup_state : "user_id"
    items ||..o| dup_index : "item_id"
    dup_index ||..o{ dup_terms : "user_id and item_id"
    items ||..o{ dup_hints : "left_id"
    items ||..o{ dup_hints : "right_id"
    items |o..o{ dup_hints : "preferred_id"
```

Table definitions · [`dup_books`](library-data-dictionary.md#library_dup_books) · [`dup_choices`](library-data-dictionary.md#library_dup_choices) · [`dup_hints`](library-data-dictionary.md#library_dup_hints) · [`dup_index`](library-data-dictionary.md#library_dup_index) · [`dup_jobs`](library-data-dictionary.md#library_dup_jobs) · [`dup_keys`](library-data-dictionary.md#library_dup_keys) · [`dup_pairs`](library-data-dictionary.md#library_dup_pairs) · [`dup_state`](library-data-dictionary.md#library_dup_state) · [`dup_terms`](library-data-dictionary.md#library_dup_terms) · [`items`](library-data-dictionary.md#library_items)

## Provider lookup and usage

Shelf lookup freezes books in chunk payloads. The first chunk points to its own ID as shelf_parent. A processing event may carry a lookup job ID and an external edition ID. Each approved provider-file intent can create one write-back record under the same ID. Throttling, budget windows and dispatch logs use a provider or bucket key. There is no provider master table.

```mermaid
erDiagram
    account ||..o{ lookup_jobs : "user_id"
    lookup_jobs |o..o{ lookup_jobs : "shelf_parent"
    items ||..o{ provider_runs : "item_id"
    lookup_jobs |o..o{ provider_runs : "populated lookup_id"
    items ||..o{ provider_files : "item_id"
    provider_files |o..o| writeback_jobs : "matching id"
    provider ||..o| lookup_quota : "provider"
    provider ||..o{ provider_days : "provider"
    provider ||..o{ provider_calls : "provider"
```

Table definitions · [`items`](library-data-dictionary.md#library_items) · [`lookup_jobs`](library-data-dictionary.md#library_lookup_jobs) · [`lookup_quota`](library-data-dictionary.md#library_lookup_quota) · [`provider_calls`](library-data-dictionary.md#library_provider_calls) · [`provider_days`](library-data-dictionary.md#library_provider_days) · [`provider_files`](library-data-dictionary.md#library_provider_files) · [`provider_runs`](library-data-dictionary.md#library_provider_runs) · [`writeback_jobs`](library-data-dictionary.md#library_writeback_jobs)

## Curation, history and transfer

The inbox decision records the reviewed book revision. Bulk edits retain per-row evidence and outcomes. An archive row is identified within its job by kind and source key. The kind determines the destination entity represented by target_id. Portable dependencies are resolved within the restore job.

```mermaid
erDiagram
    items ||..o| inbox_state : "item_id"
    items ||..o{ change_history : "item_id"
    account ||..o{ curation_jobs : "user_id"
    curation_jobs ||..o{ curation_rows : "job_id"
    items ||..o{ curation_rows : "item_id"
    account ||..o{ portable_jobs : "user_id"
    portable_jobs ||..o{ portable_rows : "job_id"
```

Table definitions · [`change_history`](library-data-dictionary.md#library_change_history) · [`curation_jobs`](library-data-dictionary.md#library_curation_jobs) · [`curation_rows`](library-data-dictionary.md#library_curation_rows) · [`inbox_state`](library-data-dictionary.md#library_inbox_state) · [`items`](library-data-dictionary.md#library_items) · [`portable_jobs`](library-data-dictionary.md#library_portable_jobs) · [`portable_rows`](library-data-dictionary.md#library_portable_rows)

## File operations and OCR

A filing row reserves the source and destination paths for its item. File sync tracks comparison, review, writing and recovery per book. Retained originals and candidates live in private appdata. OCR stores an assessment against the observed file revision and groups tasks by batch token. Result identities and the replacement recovery receipt travel in the task payload.

```mermaid
erDiagram
    account ||..o{ filing_jobs : "user_id"
    filing_jobs ||..o{ filing_rows : "job_id"
    items ||..o{ filing_rows : "item_id"
    filing_rows ||..o{ filing_paths : "job_id and item_id"
    files ||..o{ filing_paths : "library_file_id"
    account ||..o{ file_sync : "user_id"
    file_sync ||..o{ file_sync_rows : "run_id"
    items |o..o{ file_sync_rows : "positive item_id"
    file_sync |o..o{ writeback_jobs : "sync_run_id"
    items ||..o{ writeback_jobs : "item_id"
    items ||..o| ocr_state : "item_id"
    node ||..o{ ocr_state : "file_id"
    items ||..o{ ocr_tasks : "item_id"
    node |o..o{ ocr_tasks : "captured file_id"
```

Table definitions · [`file_sync`](library-data-dictionary.md#library_file_sync) · [`file_sync_rows`](library-data-dictionary.md#library_file_sync_rows) · [`files`](library-data-dictionary.md#library_files) · [`filing_jobs`](library-data-dictionary.md#library_filing_jobs) · [`filing_paths`](library-data-dictionary.md#library_filing_paths) · [`filing_rows`](library-data-dictionary.md#library_filing_rows) · [`items`](library-data-dictionary.md#library_items) · [`ocr_state`](library-data-dictionary.md#library_ocr_state) · [`ocr_tasks`](library-data-dictionary.md#library_ocr_tasks) · [`writeback_jobs`](library-data-dictionary.md#library_writeback_jobs)

## Readers and devices

State is private to the reader, item and adapter. A KOReader document binding ties an account digest to a particular item, file, revision and grant context. A grant ID of zero denotes an owned book. Each device records the generation it observed for a binding. Reader tokens and payloads have adapter-specific lifetimes.

```mermaid
erDiagram
    account ||..o{ read_devices : "user_id"
    account ||..o{ read_state : "user_id"
    items ||..o{ read_state : "item_id"
    items ||..o{ read_documents : "item_id"
    node ||..o{ read_documents : "file_id"
    root_shares |o..o{ read_documents : "positive grant_id"
    read_devices ||..o{ read_observed : "login"
    read_documents ||..o{ read_observed : "binding_id"
```

Table definitions · [`items`](library-data-dictionary.md#library_items) · [`read_devices`](library-data-dictionary.md#library_read_devices) · [`read_documents`](library-data-dictionary.md#library_read_documents) · [`read_observed`](library-data-dictionary.md#library_read_observed) · [`read_state`](library-data-dictionary.md#library_read_state) · [`root_shares`](library-data-dictionary.md#library_root_shares)
