# Library field and index dictionary

Schema at `0.6.4-rc.9`, through `Version000604Date20261221100000`. The table names are logical names. Nextcloud prepends its configured database prefix. Each entry describes one table, all declared columns and the ordered columns of each primary, unique or secondary index. [ER diagrams](library-data-model.md) · [Process description](library-processes.md)

## Conventions

Types and length limits follow the portable schema. Unsigned and generated identities are marked where declared. **Required** means the column disallows SQL NULL. A dash in the default column means the declaration has no explicit default. An empty string default is shown as `''`. JSON structures are encoded in text columns. A timestamp’s unit belongs to its producer. Byte counts, milliseconds and provider-event microseconds should be interpreted accordingly.

The XML supplies the field declarations and logical primary-key names. Database engines can choose different primary-key names. The installed-schema check compares each declared index with its physical column order and uniqueness. Two earlier indexes use a 191-character prefix on a bounded path or creator column where the engine supports it. [XML reference](../appinfo/database.xml) · [Catalogue indexes](../lib/Migration/Version000600Date20261216220000.php) · [Facet index](../lib/Migration/Version000600Date20261216220100.php)

## Contents

- **Shelves, files and scans** — [`editions`](#library_editions), [`files`](#library_files), [`filing_rules`](#library_filing_rules), [`items`](#library_items), [`roots`](#library_roots), [`scan_changes`](#library_scan_changes), [`scan_jobs`](#library_scan_jobs), [`scan_schedule`](#library_scan_schedule), [`shelf_sync`](#library_shelf_sync), [`thumbnail_users`](#library_thumbnail_users)
- **Credits and series** — [`author_operations`](#library_author_operations), [`author_state`](#library_author_state), [`author_tasks`](#library_author_tasks), [`authors`](#library_authors), [`item_authors`](#library_item_authors), [`item_series`](#library_item_series), [`series`](#library_series), [`series_operations`](#library_series_operations), [`series_state`](#library_series_state)
- **Subjects, classifications and search** — [`item_facets`](#library_item_facets), [`item_identifiers`](#library_item_identifiers), [`item_search_grams`](#library_item_search_grams), [`language_candidates`](#library_language_candidates), [`language_mappings`](#library_language_mappings), [`name_search`](#library_name_search), [`phrase_docs`](#library_phrase_docs), [`subject_topics`](#library_subject_topics), [`topic_decisions`](#library_topic_decisions), [`topic_links`](#library_topic_links), [`topic_nodes`](#library_topic_nodes), [`value_mappings`](#library_value_mappings)
- **Curated genres** — [`genre_candidates`](#library_genre_candidates), [`genre_mappings`](#library_genre_mappings), [`genre_tree`](#library_genre_tree), [`genre_tree_state`](#library_genre_tree_state), [`genres`](#library_genres), [`item_genres`](#library_item_genres)
- **Lists, sharing and private notes** — [`book_notes`](#library_book_notes), [`list_entries`](#library_list_entries), [`lists`](#library_lists), [`root_shares`](#library_root_shares), [`saved_collections`](#library_saved_collections), [`share_books`](#library_share_books), [`shared_preferences`](#library_shared_preferences)
- **Inference and magazine naming** — [`infer_jobs`](#library_infer_jobs), [`infer_results`](#library_infer_results), [`inference_batches`](#library_inference_batches), [`naming_events`](#library_naming_events), [`naming_rows`](#library_naming_rows), [`naming_runs`](#library_naming_runs)
- **Duplicate review** — [`dup_books`](#library_dup_books), [`dup_choices`](#library_dup_choices), [`dup_hints`](#library_dup_hints), [`dup_index`](#library_dup_index), [`dup_jobs`](#library_dup_jobs), [`dup_keys`](#library_dup_keys), [`dup_pairs`](#library_dup_pairs), [`dup_state`](#library_dup_state), [`dup_terms`](#library_dup_terms)
- **Provider lookup and usage** — [`lookup_jobs`](#library_lookup_jobs), [`lookup_quota`](#library_lookup_quota), [`provider_calls`](#library_provider_calls), [`provider_days`](#library_provider_days), [`provider_files`](#library_provider_files), [`provider_runs`](#library_provider_runs)
- **Curation, history and transfer** — [`change_history`](#library_change_history), [`curation_jobs`](#library_curation_jobs), [`curation_rows`](#library_curation_rows), [`inbox_state`](#library_inbox_state), [`portable_jobs`](#library_portable_jobs), [`portable_rows`](#library_portable_rows)
- **File operations and OCR** — [`file_sync`](#library_file_sync), [`file_sync_rows`](#library_file_sync_rows), [`filing_jobs`](#library_filing_jobs), [`filing_paths`](#library_filing_paths), [`filing_rows`](#library_filing_rows), [`ocr_state`](#library_ocr_state), [`ocr_tasks`](#library_ocr_tasks), [`writeback_jobs`](#library_writeback_jobs)
- **Readers and devices** — [`read_devices`](#library_read_devices), [`read_documents`](#library_read_documents), [`read_observed`](#library_read_observed), [`read_state`](#library_read_state)

## Shelves, files and scans

### library_editions

Owner-selected groups of publication formats and their last shared bibliographic corrections.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `title` | string(255) | no | — |
| `publisher` | string(255) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `lib_edition_pk` | `id` |
| Index | `lib_editions_owner` | `user_id`, `id` |

### library_files

Nextcloud file identity, observed paths/revisions, scan diagnostics and shelf/date/type worklist ordering.

file_id is the Nextcloud node. metadata_input_fingerprint includes the publication and its OPF observation. metadata_extractor_revision identifies the extractor rules. local_identity, local_sample and local_revision support reconciliation on supported Local mounts. ocr_metadata_sha256 identifies the metadata checked before PDF replacement.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | integer unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `root_id` | integer unsigned | yes | — |
| `file_id` | integer unsigned | yes | — |
| `cached_path` | string(1024) | yes | — |
| `mime_type` | string(255) | yes | — |
| `extension` | string(32) | no | — |
| `etag` | string(255) | no | — |
| `mtime` | integer unsigned | no | — |
| `size` | bigint unsigned | no | — |
| `metadata_input_fingerprint` | string(64) | no | — |
| `metadata_extractor_revision` | string(64) | no | — |
| `ocr_metadata_sha256` | string(64) | no | — |
| `scan_status` | string(32) | yes | `indexed` |
| `scan_error` | string(1024) | no | — |
| `last_scanned_at` | integer unsigned | yes | — |
| `created_at` | integer unsigned | yes | — |
| `updated_at` | integer unsigned | yes | — |
| `local_identity` | string(64) | no | — |
| `local_revision` | string(64) | no | — |
| `local_sample` | string(64) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Index | `lib_shelf_sync_cursor` | `root_id`, `id` |
| Index | `lib_catalogue_count_files` | `user_id`, `id`, `scan_status`, `root_id`, `extension` |
| Index | `library_local_id_idx` | `user_id`, `root_id`, `local_identity` |
| Primary | `library_files_id` | `id` |
| Index | `library_files_user_id` | `user_id` |
| Index | `library_files_usr_path` | `user_id`, `cached_path` (191) |
| Index | `library_files_usr_page` | `user_id`, `id`, `scan_status`, `root_id` |
| Index | `library_files_usr_root_mtime` | `user_id`, `root_id`, `mtime`, `id` |
| Index | `library_files_usr_root_ext` | `user_id`, `root_id`, `extension`, `id` |
| Index | `library_files_root_id` | `root_id` |
| Index | `library_files_usr_root_status` | `user_id`, `root_id`, `scan_status` |
| Index | `library_files_usr_status_scan` | `user_id`, `scan_status`, `last_scanned_at` |
| Unique | `library_files_file_id_unique` | `user_id`, `file_id` |
| Index | `lib_files_incoming` | `user_id`, `created_at`, `id` |

### library_filing_rules

Administrator-managed shelf filing definitions and revisions.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | integer(4) identity | yes | — |
| `name` | string(120) | yes | — |
| `revision` | integer(4) | yes | `1` |
| `definition` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_filing_rules_pk` | `id` |

### library_items

Catalogue metadata, ordered authors, series migration status, genre/language discovery markers, search-index version, provenance, field protection, review flags, reversible deletion mark and cover revision.

field_sources records per-field provenance, field_values records candidate evidence, and protected_fields_json identifies corrected fields. A null protection list on an older edited item preserves whole-item protection. authors_json holds ordered source credits. The source issue label and cover-date range are separate from issue_search_key. format_sort, workflow_sort_rank, review flags, scanner_index_hash and search_index_version support derived lookups and refresh decisions.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `edition_id` | string(32) | no | — |
| `author_source_hash` | string(64) | no | — |
| `author_sync_status` | smallint | yes | `1` |
| `scanner_index_hash` | string(64) | no | — |
| `search_index_version` | smallint | no | — |
| `authors_json` | text | no | — |
| `series_name` | string(255) | no | — |
| `series_number` | string(64) | no | — |
| `series_sync_status` | smallint | yes | `1` |
| `genre` | string(255) | no | — |
| `genre_suggestion_hash` | string(64) | no | — |
| `language_review_hash` | string(64) | no | — |
| `id` | integer unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `library_file_id` | integer unsigned | yes | — |
| `publication_type` | string(32) | yes | `other` |
| `title` | string(512) | yes | — |
| `subtitle` | string(512) | no | — |
| `creators` | string(1024) | no | — |
| `publication` | string(512) | no | — |
| `publication_date` | string(64) | no | — |
| `language` | string(64) | no | — |
| `publisher` | string(512) | no | — |
| `metadata_source` | string(32) | yes | `filename` |
| `user_edited` | boolean | yes | `false` |
| `protected_fields_json` | text | no | — |
| `field_sources` | text | no | — |
| `field_values` | text | no | — |
| `starred` | boolean | yes | `false` |
| `marked_for_deletion_at` | integer | no | — |
| `format_sort` | string(32) | yes | `''` |
| `last_opened_at` | integer | no | — |
| `description` | text | no | — |
| `workflow_status` | string(32) | no | — |
| `workflow_sort_rank` | smallint unsigned | yes | `7` |
| `subjects_json` | text | no | — |
| `classifications_json` | text | no | — |
| `personal_rating` | integer | no | — |
| `cover_override_url` | string(2048) | no | — |
| `cover_override_data` | text | no | — |
| `cover_revision` | string(32) | no | — |
| `cover_override_mime_type` | string(120) | no | — |
| `needs_metadata` | boolean | yes | `false` |
| `cover_review` | boolean | yes | `false` |
| `no_publication` | boolean | yes | `false` |
| `quality_scanner` | boolean | yes | `false` |
| `title_from_filename` | boolean | yes | `false` |
| `no_description` | boolean | yes | `false` |
| `weak_metadata` | boolean | yes | `false` |
| `unreviewed_import` | boolean | yes | `false` |
| `created_at` | integer unsigned | yes | — |
| `updated_at` | integer unsigned | yes | — |
| `printed_issue` | string(64) | no | — |
| `issue_search_key` | string(64) | no | — |
| `cover_date_end` | string(10) | no | — |
| `cover_date_label` | string(128) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Index | `lib_items_edition` | `user_id`, `edition_id`, `id` |
| Index | `lib_catalogue_topic_page` | `id`, `user_id`, `marked_for_deletion_at`, `title`, `library_file_id` |
| Index | `lib_catalogue_count_items` | `user_id`, `marked_for_deletion_at`, `library_file_id` |
| Index | `lib_mag_issue_key` | `user_id`, `issue_search_key` |
| Primary | `library_items_id` | `id` |
| Index | `library_items_user_id` | `user_id` |
| Unique | `library_items_file_unique` | `library_file_id` |
| Index | `library_items_usr_title_page` | `user_id`, `title`, `id`, `library_file_id` |
| Index | `library_items_usr_delete_mark` | `user_id`, `marked_for_deletion_at`, `id` |
| Index | `library_items_usr_pubdate_page` | `user_id`, `publication_date`, `title`, `id` |
| Index | `library_items_usr_publication_page` | `user_id`, `publication`, `publication_date`, `id` |
| Index | `library_items_usr_lastopen_page` | `user_id`, `last_opened_at`, `title`, `id` |
| Index | `library_items_usr_format_page` | `user_id`, `format_sort`, `title`, `id` |
| Index | `library_items_usr_wfrank_title` | `user_id`, `workflow_sort_rank`, `title`, `id` |
| Index | `library_genre_discovery` | `genre_suggestion_hash`, `id` |
| Index | `library_language_discovery` | `language_review_hash`, `id` |
| Index | `library_search_rebuild` | `search_index_version`, `id` |
| Index | `library_series_pending` | `series_sync_status`, `id` |
| Index | `library_series_user_status` | `user_id`, `series_sync_status`, `id` |
| Index | `library_author_pending` | `author_sync_status`, `id` |
| Index | `library_author_user_status` | `user_id`, `author_sync_status`, `id` |
| Index | `library_items_usr_title` | `user_id`, `title` |
| Index | `library_items_usr_file` | `user_id`, `library_file_id` |
| Index | `library_items_usr_pubdate` | `user_id`, `publication_date` |
| Index | `library_items_usr_publication` | `user_id`, `publication`, `publication_date` |
| Index | `library_items_usr_lastopen` | `user_id`, `last_opened_at` |
| Index | `library_items_usr_workflow` | `user_id`, `workflow_status` |
| Index | `library_items_usr_publisher` | `user_id`, `publisher` |
| Index | `library_items_usr_creator` | `user_id`, `creators` (191) |
| Index | `library_items_usr_type_title_file` | `user_id`, `publication_type`, `title`, `library_file_id` |
| Index | `library_items_usr_type_file` | `user_id`, `publication_type`, `library_file_id` |
| Index | `library_items_usr_edit_title` | `user_id`, `user_edited`, `title`, `library_file_id` |
| Index | `library_items_usr_needmeta_title` | `user_id`, `needs_metadata`, `title`, `library_file_id` |
| Index | `library_items_usr_coverrev_title` | `user_id`, `cover_review`, `title`, `library_file_id` |
| Index | `library_items_usr_nopub_title` | `user_id`, `no_publication`, `title`, `library_file_id` |
| Index | `library_items_usr_titlefile_title` | `user_id`, `title_from_filename`, `title`, `library_file_id` |
| Index | `library_items_usr_nodesc_title` | `user_id`, `no_description`, `title`, `library_file_id` |
| Index | `library_items_usr_weakmeta_title` | `user_id`, `weak_metadata`, `title`, `library_file_id` |
| Index | `library_items_usr_unrevimp_title` | `user_id`, `unreviewed_import`, `title`, `library_file_id` |
| Index | `library_items_usr_star_title` | `user_id`, `starred`, `title`, `library_file_id` |
| Index | `lib_item_changes` | `user_id`, `user_edited`, `updated_at`, `id` |

### library_roots

User-selected source folders and scan configuration. In `scan_interval`, null inherits the personal schedule, zero selects manual scans, and a positive value sets the interval in seconds. The due time, job ID and full checkpoint on this row track shelf-scoped scheduled work.

The normalized path is hashed for the per-owner unique key. Renaming a shelf label does not change its ID.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `scan_interval` | integer | no | — |
| `scan_full_revision` | string(128) | no | — |
| `scan_due_at` | bigint | yes | `0` |
| `scan_job_id` | bigint | yes | `0` |
| `scan_full_at` | bigint | yes | `0` |
| `sync_mode` | string(16) | yes | `legacy` |
| `sync_layout` | string(20) | yes | `keep` |
| `sync_epoch` | integer(4) | yes | `0` |
| `sync_cursor` | bigint(8) | yes | `0` |
| `filing_rule` | integer(4) | yes | `0` |
| `filing_generation` | integer(4) | yes | `0` |
| `filing_cutoff` | bigint(8) | yes | `0` |
| `filing_discover` | integer(4) | yes | `0` |
| `filing_batch` | text | no | — |
| `sync_plan` | text | no | — |
| `id` | integer unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `path` | string(1024) | yes | — |
| `path_hash` | string(64) | yes | — |
| `label` | string(255) | no | — |
| `enabled` | boolean | yes | `true` |
| `last_scan_at` | integer unsigned | no | — |
| `created_at` | integer unsigned | yes | — |
| `updated_at` | integer unsigned | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Index | `lib_root_filing_rule` | `filing_rule` |
| Primary | `library_roots_id` | `id` |
| Index | `library_roots_user_id` | `user_id` |
| Unique | `library_roots_usr_path_hash` | `user_id`, `path_hash` |
| Index | `lib_shelf_scan_due` | `scan_due_at`, `user_id` |

### library_scan_changes

File and directory events coalesce by owner, shelf and target. The hash includes the shelf ID and target type. A scoped job acknowledges the generations it captured for its shelf. A zero `root_id` identifies a legacy entry awaiting redistribution for selective scanning.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `root_id` | bigint | yes | `0` |
| `user_id` | string(64) | yes | — |
| `path_hash` | string(64) | yes | — |
| `target_path` | string(1024) | yes | — |
| `is_directory` | boolean | yes | `false` |
| `generation` | bigint | yes | `1` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_scan_changes_pk` | `user_id`, `path_hash` |
| Index | `lib_journal_root` | `user_id`, `root_id`, `path_hash` |

### library_scan_jobs

Scan history, counters, heartbeat and current progress.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `unsupported_archives` | integer | no | — |
| `error_samples` | text | no | — |
| `id` | integer unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(32) | yes | `running` |
| `scope_type` | string(32) | yes | `all` |
| `root_id` | integer unsigned | no | — |
| `roots_total` | integer unsigned | yes | `0` |
| `files_indexed` | integer unsigned | yes | `0` |
| `files_added` | integer unsigned | yes | `0` |
| `paths_updated` | integer unsigned | yes | `0` |
| `files_unchanged` | integer unsigned | yes | `0` |
| `files_missing` | integer unsigned | yes | `0` |
| `error_count` | integer unsigned | yes | `0` |
| `metadata_errors` | integer unsigned | yes | `0` |
| `fingerprint_skips` | integer unsigned | yes | `0` |
| `cached_warning_skips` | integer(4) | yes | `0` |
| `metadata_extractions` | integer unsigned | yes | `0` |
| `item_refreshes` | integer unsigned | yes | `0` |
| `summary` | text | no | — |
| `started_at` | integer unsigned | yes | — |
| `run_started_at` | bigint unsigned | no | — |
| `last_progress_at` | bigint unsigned | no | — |
| `current_path` | string(1024) | no | — |
| `duration_ms` | bigint unsigned | no | — |
| `finished_at` | integer unsigned | no | — |
| `scope_path` | string(1024) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_scan_jobs_id` | `id` |
| Index | `library_scan_jobs_user_started` | `user_id`, `started_at` |

### library_scan_schedule

Automatic scan interval, full checkpoint, scanner/root revisions and last job.

A successful full scan can checkpoint the scanner revision and the enabled-root set together. last_job_id records the scheduled scan when assigned.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `interval_seconds` | bigint | yes | `0` |
| `next_run_at` | bigint | yes | `0` |
| `last_job_id` | bigint | yes | `0` |
| `last_full_at` | bigint | yes | `0` |
| `last_full_revision` | string(64) | no | — |
| `last_full_roots_hash` | string(64) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_scan_schedule_pk` | `user_id` |
| Index | `library_scan_schedule_due` | `next_run_at` |

### library_shelf_sync

Per-item checkpoint and evidence for managed metadata sync and filing.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `filing_dirty` | integer(4) | yes | `0` |
| `filing_run` | string(32) | no | — |
| `filing_state` | string(16) | no | — |
| `item_id` | bigint(8) | yes | — |
| `root_id` | bigint(8) | yes | — |
| `user_id` | string(64) | yes | — |
| `epoch` | integer(4) | yes | `0` |
| `due_at` | integer(4) | yes | `0` |
| `generation` | integer(4) | yes | `0` |
| `last_ok` | integer(4) | yes | `0` |
| `attempts` | integer(4) | yes | `0` |
| `imports` | integer(4) | yes | `0` |
| `writes` | integer(4) | yes | `0` |
| `moves` | integer(4) | yes | `0` |
| `status` | string(16) | yes | `pending` |
| `local_only` | text | no | — |
| `evidence` | text | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Index | `lib_filing_batch` | `root_id`, `filing_run`, `filing_state` |
| Primary | `library_shelf_sync_pk` | `item_id` |
| Index | `lib_shelf_sync_work` | `due_at`, `item_id` |
| Index | `lib_shelf_sync_view` | `root_id`, `epoch`, `status`, `item_id` |

### library_thumbnail_users

Thumbnail-cache owners, retained after root removal.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_thumbnail_user_pk` | `user_id` |

## Credits and series

### library_author_operations

Account-private before/after journal, bounded payload, small history summaries and conditional undo.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | — |
| `undone` | smallint | yes | `0` |
| `source_name` | string(255) | yes | — |
| `target_name` | string(255) | yes | — |
| `book_count` | integer(4) | yes | — |
| `is_merge` | smallint | yes | — |
| `payload` | text(16777215) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_author_ops_pk` | `id` |
| Index | `library_author_ops_user` | `user_id`, `created_at`, `id` |

### library_author_state

Per-user transaction coordination for identity reuse.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `updated_at` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_author_state_pk` | `user_id` |

### library_author_tasks

Account-private queued merge/undo state, worker claim, preview checkpoint and completion result.

source_id and target_id refer to author identities. operation_id relates a task to its journal entry when available.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `action` | string(8) | yes | — |
| `source_id` | bigint unsigned | no | — |
| `target_id` | bigint unsigned | no | — |
| `operation_id` | string(32) | no | — |
| `preview_token` | string(64) | no | — |
| `claim_token` | string(32) | no | — |
| `book_count` | integer(4) | yes | — |
| `status` | string(16) | yes | — |
| `error_code` | string(32) | no | — |
| `created_at` | bigint | yes | — |
| `updated_at` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_author_tasks_pk` | `id` |
| Index | `library_author_tasks_user` | `user_id`, `created_at`, `id` |
| Index | `library_author_tasks_due` | `status`, `updated_at` |

### library_authors

Per-user identities, conservative comparison keys, preferred/sort names and provenance.

A comparison key may identify multiple homonyms. A merged identity redirects to the surviving author. photo_key addresses a private portrait in appdata.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `display_name` | string(255) | yes | — |
| `sort_name` | string(255) | yes | — |
| `given_name` | string(255) | no | — |
| `family_name` | string(255) | no | — |
| `comparison_key` | string(64) | yes | — |
| `normalization_version` | smallint | yes | `1` |
| `revision` | bigint | yes | `1` |
| `field_sources` | text | no | — |
| `merged_into` | bigint unsigned | no | — |
| `biography` | text | no | — |
| `photo_key` | string(36) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Index | `lib_author_search_names` | `user_id`, `merged_into`, `display_name`, `sort_name` |
| Primary | `library_authors_pk` | `id` |
| Index | `library_authors_lookup` | `user_id`, `comparison_key` |
| Index | `library_authors_sort` | `user_id`, `sort_name`, `id` |
| Index | `library_authors_display` | `user_id`, `merged_into`, `display_name`, `id` |

### library_item_authors

Ordered book credits link each position to an author identity and preserve the original credit. Position is unique within the owner and book.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `author_id` | bigint unsigned | yes | — |
| `position` | integer | yes | — |
| `source_name` | string(255) | yes | — |
| `source_sort_name` | string(255) | no | — |
| `assignment_source` | string(32) | yes | — |
| `revision` | bigint | yes | `1` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_item_authors_pk` | `id` |
| Unique | `library_item_author_position` | `user_id`, `item_id`, `position` |
| Index | `library_author_books` | `user_id`, `author_id`, `item_id` |

### library_item_series

Book-to-series slots with source name, part number and assignment provenance.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `slot` | smallint | yes | — |
| `series_id` | bigint unsigned | yes | — |
| `part_number` | string(64) | no | — |
| `source_name` | string(255) | yes | — |
| `source_number` | string(64) | no | — |
| `revision` | bigint | yes | `1` |
| `assignment_source` | string(16) | yes | `import` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_item_series_pk` | `user_id`, `item_id`, `slot` |
| Index | `library_series_books` | `user_id`, `series_id`, `item_id` |

### library_series

Per-user preferred series names, descriptions and merge redirects.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `display_name` | string(255) | yes | — |
| `comparison_key` | string(64) | yes | — |
| `description` | text | no | — |
| `revision` | bigint | yes | `1` |
| `merged_into` | bigint unsigned | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_series_pk` | `id` |
| Index | `library_series_lookup` | `user_id`, `comparison_key` |
| Index | `library_series_sort` | `user_id`, `display_name`, `id` |

### library_series_operations

Account-private move/merge snapshots and conditional Undo history.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | — |
| `undone` | smallint | yes | `0` |
| `source_name` | string(255) | yes | — |
| `target_name` | string(255) | yes | — |
| `book_count` | integer(4) | yes | — |
| `is_merge` | smallint | yes | — |
| `payload` | text(16777215) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_series_ops_pk` | `id` |
| Index | `library_series_ops_user` | `user_id`, `created_at`, `id` |

### library_series_state

Per-user series backfill and edit coordination.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `updated_at` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_series_state_pk` | `user_id` |

## Subjects, classifications and search

### library_item_facets

Indexed creators, subjects, classifications and tag/filter values.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `facet_type` | string(32) | yes | — |
| `facet_value` | string(255) | yes | — |
| `normalized_value` | string(255) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_facets_id` | `id` |
| Index | `library_facets_lookup` | `user_id`, `facet_type`, `normalized_value`, `facet_value`, `item_id` |
| Index | `library_facets_exact` | `user_id`, `facet_type`, `facet_value`, `item_id` |
| Unique | `library_facets_item_unique` | `item_id`, `facet_type`, `normalized_value` |

### library_item_identifiers

Normalized ISBN, ISSN, ASIN and GGKEY values and identifier provenance.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | integer unsigned identity | yes | — |
| `item_id` | integer unsigned | yes | — |
| `user_id` | string(64) | yes | — |
| `scheme` | string(32) | yes | — |
| `display_value` | string(128) | yes | — |
| `normalized_value` | string(128) | yes | — |
| `source` | string(64) | yes | `user` |
| `user_edited` | boolean | yes | `false` |
| `valid` | boolean | yes | `true` |
| `created_at` | integer unsigned | yes | — |
| `updated_at` | integer unsigned | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_ident_id` | `id` |
| Index | `library_ident_item` | `item_id` |
| Index | `library_ident_user_scheme_value` | `user_id`, `scheme`, `normalized_value` |

### library_item_search_grams

Materialized substring-search keys.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | integer unsigned | yes | — |
| `gram` | string(32) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_search_grams_id` | `id` |
| Index | `library_search_grams_lookup` | `user_id`, `gram`, `item_id` |
| Unique | `library_search_grams_item_unique` | `item_id`, `gram` |

### library_language_candidates

Per-book unresolved source-language evidence and application status.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `source_key` | string(64) | yes | — |
| `source_value` | string(255) | yes | — |
| `applied_code` | string(64) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_language_candidates_pk` | `user_id`, `item_id` |
| Index | `library_language_candidate_lookup` | `user_id`, `source_key`, `item_id` |

### library_language_mappings

Account-wide language mapping or ignore decisions.

A null language_codes persists an ignore decision.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `source_key` | string(64) | yes | — |
| `language_codes` | string(64) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_language_mappings_pk` | `user_id`, `source_key` |

### library_name_search

Normalized titles, subtitles and author credits. MariaDB and MySQL also index search tokens.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `item_id` | integer unsigned | yes | — |
| `user_id` | string(64) | yes | — |
| `title_key` | text | yes | — |
| `subtitle_key` | text | yes | — |
| `author_key` | text | yes | — |
| `source_credit` | string(1024) | no | — |
| `tokens` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_name_search_pk` | `item_id` |
| Index | `library_name_search_user` | `user_id` |

### library_phrase_docs

Normalized book text for phrase search.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `item_id` | integer unsigned | yes | — |
| `user_id` | string(64) | yes | — |
| `tokens` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_phrase_docs_pk` | `item_id` |
| Index | `library_phrase_user` | `user_id` |

### library_subject_topics

Account topic migration state with the preserved legacy JSON graph.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `indexed` | integer | yes | `0` |
| `user_id` | string(64) | yes | — |
| `links_json` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_subject_topics_pk` | `user_id` |

### library_topic_decisions

Per-owner decisions keyed by vocabulary proposal.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `proposal_key` | string(64) | yes | — |
| `decision` | string(12) | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `lib_topic_dec_pk` | `user_id`, `proposal_key` |

### library_topic_links

Account topic edges from a parent topic ID to a child topic ID.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `parent_id` | bigint | yes | — |
| `child_id` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `lib_topic_edge_pk` | `user_id`, `parent_id`, `child_id` |
| Index | `lib_topic_parents` | `user_id`, `child_id`, `parent_id` |

### library_topic_nodes

Account topic identities, labels and display captions.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint identity | yes | — |
| `user_id` | string(64) | yes | — |
| `label_key` | string(64) | yes | — |
| `label` | string(255) | yes | — |
| `caption` | string(255) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `lib_topic_node_pk` | `id` |
| Unique | `lib_topic_node_key` | `user_id`, `label_key` |
| Index | `lib_topic_node_label` | `user_id`, `label` |

### library_value_mappings

Owner’s reversible publisher and subject spellings used for catalogue filters, grouping and suggestions.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `field_type` | string(16) | yes | — |
| `source_key` | string(64) | yes | — |
| `source_value` | string(255) | yes | — |
| `target_value` | string(255) | yes | — |
| `created_at` | integer | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_value_mappings_pk` | `user_id`, `field_type`, `source_key` |
| Index | `library_value_mapping_target` | `user_id`, `field_type`, `target_value` |

## Curated genres

### library_genre_candidates

Per-book source, subject and folder suggestion evidence.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `candidate_key` | string(64) | yes | — |
| `display_name` | string(255) | yes | — |
| `source_kind` | string(16) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_genre_candidates_pk` | `user_id`, `item_id`, `candidate_key` |
| Index | `library_genre_candidate_lookup` | `user_id`, `candidate_key`, `item_id` |

### library_genre_mappings

Account-wide accepted or ignored suggestion decisions.

A null genre_id persists an ignore decision.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `candidate_key` | string(64) | yes | — |
| `genre_id` | bigint unsigned | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_genre_mappings_pk` | `user_id`, `candidate_key` |
| Index | `library_genre_mapping_target` | `user_id`, `genre_id` |

### library_genre_tree

Materialized transitive closure of curated genre parents. Each distinct ancestor and descendant pair has a positive depth.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `ancestor_id` | bigint | yes | — |
| `descendant_id` | bigint | yes | — |
| `depth` | smallint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `lib_genre_tree_pk` | `user_id`, `ancestor_id`, `descendant_id` |
| Index | `lib_genre_ancestors` | `user_id`, `descendant_id`, `ancestor_id` |

### library_genre_tree_state

Revision used to serialize changes to one account’s genre hierarchy.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `revision` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `lib_genre_tree_state_pk` | `user_id` |

### library_genres

Account-owned curated genre names and comparison keys.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `display_name` | string(255) | yes | — |
| `comparison_key` | string(64) | yes | — |
| `parent_id` | bigint | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_genres_pk` | `id` |
| Unique | `library_genres_unique` | `user_id`, `comparison_key` |
| Index | `library_genres_sort` | `user_id`, `display_name` |
| Index | `lib_genre_parent` | `user_id`, `parent_id`, `id` |

### library_item_genres

Book-to-genre assignments, including inactive manually removed links.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `genre_id` | bigint unsigned | yes | — |
| `active` | smallint | yes | `1` |
| `assignment_source` | string(16) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_item_genres_pk` | `user_id`, `item_id`, `genre_id` |
| Index | `library_genre_books` | `user_id`, `genre_id`, `active`, `item_id` |

## Lists, sharing and private notes

### library_book_notes

Links a reader’s accessible publication to a note file in that reader’s Files. The note body lives in the file.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint identity | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | `0` |
| `item_id` | bigint | yes | — |
| `file_id` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Unique | `lib_note_item_file` | `user_id`, `item_id`, `file_id` |

### library_list_entries

List membership, source file IDs, order and private book notes.

The parent list supplies ownership. A live entry stores the Nextcloud publication file ID as well as the item ID. unavailable_title preserves a restored placeholder.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | integer unsigned identity | yes | — |
| `list_id` | integer unsigned | yes | — |
| `item_id` | integer unsigned | no | — |
| `file_id` | bigint unsigned | no | — |
| `position` | integer | yes | — |
| `note` | text | yes | — |
| `created_at` | integer | yes | — |
| `unavailable_title` | string(512) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_list_entries_id` | `id` |
| Unique | `library_list_entry_unique` | `list_id`, `item_id` |
| Index | `library_list_entry_order` | `list_id`, `position`, `id` |

### library_lists

Private list owners, names, descriptions and revision tokens.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | integer unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `name` | string(120) | yes | — |
| `description` | text | yes | — |
| `revision` | integer | yes | `1` |
| `created_at` | integer | yes | — |
| `updated_at` | integer | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_lists_id` | `id` |
| Index | `library_lists_owner` | `user_id`, `id` |

### library_root_shares

Named-user grants for one owned root, its Files identity, access mode and optional selected-list label. Legacy recovery marker remains for interrupted Files-share creation.

owner_user_id owns the shelf. recipient_user_id receives access. The files mode depends on Files permissions. library_only checks the selected snapshot against the owner’s live file.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint unsigned identity | yes | — |
| `owner_user_id` | string(64) | yes | — |
| `recipient_user_id` | string(64) | yes | — |
| `root_id` | integer unsigned | yes | — |
| `root_file_id` | bigint unsigned | yes | — |
| `managed_share_id` | string(64) | no | — |
| `recovery_token` | string(32) | no | — |
| `access_mode` | string(16) | yes | `files` |
| `scope_name` | string(120) | no | — |
| `revoked_at` | integer unsigned | no | — |
| `created_at` | integer unsigned | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_root_shares_pk` | `id` |
| Unique | `library_root_shares_owner_unique` | `owner_user_id`, `root_id`, `recipient_user_id` |
| Index | `library_root_shares_recipient` | `recipient_user_id`, `id` |
| Index | `library_root_shares_root` | `owner_user_id`, `root_id` |

### library_saved_collections

Named saved filter definitions.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | integer unsigned identity | yes | — |
| `user_id` | string(64) | yes | — |
| `name` | string(120) | yes | — |
| `filters_json` | text | yes | — |
| `created_at` | integer unsigned | yes | — |
| `updated_at` | integer unsigned | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_saved_collections_id` | `id` |
| Index | `library_saved_coll_user` | `user_id` |
| Unique | `library_saved_coll_user_name` | `user_id`, `name` |

### library_share_books

Fixed selected-book snapshot for Library-only grants, bound to the source file ID. No publication or personal metadata is copied.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `grant_id` | bigint unsigned | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `file_id` | bigint unsigned | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_share_books_pk` | `grant_id`, `item_id` |

### library_shared_preferences

The recipient’s star, reading status and last-opened time for a shared item across its grants.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint unsigned | yes | — |
| `starred` | boolean | yes | `0` |
| `workflow_status` | string(32) | yes | `''` |
| `last_opened_at` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_share_prefs_pk` | `user_id`, `item_id` |
| Index | `library_share_prefs_item_idx` | `item_id` |

## Inference and magazine naming

### library_infer_jobs

Frozen whole-folder rule definitions, scope, progress and expiry.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(16) | yes | — |
| `payload` | text | yes | — |
| `root_id` | bigint | yes | — |
| `cursor_id` | bigint | yes | — |
| `max_id` | bigint | yes | — |
| `total` | bigint | yes | — |
| `processed` | bigint | yes | — |
| `bytes` | bigint | yes | — |
| `created_at` | bigint | yes | — |
| `expires_at` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_infer_job_pk` | `id` |
| Index | `library_infer_job_user` | `user_id`, `created_at` |
| Index | `library_infer_job_expiry` | `expires_at` |

### library_infer_results

Saved per-book extraction proposals and review status.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `job_id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `status` | string(16) | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_infer_result_pk` | `job_id`, `item_id` |
| Index | `library_infer_result_page` | `job_id`, `status`, `item_id` |
| Index | `library_infer_result_user` | `user_id` |

### library_inference_batches

Prepared/applied review snapshots and conditional Undo history.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(16) | yes | — |
| `payload` | text | yes | — |
| `created_at` | bigint | yes | — |
| `expires_at` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_infer_batch_id` | `id` |
| Index | `library_infer_batch_user` | `user_id`, `created_at` |
| Index | `library_infer_batch_expiry` | `expires_at` |

### library_naming_events

Coalesced scan notifications for an enabled naming run. file_id refers to library_files.id.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `run_id` | string(32) | yes | — |
| `file_id` | bigint | yes | — |
| `user_id` | string(64) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `run_id`, `file_id` |
| Index | `lib_naming_event_owner` | `user_id`, `file_id` |

### library_naming_rows

Seed chunk (negative item_id) or one book’s proposed metadata changes, source evidence and decision (positive item_id).

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `run_id` | string(32) | yes | — |
| `item_id` | bigint | yes | — |
| `status` | string(16) | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `run_id`, `item_id` |
| Index | `lib_naming_review` | `run_id`, `status`, `item_id` |

### library_naming_runs

Owner’s magazine naming rule, frozen selection specification and whether to apply it to future scan events.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(16) | yes | — |
| `spec` | text | yes | — |
| `enabled` | smallint | yes | `0` |
| `created_at` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_naming_work` | `status`, `created_at` |
| Index | `lib_naming_owner` | `user_id`, `enabled` |

## Duplicate review

### library_dup_books

Frozen metadata/content-hash records for a duplicate scan.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `job_id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_book_pk` | `job_id`, `item_id` |
| Index | `library_dup_book_user` | `user_id` |

### library_dup_choices

User review choices reused across scans.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `signature` | string(64) | yes | — |
| `decision` | string(16) | yes | — |
| `preferred_id` | bigint | yes | — |
| `updated_at` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_choice_pk` | `user_id`, `signature` |
| Index | `library_dup_choice_expiry` | `updated_at` |

### library_dup_hints

Pair hints and decisions for catalogue/detail suggestions.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `signature` | string(64) | yes | — |
| `decision` | string(16) | yes | — |
| `left_id` | bigint | yes | — |
| `right_id` | bigint | yes | — |
| `preferred_id` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_hints_pk` | `user_id`, `left_id`, `right_id` |
| Index | `library_dup_hints_right` | `user_id`, `right_id` |

### library_dup_index

Indexed per-book duplicate metadata.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_index_pk` | `user_id`, `item_id` |

### library_dup_jobs

Manual duplicate scan scope, state and expiry.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(16) | yes | — |
| `created_at` | bigint | yes | — |
| `expires_at` | bigint | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_job_pk` | `id` |
| Index | `library_dup_job_user` | `user_id`, `created_at` |
| Index | `library_dup_job_expiry` | `expires_at` |

### library_dup_keys

Candidate grouping keys for manual comparisons.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `job_id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `match_key` | string(66) | yes | — |
| `item_id` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_key_pk` | `job_id`, `match_key`, `item_id` |
| Index | `library_dup_key_user` | `user_id` |

### library_dup_pairs

Comparison evidence, signatures and saved review status.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `job_id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `pair_id` | string(64) | yes | — |
| `signature` | string(64) | yes | — |
| `decision` | string(16) | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_pair_pk` | `job_id`, `pair_id` |
| Index | `library_dup_pair_user` | `user_id` |
| Index | `library_dup_pair_page` | `job_id`, `decision`, `pair_id` |
| Index | `library_dup_pair_choice` | `user_id`, `signature` |

### library_dup_state

Optional browsing-index enablement and build cursor.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `status` | string(16) | yes | — |
| `enabled` | bigint | yes | `0` |
| `cursor_id` | bigint | yes | `0` |
| `max_id` | bigint | yes | `0` |
| `processed` | bigint | yes | `0` |
| `total` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_state_pk` | `user_id` |

### library_dup_terms

Candidate terms for bounded browsing lookups.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `match_key` | string(66) | yes | — |
| `item_id` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_dup_terms_pk` | `user_id`, `match_key`, `item_id` |
| Index | `library_dup_terms_item` | `user_id`, `item_id` |

## Provider lookup and usage

### library_lookup_jobs

Selected-book or shelf lookup work, including worker lease and review choices. Working rows normally expire after 30 days. Applied receipts can be archived until 90 days after application.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(16) | yes | — |
| `payload` | text(16777215) | yes | — |
| `created_at` | bigint | yes | `0` |
| `expires_at` | bigint | yes | `0` |
| `wake_at` | bigint | yes | `0` |
| `lease_until` | bigint | yes | `0` |
| `lease_token` | string(32) | yes | `''` |
| `shelf_parent` | string(32) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Index | `lib_lkup_shelf_parent` | `user_id`, `shelf_parent` |
| Primary | `lib_lookup_pk` | `id` |
| Index | `lib_lookup_owner` | `user_id`, `created_at` |
| Index | `lib_lookup_work` | `status`, `wake_at`, `lease_until` |
| Index | `lib_lookup_expiry` | `expires_at` |

### library_lookup_quota

Instance-wide next-request slot keyed by external metadata provider.

next_at_ms uses Unix milliseconds.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `provider` | string(32) | yes | — |
| `next_at_ms` | bigint unsigned | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `library_lookup_quota_pk` | `provider` |

### library_provider_calls

Instance-wide dispatch record. Outcome starts as unconfirmed and is updated after the external request.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `provider` | string(16) | yes | — |
| `operation` | string(16) | yes | — |
| `started` | bigint | yes | — |
| `outcome` | string(24) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_provider_call_time` | `provider`, `started` |

### library_provider_days

Number of reserved external requests for a provider or quota bucket and reset window.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `provider` | string(16) | yes | — |
| `window_start` | bigint | yes | — |
| `calls` | integer | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `provider`, `window_start` |

### library_provider_files

A pending or processed source-write intent captured with an approved provider patch, expected source and catalogue revision.

created_at uses Unix microseconds. wake_at is a due time in Unix seconds.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `provider` | string(16) | yes | — |
| `status` | string(24) | yes | — |
| `reason` | string(32) | yes | `''` |
| `wake_at` | bigint | yes | — |
| `created_at` | bigint | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_provider_file_work` | `status`, `wake_at` |
| Index | `lib_provider_file_item` | `user_id`, `item_id` |

### library_provider_runs

Book-specific lookup evidence. fingerprint describes the query, record_id identifies the external record and lookup_id associates a batch when present.

started uses Unix microseconds. provider_calls.started uses Unix seconds.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `provider` | string(16) | yes | — |
| `fingerprint` | string(64) | yes | — |
| `adapter_version` | integer | yes | `1` |
| `lookup_id` | string(32) | yes | `''` |
| `started` | bigint | yes | — |
| `outcome` | string(32) | yes | — |
| `cached` | smallint | yes | — |
| `record_id` | string(128) | yes | `''` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_provider_run_item` | `user_id`, `item_id`, `provider`, `started` |

## Curation, history and transfer

### library_change_history

Expiring book-change evidence with field values, provenance and conditional undo state.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint identity | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | `0` |
| `item_id` | bigint | yes | — |
| `kind` | string(32) | yes | — |
| `payload` | text(16777215) | yes | — |
| `undone` | boolean | yes | `false` |
| `expires_at` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_history_item` | `user_id`, `item_id`, `id` |
| Index | `lib_history_expire` | `expires_at` |

### library_curation_jobs

Reviewed selection, operation specification, progress, lease and expiry for bulk catalogue edits.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | `0` |
| `status` | string(16) | yes | — |
| `payload` | text(16777215) | yes | — |
| `lease_token` | string(32) | yes | `''` |
| `lease_until` | bigint | yes | `0` |
| `expires_at` | bigint | yes | `0` |
| `work_cursor` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_curate_owner` | `user_id`, `created_at` |
| Index | `lib_curate_worker` | `status`, `lease_until` |

### library_curation_rows

Per-book before/after evidence and apply or undo outcome for a curation job.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint identity | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | `0` |
| `item_id` | bigint | yes | — |
| `job_id` | string(32) | yes | — |
| `status` | string(16) | yes | — |
| `payload` | text(16777215) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Unique | `lib_curate_item` | `job_id`, `item_id` |
| Index | `lib_curate_rows` | `job_id`, `status`, `id` |

### library_inbox_state

Owner’s intake decision at a particular book revision. until_at is retained for compatibility.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint identity | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | `0` |
| `item_id` | bigint | yes | — |
| `revision` | string(64) | yes | — |
| `state` | string(16) | yes | — |
| `until_at` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Unique | `lib_inbox_item` | `user_id`, `item_id` |

### library_portable_jobs

Export or restore of a curation archive with a stage, resumable cursor, byte count and expiry.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(24) | yes | — |
| `payload` | text(16777215) | yes | — |
| `mode` | string(16) | yes | — |
| `created_at` | bigint | yes | `0` |
| `expires_at` | bigint | yes | `0` |
| `work_cursor` | bigint | yes | `0` |
| `stage` | bigint | yes | `0` |
| `bytes` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_portable_owner` | `user_id`, `created_at` |
| Index | `lib_portable_worker` | `status`, `created_at` |

### library_portable_rows

One typed archive record per job and source key. Review and target_id describe destination matching and application.

Examples of destination types include books, authors, series and lists. Source numeric IDs are archive-local.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | bigint identity | yes | — |
| `user_id` | string(64) | yes | — |
| `status` | string(24) | yes | — |
| `payload` | text(16777215) | yes | — |
| `job_id` | string(32) | yes | — |
| `kind` | string(24) | yes | — |
| `source_key` | string(64) | yes | — |
| `target_id` | bigint | no | — |
| `review` | text(16777215) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Unique | `lib_portable_key` | `job_id`, `kind`, `source_key` |
| Index | `lib_portable_rows` | `job_id`, `status`, `id` |

## File operations and OCR

### library_file_sync

Owner-scoped metadata synchronization run, worker phase, pause flag and reason.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `phase` | string(16) | yes | — |
| `created_at` | bigint | yes | — |
| `paused` | smallint | yes | `0` |
| `reason` | string(64) | yes | `''` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_fsync_work` | `paused`, `phase`, `created_at` |
| Index | `lib_fsync_owner` | `user_id`, `created_at` |

### library_file_sync_rows

A seed chunk or a book’s selected fields, source comparison, per-destination review and recovery state. Byte counts reserve capacity.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `run_id` | string(32) | yes | — |
| `item_id` | bigint | yes | — |
| `status` | string(24) | yes | — |
| `payload` | text | yes | — |
| `backup_bytes` | bigint | yes | `0` |
| `stage_bytes` | bigint | yes | `0` |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `run_id`, `item_id` |
| Index | `lib_fsync_rows` | `run_id`, `status`, `item_id` |

### library_filing_jobs

A reviewed move, with an owner, destination specification and processing state.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `created_at` | bigint | yes | — |
| `status` | string(16) | yes | — |
| `destination` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_filing_work` | `status`, `created_at` |
| Index | `lib_filing_owner` | `user_id`, `created_at` |

### library_filing_paths

Exclusive reservation of an owner’s source or destination path during filing, tied to the job row and existing Library file.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `path_hash` | string(64) | yes | — |
| `job_id` | string(32) | yes | — |
| `item_id` | bigint | yes | — |
| `library_file_id` | bigint | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `user_id`, `path_hash` |
| Index | `lib_filing_paths` | `job_id`, `item_id` |

### library_filing_rows

Move plan and checkpoints per book. target_key and stem_key support collision checks, and has_opf records a companion sidecar.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `job_id` | string(32) | yes | — |
| `item_id` | bigint | yes | — |
| `status` | string(16) | yes | — |
| `target_key` | string(64) | yes | `''` |
| `stem_key` | string(64) | yes | `''` |
| `has_opf` | smallint | yes | `0` |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `job_id`, `item_id` |
| Index | `lib_filing_next` | `job_id`, `status`, `item_id` |
| Index | `lib_filing_names` | `job_id`, `target_key` |
| Index | `lib_filing_item_jobs` | `item_id`, `job_id` |

### library_ocr_state

Most recent manual decision or sampled text-quality assessment for the owner, book and observed source revision.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `file_id` | bigint | yes | — |
| `etag` | string(128) | yes | — |
| `quality` | string(16) | yes | — |
| `manual` | integer | yes | `0` |
| `evidence` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `user_id`, `item_id` |

### library_ocr_tasks

Assessment or OCR handoff for a book. batch groups tasks. The payload records the working copy, return evidence and owner decision.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `batch` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `action` | string(12) | yes | — |
| `status` | string(16) | yes | — |
| `item_id` | bigint | yes | — |
| `etag` | string(128) | yes | `''` |
| `file_id` | bigint | yes | `0` |
| `created` | bigint | yes | — |
| `payload` | text | yes | — |
| `check_after` | bigint | yes | `0` |
| `review_token` | string(32) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Index | `lib_ocr_due` | `status`, `check_after` |
| Primary | `primary` | `id` |
| Index | `lib_ocr_pending` | `status`, `created` |
| Index | `lib_ocr_item` | `user_id`, `item_id`, `status` |
| Index | `lib_ocr_batch` | `user_id`, `batch` |

### library_writeback_jobs

Source-write checkpoint. Its payload describes source identity, hashes, destinations and recovery evidence. Private appdata holds retained bytes.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `id` | string(32) | yes | — |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `status` | string(24) | yes | — |
| `payload` | text(16777215) | yes | — |
| `created_at` | bigint | yes | — |
| `expires_at` | bigint | yes | — |
| `retained_bytes` | bigint | no | — |
| `sync_run_id` | string(32) | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `id` |
| Index | `lib_writeback_owner` | `user_id`, `item_id`, `created_at` |
| Index | `lib_writeback_expire` | `expires_at` |

## Readers and devices

### library_read_devices

Registered reader connections, their credential adapter and slot, last request and last successful sync.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `login` | string(36) | yes | — |
| `user_id` | string(64) | yes | — |
| `slot` | smallint | yes | — |
| `adapter` | string(32) | yes | — |
| `label` | string(80) | yes | — |
| `verifier` | string(64) | yes | — |
| `created_at` | bigint | yes | — |
| `last_used` | bigint | yes | `0` |
| `last_sync` | bigint | no | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `login` |
| Unique | `lib_device_slot` | `user_id`, `slot` |

### library_read_documents

One KOReader binding per account and external document digest. The binding captures the Library item, live file, access context and revision.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `digest` | string(32) | yes | — |
| `binding_id` | string(32) | yes | — |
| `item_id` | bigint | yes | — |
| `file_id` | bigint | yes | — |
| `grant_id` | bigint | yes | — |
| `revision` | string(64) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `user_id`, `digest` |
| Index | `lib_read_bound_item` | `user_id`, `item_id` |

### library_read_observed

The last generation of a document binding observed by each device login.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `login` | string(36) | yes | — |
| `binding_id` | string(32) | yes | — |
| `generation` | string(64) | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `login`, `binding_id` |
| Index | `lib_read_seen_binding` | `binding_id` |

### library_read_state

Adapter-specific position history or annotation state for one reader account and book. A generation token guards concurrent updates.

For position adapters, payload holds events with file revision, native locator and server receipt time. The annotations adapter uses the payload for a private collection.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `user_id` | string(64) | yes | — |
| `item_id` | bigint | yes | — |
| `adapter` | string(32) | yes | — |
| `generation` | string(64) | yes | — |
| `updated_at` | bigint | yes | — |
| `payload` | text | yes | — |

| Key | Index name | Columns in order |
| --- | --- | --- |
| Primary | `primary` | `user_id`, `item_id`, `adapter` |
| Index | `lib_read_recent` | `user_id`, `updated_at`, `item_id` |

### library_quality_filing

Confirmed differences between current and proposed paths. The review rechecks the file identity and filing convention before moving a book.

| Column | Type | Required | Default |
| --- | --- | --- | --- |
| `item_id` | bigint | yes | — |
| `user_id` | string(64) | yes | — |
| `root_id` | bigint | yes | — |
| `file_id` | bigint | yes | — |
| `rule_generation` | bigint | yes | — |
| `source_path` | text | yes | — |
| `target_path` | text | yes | — |
| `context` | text | yes | — |

| Key | Name | Columns |
| --- | --- | --- |
| Primary | `lib_quality_filing_pk` | `item_id` |
| Index | `lib_quality_filing_root` | `user_id`, `root_id` |
