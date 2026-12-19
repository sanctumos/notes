# Sanctum Notes — KISS Interface Candidates (P0-2, #7323)

> **Status:** Distilled and resolved. Every fork below is closed by one of Athena's locked calls
> (`docs/ATHENA-UX-DECISIONS.md`, cited as **A1…A6**) or by a P0-3 call made in `docs/VISUAL-SPEC.md` (cited as **§n**).
> `VISUAL-SPEC.md` is the normative contract. Where the two disagree, `VISUAL-SPEC.md` wins.
> **Inputs:** Visionboard (Doc #2055: Bear, Obsidian, Reflect, Craft), Architecture (Doc #2054), and the shipped Sanctum Calendar
> contract (`sanctum-calendar/docs/VISUAL-SPEC.md` and `public/assets/skins/*.css`).
> **Stack constraint:** PHP 8.3 + SQLite (FTS5) + Bootstrap 5 + vanilla ES modules + CSS custom properties. No Node, no SPA, no build step.

**Guiding rule:** each screen has one main job and one primary button. If a feature needs a tutorial, it is not in v1.

---

## 1. What we borrow and what we leave

| Source | Borrow | Leave out of v1 |
|---|---|---|
| **Bear** | Calm 3-pane layout (rail, list, editor). A narrow writing measure (~68ch). Inline `#tags`. Quiet chrome that fades into the page. | Bespoke WYSIWYG Markdown. Themes per note. |
| **Obsidian** | Plain Markdown is the source of truth. `[[wiki links]]` plus a Backlinks panel. A Cmd+K command palette. Import from a vault folder. | Force-directed graph canvas (**A4**). Plugins. Split panes. Canvas boards. |
| **Reflect** | `Today` is always one tap away. Daily notes are the default capture target. An assistant lives in a side panel, not in the editor. | Always-on AI rewrite inside the editor. Calendar-attached meeting notes (Calendar owns time). |
| **Craft** | Share pages that look publication-grade. A clean print layout. | Block or card editor. Rich page styling. Public page themes beyond one accent. |

---

## 2. Decision matrix (fork → candidates → pick → lock)

| # | Fork | Candidates | Visionboard precedent | **Pick** | Locked by |
|---|---|---|---|---|---|
| 1 | **Top nav** | A) `Notes · Today · Inbox · Agents · Settings` · B) `Notes · Inbox (n) · Agents · Settings`, with Today in the rail and the bottom bar · C) A sidebar-only nav (Obsidian) | Bear has no top nav. Reflect pins Today. | **B.** `Notes \| Inbox (n) \| Agents \| Settings`. `Today` sits at the top of the left rail and on the mobile bottom bar. | **A1** · §1, §2.4 |
| 2 | **Where Import/Export, Share Links and Webhooks live** | A) Their own top-nav items · B) Settings tabs | Calendar moved Feeds under Settings. | **B.** `/admin/settings.php` tabs (`Appearance`, `Share Links`, `Webhooks`) plus `/admin/import-export.php` rendered as a Settings tab. | **A1** · §1 |
| 3 | **Inbox bulk actions** | A) None (strict one-by-one, like Calendar Proposals) · B) Bulk accept and dismiss for everything · C) Bulk **dismiss** on `capture` only, in two steps | Reflect and Readwise use bulk archive for clippings. No tool bulk-merges edits. | **C.** `select → confirm` Bulk Dismiss on `capture` cards only. Accepts, appends and every `patch` / `append` / `summarize` proposal stay one-by-one. | **A2** · §6 |
| 4 | **Default agent policy** | A) `read_only` · B) `inbox_capture` · C) `append_direct` | Calendar uses `propose_hold`, the same trust shape. | **B.** `inbox_capture`. An agent can read and propose, but cannot silently overwrite human prose. | **A3** · §8 |
| 5 | **Editor mode** | A) Live WYSIWYG · B) `Write \| Preview \| Split` · C) `Write \| Preview` toggle | Bear is calm and single-pane. Obsidian offers a split view. | **C.** A `Write \| Preview` segmented toggle. No Split view in v1. | **A4** · §5.3 |
| 6 | **Desktop geometry** | A) 2-pane (list and editor) · B) 3-pane `220 \| 280 \| ~68ch` · C) Editor only, with a hidden list | Bear 3-pane. | **B.** `220px rail \| 280px list \| ~68ch editor` at `≥ 1200px`. | **A4** · §3 |
| 7 | **Mobile geometry** | A) Hamburger and top bar only · B) Single pane plus a thumb bottom bar | Bear iOS. Reflect mobile. | **B.** One pane, plus a bottom bar `< · Search · + · Today · Menu`. | **A4** · §3, §4.3 |
| 8 | **Status chrome** | A) A word-count toolbar · B) A quiet bottom status line | Bear's info panel. iA Writer. | **B.** `N backlinks · M words`. Clicking `N backlinks` opens the drawer on Backlinks. | **A4** · §5.4 |
| 9 | **Graph view** | A) A force-directed canvas · B) Backlinks list only | Obsidian graph. | **B.** No graph canvas in v1. | **A4** · §15 |
| 10 | **Side panels** | A) Separate panels per feature · B) One shared drawer with open-ended tabs · C) One shared 420px drawer hard-capped at 3 tabs | Reflect has one side panel. Calendar has one shared drawer. | **C.** `#note-drawer` with exactly `Backlinks · History · Archivist`. Never a fourth tab. | **A4** · §7 |
| 11 | **Companion bubble collisions** | A) Always visible · B) Hidden whenever any drawer or modal is open | Calendar's Ask Amy rule. | **B.** `body[data-note-overlay="open"]` hides `button.note-companion-bubble` with CSS alone. | **A4** · §2.2 |
| 12 | **Public share page** | A) Inherit the admin skin · B) A neutral page with one accent | Craft share pages. Calendar `/book.php`. | **B.** `/share.php?token=…`, a neutral sibling of `/book.php`. It has `--share-accent` (default `#0047ff`), print CSS, an optional raw `.md` download, and a clean 404 when the link is revoked or expired. | **A5** · §11 |
| 13 | **Companion label** | A) `Ask AI` · B) A named persona · C) `Ask Archivist`, configurable | Calendar `Ask Amy`. | **C.** `Ask Archivist` (`NOTES_COMPANION_NAME`). | **A6** · §12 |
| 14 | **Search** | A) A search box in the list pane plus Cmd+K · B) Cmd+K only | Obsidian and Reflect palettes. | **B.** One search surface: `#cmdk-modal` (FTS5). The list header has a `Search ⌘K` button, and the mobile `Search` button opens the same modal. | §5.5 |
| 15 | **Daily notes** | A) Auto-create a note every day · B) Create on first write | Reflect auto-creates. | **B.** `/admin/daily.php?date=` renders an empty Today. The note row is created on the first keystroke or the first `Append to Today`. | §5.2 |
| 16 | **Notebook color** | A) Any hex value · B) 6 palette slots per skin | Calendar `ev-1…6`. | **B.** `notebooks.color` ∈ `nb-1 … nb-6`. The values mirror Calendar's `--cal-ev-*` slot for slot. | §13.3 |
| 17 | **Skins** | A) A Notes-only theme · B) The 4 Sanctum skins | Calendar, Tasks and Invoicing. | **B.** `hey`, `ledger`, `brutalist`, `obsidian`, with `--note-*` tokens ported 1:1 from `--cal-*`. | §13 |

---

## 3. Notes-specific deltas from Calendar (summary)

- **Bulk:** Calendar allows **no** bulk at all. Notes allows exactly one bulk verb (Dismiss), on exactly one card type (`capture`), in two steps (**A2**).
- **Drawer:** Calendar switches drawer *modes*. Notes shows 3 visible *tabs* (**A4**), because Backlinks and History belong to the same open note.
- **Contrast:** Calendar's Obsidian focus ring (`rgba(232,168,56,.35)`) measures 2.12:1 on `--cal-bg-surface`, below the 3:1 floor. Notes uses a solid `#e8a838` ring (8.69:1). Notes also adds `--note-control-border`, because Ledger and Obsidian hairlines (1.85:1 and 1.77:1) cannot be the only boundary of a form control. See VISUAL-SPEC §13.4.
- **Editor typography:** Brutalist's condensed body face is not used for prose. The Brutalist editor uses IBM Plex Mono, which also keeps diffs column-true.
