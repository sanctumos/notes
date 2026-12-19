# Sanctum Notes — HTTP API

Flat `.php` endpoints under `/api/`, plus the companion pull bridge under `/companion-bridge/api/v1/`. The Python client for all of this is [`notes_sdk`](../README.md#python-sdk); the SMCP tools are documented in [agent-policies.md](agent-policies.md#smcp-tool-profiles).

## Conventions

| | |
|---|---|
| **Auth** | `X-API-Key: nts_…` or `Authorization: Bearer nts_…`. Keys in the query string are rejected (`400 auth.query_key_rejected`). Browser sessions also work; session writes need a CSRF token. |
| **Bodies** | `POST` takes a JSON object (or form fields). `GET` takes query parameters. Booleans accept `true/false/1/0`. |
| **Success** | `{"success": true, <payload keys…>, "data": {<same payload>}, "meta": {…}}`. Listing endpoints add `meta.count`. Created resources answer `201`. |
| **Error** | `{"success": false, "error": "<message>", "error_object": {"code": "note.not_found", "message": "…", "details": {…}}}` |
| **`health.php`** | The one exception: unenveloped `{"status":"ok","app":"sanctum-notes","version":…,"db_ok":true,"fts5_ok":true,"time_utc":…}`; `503` when the DB or FTS5 is unavailable. |
| **Headers** | Every API response sends `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, `Referrer-Policy: same-origin`. |

### Status codes

| Status | Meaning | SDK exception |
|---|---|---|
| `400` | Validation (`validation.*`), malformed JSON (`request.invalid_json`) | `NotesApiError` |
| `401` | Missing / invalid / revoked key (`auth.required`, `auth.invalid_api_key`) | `NotesAuthError` |
| `403` | Forbidden: agent policy (`policy.*`), admin- or human-only endpoint (`auth.forbidden`, `auth.human_required`) | `NotesPolicyDeniedError` |
| `404` | Not found — also returned for notes/notebooks you may not see | `NotesNotFoundError` |
| `405` | Wrong HTTP method | `NotesApiError` |
| `409` | **Optimistic lock** (`note.version_conflict`) or duplicate (`user.exists`) | `NotesVersionConflictError` (`.live_note`) |
| `422` | `bulk_capture_only` (see below) | `NotesBulkCaptureOnlyError` (`.offending_ids`) |
| `429` | Rate limited; `Retry-After` header + `details.retry_after` | `NotesRateLimitError` (`.retry_after`) |
| `5xx` | `server.error` | `NotesApiError` |

### Optimistic locking (409)

Every note has an integer `version` (starts at 1, +1 per effective change; each version has an immutable revision). Send `expected_version` on `update-note.php`, `restore-note-revision.php` (and accept overrides). If it differs from the stored version nothing is written and the server answers:

```json
{"success": false, "error": "Note was modified by someone else (version mismatch).",
 "error_object": {"code": "note.version_conflict", "message": "…", "details": {"expected_version": 3, "current_version": 5, "current_note": {…}}},
 "current_version": 5, "current_note": {"id": 12, "version": 5, "body_md": "…"}}
```

Re-read `current_note`, merge, retry with the new version. The SDK exposes it as `NotesVersionConflictError.live_note`. Omitting `expected_version` is last-write-wins (every write is still versioned in History). `append_note` in the SDK reads the note and writes back with the version it just read.

### `422 bulk_capture_only`

`bulk-dismiss-captures.php` only dismisses **pending `capture` proposals** (the two-step *select → confirm* triage flow, see [agent-policies.md](agent-policies.md#capture-inbox-triage-model)). If *any* id is not a pending capture (an `append`/`patch`/`summarize` edit, an already-decided item, an unknown id) the whole request is rejected and **nothing is dismissed**:

```json
{"success": false, "error": "Bulk dismiss accepts pending captures only. Offending ids: 7, 9.",
 "error_object": {"code": "bulk_capture_only", "message": "…", "details": {"offending_ids": [7, 9]}}}
```

---

## Health, identity, users & keys

| Endpoint | Method | Auth | Request | Response |
|---|---|---|---|---|
| `health.php` | GET | none | — | see above |
| `session-login.php` / `session-logout.php` / `session-me.php` | POST/POST/GET | session | credentials / — / — | `session-me`: `{user, csrf_token}` (browser sessions only; API-key callers use `check-agent-policy.php` for identity — `NotesClient.me()`) |
| `list-users.php` | GET | admin | `account_type` (`human`\|`agent`), `include_disabled` | `{users}` |
| `create-user.php` | POST | admin | `username`, `email`, `password?` (agents get a random one), `role`, `account_type` | `201 {user}`; `409 user.exists` |
| `update-user.php` | POST | admin / self | `user_id`, `email`, `password`, `role`, `timezone`, `skin_slug`, … | `{user}` |
| `create-api-key.php` | POST | human | `name`, `user_id?` (admin only for others), `scopes[]` | `201 {api_key: {id, key_prefix, api_key}}` — **plaintext shown once** |
| `list-api-keys.php` | GET | self / admin | `user_id?`, `all?` | `{api_keys}` (never the plaintext; companion-bridge keys are hidden) |
| `revoke-api-key.php` | POST | self / admin | `key_id` | `{…}` |
| `list-audit-logs.php` | GET | admin | `actor_user_id`, `action`, `entity_type`, `limit` | `{audit_logs}` |

## Notebooks

| Endpoint | Method | Request | Response |
|---|---|---|---|
| `list-notebooks.php` | GET | `include_archived`, admin: `owner_user_id` / `all` | `{notebooks}` |
| `create-notebook.php` | POST | `name`, `color?`, `description?` | `201 {notebook}` |
| `update-notebook.php` | POST/PUT/PATCH | `id`, fields | `{notebook}` |
| `archive-notebook.php` | POST | `id`, `archived` (default `true`) | `{notebook}` (reversible; SDK `delete_notebook` = archive) |

## Notes & revisions

| Endpoint | Method | Request | Response |
|---|---|---|---|
| `list-notes.php` | GET | `notebook_id`, `note_type`, `pinned`, `archived`, `trashed`, `source_type`, `limit` (1–200, 50), `offset` | `{notes}` + `meta.{count,limit,offset}` |
| `get-note.php` | GET | `id` | `{note}` — `{id, notebook_id, title, body_md, version, note_type, pinned, source_type, tags, created_at, updated_at, …}` |
| `create-note.php` | POST | `title`, `body_md`, `notebook_id?`, `tags[]`, `source_type?` (agents can never claim `human`) | `201 {note}` |
| `update-note.php` | POST/PUT/PATCH | `id`, `expected_version?`, any of `title`, `body_md`, `notebook_id`, `tags`, `pinned`, `change_summary` | `{note}`; `409` on lock failure; trashed notes → `409 note.trashed` |
| `delete-note.php` | POST/DELETE | `id`, `forever?` | trash: `{note}`; forever: `{deleted: true, id}` |
| `restore-note.php` | POST | `id` | `{note}` |
| `list-note-revisions.php` | GET | `note_id`, `include_body`, `limit`, `offset` | `{revisions}` |
| `restore-note-revision.php` | POST | `note_id`, `version` (`to_version`), `expected_version?` | `{note}` — creates a **new** version, history is never rewritten |
| `diff-note-revisions.php` | GET | `note_id`, `from_version?`, `to_version?` | `{diff}` (pure-PHP unified line diff) |

There is no append endpoint: *append* is `update-note` with the extended body (the SDK's `append_note` does the read-modify-write with the lock).

## Daily notes & templates

| Endpoint | Method | Request | Response |
|---|---|---|---|
| `daily-note.php` | GET | `date` (`YYYY-MM-DD`), `tz`, `create` | `{date, note, neighbors, month_dates}` |
| `daily-append.php` | POST | `content`, `date?`, `with_timestamp` (true), `source_type/ref/url` | `201 {…, note}` — creates the day's note when missing |
| `list-daily-notes.php` | GET | `month` (`YYYY-MM`) or `from`/`to`, `limit` (31) | `{notes}` |
| `list-templates.php` | GET | — | `{templates}` |
| `create-template.php` / `update-template.php` / `delete-template.php` | POST | `name`, `body_md`, `default_notebook_id`, `is_daily_default` (human only); `id` for update/delete | `{template}` / `{deleted}` |
| `apply-template.php` | POST | `template_id`, `title?`, `notebook_id?`, `vars{}` | `201 {note, template_id}` — `{{title}}`-style placeholders rendered |

## Search, links & tags

| Endpoint | Method | Request | Response |
|---|---|---|---|
| `search.php` | GET | `q` (supports `tag:`/`notebook:` filter tokens), `notebook`, `tag`, `type`, `source`, `pinned`, `limit`, `offset` | `{items, results}` — **ranked (bm25) hits with a `snippet`, never the full body** — + `meta.{total,count,query,filters}` |
| `backlinks.php` | GET | `note_id` | incoming + outgoing `[[wiki links]]` |
| `list-tags.php` | GET | — | `{tags}` with counts |
| `graph-summary.php` | GET | — | `{graph}` node/edge counts, hubs, orphans (no canvas in v1) |

## Agent policies

| Endpoint | Method | Auth | Request | Response |
|---|---|---|---|---|
| `list-agent-policies.php` | GET | any | `agent_user_id?` | `{policies, levels}` (levels carry rank, label, sentence) |
| `set-agent-policy.php` | POST | admin | `agent_user_id`, `level`, `notebook_id?` (per-notebook override), `max_captures_per_hour?` (default 60), `allow_public_share?` | `{policy}` |
| `delete-agent-policy.php` | POST | admin | `id` (`policy_id`) | `{deleted, id}` |
| `check-agent-policy.php` | GET/POST | self; admin for others | `action?`, `agent_user_id?`, `notebook_id?` | `{agent_user_id, notebook_id, policy, checks{action→decision}, decision?}` |

Actions: `search`, `read_note`, `read_revisions`, `submit_proposal`, `create_note`, `append_note`, `update_note`, `delete_note`, `share_note`, `capture_rate_limit`. A decision is `{allowed, reason, level, required_level, error_code, source}`. Denials raised by enforcing endpoints are `403` with `policy.snippets_only | policy.read_only | policy.requires_proposal | policy.share_forbidden | policy.rate_limited`. See [agent-policies.md](agent-policies.md).

## Inbox & proposals

| Endpoint | Method | Auth | Request | Response |
|---|---|---|---|---|
| `inbox-count.php` | GET | any | — | `{pending_count, pending, captures, edits}` |
| `inbox-capture.php` | POST | policy ≥ `inbox_capture` | `body_md`, `title`, `tags[]`, `source_url`, `source_label`, `rationale`, `target_notebook_id` | `201 {proposal}` (`kind` forced to `capture`) |
| `create-proposal.php` | POST | policy ≥ `inbox_capture` | `kind` (`capture`\|`append`\|`patch`\|`summarize`), `target_note_id` (required for edits), `title`, `body_md`, `rationale`, … | `201 {proposal}` |
| `list-proposals.php` | GET | any | `status` (`pending`\|`accepted`\|`dismissed`\|`withdrawn`), `kind`, `agent_user_id`, `target_note_id`, `limit`, `offset` | `{proposals}` |
| `get-proposal.php` | GET | any | `id` | `{proposal}` |
| `accept-proposal.php` | POST | **human** | `id`, overrides `title`, `body_md`, `notebook_id`, `review_note`, `expected_version`, `force` | `{proposal}` — applies the change with provenance; may `409` |
| `dismiss-proposal.php` | POST | **human** | `id`, `note?` | `{proposal}` |
| `bulk-dismiss-captures.php` | POST | **human** | `ids[]` (≤ 100) | `{dismissed…}`; `422 bulk_capture_only` |

## Outbox & webhooks

| Endpoint | Method | Request | Response |
|---|---|---|---|
| `list-outbox.php` | GET | `since_id`, `status`, `event_type`, `limit` | `{events}` — admins see everything, others only events they caused |
| `ack-outbox.php` | POST | `id` (`event_id`) | `{event}` |
| `list-webhooks.php` | GET | — | `{webhooks}` |
| `create-webhook.php` | POST | `url`, `events[]` (default `["*"]`, wildcard `note.*` ok), `is_active` | `201 {webhook}` — the **signing secret is returned once** |
| `update-webhook.php` | POST | `id`, fields | `{webhook}` |
| `delete-webhook.php` | POST | `id` | `{deleted: true}` |

Deliveries (`tools/dispatch-outbox.php`) carry `X-Notes-Event`, `X-Notes-Timestamp` and `X-Notes-Signature: sha256=<hmac(secret, "<ts>.<body>")>`. Private/loopback targets are refused unless `NOTES_ALLOW_LOCAL_WEBHOOKS=1`.

## Attachments, import/export & sharing

| Endpoint | Method | Request | Response |
|---|---|---|---|
| `upload-attachment.php` | POST `multipart/form-data` | `note_id`, file field **`file`** (60/h/user) | `201 {attachment}` |
| `list-attachments.php` | GET | `note_id` | `{attachments}` |
| `get-asset.php` | GET | `id`, optional `token` (a share token) | raw bytes; images inline, everything else `attachment`; `CSP: default-src 'none'; sandbox` |
| `delete-attachment.php` | POST | `id` | `{deleted, id}` |
| `import-markdown.php` | POST JSON **or** multipart | JSON: `markdown` (or `body_md`), `title`, `notebook_id`; multipart: `file`/`files[]` (`.md` or `.zip`, Obsidian vaults / Bear exports), `notebook_id`, `map_folders_to_notebooks` (30/h) | `201 {result}` (created / skipped counts) |
| `export-markdown.php` | GET | `note_id` \| `notebook_id` \| `all=1`, `format`, `include_attachments` (30/h) | a `.md` file or `.zip` with `notebook/` folders and YAML front matter (`id, created, updated, tags`); `X-Export-Count` header |
| `share-note.php` | POST | `note_id`, `expires_in_hours` (1–8760) \| `expires_at`, `allow_md` (true) (60/h) | `{share: {note_id, title, share_token, share_url, share_expires_at, share_allow_md, share_created_at}}` — calling again **rotates** the token |
| `revoke-share.php` | POST | `note_id` | `{share: {note_id, revoked}}` |
| `list-shares.php` | GET | — | `{shares}` |

The public page for a share token is `share.php?token=…` (locked UX decision #5: neutral typography, optional `&format=md` download when `share_allow_md=1`, clean `404` for revoked/expired tokens); the API above creates and revokes the tokens.

## Companion pull bridge — `/companion-bridge/api/v1/`

Only available when `NOTES_COMPANION_ENABLED=1`. The browser enqueues user messages; the companion **pulls** — the server never calls out.

| Endpoint | Method | Auth | Request | Response |
|---|---|---|---|---|
| `health.php` | GET | none | — | `{status, enabled, db_ok, …}` |
| `poll.php` | GET | `Authorization: Bearer <poll key>` | `since_id`, `limit` (1–100, 20) | `{messages: [{message_id, thread_id, user_id, username, timezone, body, context, created_at, api_key}], next_since_id}` |
| `ack.php` | POST | Bearer | `ids[]` (1–500) | `{acked}` |
| `reply.php` | POST | Bearer | `thread_id`, `body`, `in_reply_to_id?`, `metadata{}` | `201 {message}`; `404 companion.thread_not_found` |
| `threads.php` / `messages.php` | GET/POST | user session / user companion token | — | the browser drawer's endpoints |

The poll key is `NOTES_COMPANION_POLL_KEY` (or a hidden `companion_bridge` agent key). Each polled message carries the asking user's scoped `api_key`, so the companion acts under **its own agent account and policy** (see [architecture.md](architecture.md#companion-pull-bridge)). SDK: `NotesClient.companion(poll_key)` → `CompanionBridgeClient.poll/ack/reply`.
