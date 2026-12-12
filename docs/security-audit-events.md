# Library security audit events

Library emits app-specific structured events through the Nextcloud logger for security-relevant operations. Search for the message prefix:

```text
library.security_audit
```

Each event carries `event_schema`, `app`, `event`, `actor_id`, `operation`, `target_type`, `outcome`, `request_id`, and `correlation_id`. Event context is allowlisted and bounded. It intentionally excludes raw metadata JSON, comments, filenames, paths, cover bytes, tokens, passwords, credentials, uploaded content, and other secrets.

For Nextcloud's file log, use the configured `logfile` or the `nextcloud.log` file in the data directory. At log level 1, the file includes information-level success events as well as warnings. Nextcloud writes the event fields under `data` and may serialize numeric values as strings. For example:

```sh
jq -c 'select(.app == "library" and (.message | startswith("library.security_audit."))) | .data' nextcloud.log
```

## Event names

- `library.root.enabled`: root enable/disable success or unavailable root.
- `library.root.delete`: root deletion success, rejected delete confirmation or unavailable root.
- `library.root_share.grant`: read-only shelf grant success, invalid request or Files sharing failure. Recipient identifiers are not included in audit context.
- `library.root_share.revoke`: revocation success, unauthorized attempt or pending Files cleanup.
- `library.metadata_lookup.search`: explicit external lookup success, invalid query, unavailable provider or unauthorized item; logs item ID and result count, never the query.
- `library.metadata_lookup.edition`: explicit edition fetch success or failure; logs item ID, never provider data or edition payload.
- `library.metadata_lookup.editions`: edition list outcome, including validation, ownership and rate-limit rejections. Provider error reasons use fixed codes.
- `library.metadata_import.preview`: corrected-metadata import preview success/rejection.
- `library.metadata_import.apply`: corrected-metadata import apply success/rejection.
- `library.metadata_batch.reset`: batch metadata reset success.
- `library.metadata_batch.edit`: batch metadata edit success.
- `library.metadata_batch.limit_rejected`: batch metadata operation rejected by batch-size limits.
- `library.metadata_batch.selection_rejected`: batch metadata operation rejected because the selected IDs were invalid.
- `library.bulk_tag.assign`: bulk tag assignment success.
- `library.bulk_tag.remove`: bulk tag removal success.
- `library.bulk_tag.limit_rejected`: bulk tag operation rejected by batch-size limits.
- `library.bulk_tag.selection_rejected`: bulk tag operation rejected because the selected IDs were invalid.
- `library.manual_cover.replace`: manual cover upload/replacement success or rejection.
- `library.manual_cover.revert`: manual cover revert success.
- `library.archive_cover.blocked`: archive-cover extractor timeout or resource-limit block.
- `library.cover_refresh.limit_rejected` and `library.cover_refresh.selection_rejected`: rejected bulk cover refresh requests.
- `library.diagnostics.limit_rejected`: cover diagnostic requests above the 30-book probe limit.

## Monitoring guidance

Start with conservative alerting and tune after observing alpha traffic:

- Alert on 5 rejected events in 10 minutes for the same actor and operation. Count both `rejected` and `not_authorized` outcomes. Provider rate limits report HTTP 429 and the reason `rate_limited`.
- Alert on 3 `library.archive_cover.blocked` timeout/resource-limit events in 10 minutes for the same actor.
- Review any burst of root deletion, manual cover replacement, or metadata apply events outside expected tester activity.
- Treat `correlation_id` as the support handle to pair user reports with the server log entry.

## Retention expectation

Keep application logs containing `library.security_audit` for at least 30 days on alpha/test instances, or the same retention period as Nextcloud security/authentication logs if that is longer. Rotate normally; these events do not require storing request bodies or uploaded bytes.

For installed verification, copy `tests/php/security_audit_http_fixture.php` to `/tmp/security-audit-http.php` on a disposable Nextcloud container. With the standard Playwright login environment and `PW_AUDIT_FIXTURE=1`, run `tests/gui/details/security-audit-events.spec.ts`. It checks actual log entries for both outcomes of root deletion, a missing root, an invalid import, a diagnostic limit and an archive limit.
