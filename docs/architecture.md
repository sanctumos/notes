# Sanctum Notes — architecture

PHP 8.3 + SQLite (WAL, FTS5), no framework, no runtime Composer dependencies. Flat `public/api/*.php` endpoints share a thin layer in `public/includes/`. The Python SDK and SMCP plugin are pure standard library.

Operator walkthrough: [user-guide.md](user-guide.md). Code is [AGPL-3.0-or-later](../LICENSE); docs and screenshots are [CC BY-SA 4.0](../LICENSE-DOCS).

```
public/
  api/*.php                   one file per endpoint (method check → auth → domain call → envelope)
  companion-bridge/api/v1/    pull bridge (poll / ack / reply / threads / messages / health)
  includes/                   domain code (notes, notebooks, revisions, diff, search, links_tags, daily,
                              templates, proposals, agent_policies, outbox, attachments, markdown_io,
                              sharing, rate_limit, auth, csrf, audit, skin, layout, companion_bridge)
  admin/ assets/ uploads/     UI shell, 4 skins, attachment storage
tools/                        bootstrap-admin.php, dispatch-outbox.php, reindex-fts.php, migrations/*.sql
notes_sdk/                    Python client (urllib)         smcp_plugin/notes/   MCP tools + profiles
```

## Storage — one SQLite file, WAL

`notesOpenDb()` opens the DB with `journal_mode=WAL`, `foreign_keys=ON`, `busy_timeout=5000` and applies `tools/migrations/*.sql` in name order (idempotent). Concurrent readers never block the single writer; backups are a file copy plus the `-wal`.

### The 16 tables (+ FTS5)

| Group | Tables |
|---|---|
| Identity & ops | `users` (human/agent, role, skin), `api_keys` (SHA-256 hash, `key_kind` `standard`\|`companion_bridge`, scopes), `app_settings`, `audit_logs`, `rate_limits` (sliding window, one row per hit) |
| Content | `notebooks`, `notes` (`version`, `note_type` note/daily, `daily_date`, soft-trash/archive, share columns), `note_revisions` (immutable, one per version), `note_tags`, `note_links` (`[[wiki links]]` resolved to ids), `note_templates`, `note_attachments` |
| Agents & Inbox | `agent_policies` (`level`, optional `notebook_id`, `max_captures_per_hour`, `allow_public_share`), `proposals` (`capture`/`append`/`patch`/`summarize`, status) |
| Events | `outbox_events`, `webhooks` |
| Search | virtual table `notes_fts` (FTS5, bm25 ranking, snippet(), rebuilt by `tools/reindex-fts.php`) |

`outbox_dispatch` (delivery bookkeeping) is created lazily and idempotently by the outbox module.

**Write path.** `notesUpdateNote()` runs in a transaction: compare `expected_version` (→ `409` with the live note), apply field changes, bump `version`, insert a `note_revisions` row, refresh tags/links/FTS, write the audit log and emit an outbox event. A no-op update changes nothing. Restoring a revision creates a *new* version, so history is append-only.

## Pure-PHP engines

* **Diff** (`diff.php`): line-based LCS unified diff, CRLF/CR-normalised, trailing-newline aware, memory-bounded (`NOTES_DIFF_MAX_CELLS` — beyond it the middle falls back to a plain replace). Used by revision diffs and by patch proposals.
* **Markdown** (`markdown_io.php`): YAML front-matter parse/emit (`id, created, updated, tags`), title derivation, tag extraction, safe file names. `[[links]]` are kept as written.
* **Zip** (`markdown_io.php`): reads and writes archives with `zlib` only (no `ext-zip`), `gzinflate` for deflated entries, `notesZipSafePath()` against zip-slip, limits against zip bombs (500 files, 50 MiB archive / 50 MiB uncompressed). Imports handle Obsidian vaults and Bear exports (`map_folders_to_notebooks`); exports produce `notebook/…md` trees.

## Search & links

Search is SQLite FTS5 with bm25 ranking and filter tokens (`tag:`, `notebook:`). Results carry a snippet, never the body. Backlinks come from `note_links`; the "graph" is a summary (counts, hubs, orphans) — there is deliberately no force-directed canvas in v1.

## Agents, Inbox, events

* **Policy engine** (`agent_policies.php`): 5 ranked levels, notebook override > global > `inbox_capture`; `notesCheckAgentAction()` never throws, `notesRequireAgentAction()` raises `403 policy.*`. Details and the current enforcement coverage are in [agent-policies.md](agent-policies.md).
* **Proposals** (`proposals.php`): agents submit; **humans** accept/dismiss. Bulk dismiss is capture-only (`422 bulk_capture_only`).
* **Outbox + webhooks** (`outbox.php`): domain code writes `outbox_events` in the same transaction as the change; consumers either poll `list-outbox.php` + `ack-outbox.php`, or `tools/dispatch-outbox.php` (cron) delivers to webhooks signed `X-Notes-Signature: sha256=HMAC(secret, "<ts>.<body>")`. Loopback/private targets are refused unless `NOTES_ALLOW_LOCAL_WEBHOOKS=1`.

## Companion pull bridge

The "Ask Archivist" chat (label from `NOTES_COMPANION_NAME`, default `Ask Archivist`) is a **pull** design — the Notes server never makes an outbound call to an LLM host:

```
 browser drawer ──POST messages.php──▶ companion DB (separate SQLite file)
                                        companion_threads / _messages / _cursors / _tokens / _rate
 companion agent ──GET poll.php (Bearer poll key)──▶ pending messages + per-user scoped api_key
 companion agent ──POST ack.php──▶ marks them picked up
 companion agent ──POST reply.php──▶ delivered into the thread; browser polls threads/messages
```

* Enabled with `NOTES_COMPANION_ENABLED=1`; authenticated with `NOTES_COMPANION_POLL_KEY` (or a hidden `companion_bridge` agent key). Isolated in its own DB (`NOTES_COMPANION_DB_PATH`).
* Per-user hidden `companion_bridge` API keys are stored AES-256-GCM-encrypted (key derived from the poll key + per-install secret) and only ever returned by the authenticated poll — never in HTML, session JSON or key listings.
* The companion therefore acts under **its own agent account and its own policy** (default `inbox_capture`): it answers, and when it wants a change it sends a `patch`/`append` proposal ("± Patch sent to Inbox → Review"), never an in-place edit. Message context hands it a bounded selection (≤ 4000 chars); content is fetched by `note_id` under its policy. Rate limit: 30 user messages / 60 s.
* Python: `CompanionBridgeClient(base_url, poll_key).poll() / .ack(ids) / .reply(thread_id, body)`; the SMCP `companion_notes` profile is the tool lane for the Archivist.

## Security model

* **Authentication:** API keys (`nts_` + 48 hex, only the SHA-256 stored, plaintext shown once, revocable, optional scopes). Header-only — query-string keys are rejected. Sessions require CSRF on writes.
* **Authorisation:** notebook ownership (non-owners get `404`, not `403`, so ids don't leak); admin = human admin; Inbox decisions, API-key creation and daily-default templates are human-only; agents can never stamp `source_type=human`; agent policy levels as above.
* **Output:** all API responses `Cache-Control: no-store`, `nosniff`; assets are served with `Content-Security-Policy: default-src 'none'; sandbox`, only images inline; attachment MIME allow-list and size cap (`NOTES_MAX_UPLOAD_BYTES`); uploads stored under `NOTES_ASSET_STORAGE_DIR` with generated names.
* **Abuse limits:** sliding-window rate limits on upload (60/h), import (30/h), export (30/h), share (60/h), anonymous assets (300/min/IP), companion messages, and per-agent capture quota. `429` + `Retry-After`.
* **Sharing:** unguessable 128-bit token per note, optional expiry (1 h – 1 year) and `.md` download toggle; re-sharing rotates the token; revoke = immediate `404`. The public page (locked spec) never inherits admin skins and is `noindex`.
* **Audit:** note/proposal/policy/share/key mutations write `audit_logs` with actor, entity and detail.
* **Secrets:** never in the repo — DB path, crypto/poll keys and admin bootstrap come from the environment (`NOTES_*`).

## Python surface

`notes_sdk` is a thin typed wrapper — one method per endpoint, an injectable `transport` for tests, no third-party packages. `smcp_plugin/notes` builds MCP tools from a declarative table (name, params, enum, SDK method) so schemas, validation, profile filtering and dispatch cannot drift apart; `manifest.json` is checked against `tool_profiles.py` in the test-suite.
