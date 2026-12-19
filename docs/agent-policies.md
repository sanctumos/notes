# Agent policies, tool profiles & the Capture Inbox

Agents (`account_type = agent`) never get ambient authority over a notebook. What an agent may do is one of **five levels** stored in `agent_policies.level`; humans are never restricted by this engine. The labels and sentences below are the locked UI copy from [`VISUAL-SPEC.md` §8](VISUAL-SPEC.md) and the decisions in [`ATHENA-UX-DECISIONS.md`](ATHENA-UX-DECISIONS.md).

## The 5-level matrix

Levels are ordered; each includes everything below it.

| Rank | Level (API / DB) | UI label | May | Notes body visible? |
|---|---|---|---|---|
| 1 | `search_snippets_only` | **Snippets Only** | full-text search → titles, tags, short snippets | **never** |
| 2 | `read_full` | **Read Full** | + read notes, backlinks, revision history in scope | yes |
| 3 | `inbox_capture` ★ default | **Capture & Propose** | + send captures and suggested edits (`append`/`patch`/`summarize`) to the Inbox | yes |
| 4 | `append_and_create` | **Create & Append** | + create notes, append to Today or notes in scope without asking | yes |
| 5 | `full_manage` | **Full Manage** | + edit in place, delete, share, organize — every change versioned and audit-logged | yes |

★ Every new agent defaults to `inbox_capture`: it can search, read, and propose, but is *structurally* unable to silently overwrite human prose. "Disabled" is the account's *Active* switch, not a level.

Action → minimum rank (as enforced by `check-agent-policy.php`):

| Action | Min level | Action | Min level |
|---|---|---|---|
| `search` | 1 | `create_note` | 4 |
| `read_note`, `read_revisions` | 2 | `append_note` | 4 |
| `submit_proposal`, `capture_rate_limit` | 3 | `update_note`, `delete_note`, `share_note` | 5 |

Extra knobs per policy row: `max_captures_per_hour` (default 60; exceeding it → `403 policy.rate_limited`) and `allow_public_share` (a level-5 agent still needs this to create share links).

Denial codes: `policy.snippets_only` (rank 1), `policy.read_only` (rank 2), `policy.requires_proposal` (rank 3–4 attempting a higher action — *send it to the Inbox instead*), `policy.share_forbidden`, `policy.rate_limited`.

## Per-notebook override precedence

`set-agent-policy.php` with a `notebook_id` creates an **override** for that notebook. The effective policy for `(agent, notebook)` resolves, first match wins:

1. exact notebook override (`source: "notebook"`)
2. the agent's global row, `notebook_id IS NULL` (`source: "global"`)
3. the safe fallback `inbox_capture` (`source: "default"`)

So a global `full_manage` agent can be pinned to `read_full` in a *Journal* notebook, or a `read_full` agent can be allowed `append_and_create` in *Scratch* only. Deleting an override falls back to the next rule. Check what applies with `check-agent-policy.php?agent_user_id=…&notebook_id=…`.

## Zero-body-leak `search_snippets_only`

`search.php` returns ranked hits as metadata plus a `snippet` (`id, slug, title, note_type, tags, updated_at, score, snippet, snippet_format`) — an excerpt, **never `body_md`**. In `snippets_only` mode the snippet is plain text with no highlight markup, and `notesRedactNoteForPolicy()` reduces any note to exactly `id, title, notebook_id, tags, updated_at` and a ≤ 160-char `snippet`, dropping every other field. The `notes_search` SMCP profile mirrors this on the tool side: it exposes `search`, `list-tags` and `graph-summary` and **none** of `get-note`, `get-revision`, `list-notes`, `download-asset` or `export-markdown`.

## Enforcement status

The policy engine (`public/includes/agent_policies.php`) is the single source of truth and is **hard-enforced server-side across every API surface**: core note CRUD (`create-note`, `update-note`, `delete-note`, `restore-note`, `get-note`, `list-notes`), revision endpoints (`list-note-revisions`, `diff-note-revisions`, `restore-note-revision`), `search` (`search_snippets_only` forces `snippets_only=true`, `list-notes` redacts via `notesRedactNoteForPolicy()`), `backlinks`, `daily-note` / `daily-append` / `apply-template`, Inbox submission (`inbox-capture`, `create-proposal`: rank 3 + capture rate limit), `share-note` / `revoke-share` / `list-shares`, `import-markdown` / `export-markdown`, and attachments. Every write endpoint also loads `links_tags.php` and `outbox.php` so `[[wiki links]]`, `#tags`, and `outbox_events` stay live in real time. SMCP tool profiles mirror the exact same boundaries on the client/tool side. (`NotesClient.check_agent_policy()` lets a client ask before it acts.)

## SMCP tool profiles

`smcp_plugin/notes` exposes MCP tools named `notes__<command>`. The profile decides which tools an agent is *shown*; it is aligned 1:1 with the policy levels (`tool_profiles.POLICY_LEVEL_PROFILE`) plus a companion lane. Select with `NOTES_TOOL_PROFILE` (default **`notes_capture`**, matching the default policy) or `get_tools(profile=…)`.

| Profile | Matches | Tools |
|---|---|---|
| `notes_search` | `search_snippets_only` | `search`, `list-tags`, `graph-summary` |
| `notes_reader` | `read_full` | search + `list-notebooks`, `list-notes`, `get-note`, `backlinks`, `list-revisions`, `get-revision`, `get-daily-note`, `list-daily-notes`, `list-templates` |
| `notes_capture` | `inbox_capture` (default) | reader + `inbox-capture`, `create-proposal`, `list-proposals`, `inbox-count` |
| `notes_writer` | `append_and_create` | capture + `create-note`, `append-note`, `append-daily-note`, `apply-template`, `upload-attachment` |
| `notes_admin` | `full_manage` / human admin | everything: + `update-note`, `delete-note`, `restore-note`, `restore-revision`, `get-proposal`, `accept-proposal`, `dismiss-proposal`, `bulk-dismiss-captures`, `set-agent-policy`, `list-agent-policies`, `delete-agent-policy`, `check-agent-policy`, `diff-revisions`, `share-note`, `revoke-share`, `list-shares`, `list-outbox`, `ack-outbox`, notebook/template/webhook management, attachments, import/export, `health`, `whoami` |
| `companion_notes` | the Archivist lane | capture + `check-agent-policy`, `diff-revisions` — proposes edits, **never silently overwrites** |

Invariants (asserted by `tests/python/test_smcp_plugin.py`): `search ⊂ reader ⊂ capture ⊂ writer ⊂ admin` strictly; no profile below `notes_writer` can mutate a note; only `notes_admin` can decide Inbox items; `companion_notes` has no direct-write tool. A call to a tool outside the active profile is refused *before any HTTP request*.

```python
from smcp_plugin.notes.plugin import get_tools, call_tool
get_tools(profile="notes_reader")                                   # MCP definitions
call_tool("notes__inbox-capture", {"body_md": "Read this later", "source_url": "https://…"})
# -> {"status": "success", "proposal": {...}}  |  {"status": "error", "error": "...", "error_type": "policy_denied", ...}
```

Errors are structured and human-readable: `error_type` is one of `invalid_profile`, `unknown_tool`, `tool_not_in_profile`, `invalid_arguments`, `configuration_error`, `version_conflict` (carries `live_note`), `bulk_capture_only` (carries `offending_ids`), `rate_limited` (`retry_after`), `policy_denied`, `authentication_error`, `not_found`, `api_error`.

## Capture Inbox triage model

The Inbox (`Notes | Inbox (n) | Agents | Settings`) is where agent output waits for a human. Items are **proposals** with a `kind`:

| Kind | What it is | Decision |
|---|---|---|
| `capture` | a clipping: title, body, tags, source URL/label, optional target notebook — creates a *new* note when accepted | accept, dismiss, or **bulk dismiss** |
| `append` | text to add to an existing note | one by one |
| `patch` | a replacement body shown as a diff against the live note | one by one |
| `summarize` | a proposed summary of a note | one by one |

Locked rules (ATHENA-UX-DECISIONS #2):

* **Bulk dismiss is for captures only**, via a two-step `select → confirm` flow — there is no single "nuke it all" button. The API enforces it: any non-capture id in `ids` → `422 bulk_capture_only`, nothing dismissed.
* **Accepts, appends and edit/diff proposals are always one by one**, and only by a **human** account (`accept-proposal`, `dismiss-proposal`, `bulk-dismiss-captures` return `403 auth.human_required` for agents).
* Accepting a `patch` is conflict-aware (`expected_version`; `409` with the live note when the target moved on).
* Every submit/accept/dismiss writes the audit log and emits an outbox event (`proposal.submitted` / `accepted` / `dismissed`; webhooks may also subscribe with the aliases `inbox.proposal.created` / `inbox.proposal.decided`).
