# Notes SMCP plugin

MCP/SMCP tools for the Sanctum Notes API. Tool names are `notes__<command>`. The active **profile** decides which tools an agent is shown; the server policy decides what the API key may do. Configure both.

## Setup

```bash
export NOTES_API_BASE_URL=https://notes.example.com
export NOTES_SMCP_API_KEY=nts_...
export NOTES_TOOL_PROFILE=notes_capture    # default; matches inbox_capture
```

## Usage

```bash
python -m smcp_plugin.notes.plugin --describe
python -m smcp_plugin.notes.plugin call notes__search '{"q": "ledger"}'
```

From Python:

```python
from smcp_plugin.notes.plugin import get_tools, call_tool
get_tools(profile="notes_reader")
call_tool("notes__inbox-capture", {"body_md": "Read this later", "source_url": "https://example.com"})
```

## Profiles

| Profile | Matches policy | Tools (summary) |
|---|---|---|
| `notes_search` | Snippets Only | `search`, `list-tags`, `graph-summary` — no note bodies |
| `notes_reader` | Read Full | search + list/get notes, backlinks, revisions, daily notes, templates |
| `notes_capture` | Capture & Propose (default) | reader + inbox capture, create/list proposals, inbox count |
| `notes_writer` | Create & Append | capture + create, append, daily append, templates, upload |
| `notes_admin` | Full Manage / human admin | everything, including Inbox decisions, policies, shares, import/export |
| `companion_notes` | Archivist lane | capture + policy check + revision diffs — proposes, never silently overwrites |

Invariants: `notes_search ⊂ notes_reader ⊂ notes_capture ⊂ notes_writer ⊂ notes_admin`. Only `notes_admin` decides Inbox items. A tool outside the active profile is refused before any HTTP request.

Full matrix: [docs/agent-policies.md](../../docs/agent-policies.md). User-facing Inbox: [docs/user-guide.md](../../docs/user-guide.md).

## License

Code: AGPL-3.0-or-later ([LICENSE](../../LICENSE)). This README: CC BY-SA 4.0 ([LICENSE-DOCS](../../LICENSE-DOCS)).
