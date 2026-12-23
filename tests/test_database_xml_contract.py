from pathlib import Path
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
DATABASE_XML = ROOT / "appinfo" / "database.xml"

EXPECTED_TABLES = {
    '*dbprefix*library_ocr_state': {'fields': {'user_id','item_id','file_id','etag','quality','manual','evidence'}, 'indexes': {'primary'}},
    '*dbprefix*library_ocr_tasks': {'fields': {'id','batch','user_id','action','status','item_id','etag','file_id','created','payload'}, 'indexes': {'primary','lib_ocr_pending','lib_ocr_item','lib_ocr_batch'}},
    '*dbprefix*library_lookup_quota': {'fields': {'provider', 'next_at_ms'}, 'indexes': {'library_lookup_quota_pk'}},
    '*dbprefix*library_root_shares': {
        'fields': {'id', 'owner_user_id', 'recipient_user_id', 'root_id', 'root_file_id', 'managed_share_id', 'recovery_token', 'access_mode', 'scope_name', 'revoked_at', 'created_at'},
        'indexes': {'library_root_shares_pk', 'library_root_shares_owner_unique', 'library_root_shares_recipient', 'library_root_shares_root'},
    },
    '*dbprefix*library_share_books': {'fields': {'grant_id', 'item_id', 'file_id'}, 'indexes': {'library_share_books_pk'}},
    "*dbprefix*library_thumbnail_users": {"fields": {"user_id"}, "indexes": {"library_thumbnail_user_pk"}},
    '*dbprefix*library_scan_schedule': {'fields': {'user_id', 'interval_seconds', 'next_run_at', 'last_job_id', 'last_full_at', 'last_full_revision', 'last_full_roots_hash'}, 'indexes': {'library_scan_schedule_pk', 'library_scan_schedule_due'}},
    '*dbprefix*library_scan_changes': {'fields': {'user_id', 'path_hash', 'target_path', 'is_directory', 'generation', 'root_id'}, 'indexes': {'lib_journal_root', 'library_scan_changes_pk'}},
    '*dbprefix*library_dup_state': {'fields': {'user_id', 'cursor_id', 'max_id', 'processed', 'status', 'enabled', 'total'}, 'indexes': {'library_dup_state_pk'}},
    '*dbprefix*library_dup_index': {'fields': {'payload', 'user_id', 'item_id'}, 'indexes': {'library_dup_index_pk'}},
    '*dbprefix*library_dup_terms': {'fields': {'user_id', 'match_key', 'item_id'}, 'indexes': {'library_dup_terms_pk', 'library_dup_terms_item'}},
    '*dbprefix*library_dup_hints': {'fields': {'preferred_id', 'user_id', 'right_id', 'left_id', 'signature', 'decision'}, 'indexes': {'library_dup_hints_pk', 'library_dup_hints_right'}},

    '*dbprefix*library_dup_jobs': {'fields': {'expires_at', 'created_at', 'payload', 'user_id', 'id', 'status'}, 'indexes': {'library_dup_job_expiry', 'library_dup_job_user', 'library_dup_job_pk'}},
    '*dbprefix*library_dup_books': {'fields': {'job_id', 'item_id', 'user_id', 'payload'}, 'indexes': {'library_dup_book_pk', 'library_dup_book_user'}},
    '*dbprefix*library_dup_keys': {'fields': {'job_id', 'match_key', 'item_id', 'user_id'}, 'indexes': {'library_dup_key_user', 'library_dup_key_pk'}},
    '*dbprefix*library_dup_pairs': {'fields': {'pair_id', 'decision', 'payload', 'job_id', 'user_id', 'signature'}, 'indexes': {'library_dup_pair_page', 'library_dup_pair_choice', 'library_dup_pair_pk', 'library_dup_pair_user'}},
    '*dbprefix*library_dup_choices': {'fields': {'decision', 'updated_at', 'preferred_id', 'user_id', 'signature'}, 'indexes': {'library_dup_choice_expiry', 'library_dup_choice_pk'}},

    '*dbprefix*library_infer_jobs': {'fields': {'total', 'id', 'expires_at', 'bytes', 'created_at', 'max_id', 'user_id', 'payload', 'status', 'processed', 'cursor_id', 'root_id'}, 'indexes': {'library_infer_job_pk', 'library_infer_job_expiry', 'library_infer_job_user'}},
    '*dbprefix*library_infer_results': {'fields': {'item_id', 'user_id', 'payload', 'status', 'job_id'}, 'indexes': {'library_infer_result_page', 'library_infer_result_user', 'library_infer_result_pk'}},

    "*dbprefix*library_inference_batches": {
        "fields": {"id", "user_id", "status", "payload", "created_at", "expires_at"},
        "indexes": {"library_infer_batch_id", "library_infer_batch_user", "library_infer_batch_expiry"},
    },
    "*dbprefix*library_lists": {
        "fields": {"id", "user_id", "name", "description", "revision", "created_at", "updated_at"},
        "indexes": {"library_lists_id", "library_lists_owner"},
    },
    "*dbprefix*library_list_entries": {
        "fields": {"id", "list_id", "item_id", "file_id", "position", "note", "created_at"},
        "indexes": {"library_list_entries_id", "library_list_entry_unique", "library_list_entry_order"},
    },
    "*dbprefix*library_roots": {
        "fields": {
            "id", "user_id", "path", "path_hash", "label", "enabled", "last_scan_at", "created_at", "updated_at",
        },
        "indexes": {
            "library_roots_id", "library_roots_user_id", "library_roots_usr_path_hash",
        },
    },
    "*dbprefix*library_files": {
        "fields": {
            "id", "user_id", "root_id", "file_id", "cached_path", "mime_type", "extension", "etag",
            "mtime", "size", "scan_status", "scan_error", "last_scanned_at", "created_at", "updated_at",
            "metadata_input_fingerprint", "metadata_extractor_revision", "ocr_metadata_sha256",
        },
        "indexes": {
            "library_files_id", "library_files_user_id", "library_files_root_id", "library_files_file_id_unique",
            "library_files_usr_page", "library_files_usr_root_status", "library_files_usr_path", "library_files_usr_status_scan", "library_files_usr_root_mtime", "library_files_usr_root_ext",
        },
    },
    "*dbprefix*library_items": {
        "fields": {
            "id", "user_id", "library_file_id", "publication_type", "title", "subtitle", "creators", "authors_json",
            "publication", "publication_date", "language", "publisher", "metadata_source", "user_edited", "protected_fields_json", "series_name", "series_number", "genre",
            "field_sources", "field_values", "starred", "last_opened_at", "description", "workflow_status",
            "subjects_json", "classifications_json", "personal_rating", "cover_override_url", "cover_override_data",
            "cover_override_mime_type", "cover_revision", "scanner_index_hash", "needs_metadata", "cover_review", "no_publication", "title_from_filename",
            "no_description", "weak_metadata", "unreviewed_import", "format_sort", "created_at", "updated_at",
        },
        "indexes": {
            "library_items_id", "library_items_user_id", "library_items_file_unique",
            "library_items_usr_title_page", "library_items_usr_title", "library_items_usr_file", "library_items_usr_pubdate",
            "library_items_usr_publication", "library_items_usr_lastopen", "library_items_usr_workflow",
            "library_items_usr_pubdate_page", "library_items_usr_publication_page",
            "library_items_usr_lastopen_page", "library_items_usr_format_page",
            "library_items_usr_publisher", "library_items_usr_creator",
            "library_items_usr_type_title_file", "library_items_usr_type_file",
            "library_items_usr_edit_title", "library_items_usr_star_title",
            "library_items_usr_needmeta_title", "library_items_usr_coverrev_title", "library_items_usr_nopub_title",
            "library_items_usr_titlefile_title", "library_items_usr_nodesc_title", "library_items_usr_weakmeta_title",
            "library_items_usr_unrevimp_title",
        },
    },
    "*dbprefix*library_name_search": {
        "fields": {"item_id", "user_id", "title_key", "subtitle_key", "author_key", "source_credit", "tokens"},
        "indexes": {"library_name_search_pk", "library_name_search_user"},
    },
    "*dbprefix*library_phrase_docs": {
        "fields": {"item_id", "user_id", "tokens"},
        "indexes": {"library_phrase_docs_pk", "library_phrase_user"},
    },
    "*dbprefix*library_item_search_grams": {
        "fields": {
            "id", "user_id", "item_id", "gram",
        },
        "indexes": {
            "library_search_grams_id", "library_search_grams_lookup", "library_search_grams_item_unique",
        },
    },
    "*dbprefix*library_item_identifiers": {
        "fields": {
            "id", "item_id", "user_id", "scheme", "display_value", "normalized_value",
            "source", "user_edited", "valid", "created_at", "updated_at",
        },
        "indexes": {
            "library_ident_id", "library_ident_item", "library_ident_user_scheme_value",
        },
    },
    "*dbprefix*library_item_facets": {
        "fields": {
            "id", "user_id", "item_id", "facet_type", "facet_value", "normalized_value",
        },
        "indexes": {
            "library_facets_id", "library_facets_lookup", "library_facets_exact", "library_facets_item_unique",
        },
    },
    "*dbprefix*library_scan_jobs": {
        "fields": {
            "id", "user_id", "status", "scope_type", "root_id", "roots_total", "files_indexed",
            "files_added", "paths_updated", "files_unchanged", "files_missing", "error_count",
            "metadata_errors", "summary", "started_at", "finished_at", "run_started_at", "duration_ms",
            "fingerprint_skips", "cached_warning_skips", "metadata_extractions", "item_refreshes", "last_progress_at", "current_path",
        },
        "indexes": {
            "library_scan_jobs_id", "library_scan_jobs_user_started",
        },
    },
    "*dbprefix*library_saved_collections": {
        "fields": {
            "id", "user_id", "name", "filters_json", "created_at", "updated_at",
        },
        "indexes": {
            "library_saved_collections_id", "library_saved_coll_user", "library_saved_coll_user_name",
        },
    },
}


EXPECTED_TABLES.update({
    "*dbprefix*library_author_operations": {"fields": {"id", "user_id", "created_at", "undone", "source_name", "target_name", "book_count", "is_merge", "payload"}, "indexes": {"library_author_ops_pk", "library_author_ops_user"}},
    "*dbprefix*library_author_tasks": {
        "fields": {"id", "user_id", "action", "source_id", "target_id", "operation_id", "preview_token", "claim_token", "book_count", "status", "error_code", "created_at", "updated_at"},
        "indexes": {"library_author_tasks_pk", "library_author_tasks_user", "library_author_tasks_due"},
    },
    "*dbprefix*library_authors": {
        "fields": {"id", "user_id", "display_name", "sort_name", "given_name", "family_name", "comparison_key", "normalization_version", "revision", "field_sources", "merged_into", "biography", "photo_key"},
        "indexes": {"library_authors_pk", "library_authors_lookup", "library_authors_sort", "library_authors_display"},
    },
    "*dbprefix*library_item_authors": {
        "fields": {"id", "user_id", "item_id", "author_id", "position", "source_name", "source_sort_name", "assignment_source", "revision"},
        "indexes": {"library_item_authors_pk", "library_item_author_position", "library_author_books"},
    },
    "*dbprefix*library_author_state": {
        "fields": {"user_id", "updated_at"}, "indexes": {"library_author_state_pk"},
    },
    "*dbprefix*library_series": {
        "fields": {"id", "user_id", "display_name", "comparison_key", "description", "revision", "merged_into"},
        "indexes": {"library_series_pk", "library_series_lookup", "library_series_sort"},
    },
    "*dbprefix*library_item_series": {
        "fields": {"user_id", "item_id", "slot", "series_id", "part_number", "source_name", "source_number", "revision", "assignment_source"},
        "indexes": {"library_item_series_pk", "library_series_books"},
    },
    "*dbprefix*library_series_state": {
        "fields": {"user_id", "updated_at"}, "indexes": {"library_series_state_pk"},
    },
    "*dbprefix*library_series_operations": {
        "fields": {"id", "user_id", "created_at", "undone", "source_name", "target_name", "book_count", "is_merge", "payload"},
        "indexes": {"library_series_ops_pk", "library_series_ops_user"},
    },
})
EXPECTED_TABLES.update({
    '*dbprefix*library_genres': {"fields": {'comparison_key', 'user_id', 'id', 'display_name'}, "indexes": {'library_genres_pk', 'library_genres_unique', 'library_genres_sort'}},
    '*dbprefix*library_item_genres': {"fields": {'active', 'item_id', 'assignment_source', 'user_id', 'genre_id'}, "indexes": {'library_genre_books', 'library_item_genres_pk'}},
    '*dbprefix*library_genre_candidates': {"fields": {'source_kind', 'display_name', 'item_id', 'user_id', 'candidate_key'}, "indexes": {'library_genre_candidates_pk', 'library_genre_candidate_lookup'}},
    '*dbprefix*library_language_candidates': {"fields": {'applied_code', 'source_value', 'item_id', 'source_key', 'user_id'}, "indexes": {'library_language_candidate_lookup', 'library_language_candidates_pk'}},
    '*dbprefix*library_language_mappings': {"fields": {'language_codes', 'source_key', 'user_id'}, "indexes": {'library_language_mappings_pk'}},
    '*dbprefix*library_value_mappings': {"fields": {'target_value', 'source_value', 'source_key', 'user_id', 'field_type', 'created_at'}, "indexes": {'library_value_mapping_target', 'library_value_mappings_pk'}},
})
EXPECTED_TABLES["*dbprefix*library_genre_mappings"] = {
    "fields": {"user_id", "candidate_key", "genre_id"},
    "indexes": {"library_genre_mappings_pk", "library_genre_mapping_target"},
}
EXPECTED_TABLES["*dbprefix*library_items"]["fields"].update({"author_sync_status", "author_source_hash", "series_sync_status", "genre_suggestion_hash", "language_review_hash", "search_index_version", "marked_for_deletion_at", "workflow_sort_rank"})
EXPECTED_TABLES["*dbprefix*library_items"]["indexes"].update({"library_author_pending", "library_author_user_status", "library_series_pending", "library_series_user_status", "library_genre_discovery", "library_language_discovery", "library_search_rebuild", "library_items_usr_delete_mark", "library_items_usr_wfrank_title"})


EXPECTED_TABLES.update({
    '*dbprefix*library_book_notes': {
        'fields': {'id', 'user_id', 'created_at', 'item_id', 'file_id'},
        'indexes': {'primary', 'lib_note_item_file'},
    },
    '*dbprefix*library_change_history': {
        'fields': {'id', 'user_id', 'created_at', 'item_id', 'kind', 'payload', 'undone', 'expires_at'},
        'indexes': {'primary', 'lib_history_item', 'lib_history_expire'},
    },
    '*dbprefix*library_curation_jobs': {
        'fields': {'id', 'user_id', 'created_at', 'status', 'payload', 'lease_token', 'lease_until', 'expires_at', 'work_cursor'},
        'indexes': {'primary', 'lib_curate_owner', 'lib_curate_worker'},
    },
    '*dbprefix*library_curation_rows': {
        'fields': {'id', 'user_id', 'created_at', 'item_id', 'job_id', 'status', 'payload'},
        'indexes': {'primary', 'lib_curate_item', 'lib_curate_rows'},
    },
    '*dbprefix*library_filing_jobs': {
        'fields': {'id', 'user_id', 'created_at', 'status', 'destination'},
        'indexes': {'primary', 'lib_filing_work', 'lib_filing_owner'},
    },
    '*dbprefix*library_filing_paths': {
        'fields': {'user_id', 'path_hash', 'job_id', 'item_id', 'library_file_id'},
        'indexes': {'primary', 'lib_filing_paths'},
    },
    '*dbprefix*library_filing_rows': {
        'fields': {'job_id', 'item_id', 'status', 'target_key', 'stem_key', 'has_opf', 'payload'},
        'indexes': {'primary', 'lib_filing_next', 'lib_filing_names', 'lib_filing_item_jobs'},
    },
    '*dbprefix*library_topic_nodes': {
        'fields': {'id', 'user_id', 'caption', 'label_key', 'label'},
        'indexes': {'lib_topic_node_pk', 'lib_topic_node_key', 'lib_topic_node_label'},
    },
    '*dbprefix*library_topic_links': {
        'fields': {'user_id','parent_id','child_id'},
        'indexes': {'lib_topic_edge_pk','lib_topic_parents'},
    },
    '*dbprefix*library_topic_decisions': {
        'fields': {'user_id','proposal_key','decision','payload'},
        'indexes': {'lib_topic_dec_pk'},
    },
    '*dbprefix*library_subject_topics': {
        'fields': {'user_id', 'links_json', 'indexed'},
        'indexes': {'library_subject_topics_pk'},
    },
    '*dbprefix*library_genre_tree': {
        'fields': {'user_id', 'ancestor_id', 'descendant_id', 'depth'},
        'indexes': {'lib_genre_tree_pk', 'lib_genre_ancestors'},
    },
    '*dbprefix*library_genre_tree_state': {
        'fields': {'user_id', 'revision'},
        'indexes': {'lib_genre_tree_state_pk'},
    },
    '*dbprefix*library_inbox_state': {
        'fields': {'id', 'user_id', 'created_at', 'item_id', 'revision', 'state', 'until_at'},
        'indexes': {'primary', 'lib_inbox_item'},
    },
    '*dbprefix*library_lookup_jobs': {
        'fields': {'id', 'user_id', 'status', 'payload', 'created_at', 'expires_at', 'wake_at', 'lease_until', 'lease_token'},
        'indexes': {'lib_lookup_pk', 'lib_lookup_owner', 'lib_lookup_work', 'lib_lookup_expiry'},
    },
    '*dbprefix*library_portable_jobs': {
        'fields': {'id', 'user_id', 'status', 'payload', 'mode', 'created_at', 'expires_at', 'work_cursor', 'stage', 'bytes'},
        'indexes': {'primary', 'lib_portable_owner', 'lib_portable_worker'},
    },
    '*dbprefix*library_portable_rows': {
        'fields': {'id', 'user_id', 'status', 'payload', 'job_id', 'kind', 'source_key', 'target_id', 'review'},
        'indexes': {'primary', 'lib_portable_key', 'lib_portable_rows'},
    },
    '*dbprefix*library_provider_calls': {
        'fields': {'id', 'provider', 'operation', 'started', 'outcome'},
        'indexes': {'primary', 'lib_provider_call_time'},
    },
    '*dbprefix*library_provider_days': {
        'fields': {'provider', 'window_start', 'calls'},
        'indexes': {'primary'},
    },
    '*dbprefix*library_provider_files': {
        'fields': {'id', 'user_id', 'item_id', 'provider', 'status', 'reason', 'wake_at', 'created_at', 'payload'},
        'indexes': {'primary', 'lib_provider_file_work', 'lib_provider_file_item'},
    },
    '*dbprefix*library_provider_runs': {
        'fields': {'id', 'user_id', 'item_id', 'provider', 'fingerprint', 'adapter_version', 'lookup_id', 'started', 'outcome', 'cached', 'record_id'},
        'indexes': {'primary', 'lib_provider_run_item'},
    },
    '*dbprefix*library_writeback_jobs': {
        'fields': {'id', 'user_id', 'item_id', 'status', 'payload', 'created_at', 'expires_at'},
        'indexes': {'primary', 'lib_writeback_owner', 'lib_writeback_expire'},
    },
})
EXPECTED_TABLES['*dbprefix*library_list_entries']['fields'].update({'unavailable_title'})
EXPECTED_TABLES['*dbprefix*library_files']['indexes'].update({'lib_files_incoming'})
EXPECTED_TABLES['*dbprefix*library_items']['indexes'].update({'lib_item_changes'})
EXPECTED_TABLES['*dbprefix*library_scan_jobs']['fields'].update({'error_samples', 'unsupported_archives'})
EXPECTED_TABLES['*dbprefix*library_genres']['fields'].update({'parent_id'})
EXPECTED_TABLES['*dbprefix*library_genres']['indexes'].update({'lib_genre_parent'})

EXPECTED_TABLES['*dbprefix*library_file_sync'] = {
    'fields': {'id', 'user_id', 'phase', 'created_at', 'paused', 'reason'},
    'indexes': {'primary', 'lib_fsync_work', 'lib_fsync_owner'},
}
EXPECTED_TABLES['*dbprefix*library_file_sync_rows'] = {
    'fields': {'run_id', 'item_id', 'status', 'payload', 'backup_bytes', 'stage_bytes'},
    'indexes': {'primary', 'lib_fsync_rows'},
}
EXPECTED_TABLES['*dbprefix*library_items']['fields'].update({'printed_issue', 'issue_search_key', 'cover_date_end', 'cover_date_label'})
EXPECTED_TABLES['*dbprefix*library_items']['indexes'].update({'lib_mag_issue_key'})
EXPECTED_TABLES['*dbprefix*library_naming_events'] = {
    'fields': {'run_id', 'file_id', 'user_id'},
    'indexes': {'primary', 'lib_naming_event_owner'},
}
EXPECTED_TABLES['*dbprefix*library_naming_rows'] = {
    'fields': {'run_id', 'item_id', 'status', 'payload'},
    'indexes': {'primary', 'lib_naming_review'},
}
EXPECTED_TABLES['*dbprefix*library_naming_runs'] = {
    'fields': {'id', 'user_id', 'status', 'spec', 'enabled', 'created_at'},
    'indexes': {'primary', 'lib_naming_work', 'lib_naming_owner'},
}
EXPECTED_TABLES['*dbprefix*library_read_devices'] = {
    'fields': {'login', 'user_id', 'slot', 'adapter', 'label', 'verifier', 'created_at', 'last_used', 'last_sync'},
    'indexes': {'primary', 'lib_device_slot'},
}
EXPECTED_TABLES['*dbprefix*library_read_documents'] = {
    'fields': {'user_id', 'digest', 'binding_id', 'item_id', 'file_id', 'grant_id', 'revision'},
    'indexes': {'primary', 'lib_read_bound_item'},
}
EXPECTED_TABLES['*dbprefix*library_read_observed'] = {
    'fields': {'login', 'binding_id', 'generation'},
    'indexes': {'primary', 'lib_read_seen_binding'},
}
EXPECTED_TABLES['*dbprefix*library_read_state'] = {
    'fields': {'user_id', 'item_id', 'adapter', 'generation', 'updated_at', 'payload'},
    'indexes': {'primary', 'lib_read_recent'},
}
EXPECTED_TABLES['*dbprefix*library_writeback_jobs']['fields'].update({'retained_bytes', 'sync_run_id'})
EXPECTED_TABLES['*dbprefix*library_lookup_jobs']['fields'].add('shelf_parent')
EXPECTED_TABLES['*dbprefix*library_lookup_jobs']['indexes'].add('lib_lkup_shelf_parent')
EXPECTED_TABLES['*dbprefix*library_ocr_tasks']['fields'].update({'check_after', 'review_token'})
EXPECTED_TABLES['*dbprefix*library_ocr_tasks']['indexes'].add('lib_ocr_due')
EXPECTED_TABLES['*dbprefix*library_files']['indexes'].update({'lib_catalogue_count_files'})
EXPECTED_TABLES['*dbprefix*library_items']['indexes'].update({'lib_catalogue_count_items', 'lib_catalogue_topic_page'})
EXPECTED_TABLES['*dbprefix*library_authors']['indexes'].update({'lib_author_search_names'})
EXPECTED_TABLES['*dbprefix*library_files']['fields'].update({'local_identity', 'local_revision', 'local_sample'})
EXPECTED_TABLES['*dbprefix*library_files']['indexes'].add('library_local_id_idx')
EXPECTED_TABLES['*dbprefix*library_scan_jobs']['fields'].add('scope_path')
EXPECTED_TABLES['*dbprefix*library_shared_preferences'] = {
    'fields': {'user_id', 'item_id', 'starred', 'workflow_status', 'last_opened_at'},
    'indexes': {'library_share_prefs_pk', 'library_share_prefs_item_idx'},
}



EXPECTED_TABLES['*dbprefix*library_shelf_sync'] = {
    'fields': {'item_id', 'root_id', 'user_id', 'epoch', 'due_at', 'generation', 'last_ok', 'attempts',
               'imports', 'writes', 'moves', 'status', 'local_only', 'evidence', 'filing_dirty', 'filing_run', 'filing_state'},
    'indexes': {'library_shelf_sync_pk', 'lib_shelf_sync_work', 'lib_shelf_sync_view', 'lib_filing_batch'},
}
EXPECTED_TABLES['*dbprefix*library_filing_rules'] = {
    'fields': {'id', 'name', 'revision', 'definition'},
    'indexes': {'library_filing_rules_pk'},
}
EXPECTED_TABLES['*dbprefix*library_roots']['fields'].update({
    'sync_mode', 'sync_layout', 'sync_epoch', 'sync_cursor', 'sync_plan', 'filing_rule', 'filing_generation',
    'filing_cutoff', 'filing_discover', 'filing_batch', 'scan_interval', 'scan_due_at', 'scan_job_id', 'scan_full_at', 'scan_full_revision',
})
EXPECTED_TABLES['*dbprefix*library_roots']['indexes'].update({'lib_root_filing_rule','lib_shelf_scan_due'})
EXPECTED_TABLES['*dbprefix*library_files']['indexes'].add('lib_shelf_sync_cursor')


EXPECTED_TABLES['*dbprefix*library_items']['fields'].add('edition_id')
EXPECTED_TABLES['*dbprefix*library_items']['indexes'].add('lib_items_edition')
EXPECTED_TABLES['*dbprefix*library_editions'] = {
    'fields': {'id', 'user_id', 'title', 'publisher'}, 'indexes': {'lib_edition_pk', 'lib_editions_owner'},
}


EXPECTED_TABLES['*dbprefix*library_items']['fields'].add('quality_scanner')
EXPECTED_TABLES['*dbprefix*library_quality_filing'] = {
    'fields': {'item_id', 'user_id', 'root_id', 'file_id', 'rule_generation', 'source_path', 'target_path', 'context'},
    'indexes': {'lib_quality_filing_pk', 'lib_quality_filing_root'},
}


def child_text(element: ET.Element, name: str) -> str:
    found = element.find(name)
    assert found is not None, f"missing <{name}> in {ET.tostring(element, encoding='unicode')}"
    assert found.text is not None
    return found.text


def test_database_xml_declares_all_library_tables_fields_and_indexes():
    assert DATABASE_XML.exists(), "appinfo/database.xml should document the app-owned DB schema for App Store validation"

    root = ET.parse(DATABASE_XML).getroot()
    assert root.tag == "database"
    assert root.attrib["{http://www.w3.org/2001/XMLSchema-instance}noNamespaceSchemaLocation"] == "https://apps.nextcloud.com/schema/apps/database.xsd"

    tables = {child_text(table, "name"): table.find("declaration") for table in root.findall("table")}
    assert set(tables) == set(EXPECTED_TABLES)

    for table_name, expected in EXPECTED_TABLES.items():
        declaration = tables[table_name]
        assert declaration is not None, f"{table_name} should have a declaration"
        fields = {child_text(field, "name"): field for field in declaration.findall("field")}
        indexes = {child_text(index, "name"): index for index in declaration.findall("index")}
        assert set(fields) == expected["fields"], table_name
        assert set(indexes) == expected["indexes"], table_name


def required_declaration(tables: dict[str, ET.Element | None], table_name: str) -> ET.Element:
    declaration = tables[table_name]
    assert declaration is not None, f"{table_name} should have a declaration"
    return declaration


def test_database_xml_preserves_key_types_defaults_and_uniqueness():
    root = ET.parse(DATABASE_XML).getroot()
    tables = {child_text(table, "name"): table.find("declaration") for table in root.findall("table")}

    items_declaration = required_declaration(tables, "*dbprefix*library_items")
    items = {child_text(field, "name"): field for field in items_declaration.findall("field")}
    assert child_text(items["id"], "type") == "integer"
    assert child_text(items["id"], "autoincrement") == "true"
    assert child_text(items["publication_type"], "default") == "other"
    assert child_text(items["metadata_source"], "default") == "filename"
    assert child_text(items["starred"], "type") == "boolean"
    assert child_text(items["starred"], "default") == "false"
    assert child_text(items["cover_override_url"], "length") == "2048"

    scan_jobs_declaration = required_declaration(tables, "*dbprefix*library_scan_jobs")
    scan_jobs = {child_text(field, "name"): field for field in scan_jobs_declaration.findall("field")}
    assert child_text(scan_jobs["status"], "default") == "running"
    assert child_text(scan_jobs["scope_type"], "default") == "all"
    assert child_text(scan_jobs["metadata_errors"], "default") == "0"
    assert child_text(scan_jobs["fingerprint_skips"], "default") == "0"

    saved_declaration = required_declaration(tables, "*dbprefix*library_saved_collections")
    saved_indexes = {child_text(index, "name"): index for index in saved_declaration.findall("index")}
    assert child_text(saved_indexes["library_saved_coll_user_name"], "unique") == "true"


def test_relationship_lifecycle_inventory_covers_declared_tables():
    import re
    expected = {name.removeprefix('*dbprefix*library_') for name in EXPECTED_TABLES}
    policy = (ROOT / 'docs/relationship-lifecycles.md').read_text()
    groups = [line.split('|')[1] for line in policy.splitlines() if line.startswith('| `')]
    names = re.findall(r'`(\w+)`', ' '.join(groups))
    assert len(names) == len(set(names))
    assert set(names) == expected


def test_catalogue_covering_index_column_order():
    root = ET.parse(DATABASE_XML)
    indexes = {index.findtext('name'): [field.text for field in index.findall('field/name')]
               for index in root.findall('table/declaration/index')}
    expected = {
        'lib_catalogue_count_files': ['user_id', 'id', 'scan_status', 'root_id', 'extension'],
        'lib_catalogue_count_items': ['user_id', 'marked_for_deletion_at', 'library_file_id'],
        'lib_catalogue_topic_page': ['id', 'user_id', 'marked_for_deletion_at', 'title', 'library_file_id'],
        'lib_author_search_names': ['user_id', 'merged_into', 'display_name', 'sort_name'],
        'library_facets_lookup': ['user_id', 'facet_type', 'normalized_value', 'facet_value', 'item_id'],
    }
    assert {name: indexes[name] for name in expected} == expected


def test_model_and_dictionary_match_the_schema():
    import re
    declarations = ET.parse(DATABASE_XML).findall('table')
    dictionary = (ROOT / 'docs/library-data-dictionary.md').read_text()
    sections = {section.splitlines()[0]: section for section in dictionary.split('### ')[1:]}
    model = (ROOT / 'docs/library-data-model.md').read_text()
    edges = re.findall(r'^    (\w+) [|o{}.]+ (\w+) :', model, re.MULTILINE)
    entities = {entity for edge in edges for entity in edge}
    tables = {t.findtext('name').removeprefix('*dbprefix*') for t in declarations}
    assert set(sections) == tables
    assert entities - {'account', 'node', 'provider'} == {n.removeprefix('library_') for n in tables}
    for table in declarations:
        section = sections[table.findtext('name').removeprefix('*dbprefix*')]
        assert re.findall(r'^\| `(\w+)` \|', section, re.MULTILINE) == [
            field.findtext('name') for field in table.findall('declaration/field')]
        keys = re.findall(r'^\| (?:Primary|Unique|Index) \| `(\w+)` \| (.+?) \|$', section, re.MULTILINE)
        assert [(name, re.findall(r'`(\w+)`', columns)) for name, columns in keys] == [
            (idx.findtext('name'), [col.text for col in idx.findall('field/name')])
            for idx in table.findall('declaration/index')]
