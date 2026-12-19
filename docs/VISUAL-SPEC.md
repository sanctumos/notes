# Sanctum Notes — Visual & UX Contract (P0-3, LOCKED)

> **Status:** LOCKED (#7324). This file supersedes `docs/UX-CANDIDATES.md` wherever the two disagree.
> **Implemented by:** P4-2 (`public/share.php`), P5-1 (shell, nav, skin layer and the 4 skins), P5-2 (Workspace, Daily, Editor, Cmd+K, Backlinks, History), P5-3 (Inbox, Agents, Import/Export), P5-4 (Ask Archivist companion bridge).
> **Sibling contract:** `sanctum-calendar/docs/VISUAL-SPEC.md`. Notes mirrors its structure, skin system, overlay rule and public-page rule. Deviations are called out inline as **Δ Calendar**.
> **Stack:** PHP 8.3 + SQLite (FTS5) + Bootstrap 5.3 + vanilla ES modules + CSS custom properties. No Node, no SPA, no build step.
> **Keywords:** **MUST**, **MUST NOT** and **SHOULD** are normative. Anything not stated here follows `UX-CANDIDATES.md`.

**Guiding rule:** each screen has one main job and one primary button. If a feature needs a tutorial, it is not in v1.

---

## 0. Athena's locked decisions (verbatim)

Source: `docs/ATHENA-UX-DECISIONS.md` (2026-12-18). Reproduced word for word:

1. **Top Nav (Option B):** `Notes | Inbox (n) | Agents | Settings` — `Today` lives at the top of the left rail and on the mobile bottom bar (one-tap daily ritual without paying top-nav rent on a sibling tab). Import/Export, Share Links, and Webhooks live under Settings tabs.
2. **Inbox Triage Trust Boundary:** Bulk Dismiss allowed on `capture` clippings **only** via a two-step flow (`select -> confirm`, never a single nuke button). All accepts, appends, and edit/diff proposals (`patch` / `append` / `summarize`) remain strictly one-by-one.
3. **Default `agent_policy`:** `inbox_capture` for every new agent (can search/read and submit captures/diff proposals into Inbox; structurally unable to silently overwrite human prose).
4. **Workspace & Shared Drawer Trims:**
   - **Editor:** `Write | Preview` toggle only in v1 (no `Split` view; Bear-calm ~68ch writing measure; quiet bottom status bar `N backlinks · M words`).
   - **Shared 420px right drawer (`#note-drawer`):** Hard-capped at **3 explicit tabs** (`Backlinks`, `History`, `Archivist`) — never a fourth tab. Floating Companion bubble hides automatically via `body[data-note-overlay="open"]` whenever any drawer or modal is open.
   - **Desktop/Mobile geometry:** Desktop `>= 1200px` calm 3-pane (`Notebooks/Tags rail 220px | Scannable note list 280px | ~68ch editor`); Mobile `< 768px` single-pane + thumb bottom bar (`< · Search · + · Today · Menu`). Skip force-directed graph canvas in v1.
5. **Public Share Page (`public/share.php?token=...`):** Exact neutral sibling of Calendar's `/book.php` — publication-grade system typography, never inherits admin skins, configurable `--share-accent`, optional raw `.md` download, clean 404 on revoked/expired token.
6. **Companion Bridge Default Label:** `Ask Archivist` (`NOTES_COMPANION_NAME`, configurable so Mark can rename or wire a named persona later).

### 0.1 Binding elaborations (P0-3)

These make the six calls above concrete. They MUST NOT be read as loosening any of them.

| # | Elaboration | Where |
|---|---|---|
| A1 | Settings tabs are real routes: `/admin/settings.php` (`Appearance`, `Share Links`, `Webhooks`) and `/admin/import-export.php` (the `Import / Export` tab, rendered in the Settings shell). | §1, §9 |
| A2 | Only `capture` cards render a checkbox. Bulk Dismiss is a sticky bar with two states (`selected` → `confirm`). The server rejects any bulk request that contains a non-`capture` id. No endpoint accepts, appends or merges more than one proposal per request. | §6.4 |
| A3 | The agent policy enum, its labels and sentences are in §8. `inbox_capture` is the DB default and the UI's pre-selected segment. | §8 |
| A4 | Editor and geometry: §3, §4 and §5. Drawer: §7. The overlay rule: §2.2. There is no `Split` button, no graph route and no fourth drawer tab, even behind a feature flag. | §3–§7 |
| A5 | `--share-accent` defaults to `#0047ff`. The page has clean print CSS and a raw `.md` download. A revoked, expired or unknown token gives an identical 404. | §11 |
| A6 | `NOTES_COMPANION_NAME` (default `Archivist`) produces the visible label `Ask {name}`, the bubble's `aria-label`, the drawer tab label `{name}` and the companion page title. | §12 |

---

## 1. Routes (canonical, 1:1 with P4/P5 cards)

| Route | Screen | Top-nav item | Card |
|---|---|---|---|
| `/admin/index.php` | **Notes workspace** (landing). State is in the query string: `?nb={id}`, `?tag={tag}`, `?note={id}`, `?mode=write\|preview`, `?pane=rail\|list\|editor` (`< 768px` only), `?view=trash`. | **Notes** | P5-2 |
| `/admin/daily.php?date=YYYY-MM-DD` | **Daily note** (Today when `date` is omitted). Same 3-pane shell; the list shows dailies. | none (reached from `Today` in the rail or bottom bar) | P5-2 |
| `/admin/inbox.php` | **Inbox** (captures and edit proposals) | **Inbox (n)** | P5-3 |
| `/admin/agents.php` | **Agents & Policies** | **Agents** | P5-3 |
| `/admin/settings.php` | Settings. Tabs: `?tab=appearance` (default), `?tab=share`, `?tab=webhooks` | **Settings** | P5-1 / P5-3 |
| `/admin/import-export.php` | Settings → **Import / Export** tab (its own route, rendered inside the Settings shell) | **Settings** (active) | P5-3 |
| `/admin/companion.php` | **Ask Archivist** fullscreen companion | none (reached from the drawer's `⤢ Expand`) | P5-4 |
| `/share.php?token=…` | Public read-only shared note. `&format=md` serves the raw Markdown. | n/a (public) | P4-2 |

- `/admin/settings.php?tab=import-export` MUST respond `302` to `/admin/import-export.php`, so there is exactly one Import/Export implementation.
- **Settings tab bar.** `settings.php` and `import-export.php` render identical markup from one shared include:
  `Appearance` → `/admin/settings.php?tab=appearance` · `Share Links` → `/admin/settings.php?tab=share` · `Webhooks` → `/admin/settings.php?tab=webhooks` · `Import / Export` → `/admin/import-export.php`.
  These are real links (`<a class="nav-link">` inside `nav-tabs`), not JS tabs. The active tab carries `aria-current="page"`.
- These routes MUST NOT exist: `/admin/graph.php`, `/admin/today.php` (Today is `daily.php`), `/admin/share-links.php`, `/admin/webhooks.php`, `/admin/search.php` (search is `#cmdk-modal`, §5.5).

---

## 2. Global chrome & required HTML attributes

### 2.1 `<html>` (every `/admin/*` page)

```html
<html lang="en" data-bs-theme="light|dark" data-skin-comp="hey|ledger|brutalist|obsidian">
```

| Attribute | Values | Rule |
|---|---|---|
| `data-skin-comp` | `hey` · `ledger` · `brutalist` · `obsidian` | The resolved skin slug. All skin CSS is scoped as `html[data-skin-comp="<slug>"]`, the same as Calendar, Tasks and Invoicing. |
| `data-bs-theme` | `dark` when the skin is `obsidian`; `light` for the other three | Drives Bootstrap 5.3 component theming. |

- **Skin resolution chain:** `?preview_skin=` (admins only, not persisted) → `users.skin_slug` → `app_settings['default_skin_slug']` → `hey`. An unknown slug falls through to the next step.
- **Navbar:** `hey`, `ledger` and `brutalist` use `navbar-light`. `obsidian` relies on `data-bs-theme="dark"`. There is no Skin Lab comp bar.
- `/share.php` MUST NOT carry `data-skin-comp` (§11).

### 2.2 `<body>` overlay state

```html
<body data-note-overlay="closed|open">
```

`data-note-overlay="open"` is set while **any** offcanvas, modal or sheet is shown. That covers `#note-drawer`, `#cmdk-modal`, the mobile `Menu` sheet, the `≤ 991px` rail overlay, and every confirm modal. It is set on Bootstrap `show.bs.offcanvas` / `show.bs.modal`, and reset to `closed` on the last `hidden.bs.*` (keep an open-count, not a boolean). The bubble is hidden by CSS alone:

```css
body[data-note-overlay="open"] .note-companion-bubble { display: none; }
```

The bubble can therefore never cover **Save**, **Merge Diff**, **Restore** or a confirm button. Non-modal popovers (the `[[` link suggester, dropdowns, tooltips) do **not** change this attribute.

### 2.3 `<main>` companion context

```html
<main id="note-main" data-companion-context='{"page":"notes","note_id":42,"note_version":14,"notebook_id":3,"tag":null,"daily_date":null,"focused_proposal_id":null}'>
```

- The value is JSON with **exactly these keys**. `page` ∈ `notes | daily | inbox | agents | settings | import-export | companion`. Absent concepts are `null`, never omitted. `daily_date` is `YYYY-MM-DD` on `daily.php`, otherwise `null`.
- Pages update it client-side when the open note, its version, the notebook/tag filter or the focused Inbox card changes. The Archivist tab reads it at send time.
- Server output is JSON-encoded and attribute-escaped: `htmlspecialchars(json_encode($ctx), ENT_QUOTES)`.
- Note **content** is never placed in this attribute. The companion fetches content by `note_id` under its own policy.

### 2.4 Top navigation (`≥ 768px`)

```
[◆ Notes]   Notes · Inbox (4) · Agents                                          ⚙ Settings
```

- Exactly **3 items + Settings**, in this order. Settings is right-aligned. There is **no `Today` item** in the top nav (A1).
- **Inbox badge:** a `badge rounded-pill.note-nav-badge` with the pending count, polled every 60s from `GET /api/inbox-count.php` (`{"pending":n,"captures":c,"edits":e}`). It is hidden at 0 and never renders "0". It uses `--note-accent` / `--note-on-accent`.
- `Notes` is active on `index.php` **and** `daily.php`.
- **Below 768px** the top navbar shrinks to a 48px header (brand glyph and page title, no nav items, no hamburger). Navigation moves to the bottom bar's `Menu` sheet (§4.3).

### 2.5 Shared component attributes (normative hooks for JS and tests)

| Element | Selector & attributes |
|---|---|
| Overlay state | `body[data-note-overlay="closed\|open"]` |
| Companion context | `main#note-main[data-companion-context='…']` (§2.3) |
| Rail | `nav#note-rail` · Today link `a[data-nav="today"]` (first item) · notebook row `a.note-nb[data-notebook-id][data-nb="1"…"6"]` · tag row `a.note-tag[data-tag]` |
| Note list | `section#note-list` · row `a.note-row[data-note-id][data-version][data-nb="1"…"6"]`; the open row carries `aria-current="true"` |
| Editor | `form#note-editor[data-note-id][data-version]` · toggle `.note-mode[data-mode="write\|preview"]` · `textarea#note-body` · `article#note-preview` · status line `#note-status` |
| Shared drawer | `#note-drawer.offcanvas.offcanvas-end[data-drawer-tab="backlinks\|history\|archivist"]`. Exactly **one** in the DOM. |
| Drawer tabs | `#note-drawer [role="tab"][data-tab="backlinks\|history\|archivist"]`. Exactly **3**. |
| Command palette | `#cmdk-modal.modal` · input `#cmdk-input` · result `[role="option"][data-note-id]` or `[role="option"][data-action]` |
| Inbox card | `article.note-proposal[data-proposal-id][data-proposal-type="capture\|append\|patch\|summarize"][data-version]`. Edit cards also carry `data-target-note-id` and `data-base-version`. |
| Bulk dismiss bar | `#inbox-bulk-bar[data-step="idle\|selected\|confirm"]` |
| Diff block | `.note-diff` · line `.note-diff__line[data-op="add\|del\|ctx"]` · hunk header `.note-diff__hunk` |
| Provenance chip | `a.note-prov[data-source-type]` (or `span` when there is no `source_url`) |
| Companion bubble | `button.note-companion-bubble[aria-label="Ask Archivist"][data-attention="0\|1"]` (the label follows `NOTES_COMPANION_NAME`) |
| Mobile bottom bar | `nav#note-bottom-bar` with buttons `[data-bb="back\|search\|new\|today\|menu"]` |

---

## 3. Responsive breakpoints (exact)

Bootstrap 5 defaults: `md = 768px`, `lg = 992px`, `xl = 1200px`. Media queries are mobile-first (`min-width`).

| Range | Workspace panes | Rail (Today · Notebooks · Tags) | Shared drawer | Navigation | Companion bubble |
|---|---|---|---|---|---|
| `< 768px` | **Single pane**, chosen by `?pane=rail\|list\|editor` (default `list`; `editor` when `?note=` is set) | A full pane (`?pane=rail`) | `offcanvas-bottom`, `h-100` (full-height sheet) | 48px header + **bottom bar** `< · Search · + · Today · Menu` (§4.3) | `right:16px; bottom: calc(16px + var(--note-bottom-bar-h) + env(safe-area-inset-bottom))` |
| `768–991px` | **2-pane:** `list 260px \| editor 1fr` | Hidden. An `offcanvas-start` overlay (280px) opens from `☰` in the list header or with `[` | `offcanvas-end`, 420px (overlays the editor) | Top nav (§2.4) | `right:24px; bottom:24px` |
| `992–1199px` | **3-pane:** `strip 44px \| list 280px \| editor 1fr` | A 44px icon strip (`☀` Today, `▤` All Notes, `◧` Notebooks, `#` Tags). It expands as an overlay with `[` | `offcanvas-end`, 420px | Top nav | same |
| `≥ 1200px` | **3-pane:** `rail 220px \| list 280px \| editor 1fr` | Expanded 220px; `[` collapses it to the 44px strip (the choice persists in `localStorage['note.rail']`) | `offcanvas-end`, 420px | Top nav | same |

- **Editor measure:** the writing column is `max-width: var(--note-editor-measure)` (`68ch`), centered in its pane, with `width: 100%` and pane padding `clamp(16px, 4vw, 48px)`. It never sets a fixed pixel width.
- The drawer always **overlays** content. It never reflows the panes, so opening it cannot cause horizontal overflow.

### 3.1 Zero horizontal overflow (hard requirement)

At **`390×844`** and **`1280×800`**, on every `/admin/*` route, `/share.php` and the 404 page, in all 4 skins, with the drawer closed **and** open:

```js
document.documentElement.scrollWidth <= window.innerWidth   // MUST be true (0px overflow)
```

Required CSS to guarantee this:

1. Every pane grid/flex child sets `min-width: 0`.
2. Titles, snippets, `source_ref` and wiki links use `overflow-wrap: anywhere`. Single-line rows use `text-overflow: ellipsis` with `white-space: nowrap; overflow: hidden`.
3. `<pre>`, preview tables and `.note-diff` scroll **inside** their own box (`overflow-x: auto; max-width: 100%`). Diff lines use `white-space: pre-wrap; overflow-wrap: anywhere`.
4. `textarea#note-body` is `width: 100%; resize: none`. It grows with content; it is never wider than its pane.
5. `img, video, iframe { max-width: 100%; height: auto; }` in Preview and on `/share.php`.
6. The Inbox action row and the bulk bar use `flex-wrap: wrap`.
7. `#cmdk-modal` is `width: min(640px, calc(100vw - 32px))`.

P5-1 MUST add an overflow check (no Node: a headless-Chrome CLI script, or a documented manual pass in the PR) that records `scrollWidth` at both sizes for every route × skin.

---

## 4. Workspace shell

### 4.1 Rail (`nav#note-rail`)

In order, top to bottom:

1. **`☀ Today`** (`a[data-nav="today"]`) → `/admin/daily.php`. It is always the first item. Active on `daily.php` for today's date.
2. **`All Notes`** with a count.
3. **Notebooks** heading with a `+` (new notebook, inline input). Each row: an 8px dot in `--note-nb-N`, the name, and a muted count. The `⋯` menu offers Rename, Color (6 swatches, §13.3) and Delete (only when empty).
4. **Tags** heading, collapsible. `#tag` rows parsed from note bodies, sorted by count. Nested tags (`#a/b`) indent one level, with no further nesting.
5. **`Trash`** at the bottom, muted. Shows soft-deleted notes; `Restore` and `Delete forever` (confirm) per note.

The rail has no `Inbox`, `Graph`, `Starred` or `Recent` items.

### 4.2 Note list (`section#note-list`)

- **Header:** the scope name (`All Notes`, the notebook, `#tag` or `Daily`), a muted count, a `Search ⌘K` button that opens `#cmdk-modal`, and `+` (new note in the current notebook; `Unfiled` from `All Notes`).
- **Row** (`a.note-row`): the title (one line, weight 600, `--note-text-primary`); a 2-line snippet (`--note-text-muted`) with Markdown stripped; and a meta line: the relative date of `updated_at` and, in `All Notes` or tag scope, the notebook dot and name.
- **Selected row:** `--note-row-selected-bg` **plus** a 3px left rail in `--note-accent` **plus** `aria-current="true"`. The selection is never shown by color alone.
- **Sort:** `updated_at` descending. There is no sort menu and no pinning in v1.
- **Title rule:** the title is the first non-empty line of the body, with leading `#`s and whitespace stripped. An empty note's title is `Untitled` (muted, italic).
- **Empty states:** `All Notes`: "No notes yet. Press **+** or start with **Today**." Notebook: "This notebook is empty." Tag: "No notes tagged #x."

### 4.3 Mobile bottom bar (`< 768px`)

```
  ‹        ⌕        ＋        ☀        ☰
 Back    Search    New      Today     Menu
```

- `nav#note-bottom-bar`, fixed, `height: var(--note-bottom-bar-h)` (56px) + `env(safe-area-inset-bottom)` padding. It uses `--note-bg-surface` with a top border in `--note-border-strong`. Each target is ≥ 44×44px. Labels are visible under the icons (`font-size: .7rem`).
- **`‹` Back** goes up one level: `editor → list → rail`. It is disabled (`aria-disabled="true"`) on `?pane=rail`. On non-workspace pages it links to `/admin/index.php`.
- **`⌕` Search** opens `#cmdk-modal` (full-screen below 768px).
- **`＋` New** creates a note in the current notebook and opens it in Write mode with the caret in the body.
- **`☀` Today** → `/admin/daily.php`. It is `aria-current="page"` when Today is shown.
- **`☰` Menu** opens an `offcanvas-bottom` sheet with: `Notes · Inbox (n) · Agents · Settings`, then the user's skin name and Sign out. The Menu icon carries a 6px `--note-accent` dot while Inbox `pending > 0`, so the count is never hidden.
- The bar is shown on every `/admin/*` page except `/admin/companion.php`. Page content gets `padding-bottom: calc(var(--note-bottom-bar-h) + env(safe-area-inset-bottom))`.
- While Write mode has focus and the on-screen keyboard is up (`visualViewport.height < innerHeight * .75`), the bar hides so it never sits above the keyboard.

---

## 5. Notes, Daily, Editor and Cmd+K (P5-2)

### 5.1 Editor layout

```
 ┌───────────────────────────────────────── editor pane ─────────────────────────────────────────┐
 │  ● Research ▾      Write | Preview          Saved            ⋯   ⧉                            │  ← header (quiet)
 │                                                                                                 │
 │        # Field notes on FTS5                                                                    │
 │        Tokenizer trial results from Tuesday, see [[SQLite tuning]] …                            │  ← ≤ 68ch column
 │                                                                                                 │
 │        3 backlinks · 412 words                                                                  │  ← status line
 └─────────────────────────────────────────────────────────────────────────────────────────────────┘
```

- **Header** (left to right): a notebook select (dot + name, moves the note); the **`Write | Preview`** segmented toggle; the save state (`Saved` · `Saving…` · `Unsaved` · `⚠ Not saved`) in `--note-text-muted`; a `⋯` menu (`Share link…`, `Copy Markdown`, `Download .md`, `Move to Trash`); and `⧉`, which opens `#note-drawer` on its last-used tab.
- The header uses `--note-text-muted` for everything except the active toggle segment. Nothing in it is bold except the active segment.

### 5.2 Daily note (`/admin/daily.php`)

- The same 3-pane shell. The list scope is `Daily`, with dailies newest first. The editor header adds `‹ ›` (previous/next day) and the date title `Friday, December 18, 2026` (locale-formatted; **not** editable; it is not the first body line).
- **Create-on-write:** viewing an empty day creates no row. The placeholder is "Start today's note…". The note is created on the first keystroke, or by `Append to Today` (§6.3).
- `G` then `T` (outside inputs) and the rail/bottom-bar `Today` all go to today in the **user's timezone** (`users.timezone`).

### 5.3 `Write | Preview` toggle (A4)

- **Exactly two segments**, `Write` and `Preview`. A `Split` button, side-by-side mode or live preview pane MUST NOT exist. `Ctrl/⌘+E` toggles them.
- **Write:** a plain `<textarea id="note-body">` holding raw Markdown, in `--note-editor-font` / `--note-editor-size` / `--note-editor-leading`. No toolbar, no formatting buttons. `Tab` inserts 2 spaces; `Esc` moves focus out of the textarea, so keyboard users are never trapped.
- **Preview:** server-rendered HTML (the same renderer as `/share.php`) in `article#note-preview`. Sanitized: no raw HTML passthrough and no `<script>`. Links are always underlined.
- `?mode=` persists the choice in the URL. The default is `write` for a new or empty note and `preview` for others.

### 5.4 Status line (A4)

- `#note-status` sits under the writing column, `--note-text-muted`, `.8rem`, tabular-nums. Its text is exactly **`N backlinks · M words`** (singular `1 backlink`, `1 word`).
- `N backlinks` is a button that opens `#note-drawer` on the `Backlinks` tab. Nothing else goes on this line: no character count, reading time or cursor position.

### 5.5 Command palette (`#cmdk-modal`)

- Opened by `⌘K` / `Ctrl+K` everywhere (including inside the textarea), by the list header `Search ⌘K` button, and by the mobile `Search` button. It is a Bootstrap modal, so it sets `data-note-overlay="open"`.
- One input. Results come from FTS5 (`GET /api/search?q=`, debounced 120ms) and are grouped: **Notes** (title with the match in `<mark>`, a 1-line snippet, the notebook dot) and then **Actions** (`New note "{query}"`, `Go to Today`, `Go to Inbox`, `Open notebook…`).
- `↑`/`↓` move; `Enter` opens; `⌘/Ctrl+Enter` creates a note titled with the query. It uses the `listbox` / `option` ARIA pattern with `aria-activedescendant`.
- Below 768px it is full-screen (`modal-fullscreen-md-down`).

### 5.6 Wiki links & tags

- **Write:** typing `[[` opens an inline listbox popover under the caret with title matches (max 8) and `Create "…"`. `Enter` inserts `[[Title]]`. It is a popover and does **not** set the overlay state.
- **Preview:** resolved `[[Title]]` renders as a link in `--note-link`, underlined. An **unresolved** link renders in `--note-text-muted` with a **dashed** underline (non-color cue); clicking it creates that note. `[[Title|alias]]` shows the alias.
- `#tag` renders as plain text in `--note-text-secondary`, with a link to `?tag=`.

### 5.7 Autosave & optimistic lock

- Autosave runs 1.5s after the last keystroke and on `blur` / `visibilitychange`. Each save sends `version`; success updates `data-version` on the form and the list row.
- **On `409`:** autosave stops. A banner is pinned above the body: "⚠ This note changed elsewhere — {actor} saved v{n}, {ago}." with `[Review changes]` (opens drawer → History with the diff) and `[Keep mine & save as v{n+1}]`. Changes are never silently overwritten.
- **Undo toast:** 8s, **bottom-left**, for Trash, Restore version, Merge Diff, Accept & File, Append to Today and Dismiss.

---

## 6. Inbox & Diff visual grammar (`/admin/inbox.php`, P5-3)

### 6.1 Page layout

- **Header:** `Inbox` · a filter segmented control `All (n) · Captures (c) · Edits (e)` (`?filter=all|captures|edits`).
- Single column, max-width 860px, centered. Sort is newest `created_at` first.
- **Empty state:** "Inbox zero. Agents will drop captures and suggested edits here." followed by a link to **Agents**.
- **History:** a collapsed `Decided in the last 7 days` section below the list. It is read-only and shows the status (`accepted`, `merged`, `appended`, `dismissed`, `withdrawn`). There are no actions in it.

### 6.2 The two card families (always distinguishable without color)

| | **Capture card** (`capture`) | **Edit-diff card** (`append` · `patch` · `summarize`) |
|---|---|---|
| Left rail | 3px **dotted** in `--note-capture-rail` | 3px **solid** in `--note-proposal-rail` |
| Leading control | **Checkbox** (the only cards that have one) | **None** |
| Type label | `⎘ Capture` | `+ Append` · `± Patch` · `Σ Summarize` |
| Body | Title (weight 600) + an excerpt clamped to 6 lines (`Show more` expands it) | Target note title (link) + **`.note-diff` block** (§6.5) |
| Primary action | **`Accept & File`** | **`Merge Diff`** |
| Secondary actions | `Append to Today` · `Dismiss` | `Edit & Save` · `Dismiss` |
| Bulk | Bulk Dismiss only (§6.4) | **Never.** One at a time. |

```
┌──────────────────────────────────────────────────────────────────────────────────────┐
┆ ☐  ⎘ Capture · Scout · 14 min ago                                                    │
┆    [Web] arstechnica.com/sqlite-fts5-… ↗                                             │  ← provenance row
┆    SQLite FTS5 trigram tokenizer benchmarks                                          │
┆    "The trigram tokenizer trades index size for substring matching…"                 │
┆    [ Accept & File ] in [● Research ▾]    Append to Today    Dismiss                 │
└──────────────────────────────────────────────────────────────────────────────────────┘
┌──────────────────────────────────────────────────────────────────────────────────────┐
┃ ± Patch · Archivist · 2 h ago                              based on v14              │
┃    [Agent] weekly-tidy run #118                                                       │
┃    → Field notes on FTS5                                                              │
┃    ┌ Lines 4–9 ─────────────────────────────────────────────────────────────────────┐ │
┃    │   Tokenizer trial results from Tuesday.                                        │ │
┃    │ − Trigram was 3x larger                                                        │ │
┃    │ + Trigram index was 3.1× larger than unicode61 (412 MB vs 133 MB).             │ │
┃    └────────────────────────────────────────────────────────────────────────────────┘ │
┃    [ Merge Diff ]   Edit & Save   Dismiss                                             │
└──────────────────────────────────────────────────────────────────────────────────────┘
```

**Card header (both families):** type label · agent name · relative time. Edit cards add `based on v{base_version}`, right-aligned and tabular-nums.

**Stale edit:** when the target note's current `version` ≠ `data-base-version`, a `▲ Note changed since this proposal (v14 → v16)` line appears in `--note-warn`. `Merge Diff` is disabled, with `title` explaining why. `Edit & Save` stays enabled, and the server always rechecks; a `409` updates the card in place.

### 6.3 Actions (1-click, one card at a time)

| Action | Card | Style | Effect |
|---|---|---|---|
| **Accept & File** | capture | `btn-primary` | One click creates a note from the capture in the notebook shown in the adjacent `in [● Notebook ▾]` select. The select is pre-set to the proposal's suggested notebook, else `Unfiled`. The card collapses; an Undo toast offers `Open`. |
| **Append to Today** | capture | `btn-outline` | Appends to today's daily note (creating it if needed): a blank line, then the capture body, then a provenance line `> via {agent} · {Label}: {source_ref} — {source_url}`. The card collapses; Undo toast. |
| **Merge Diff** | append · patch · summarize | `btn-primary` | Applies the diff as a new version of the target note (`author = human`, `via_proposal_id` recorded in History). The card collapses; Undo toast (Undo restores the previous version). |
| **Edit & Save** | append · patch · summarize | `btn-outline` | Opens `/admin/index.php?note={target}&proposal={id}&mode=write` with the proposal applied as an **unsaved draft**. A banner reads "Reviewing {agent}'s {type} — **Save & Accept** keeps your edits; **Discard** returns it to Inbox." Autosave is off until the user saves. |
| **Dismiss** | all | text button | Dismisses immediately (`status = dismissed`). The Undo toast offers an optional one-line "Tell {agent} why" field (`decision_note`). |

- **Keyboard:** `J` / `K` move focus between cards. These keys act on the **focused card only**: `A` (primary action), `T` (Append to Today, captures only), `E` (Edit & Save, edits only), `D` (Dismiss), `X` (toggle selection, captures only).
- **Mobile:** the same cards at full width. The actions wrap inline in the card; there is no per-card sticky bar.

### 6.4 Two-step Bulk Dismiss (A2: captures only)

```
step=selected   ┃ 3 captures selected       [ Dismiss 3… ]   Clear
step=confirm    ┃ Dismiss 3 captures? They move to Dismissed.     [ Cancel ]  [ Confirm dismiss ]
```

- `#inbox-bulk-bar` is a sticky bar at the bottom of the list (above the mobile bottom bar). `data-step="idle"` hides it.
- **Step 1, select:** checking any **capture** checkbox sets `step=selected`. A `Select all captures on this page` checkbox sits in the list header. It is visible only when ≥ 2 captures are shown, and it never selects edit cards (they have no checkbox).
- **Step 2, confirm:** `Dismiss N…` swaps the bar **in place** to `step=confirm`, and focus moves to **Cancel**. Only `Confirm dismiss` (`btn-danger` in `--note-danger`) sends the request. `Esc` or `Cancel` returns to `step=selected`.
- **Request:** `POST /api/bulk-dismiss-captures.php` with `{"ids":[…]}` (max 100). The server MUST reject the **whole** request with `422 bulk_capture_only` if any id is not a pending `capture`. Success shows one Undo toast ("3 captures dismissed · Undo").
- **MUST NOT exist:** a single-click bulk button, `Accept all`, `Merge all`, `Append all`, multi-select keyboard chords, or any endpoint that accepts, appends or merges more than one proposal per request.

### 6.5 Diff block (`.note-diff`)

- **Unified, line-level** diff computed by the server (`base_version` → proposed body). Lines are monospace (`--note-mono`), `.85rem`, and tabular.
- **Line grammar.** Each line is identifiable without color: gutter glyph + rail + color.

| `data-op` | Background | Text | Gutter glyph (`::before`, `user-select:none`) | Rail |
|---|---|---|---|---|
| `add` | `--note-diff-add-bg` | `--note-diff-add-fg` | `+` | 3px solid `--note-diff-add-fg` |
| `del` | `--note-diff-del-bg` | `--note-diff-del-fg` | `−` | 3px solid `--note-diff-del-fg` |
| `ctx` | transparent | `--note-text-secondary` | ` ` (space) | none |

- Each line also carries a visually hidden prefix ("added:" / "removed:") for screen readers.
- **Hunk header:** `.note-diff__hunk` reads `Lines 4–9` (never raw `@@`), on `--note-diff-hunk-bg` / `--note-diff-hunk-fg`.
- More than 3 unchanged lines collapse to a `⋯ 12 unchanged lines` button. Past 24 rendered lines the block clamps, with `Show full diff`.
- `append` cards show one `ctx` anchor line (the last line of the note, or the target heading) followed by `add` lines. `summarize` cards show the summary block as `add` lines at its insertion point.
- **History reuses this exact component** (§7.3).
- No word-level intra-line highlighting in v1.

### 6.6 Provenance chip (`source_type`, `source_ref`, `source_url`)

**Placement:** the provenance row sits directly **under the card header**, on every Inbox card. It also appears on History entries (§7.3). It **never** appears in the editor body, the note list or `/share.php`.

**Form:** `[Label]` outline pill (`--note-border-strong` border, `--note-text-secondary` text), then `source_ref` in `--note-text-muted`, truncated with an ellipsis (full text in `title`). When `source_url` is present the whole row is one `<a target="_blank" rel="noopener noreferrer">` ending in `↗`.

| `source_type` | Label |
|---|---|
| `web` | `Web` |
| `email` | `Email` |
| `crm` | `CRM` |
| `tasks` | `Tasks` |
| `calendar` | `Calendar` |
| `import` | `Import` |
| `agent` (default), or any other value | `Agent` |

---

## 7. Shared right drawer (`#note-drawer`): 3 tabs, hard cap (A4)

- There is **one** offcanvas element, `#note-drawer` (`offcanvas-end`, `width: var(--note-drawer-w)` = 420px; a full-height `offcanvas-bottom` sheet below 768px).
- Its tab list renders **exactly three** tabs, in this order: **`Backlinks` · `History` · `{NOTES_COMPANION_NAME}`** (default `Archivist`). `data-drawer-tab` reflects the active one. A fourth tab MUST NOT be added (no Outline, Properties, Graph or Comments), even behind a flag. New features go elsewhere or wait for v2.
- On pages with no open note (Inbox, Agents, Settings, empty Daily), `Backlinks` and `History` render `aria-disabled="true"`, and the drawer opens on the companion tab.
- **Elevation:** `--note-shadow-md` **plus** `border-left: 2px solid var(--note-border-strong)`. This is required because `brutalist` has no shadows.
- The header holds the tabs and `✕`; the companion tab adds `⤢ Expand` (§12). `Esc` closes the drawer.

### 7.1 Opening rules

| Trigger | Opens on |
|---|---|
| `N backlinks` (status line) | `backlinks` |
| `⧉` in the editor header | last-used tab (default `backlinks`) |
| `[Review changes]` on a 409 banner | `history`, with the conflicting version's diff open |
| The bubble, or `/` outside inputs | the companion tab |

### 7.2 `Backlinks` tab

- **Linked mentions only:** notes whose bodies contain `[[This Title]]` or `[[This Title|…]]`. Each row shows the title (link) and a one-line context snippet with the link text in `<mark>`. Newest first.
- **Empty state:** "No notes link here yet. Type `[[` in any note to link to it."

### 7.3 `History` tab

- **Version list,** newest first: `v16 · You · 12 min ago`, `v15 · Archivist (agent) · yesterday`. Agent-authored and merged-proposal versions show the provenance chip (§6.6) under the row.
- Selecting a version shows `.note-diff` (that version → current) and **`Restore this version`** (`btn-outline`). Restore creates a new version (nothing is lost), so it needs no confirm; it shows an Undo toast.

### 7.4 Companion tab

The companion tab is the companion chat (§12).

---

## 8. Agents & Policies (`/admin/agents.php`, P5-3)

There is one row per agent account. Each row has an `Active` switch, the agent name and last activity, and a **5-segment control** (`btn-group` of radios) bound 1:1 to `agent_policies.level`. The sentence under the control restates the selected level verbatim.

| Enum value (API / DB) | UI label | Sentence (verbatim) |
|---|---|---|
| `search_snippets_only` | **Snippets Only** | "Can run full-text search and see titles, tags, and short snippets; never sees full note bodies." |
| `read_full` | **Read Full** | "Can search and read full notes, backlinks, and revision history in scope; cannot submit or edit anything." |
| `inbox_capture` *(default)* | **Capture & Propose** | "Can search, read, and send captures and suggested edits to your Inbox; never changes a note on its own." |
| `append_and_create` | **Create & Append** | "Can create notes and append to Today or notes in scope without asking; overwrites and deletes still go to Inbox." |
| `full_manage` | **Full Manage** | "Can create, edit, and organize notes in scope directly; every change is versioned in History and audit-logged." |

- **Every new agent defaults to `inbox_capture`** (A3), both in the DB default and in the pre-selected segment. P1 schema (`agent_policies.level`) uses these exact five values. Disabling an agent is the `Active` switch, not a policy level.
- Choosing `append_and_create` or `full_manage` the first time shows a confirm modal: "This agent will change your notes without asking. Every change stays in History."
- **Scope** (behind `Scope ▾`): notebooks (multi-select; empty means all), plus `Allowed proposal types` checkboxes (`capture`, `append`, `patch`, `summarize`). Saving is explicit (`[Save policy]`) and audit-logged. There is no autosave.
- Below 768px the control renders as a vertical radio list with the same labels and sentences.

---

## 9. Settings (`/admin/settings.php`, `/admin/import-export.php`)

The tab bar is described in §1. Each tab has one primary `[Save]` button, or none when every action is immediate.

| Tab | Route | Contents |
|---|---|---|
| **Appearance** | `?tab=appearance` | 4 skin cards (`hey`, `ledger`, `brutalist`, `obsidian`). Each has a live mini-preview: a list row, a paragraph at the editor font, one `+` and one `−` diff line, and a notebook dot. Saves `users.skin_slug`. Admins also see the "Site default skin" control. |
| **Share Links** | `?tab=share` | A table of active links: note title, created, expires (`Never` / date), `.md download` on/off, `Copy link`, `Revoke` (confirm). Plus the **Public page accent** color input (`app_settings['share_accent']`, default `#0047ff`). Save MUST reject a value below 4.5:1 against `#ffffff`, with an inline error. Links are created from the editor `⋯ → Share link…` modal (expiry `Never · 7 days · 30 days`; `Allow .md download` switch; `Copy link`). |
| **Webhooks** | `?tab=webhooks` | Endpoints: URL, events (`note.created`, `note.updated`, `note.deleted`, `inbox.proposal.created`, `inbox.proposal.decided`), Active switch, a signing secret shown **once** on create, `Send test`, and a last-delivery status pill (time + HTTP code, with the error in a tooltip). |
| **Import / Export** | `/admin/import-export.php` | **Import:** drop `.md` files or a `.zip` (Obsidian vault, Bear export), pick the target notebook, see a dry-run summary ("212 notes, 37 tags, 4 attachments skipped"), then `[Import]`. `[[links]]` are kept as-is. **Export:** `[Download all as .zip]`: one `.md` per note in `notebook/` folders, with YAML front matter (`id`, `created`, `updated`, `tags`). |

---

## 10. Components shared across pages

- **Undo toast:** bottom-left, 8s, one at a time (a newer toast replaces the old one). `aria-live="polite"`.
- **Confirm modals:** used only for destructive or irreversible actions: `Delete forever`, `Revoke` share link, first-time `append_and_create` / `full_manage`. Bulk Dismiss confirms **in its bar**, not in a modal (§6.4).
- **Buttons:** at most one `btn-primary` per card, drawer pane or page header.

---

## 11. Public share page (`/share.php?token=…`, P4-2) (A5)

- **Neutral, never the admin skin.** The page MUST NOT emit `data-skin-comp`, MUST NOT load `assets/skins/*.css`, Google Fonts or display faces, and MUST NOT render the companion bubble, nav, rail or provenance. Its root is exactly:
  `<html lang="en" data-bs-theme="light" style="--share-accent:#0047ff">`
- **Stylesheet:** `assets/share.css` only (on top of Bootstrap), mirroring Calendar's `assets/book.css`. Tokens:
  `--share-accent` (`app_settings['share_accent']`, default `#0047ff`) · `--share-bg: #f6f7f9` · `--share-surface: #ffffff` · `--share-text: #111418` · `--share-muted: #5b6470` · `--share-border: #e3e6ea` · `--share-code-bg: #f3f4f6` · `--share-radius: 12px`.
- **Typography:** the system stack `system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif` for everything, and `ui-monospace, SFMono-Regular, Menlo, Consolas, monospace` for code. Body `1.0625rem / 1.7`; `h1` `clamp(1.75rem, 4vw, 2.25rem) / 1.15`, weight 700.
- **Layout:** a centered article card on `--share-bg`, `max-width: 68ch` (measure parity with the editor), padding `clamp(20px, 5vw, 56px)`. In order: the title (`h1`); a meta line in `--share-muted` ("Updated December 18, 2026"); the rendered Markdown; then a footer: `Download .md` (only when allowed) on the left, and "Shared with Sanctum Notes" (muted) on the right.
- **Content rules:** the same sanitized renderer as Preview. `[[wiki links]]` render as **plain text** (other notes are private). Links use `--share-accent` and are underlined. Tags render as plain text.
- **Raw download:** `share.php?token=…&format=md` → `200`, `Content-Type: text/markdown; charset=utf-8`, `Content-Disposition: attachment; filename="{slug}.md"`. It is `404` when the download is not allowed.
- **Clean 404:** an unknown, revoked or expired token returns HTTP **404** with an **identical** body in every case (no oracle). It is the same neutral shell with "This link isn't available. It may have expired or been turned off." and no other links.
- **Headers on all responses:** `X-Robots-Tag: noindex, nofollow`, `<meta name="robots" content="noindex">`, `Referrer-Policy: no-referrer`, `Cache-Control: private, no-store`.
- **Print CSS (`@media print`):** `@page { margin: 2cm }`; card chrome, background and footer hidden; text `#000` on `#fff` at `11pt / 1.5`; `--share-accent` forced to `#000`; external links append ` (URL)` via `a[href^="http"]::after`; `pre`, `blockquote` and `table` get `break-inside: avoid`; and `h1–h3` get `break-after: avoid`.
- **Responsive:** one column at every width. 0px horizontal overflow at 390×844 and 1280×800 (§3.1).

---

## 12. Ask Archivist companion bridge (P5-4) (A6)

- **Name:** `NOTES_COMPANION_NAME` (config/env, default `Archivist`). The visible label is `Ask {name}`. `aria-label="Ask {name}"` goes on the bubble, the drawer tab label is `{name}`, and the companion page `<title>` is `Ask {name} · Notes`. Nothing in markup or CSS hard-codes "Archivist" except the default value.
- **Bubble:** `button.note-companion-bubble`, 56px, fixed bottom-right on every `/admin/*` page **except** `/admin/companion.php`. Its position follows §3. It hides via `body[data-note-overlay="open"]` (§2.2). It is never present on `/share.php`.
- **Drawer tab:** the shared drawer on the companion tab. On send it reads `#note-main[data-companion-context]`. `⤢ Expand` opens `/admin/companion.php?ctx=` with the same context (URL-encoded JSON).
- **Companion page:** a fullscreen chat column (max-width 760px, centered) with the same skin and nav. It shows no bubble and no bottom bar.
- **Trust boundary:** the companion acts under its own agent account and **its own `agent_policy`** (default `inbox_capture`). When it proposes a change, the reply shows a compact card `± Patch sent to Inbox → Review`. It never edits the open note directly unless its policy allows it.
- **Attention:** a small `--note-danger` dot (`data-attention="1"`) appears when the companion has an unseen reply. There is no animation.

---

## 13. Four-skin token contract (`--note-*`)

Notes component CSS MAY reference only `--note-*` tokens (and `--share-*` on `/share.php`). A hard-coded color in component CSS fails review. Each skin file `public/assets/skins/<slug>.css` declares every token under `html[data-skin-comp="<slug>"]`.

### 13.1 Base tokens (1:1 port of the shipped `--cal-*` values)

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--note-bg-app` | `#e9edf3` | `#faf6ef` | `#d8d8d6` | `#0a0b0f` |
| `--note-bg-surface` | `#ffffff` | `#fffdf8` | `#ececea` | `#14161c` |
| `--note-bg-soft` | `#ffffff` | `#f5f0e6` | `#cfcfcf` | `#101218` |
| `--note-bg-elevated` | `#ffffff` | `#fffdf8` | `#f2f2f0` | `#1a1d24` |
| `--note-bg-input` | `#ffffff` | `#ffffff` | `#ffffff` | `#0d1117` |
| `--note-border-subtle` | `#000000` | `rgba(26,24,20,.14)` | `#000000` | `rgba(242,235,227,.10)` |
| `--note-border-strong` | `#000000` | `rgba(26,24,20,.28)` | `#000000` | `rgba(242,235,227,.20)` |
| `--note-text-primary` | `#000000` | `#1a1814` | `#000000` | `#f2ebe3` |
| `--note-text-secondary` | `#111111` | `#3d3830` | `#111111` | `#cfc5b8` |
| `--note-text-muted` | `#444444` | `#6b6458` | `#333333` | `#8f877c` |
| `--note-accent` | `#0047ff` | `#1a1814` | `#000000` | `#e8a838` |
| `--note-accent-soft` | `#e8f0ff` | `#efe9dc` | `#c8c8c6` | `rgba(232,168,56,.12)` |
| `--note-accent-hover` | `#0036cc` | `#000000` | `#000000` | `#f0b84a` |
| `--note-on-accent` | `#ffffff` | `#fffdf8` | `#ffffff` | `#0a0b0f` |
| `--note-shadow-sm` | `2px 2px 0 rgba(0,0,0,.12)` | `0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)` | `none` | `0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)` |
| `--note-shadow-md` | `3px 3px 0 rgba(0,0,0,.14)` | `0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)` | `none` | `0 12px 32px rgba(0,0,0,.55)` |
| `--note-radius` / `-sm` | `12px` / `8px` | `0` / `0` | `0` / `0` | `10px` / `8px` |

### 13.2 Notes-only tokens

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--note-control-border` **(Δ Calendar)** | `#000000` | `#8a8173` | `#000000` | `#7a7268` |
| `--note-focus-ring` **(Δ Calendar for obsidian)** | `0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff` | `0 0 0 2px #1a1814` | `outline: 3px solid #000000` (offset 2px) | `0 0 0 2px #e8a838` |
| `--note-link` | `#0047ff` | `#2b4c7e` | `#0033cc` | `#8fb3e8` |
| `--note-row-selected-bg` | `#e8f0ff` | `#efe9dc` | `#c8c8c6` | `rgba(232,168,56,.12)` → `#2d281f` |
| `--note-mark-bg` | `#fff1a8` | `#f1e2a6` | `#ffe500` | `rgba(232,168,56,.30)` → `#544224` |
| `--note-code-bg` | `#f3f5f8` | `#f5f0e6` | `#dcdcda` | `#0d1117` |
| `--note-ok` | `#0a7a3d` | `#2f5d3a` | `#006b2e` | `#6fcf8e` |
| `--note-warn` | `#8a5300` | `#7a5600` | `#8a3d00` | `#e0be7a` |
| `--note-danger` | `#c8102e` | `#9b1c1c` | `#b00000` | `#ff6b6b` |
| `--note-capture-rail` | `#444444` | `#6b6458` | `#333333` | `#8f877c` |
| `--note-proposal-rail` | `#0047ff` | `#2b4c7e` | `#000000` | `#e8a838` |
| `--note-diff-add-bg` | `#e6f4ea` | `#e9efe1` | `#c9e8d2` | `#16291e` |
| `--note-diff-add-fg` | `#0a5c2e` | `#2f5d3a` | `#004d21` | `#8fe0a8` |
| `--note-diff-del-bg` | `#fde8ea` | `#f5e4e1` | `#f2c9c9` | `#2e1719` |
| `--note-diff-del-fg` | `#a10e25` | `#8a1a1a` | `#8f0000` | `#ff9a9a` |
| `--note-diff-hunk-bg` / `-fg` | `var(--note-code-bg)` / `var(--note-text-muted)` | same | same | same |
| `--note-nb-fill-pct` | `14%` | `12%` | `18%` | `24%` |
| `--note-editor-font` | `"IBM Plex Sans", system-ui, sans-serif` | `"Crimson Pro", Georgia, serif` | `"IBM Plex Mono", ui-monospace, monospace` | `"Source Sans 3", system-ui, sans-serif` |
| `--note-editor-size` / `-leading` | `1.0625rem` / `1.65` | `1.1875rem` / `1.6` | `1rem` / `1.6` | `1.0625rem` / `1.65` |
| `--note-mono` | `"IBM Plex Mono", ui-monospace, monospace` (all skins) | | | |

**Geometry tokens (all skins):** `--note-rail-w: 220px` · `--note-strip-w: 44px` · `--note-list-w: 280px` (`260px` at 768–991) · `--note-editor-measure: 68ch` · `--note-drawer-w: 420px` · `--note-bottom-bar-h: 56px`.

### 13.3 Notebook palette `--note-nb-1 … --note-nb-6` (exact hex; Calendar `--cal-ev-*` siblings)

`notebooks.color` stores a **slot**, never a hex value: `nb-1 … nb-6` (default `nb-1`; any other stored value renders as `nb-1`). Notebook color appears only as **an 8px dot** (rail, list meta, editor notebook select) and as an **optional tint chip** (`color-mix(in srgb, var(--nb) var(--note-nb-fill-pct), var(--note-bg-surface))` with `--note-text-primary` text). Note text is never colored by notebook.

| Slot | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--note-nb-1` | `#0047ff` blue | `#2b4c7e` ink-blue | `#0033cc` blue | `#8fb3e8` blue |
| `--note-nb-2` | `#d1242f` red | `#7a2840` claret | `#d40000` red | `#e8949a` rose |
| `--note-nb-3` | `#16804f` green | `#4a6b3a` moss | `#007a33` green | `#8fcfa6` green |
| `--note-nb-4` | `#b35c00` amber | `#8a6200` ochre | `#b34700` orange | `#e0be7a` amber |
| `--note-nb-5` | `#6e3ad6` violet | `#6b3a5e` plum | `#7a00cc` violet | `#b9a2e3` lavender |
| `--note-nb-6` | `#00777a` teal | `#4a5866` slate | `#006b75` teal | `#86c9c4` teal |

### 13.4 Verified contrast (WCAG 2.x relative luminance)

Ratios are computed with the WCAG 2.x formula: sRGB linearization (`c/12.92` when `c ≤ 0.03928`, otherwise `((c+0.055)/1.055)^2.4`), `L = 0.2126R + 0.7152G + 0.0722B`, ratio `(L1+0.05)/(L2+0.05)`. Translucent tokens are alpha-composited over `--note-bg-surface` before measuring. Targets: **text ≥ 4.5:1**; **UI boundaries, controls, focus rings and the dots/rails that carry meaning ≥ 3:1**.

**Text (≥ 4.5:1)**

| Pair | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `text-primary` / `bg-surface` | 21.00 | 17.44 | 17.75 | 15.30 |
| `text-primary` / `bg-app` | 17.87 | 16.45 | 14.71 | 16.64 |
| `text-primary` / `bg-soft` | 21.00 | 15.61 | 13.48 | 15.84 |
| `text-primary` / `bg-elevated` | 21.00 | 17.44 | 18.73 | 14.27 |
| `text-secondary` / `bg-surface` | 18.88 | 11.43 | 15.96 | 10.62 |
| `text-secondary` / `bg-soft` | 18.88 | 10.23 | 12.12 | 10.99 |
| `text-muted` / `bg-surface` | 9.74 | 5.76 | 10.68 | 5.10 |
| `text-muted` / `bg-app` | 8.29 | 5.43 | 8.85 | 5.55 |
| `text-muted` / `bg-soft` | 9.74 | 5.15 | 8.11 | 5.28 |
| `diff-hunk-fg` / `diff-hunk-bg` (`text-muted` / `code-bg`) | 8.92 | 5.15 | 9.20 | 5.34 |
| `text-muted` / `bg-elevated` (drawer) | 9.74 | 5.76 | 11.27 | 4.76 |
| `link` / `bg-surface` | 6.28 | 8.47 | 7.57 | 8.42 |
| `on-accent` / `accent` (primary button, active toggle, nav badge) | 6.28 | 17.44 | 21.00 | 9.45 |
| `text-primary` / `row-selected-bg` | 18.34 | 14.65 | 12.53 | 12.38 |
| `text-primary` / `mark-bg` | 18.40 | 13.65 | 16.46 | 8.14 |
| `text-primary` / `code-bg` | 19.23 | 15.61 | 15.29 | 16.01 |
| `ok` / `bg-surface` | 5.43 | 7.52 | 5.65 | 9.47 |
| `warn` / `bg-surface` (stale line) | 6.33 | 6.54 | 6.46 | 10.17 |
| `danger` / `bg-surface` | 5.88 | 8.02 | 6.24 | 6.52 |
| `on-accent`-equivalent / `danger` (`Confirm dismiss`; fg = `#fff`, `#fffdf8`, `#fff`, `#0a0b0f`) | 5.88 | 8.02 | 7.38 | 7.09 |
| **`diff-add-fg` / `diff-add-bg`** | **7.16** | **6.51** | **7.66** | **9.78** |
| **`diff-del-fg` / `diff-del-bg`** | **6.87** | **7.61** | **6.45** | **8.25** |
| `text-primary` / `diff-add-bg` (selection, copy) | 18.49 | 15.11 | 15.96 | 12.97 |
| `text-primary` / `diff-del-bg` | 17.91 | 14.41 | 13.97 | 14.18 |

**UI components (≥ 3:1)**

| Pair | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `control-border` / `bg-surface` | 21.00 | 3.78 | 17.75 | 3.82 |
| `control-border` / `bg-input` | 21.00 | 3.84 | 21.00 | 4.00 |
| `control-border` / `bg-soft` · `bg-elevated` (worst) | 21.00 | 3.38 | 13.48 | 3.56 |
| Focus ring color / `bg-surface` | 6.28 | 17.44 | 17.75 | 8.69 |
| `accent` / `bg-surface` (selected-row rail, active nav underline) | 6.28 | 17.44 | 17.75 | 8.69 |
| `proposal-rail` / `bg-surface` | 6.28 | 8.47 | 17.75 | 8.69 |
| `capture-rail` / `bg-surface` | 9.74 | 5.76 | 10.68 | 5.10 |
| `diff-add-fg` rail / `bg-surface` | 8.13 | 7.52 | 8.52 | 11.54 |
| `diff-del-fg` rail / `bg-surface` | 8.06 | 9.21 | 8.19 | 8.90 |

**Notebook palette:** the dot against `bg-surface` (≥ 3:1), and `text-primary` on the tint chip (≥ 4.5:1)

| Skin | nb-1 | nb-2 | nb-3 | nb-4 | nb-5 | nb-6 |
|---|---|---|---|---|---|---|
| hey: dot | 6.28 | 5.24 | 4.96 | 4.72 | 6.48 | 5.36 |
| hey: tint (hex) / text | `#dbe5ff` 16.66 | `#f9e0e2` 16.79 | `#deede6` 17.36 | `#f4e8db` 17.41 | `#ebe3f9` 16.89 | `#dbecec` 17.22 |
| ledger: dot | 8.47 | 9.37 | 5.98 | 5.40 | 8.64 | 7.18 |
| ledger: tint / text | `#e6e8e9` 14.42 | `#efe3e2` 14.14 | `#e9ebe1` 14.72 | `#f1eada` 14.79 | `#ede6e6` 14.40 | `#e9e9e6` 14.57 |
| brutalist: dot | 7.57 | 4.67 | 4.63 | 4.65 | 6.58 | 5.28 |
| brutalist: tint / text | `#c2cbe5` 12.97 | `#e8c2c0` 12.91 | `#c2d7c9` 13.86 | `#e2cec0` 13.82 | `#d7c2e5` 12.74 | `#c2d5d5` 13.77 |
| obsidian: dot | 8.42 | 7.87 | 10.03 | 10.17 | 8.04 | 9.61 |
| obsidian: tint / text | `#323c4d` 9.41 | `#47343a` 9.76 | `#32423d` 8.96 | `#453e33` 8.93 | `#3c384c` 9.54 | `#2f4144` 9.06 |

**Minimums across all four skins:** body text 4.76:1 (`text-muted` on obsidian's elevated drawer), diff text 6.45:1, UI controls 3.38:1, notebook dots 4.63:1. **Every pair passes.**

**Decorative-only tokens.** `--note-border-subtle` and `--note-border-strong` in `ledger` (1.85:1 for strong) and `obsidian` (1.77:1 for strong) are hairline dividers. They are deliberately below 3:1 and therefore MUST NOT be the only visible boundary of a form control, checkbox, toggle or drawer tab. Those use `--note-control-border`. **Δ Calendar:** Calendar's obsidian focus ring `rgba(232,168,56,.35)` measures 2.12:1. Notes uses a solid `#e8a838` (8.69:1).

**`/share.php`** (`--share-*`)

| Pair | Ratio |
|---|---|
| `--share-text` / `--share-surface` | 18.47 |
| `--share-text` / `--share-bg` | 17.23 |
| `--share-text` / `--share-code-bg` | 16.78 |
| `--share-muted` / `--share-surface` | 6.00 |
| `--share-muted` / `--share-bg` | 5.59 |
| `--share-accent` (`#0047ff`) / `--share-surface` | 6.28 |
| `--share-accent` / `--share-bg` | 5.86 |

P5-1 MUST add a contrast check (PHP CLI, no Node) that parses the four skin files and `share.css`, recomputes every row above, and exits non-zero below 4.5:1 (text) or 3:1 (UI). The `share_accent` setting is validated with the same function at save time.

### 13.5 Skin guardrails

1. `ledger` and `brutalist` use a black accent. **Never** derive notebook colors, diff colors or status from `--note-accent`. Use `--note-nb-*`, `--note-diff-*`, `--note-ok`, `--note-warn` and `--note-danger`.
2. Brutalist display type (Impact / Teko stack) is scoped to `.page-header__title` only. The editor, preview, list rows, Inbox cards, diffs and the drawer use body size and are **never** `text-transform: uppercase`. Condensed caps are allowed only on rail section headings (`Notebooks`, `Tags`).
3. Brutalist prose uses `--note-editor-font` (IBM Plex Mono), not Barlow Condensed. Condensed faces are for chrome only.
4. HEY stamp frames (2px black border + offset shadow) go on cards, the drawer, modals, Inbox cards and buttons; **never on note list rows or diff lines**.
5. Brutalist has no shadows. Layer separation always includes a `2px solid var(--note-border-strong)` border (§7).
6. Obsidian: gold (`--note-accent`) is identity, never alarm. Stale and urgent states use `--note-warn` and `--note-danger`.
7. Fonts are loaded by the layout only for the active skin (as in Calendar). `/share.php` loads none.
8. `prefers-reduced-motion: reduce` disables drawer slide, bubble, toast and card-collapse transitions. There are no pulsing or bouncing animations in any skin.

---

## 14. Keyboard (desktop, ignored while typing unless noted)

`⌘/Ctrl+K` command palette (works in inputs) · `⌘/Ctrl+E` Write ↔ Preview (works in the editor) · `G` then `T` Today (a chord, so it never collides with Inbox `T`) · `N` new note · `[` toggle rail · `G` then `I` Inbox · `G` then `N` Notes · `/` Ask Archivist · `?` cheat-sheet modal · **on Inbox:** `J`/`K` focus · `A` / `T` / `E` / `D` act on the focused card only · `X` toggles selection on a focused **capture**.

---

## 15. Out of v1

Force-directed graph canvas · `Split` / side-by-side editor · a fourth drawer tab (Outline, Properties, Comments…) · WYSIWYG or block editor · unlinked mentions · word-level diff highlighting · bulk accept, append or merge (any form) · bulk dismiss of non-capture proposals · pinned or starred notes · per-note themes or custom hex colors · share-page theming beyond `--share-accent` · collaborative real-time editing · attachments beyond what import preserves as links.

---

## 16. Acceptance checklist (for P4-2 / P5-x PR review)

- [ ] The top nav renders exactly `Notes | Inbox (n) | Agents | Settings`. There is no `Today` top-nav item. `Today` is the first rail item and a bottom-bar button.
- [ ] Settings tabs are `Appearance · Share Links · Webhooks · Import / Export`. `/admin/import-export.php` renders in the Settings shell. `settings.php?tab=import-export` → 302. The routes listed as forbidden in §1 do not exist.
- [ ] `<html>` carries `data-skin-comp` and `data-bs-theme` (`dark` only for `obsidian`). `main#note-main` carries valid `data-companion-context` JSON with exactly the §2.3 keys.
- [ ] Opening the drawer, `#cmdk-modal`, the Menu sheet, the rail overlay or any modal hides `.note-companion-bubble`. Exactly one `#note-drawer` exists, with exactly 3 tabs.
- [ ] The editor offers only `Write | Preview`. The status line reads exactly `N backlinks · M words`.
- [ ] At `≥ 1200px` the panes measure 220 / 280 / editor, and the writing column is ≤ 68ch. Below 768px it is one pane plus the `< · Search · + · Today · Menu` bar.
- [ ] 0px horizontal overflow at 390×844 and 1280×800 on every route, in every skin, with the drawer open and closed (§3.1).
- [ ] Only `capture` cards have checkboxes. Bulk Dismiss is `select → confirm`. `POST /api/bulk-dismiss-captures.php` returns 422 for any non-capture id. No bulk accept, append or merge UI or endpoint exists.
- [ ] Capture and edit cards differ by rail style (dotted vs solid), checkbox, type label and actions, not by color alone. Diff lines carry `+`/`−` glyphs and rails.
- [ ] Provenance chips use the §6.6 mapping and appear on Inbox cards and History entries only.
- [ ] Agents writes exactly `search_snippets_only | read_full | inbox_capture | append_and_create | full_manage`, with the §8 labels and sentences verbatim. New agents default to `inbox_capture`.
- [ ] `/share.php` has no `data-skin-comp`, no skin CSS, no fonts and no bubble. `--share-accent` defaults to `#0047ff`, and saves below 4.5:1 are rejected. `&format=md` serves `text/markdown`. Unknown, revoked and expired tokens give identical 404s. Print CSS hides the chrome.
- [ ] The companion label comes from `NOTES_COMPANION_NAME` (default `Archivist` → `Ask Archivist`).
- [ ] The contrast script passes every §13.4 row for all 4 skins and `/share.php`.
