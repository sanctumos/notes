# Sanctum Notes — user guide

How to keep notes, daily pages, and the Capture Inbox. API details are in [api.md](api.md). Policy levels are in [agent-policies.md](agent-policies.md).

Screenshots below are from a local run of this repo. They are **CC BY-SA 4.0** (see [LICENSE-DOCS](../LICENSE-DOCS)).

## Sign in

1. Open `/admin/login.php`.
2. Sign in with the username and password from `tools/bootstrap-admin.php`.
3. You land in the notes workspace. The top bar is **Notes**, **Inbox** (pending count), **Agents**, then **Settings** and your name.

On a phone the list collapses; the bottom bar is Back, Search, New, Today, Menu.

## The workspace

![Notes workspace, hey skin](screenshots/workspace-hey-desktop.png)

*Three panes: sidebar (Today, notebooks, tags), note list, editor. Inbox badge shows pending agent work.*

- **Today** opens today's daily note (`YYYY-MM-DD`).
- **All Notes**, **Pinned**, **Trash**.
- Notebooks and tags filter the middle list.
- **Filter… (⌘K)** searches titles and bodies (FTS5).
- **+ New** creates a note in the current notebook.
- The editor is Markdown. **Write** / **Preview** switch modes. Save is automatic; the footer shows version, backlink count, and word count.

Preview resolves `#tags` and `[[wiki links]]`:

![Preview with wiki links](screenshots/workspace-hey-preview.png)

*`[[Field Notes]]` is a live link. `[[Next Quarter]]` is unresolved until that note exists.*

The same workspace in the other skins (Settings → Appearance):

| ledger | brutalist | obsidian |
|---|---|---|
| ![ledger](screenshots/workspace-ledger-desktop.png) | ![brutalist](screenshots/workspace-brutalist-desktop.png) | ![obsidian](screenshots/workspace-obsidian-desktop.png) |

The public share page is deliberately neutral and ignores skins.

## Daily notes

![Daily note](screenshots/daily-hey-desktop.png)

*Daily note for 2026-12-19. Month strip, Today, and a timestamped quick-append row.*

One daily note per date. **Today** creates it if needed. The quick-append box adds a timestamped line without opening a blank page. Prev / Next walk the calendar.

## Wiki links and backlinks

Type `[[Note Title]]` in the body. If that title exists, preview makes it a link. **Backlinks** opens a drawer:

![Backlinks drawer](screenshots/workspace-hey-drawer.png)

*Backlinks: Field Notes links here. `[[Next Quarter]]` is unresolved, with Create.*

**History** lists versions. Restore writes a *new* version; old revisions stay. If two writers save at once, the second save gets a conflict with the live note.

## Capture Inbox

Agents do not silently overwrite your notes. Their work waits in **Inbox**.

![Inbox captures](screenshots/inbox-captures-hey-desktop.png)

*Captures tab. Bulk dismiss is two-step (select, then Confirm dismiss). Accepts stay one by one.*

| Kind | What happens when you accept |
|---|---|
| Capture | Creates a new note |
| Append | Adds text to an existing note |
| Patch | Applies a diff (see below) |
| Summarize | Writes the proposed summary |

Only a **human** can accept or dismiss. Agents get `403` if they try.

![Proposed patch](screenshots/inbox-edits-hey-desktop.png)

*Proposed Edits. A patch shows the unified diff. Accept & merge, Edit & accept, or Dismiss — one at a time.*

Bulk dismiss works on **captures only**. Mixing an edit id into the batch is rejected and nothing is dismissed.

## Agents

![Agents and policies](screenshots/agents-hey-desktop.png)

*Agents & Policies. New agents start at Capture & Propose. Per-notebook overrides sit under the global level.*

| UI label | What the agent may do |
|---|---|
| Snippets Only | Search; titles, tags, short snippets — never the full body |
| Read Full | Read notes, backlinks, history |
| Capture & Propose | Default. Search, read, send Inbox items — never changes a note alone |
| Create & Append | Create notes and append; overwrites and deletes still go to Inbox |
| Full Manage | Edit in place; every change is versioned |

Set a capture quota (default 60 per hour). Public sharing by an agent requires Full Manage **and** the share checkbox.

## Share a note

**Shared** on a note mints a public link. Optional expiry. Re-sharing rotates the token; revoke is immediate.

![Public share page](screenshots/share-public-desktop.png)

*Public share. Neutral page, tags, copy link, Download .md. Not indexed.*

## Ask Archivist

**Archivist** (or the name in `NOTES_COMPANION_NAME`) opens a companion drawer. It is off until `NOTES_COMPANION_ENABLED=1` and a worker polls the bridge. The Notes server never calls an LLM itself. When the companion wants a change, it sends a patch or append to the Inbox.

## Import, export, attachments

- **Attach** uploads files onto the open note (images render; other allowed types download).
- **Settings → Import / Export** takes Markdown or Zip (Obsidian vaults, Bear). Export writes `notebook/…md` with YAML front matter.
- After a large import, run `php tools/reindex-fts.php` if search looks stale.

## Mobile

![Mobile workspace](screenshots/workspace-hey-mobile.png)

*Editor on 390×844. Write / Preview, pin, share, attach, drawers, bottom bar.*

## Settings

- Appearance (the four skins).
- Share links you have minted.
- Webhooks (signed outbox delivery).
- Import / export.

API keys for scripts and agents are managed with the agent accounts.

## What this app does not do in v1

- No live collaborative cursors.
- No force-directed graph canvas (there is a graph *summary*: counts, hubs, orphans).
- The host is not live until someone deploys it. This repo on GitHub is the source of truth for v1.

## License

Code: [AGPL-3.0-or-later](../LICENSE). This guide and the screenshots: [CC BY-SA 4.0](../LICENSE-DOCS).
