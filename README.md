# Sanctum Notes

Self-hosted, agent-first notes for the Sanctum Productivity Suite: Markdown notes in notebooks, daily notes with quick append, `[[wiki links]]` and backlinks, FTS5 full-text search, revision history with diffs and optimistic locking, and a **Capture Inbox** where AI agents *propose* — humans decide. PHP 8.3 + SQLite (WAL), no framework.

- **Board:** [DSC Tasks project #89](https://tasks.decisionsciencecorp.com/admin/project.php?id=89) (`Sanctum Productivity Suite`)
- **Architecture & build plan:** Tasks Doc #2054
- **Repo:** [github.com/sanctumos/notes](https://github.com/sanctumos/notes)

![Notes workspace in the hey skin](docs/screenshots/workspace-hey-desktop.png)

*Workspace (`hey` skin). Sidebar, note list, and Markdown editor. Inbox badge is pending agent work.*

## Licensing

- **All code** in this repository is licensed under the **GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later)**. See [LICENSE](LICENSE).
- **All other content** (documentation, screenshots, and any non-code material) is licensed under **Creative Commons Attribution-ShareAlike 4.0 International (CC BY-SA 4.0)**. See [LICENSE-DOCS](LICENSE-DOCS).

## Features

* **Notes** — notebooks, tags, pinned/archived/trash, templates, Markdown/Zip import (Obsidian vaults, Bear) and export, attachments, public share links with expiry.
* **Daily notes** — one per `YYYY-MM-DD`, one-tap *Today*, timestamped quick append.
* **Search & links** — bm25-ranked FTS5 with snippets, backlinks, tag filters, graph summary.
* **History** — every change is a version + immutable revision; unified diffs; restore creates a new version; `409` on stale `expected_version`.
* **Agents** — 5-level policy per agent (+ per-notebook overrides), default `inbox_capture`; Inbox with capture / append / patch / summarize proposals; signed webhooks + outbox.
* **Ask Archivist** — a configurable companion chat over a *pull* bridge (the server never calls out).
* **Python** — [`notes_sdk`](#python-sdk) (stdlib only) and an MCP/SMCP plugin with six tool profiles.

How to use the UI: [docs/user-guide.md](docs/user-guide.md). Every doc: [docs/README.md](docs/README.md).

### Four Sanctum skins

`hey` (HEY Bold — high contrast, electric blue), `ledger`, `brutalist`, `obsidian` — the same slugs as Calendar, Tasks, CRM and Invoicing, chosen per user under *Settings → Appearance*. The public share page is deliberately neutral and ignores skins. Locked layout and tokens: [`docs/VISUAL-SPEC.md`](docs/VISUAL-SPEC.md), decisions: [`docs/ATHENA-UX-DECISIONS.md`](docs/ATHENA-UX-DECISIONS.md).

## Screenshots

| | |
|---|---|
| ![Preview with wiki links](docs/screenshots/workspace-hey-preview.png) | ![Backlinks drawer](docs/screenshots/workspace-hey-drawer.png) |
| Preview — `#tags` and `[[wiki links]]` resolve. | Backlinks — Field Notes, plus unresolved `[[Next Quarter]]`. |
| ![Daily note](docs/screenshots/daily-hey-desktop.png) | ![Inbox captures](docs/screenshots/inbox-captures-hey-desktop.png) |
| Daily note with quick append. | Inbox captures — two-step bulk dismiss; accepts stay one by one. |
| ![Proposed patch](docs/screenshots/inbox-edits-hey-desktop.png) | ![Agents and policies](docs/screenshots/agents-hey-desktop.png) |
| Proposed edit as a unified diff. | Five policy levels; new agents start at Capture & Propose. |
| ![Public share](docs/screenshots/share-public-desktop.png) | ![Mobile workspace](docs/screenshots/workspace-hey-mobile.png) |
| Public share page (neutral; skins ignored). | Mobile workspace (`hey`, 390×844). |

Captures are from a local `php -S` session of this repo (`tools/design-smoke/verify.py`), not a public hostname. Visual E (does it look right to you) is Mark's call.

## Quickstart

```bash
composer install                                   # dev tooling only (PHPUnit)
export NOTES_DB_PATH=$PWD/db/notes.db              # default: ./db/notes.db
php tools/bootstrap-admin.php --username=admin --email=you@example.com --password='…'
php -S 127.0.0.1:8080 -t public                    # dev server
curl -s http://127.0.0.1:8080/api/health.php
```

Create an API key for your admin (`POST /api/create-api-key.php` from a logged-in session — the plaintext is shown once; see [`docs/api.md`](docs/api.md)), then:

### Python SDK

```python
from notes_sdk import NotesClient, NotesVersionConflictError

notes = NotesClient("http://127.0.0.1:8080", api_key="nts_…")           # urllib, no dependencies
nb = notes.create_notebook("Journal")["notebook"]
note = notes.create_note("Ledger thoughts", "A quiet zebra.", notebook_id=nb["id"], tags=["ideas"])["note"]
notes.search("zebra")["items"]
try:
    notes.update_note(note["id"], expected_version=1, body_md="…")
except NotesVersionConflictError as e:
    print(e.live_note["version"])                   # merge and retry
notes.bulk_dismiss_captures([1, 2])                 # NotesBulkCaptureOnlyError (422) if any id isn't a pending capture
```

Exceptions: `NotesApiError` ← `NotesAuthError` (401) ← `NotesPolicyDeniedError` (403); `NotesNotFoundError` (404); `NotesVersionConflictError` (409, `.live_note`); `NotesBulkCaptureOnlyError` (422, `.offending_ids`); `NotesRateLimitError` (429, `.retry_after`). `CompanionBridgeClient` (or `notes.companion_poll/ack/reply`) covers the pull bridge. Every endpoint is catalogued in [`docs/api.md`](docs/api.md).

### SMCP plugin

```bash
export NOTES_API_BASE_URL=https://notes.example.com NOTES_SMCP_API_KEY=nts_… NOTES_TOOL_PROFILE=notes_reader
python -m smcp_plugin.notes.plugin --describe                       # MCP tool schemas for the profile
python -m smcp_plugin.notes.plugin call notes__search '{"q": "ledger"}'
```

Profiles — `notes_search`, `notes_reader`, `notes_capture` (default), `notes_writer`, `notes_admin`, `companion_notes` — line up with the policy levels; see [`docs/agent-policies.md`](docs/agent-policies.md) and [`smcp_plugin/notes/README.md`](smcp_plugin/notes/README.md).

## Testing

```bash
composer test:php                                   # PHPUnit unit / integration / e2e
composer test:php:coverage                          # PCOV, ≥ 90 % on public/includes

python -m pip install -e '.[dev]'                   # pytest, pytest-cov (the SDK itself needs nothing)
python -m pytest --cov=notes_sdk --cov=smcp_plugin.notes --cov-report=term-missing tests/python
```

`tests/python/test_live_php_roundtrip.py` starts an ephemeral `php -S 127.0.0.1:<port> -t public` on a temp SQLite DB (always torn down in `finally`) and drives the SDK end-to-end; it skips itself when `php` or `vendor/` is missing.

Visual smoke (Python Playwright, ephemeral `php -S`):

```bash
/path/to/venv/bin/python tools/design-smoke/verify.py
```

## Multihost deploy

One codebase, one SQLite file per site — run as many Notes sites on a host as you like, each with its own environment:

| Variable | Purpose |
|---|---|
| `NOTES_DB_PATH` | the site's SQLite file (keep outside the web root) |
| `NOTES_ASSET_STORAGE_DIR`, `NOTES_MAX_UPLOAD_BYTES` | attachment storage and size cap |
| `NOTES_COMPANION_ENABLED`, `NOTES_COMPANION_POLL_KEY`, `NOTES_COMPANION_DB_PATH`, `NOTES_COMPANION_NAME` | Ask Archivist bridge |
| `NOTES_ALLOW_LOCAL_WEBHOOKS` | allow loopback/private webhook targets (off by default) |
| `NOTES_SESSION_NAME` | distinct cookie name per site on a shared domain |
| `NOTES_ADMIN_USERNAME/EMAIL/PASSWORD` | non-interactive `bootstrap-admin.php` |

Point each vhost's document root at that site's `public/`, run PHP-FPM (or Apache `mod_php`) with the variables above, and add cron entries for `php tools/dispatch-outbox.php` (webhooks) and, after bulk imports, `php tools/reindex-fts.php`. Back up the SQLite file (and its `-wal`) and the asset directory.

## Docs

[`docs/README.md`](docs/README.md) · [`docs/user-guide.md`](docs/user-guide.md) · [`docs/api.md`](docs/api.md) · [`docs/agent-policies.md`](docs/agent-policies.md) · [`docs/architecture.md`](docs/architecture.md) · [`docs/VISUAL-SPEC.md`](docs/VISUAL-SPEC.md) · [`docs/ATHENA-UX-DECISIONS.md`](docs/ATHENA-UX-DECISIONS.md)
