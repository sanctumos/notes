#!/usr/bin/env python3
"""
Sanctum Notes — full-app 4-skin Python Playwright E2E & visual smoke.
Run: /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify.py
"""
from __future__ import annotations

import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "public"
OUT_DIR = ROOT / "build" / "design-smoke"
SKINS = ["hey", "ledger", "brutalist", "obsidian"]
VIEWPORTS = {
    "desktop": {"width": 1280, "height": 800},
    "mobile": {"width": 390, "height": 844},
}


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


def seed_db(db_path: Path) -> dict:
    php = f"""<?php
putenv('NOTES_DB_PATH=' . {json.dumps(str(db_path))});
require_once {json.dumps(str(PUBLIC / 'includes/database.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/auth.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/notebooks.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/notes.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/links_tags.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/daily.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/sharing.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/proposals.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/skin.php'))};

$db = notesGetDb();
notesEnsureShareColumns($db);
$admin = notesCreateUser([
    'username' => 'mark',
    'display_name' => 'Mark',
    'email' => 'mark@example.com',
    'password' => 'CorrectHorseBatteryStaple1!',
    'role' => 'admin',
], $db);
$db->prepare('UPDATE users SET must_change_password = 0 WHERE id = :id')->execute([':id' => $admin['id']]);
$admin = notesGetUserById((int)$admin['id'], $db);

$agent = notesCreateUser([
    'username' => 'archivist',
    'display_name' => 'The Archivist',
    'email' => 'archivist@example.local',
    'account_type' => 'agent',
    'role' => 'member',
], $db);
$agent = notesGetUserById((int)$agent['id'], $db);

$nbWork = notesCreateNotebook(['name' => 'Work'], (int)$admin['id'], $db);
$nbPersonal = notesCreateNotebook(['name' => 'Personal'], (int)$admin['id'], $db);

$n1 = notesCreateNote([
    'title' => 'Project Roadmap',
    'body_md' => "# Project Roadmap\\n\\nQuiet workspace for personal notes and **agent collaboration**.\\n\\n- Ship v1 notes core #launch\\n- Review [[Field Notes]] before Friday\\n- Keep an unresolved link like [[Next Quarter]]\\n",
    'notebook_id' => $nbWork['id'],
    'is_pinned' => 1,
], (int)$admin['id'], $db);
notesUpdateNote((int)$n1['id'], [
    'body_md' => "# Project Roadmap\\n\\nQuiet workspace for personal notes and **agent collaboration**.\\n\\n- Ship v1 notes core #launch\\n- Review [[Field Notes]] before Friday\\n- Keep an unresolved link like [[Next Quarter]]\\n- Verify all 4 Sanctum skins on desktop and mobile #qa\\n",
], (int)$admin['id'], (int)$n1['version'], $db);

$n2 = notesCreateNote([
    'title' => 'Field Notes',
    'body_md' => "Linked back to [[Project Roadmap]].\\n\\n> Keep the editor calm. No split-pane clutter in v1.\\n",
    'notebook_id' => $nbPersonal['id'],
], (int)$admin['id'], $db);

notesSyncNoteIndexes($db, (int)$n1['id']);
notesSyncNoteIndexes($db, (int)$n2['id']);
$share = notesEnableNoteShare($db, $admin, (int)$n1['id'], ['allow_md' => true]);
$daily = notesDailyQuickAppend($db, $admin, 'Started final release verification pass.', date('Y-m-d'), true);

notesSubmitProposal($db, $agent, [
    'kind' => 'capture',
    'proposed_title' => 'Ferry schedule reminder',
    'proposed_body_md' => 'Last boat leaves at 19:45 on Sundays. Book tickets 20 minutes early.',
    'target_notebook_id' => $nbPersonal['id'],
    'rationale' => 'Captured from morning voice memo',
    'source_label' => 'telegram',
]);
notesSubmitProposal($db, $agent, [
    'kind' => 'capture',
    'proposed_title' => 'Book recommendation: A Pattern Language',
    'proposed_body_md' => 'Christopher Alexander — timeless notes on calm physical and digital spaces.',
    'target_notebook_id' => $nbPersonal['id'],
    'source_label' => 'omi',
]);
notesSubmitProposal($db, $agent, [
    'kind' => 'patch',
    'target_note_id' => $n1['id'],
    'base_version' => 2,
    'proposed_body_md' => "# Project Roadmap\\n\\nQuiet workspace for personal notes and **agent collaboration**.\\n\\n- Ship v1 notes core #launch\\n- Review [[Field Notes]] before Thursday\\n- Keep an unresolved link like [[Next Quarter]]\\n- Verify all 4 Sanctum skins on desktop and mobile #qa\\n",
    'rationale' => 'Moved review from Friday to Thursday per standup',
    'source_label' => 'standup',
]);

echo json_encode([
    'note1' => $n1['id'],
    'note2' => $n2['id'],
    'share_url' => $share['share_url'],
    'daily_date' => $daily['date'] ?? date('Y-m-d'),
]);
"""
    res = subprocess.run(["php"], input=php, text=True, capture_output=True, check=False)
    if res.returncode != 0:
        raise RuntimeError(f"Seed failed: {res.stderr}\n{res.stdout}")
    return json.loads(res.stdout.strip())


def set_skin(db_path: Path, slug: str) -> None:
    php = f"""<?php
putenv('NOTES_DB_PATH=' . {json.dumps(str(db_path))});
require_once {json.dumps(str(PUBLIC / 'includes/database.php'))};
require_once {json.dumps(str(PUBLIC / 'includes/skin.php'))};
notesSetDefaultSkin({json.dumps(slug)}, notesGetDb());
"""
    subprocess.run(["php"], input=php, text=True, check=True)


def wait_server(base: str, timeout: float = 10.0) -> None:
    deadline = time.time() + timeout
    while time.time() < deadline:
        try:
            with urllib.request.urlopen(f"{base}/api/health.php", timeout=1.0) as r:
                if r.status == 200:
                    return
        except Exception:
            time.sleep(0.15)
    raise RuntimeError("php -S failed to become healthy")


def check_no_overflow(page, label: str) -> None:
    metrics = page.evaluate(
        "() => ({sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth})"
    )
    if metrics["sw"] > metrics["cw"] + 1:
        raise AssertionError(f"Horizontal overflow on {label}: scrollWidth={metrics['sw']} > clientWidth={metrics['cw']}")


def main() -> int:
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    for old in OUT_DIR.glob("*.png"):
        old.unlink()

    tmpdir = Path(tempfile.mkdtemp(prefix="sanctum-notes-smoke-"))
    db_path = tmpdir / "smoke.db"
    port = free_port()
    base = f"http://127.0.0.1:{port}"
    proc = None
    try:
        meta = seed_db(db_path)
        env = os.environ.copy()
        env["NOTES_DB_PATH"] = str(db_path)
        env["NOTES_SITE_NAME"] = "Sanctum Notes"
        proc = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)],
            env=env,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        wait_server(base)

        chrome = "/usr/bin/google-chrome"
        launch_kwargs = {"headless": True, "args": ["--no-sandbox", "--disable-gpu"]}
        if os.path.exists(chrome):
            launch_kwargs["executable_path"] = chrome

        errors: list[str] = []
        screenshots: list[str] = []

        with sync_playwright() as p:
            browser = p.chromium.launch(**launch_kwargs)
            ctx = browser.new_context(viewport=VIEWPORTS["desktop"])
            page = ctx.new_page()
            page.on("pageerror", lambda e: errors.append(f"pageerror: {e}"))
            page.on(
                "console",
                lambda m: errors.append(f"console.error: {m.text}")
                if m.type == "error" and "fonts.gstatic" not in m.text and "fonts.googleapis" not in m.text
                else None,
            )

            # 1. Login
            page.goto(f"{base}/admin/login.php", wait_until="networkidle")
            page.fill('input[name="username"]', "mark")
            page.fill('input[name="password"]', "CorrectHorseBatteryStaple1!")
            page.click('button[type="submit"]')
            page.wait_for_url("**/admin/index.php**")
            assert page.locator("#note-workspace").count() == 1, "Workspace missing after login"

            # 2. All 4 skins on Workspace (desktop + mobile)
            for skin in SKINS:
                set_skin(db_path, skin)
                for vp_name, vp in VIEWPORTS.items():
                    page.set_viewport_size(vp)
                    url = f"{base}/admin/index.php?note={meta['note1']}&pane=editor"
                    resp = page.goto(url, wait_until="networkidle")
                    assert resp and resp.status == 200, f"{skin}/{vp_name} HTTP {resp and resp.status}"
                    got_skin = page.get_attribute("html", "data-skin-comp")
                    assert got_skin == skin, f"Expected skin {skin}, got {got_skin}"
                    assert page.locator("#btn-mode-split").count() == 0, "Split button must not exist"
                    check_no_overflow(page, f"workspace-{skin}-{vp_name}")
                    shot = OUT_DIR / f"workspace-{skin}-{vp_name}.png"
                    page.screenshot(path=str(shot), full_page=False)
                    screenshots.append(str(shot))

            # 3. Interactive checks on 'hey' desktop
            set_skin(db_path, "hey")
            page.set_viewport_size(VIEWPORTS["desktop"])
            page.goto(f"{base}/admin/index.php?note={meta['note1']}&pane=editor", wait_until="networkidle")

            # Write | Preview toggle
            page.click("#btn-mode-preview")
            page.wait_for_selector("#note-preview h1", timeout=5000)
            assert page.locator("#note-preview strong").count() >= 1
            shot = OUT_DIR / "workspace-hey-preview.png"
            page.screenshot(path=str(shot), full_page=False)
            screenshots.append(str(shot))
            page.click("#btn-mode-write")

            # Drawer overlay flag + Backlinks tab
            page.click('[data-open-drawer="backlinks"]')
            page.wait_for_function("() => document.body.getAttribute('data-note-overlay') === 'open'")
            page.wait_for_selector("#note-drawer-panel-backlinks .note-drawer-item", timeout=5000)
            page.wait_for_timeout(450)
            shot = OUT_DIR / "workspace-hey-drawer.png"
            page.screenshot(path=str(shot), full_page=False)
            screenshots.append(str(shot))
            page.click("#note-drawer .btn-close")
            page.wait_for_function("() => document.body.getAttribute('data-note-overlay') === 'closed'", timeout=5000)

            # Daily note (desktop + mobile)
            for vp_name, vp in VIEWPORTS.items():
                page.set_viewport_size(vp)
                page.goto(f"{base}/admin/daily.php", wait_until="networkidle")
                check_no_overflow(page, f"daily-hey-{vp_name}")
                if vp_name == "desktop":
                    shot = OUT_DIR / "daily-hey-desktop.png"
                    page.screenshot(path=str(shot), full_page=False)
                    screenshots.append(str(shot))

            # Inbox Captures + two-step bulk dismiss
            page.set_viewport_size(VIEWPORTS["desktop"])
            page.goto(f"{base}/admin/inbox.php?tab=captures", wait_until="networkidle")
            assert page.get_attribute("#inbox-bulk-bar", "data-step") == "idle"
            assert page.locator("#btn-bulk-accept").count() == 0
            page.click("#btn-bulk-start")
            assert page.get_attribute("#inbox-bulk-bar", "data-step") == "select"
            page.locator(".note-bulk-check").first.check()
            page.click("#btn-bulk-review")
            assert page.get_attribute("#inbox-bulk-bar", "data-step") == "confirm"
            shot = OUT_DIR / "inbox-captures-hey-desktop.png"
            page.screenshot(path=str(shot), full_page=False)
            screenshots.append(str(shot))
            page.click("#btn-bulk-cancel")
            assert page.get_attribute("#inbox-bulk-bar", "data-step") == "idle"
            check_no_overflow(page, "inbox-captures-desktop")

            # Inbox Proposed Edits (NO bulk bar, NO checkboxes, diff visible)
            page.goto(f"{base}/admin/inbox.php?tab=edits", wait_until="networkidle")
            assert page.locator("#inbox-bulk-bar").count() == 0
            assert page.locator(".note-bulk-check").count() == 0
            assert page.locator(".note-diff").count() >= 1
            check_no_overflow(page, "inbox-edits-desktop")
            shot = OUT_DIR / "inbox-edits-hey-desktop.png"
            page.screenshot(path=str(shot), full_page=False)
            screenshots.append(str(shot))

            # Agents (5 policies) & Import/Export (desktop + mobile overflow)
            for path, name in [("/admin/agents.php", "agents"), ("/admin/import-export.php", "import-export")]:
                for vp_name, vp in VIEWPORTS.items():
                    page.set_viewport_size(vp)
                    resp = page.goto(f"{base}{path}", wait_until="networkidle")
                    assert resp and resp.status == 200
                    check_no_overflow(page, f"{name}-{vp_name}")
                    if vp_name == "desktop":
                        shot = OUT_DIR / f"{name}-hey-desktop.png"
                        page.screenshot(path=str(shot), full_page=False)
                        screenshots.append(str(shot))
            assert page.goto(f"{base}/admin/agents.php", wait_until="networkidle")
            assert page.locator(".note-policy-option").count() == 5

            # Public neutral share page (fresh incognito context)
            pub_ctx = browser.new_context(viewport=VIEWPORTS["desktop"])
            pub = pub_ctx.new_page()
            resp = pub.goto(f"{base}{meta['share_url']}", wait_until="networkidle")
            assert resp and resp.status == 200
            assert pub.get_attribute("html", "data-skin-comp") is None, "Public share must be neutral (no skin)"
            check_no_overflow(pub, "share-public-desktop")
            shot = OUT_DIR / "share-public-desktop.png"
            pub.screenshot(path=str(shot), full_page=False)
            screenshots.append(str(shot))
            pub_ctx.close()

            # Mobile inbox overflow check
            page.set_viewport_size(VIEWPORTS["mobile"])
            page.goto(f"{base}/admin/inbox.php?tab=captures", wait_until="networkidle")
            check_no_overflow(page, "inbox-captures-mobile")
            page.goto(f"{base}/admin/inbox.php?tab=edits", wait_until="networkidle")
            check_no_overflow(page, "inbox-edits-mobile")

            browser.close()

        if errors:
            raise AssertionError("Browser console/page errors:\n" + "\n".join(errors))

        print(json.dumps({"ok": True, "screenshots": screenshots, "count": len(screenshots)}, indent=2))
        return 0
    finally:
        if proc is not None:
            proc.terminate()
            try:
                proc.wait(timeout=3)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait(timeout=2)
        shutil.rmtree(tmpdir, ignore_errors=True)


if __name__ == "__main__":
    sys.exit(main())
