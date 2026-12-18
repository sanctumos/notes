# Sanctum Notes — Athena UX Critique & Locked Calls (P0)

**Date:** 2026-12-18
**Tasks References:** [Doc #2054 — Architecture](https://tasks.decisionsciencecorp.com/admin/doc.php?id=2054), [Doc #2055 — Visionboard](https://tasks.decisionsciencecorp.com/admin/doc.php?id=2055), [#7324 (P0-3)](https://tasks.decisionsciencecorp.com/admin/task.php?id=7324)

## Locked Decisions (Input for Opus `docs/VISUAL-SPEC.md`)

1. **Top Nav (Option B):** `Notes | Inbox (n) | Agents | Settings` — `Today` lives at the top of the left rail and on the mobile bottom bar (one-tap daily ritual without paying top-nav rent on a sibling tab). Import/Export, Share Links, and Webhooks live under Settings tabs.
2. **Inbox Triage Trust Boundary:** Bulk Dismiss allowed on `capture` clippings **only** via a two-step flow (`select -> confirm`, never a single nuke button). All accepts, appends, and edit/diff proposals (`patch` / `append` / `summarize`) remain strictly one-by-one.
3. **Default `agent_policy`:** `inbox_capture` for every new agent (can search/read and submit captures/diff proposals into Inbox; structurally unable to silently overwrite human prose).
4. **Workspace & Shared Drawer Trims:**
   - **Editor:** `Write | Preview` toggle only in v1 (no `Split` view; Bear-calm ~68ch writing measure; quiet bottom status bar `N backlinks · M words`).
   - **Shared 420px right drawer (`#note-drawer`):** Hard-capped at **3 explicit tabs** (`Backlinks`, `History`, `Archivist`) — never a fourth tab. Floating Companion bubble hides automatically via `body[data-note-overlay="open"]` whenever any drawer or modal is open.
   - **Desktop/Mobile geometry:** Desktop `>= 1200px` calm 3-pane (`Notebooks/Tags rail 220px | Scannable note list 280px | ~68ch editor`); Mobile `< 768px` single-pane + thumb bottom bar (`< · Search · + · Today · Menu`). Skip force-directed graph canvas in v1.
5. **Public Share Page (`public/share.php?token=...`):** Exact neutral sibling of Calendar's `/book.php` — publication-grade system typography, never inherits admin skins, configurable `--share-accent`, optional raw `.md` download, clean 404 on revoked/expired token.
6. **Companion Bridge Default Label:** `Ask Archivist` (`NOTES_COMPANION_NAME`, configurable so Mark can rename or wire a named persona later).
