"""End-to-end: the Python SDK against a real ephemeral ``php -S`` Sanctum Notes server (temp SQLite DB)."""

from __future__ import annotations

import contextlib
import json
import os
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.request
from pathlib import Path
from typing import Dict, Iterator

import pytest

from notes_sdk import (
    NotesApiError,
    NotesBulkCaptureOnlyError,
    NotesClient,
    NotesNotFoundError,
    NotesPolicyDeniedError,
    NotesAuthError,
    NotesVersionConflictError,
)
from smcp_plugin.notes import plugin

REPO_ROOT = Path(__file__).resolve().parents[2]
PUBLIC = REPO_ROOT / "public"
POLL_KEY = "pytest-poll-key"

pytestmark = pytest.mark.skipif(
    shutil.which("php") is None or not (PUBLIC / "index.php").exists() or not (REPO_ROOT / "vendor").exists(),
    reason="php or the repository checkout is not available",
)

_MINT = r"""
require_once %(root)r . '/public/includes/database.php';
require_once %(root)r . '/public/includes/auth.php';
$u = notesGetDb()->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
$k = notesCreateApiKey((int)$u, 'pytest', []);
echo json_encode(['id' => (int)$u, 'key' => $k['api_key']]);
"""


def _free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


@contextlib.contextmanager
def php_server() -> Iterator[Dict[str, str]]:
    """Start ``php -S 127.0.0.1:<port> -t public``; ALWAYS terminate/kill it and remove the temp dir."""
    workdir = Path(tempfile.mkdtemp(prefix="sanctum-notes-pytest-"))
    env = dict(os.environ)
    env.update({
        "NOTES_DB_PATH": str(workdir / "db" / "notes.db"),
        "NOTES_COMPANION_DB_PATH": str(workdir / "db" / "companion.db"),
        "NOTES_ASSET_STORAGE_DIR": str(workdir / "assets"),
        "NOTES_COMPANION_ENABLED": "1",
        "NOTES_COMPANION_POLL_KEY": POLL_KEY,
    })
    proc = None
    log = None
    try:
        subprocess.run(
            ["php", str(REPO_ROOT / "tools" / "bootstrap-admin.php"), "--username=admin",
             "--email=admin@example.test", "--password=correct-horse-battery"],
            env=env, check=True, capture_output=True, timeout=60,
        )
        minted = subprocess.run(["php", "-r", _MINT % {"root": str(REPO_ROOT)}], env=env, check=True,
                                capture_output=True, timeout=60, text=True)
        info = json.loads(minted.stdout.strip().splitlines()[-1])
        port = _free_port()
        log = open(workdir / "php-server.log", "wb")
        proc = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                stdout=log, stderr=subprocess.STDOUT)
        base = f"http://127.0.0.1:{port}"
        deadline = time.time() + 20
        while time.time() < deadline:
            if proc.poll() is not None:
                raise RuntimeError("php -S exited early: " + (workdir / "php-server.log").read_text())
            try:
                with urllib.request.urlopen(base + "/api/health.php", timeout=1):
                    break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError("php -S did not become ready")
        yield {"base_url": base, "admin_key": info["key"], "admin_id": str(info["id"])}
    finally:
        if proc is not None:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait(timeout=5)
        if log is not None:
            log.close()
        shutil.rmtree(workdir, ignore_errors=True)


@pytest.fixture(scope="module")
def server() -> Iterator[Dict[str, str]]:
    with php_server() as s:
        yield s


@pytest.fixture(scope="module")
def admin(server) -> NotesClient:
    return NotesClient(server["base_url"], server["admin_key"])


@pytest.fixture(scope="module")
def agent(server, admin) -> Dict[str, object]:
    u = admin.create_user("archivist-bot", "bot@example.test", account_type="agent")["user"]
    key = admin.create_api_key("bot", user_id=u["id"])["api_key"]["api_key"]
    return {"id": u["id"], "client": NotesClient(server["base_url"], key)}


def test_full_roundtrip(server, admin, tmp_path):
    # health -> me
    health = admin.health()
    assert health["status"] == "ok" and health["fts5_ok"] is True
    assert admin.me()["agent_user_id"] == int(server["admin_id"])

    # notebook -> note -> search
    nb = admin.create_notebook("Journal")["notebook"]
    note = admin.create_note("Ledger thoughts", "A quiet zebra crossing.\n", notebook_id=nb["id"], tags=["ideas"])["note"]
    assert note["version"] == 1
    hits = admin.search("zebra")
    assert any(h["id"] == note["id"] for h in hits["items"])
    assert admin.get_note(note["id"])["note"]["title"] == "Ledger thoughts"
    assert any(n["id"] == note["id"] for n in admin.list_notes(notebook_id=nb["id"])["notes"])

    # optimistic lock + append + revisions + diff
    appended = admin.append_note(note["id"], "Second paragraph.")["note"]
    assert appended["version"] == 2 and appended["body_md"].endswith("Second paragraph.")
    with pytest.raises(NotesVersionConflictError) as ei:
        admin.update_note(note["id"], expected_version=1, body_md="stale")
    assert ei.value.live_note["version"] == 2
    assert admin.get_revision(note["id"], 1)["revision"]["version"] == 1
    assert admin.diff_revisions(note["id"], 1, 2)["diff"]
    assert admin.restore_revision(note["id"], 1)["note"]["version"] == 3

    # daily + templates
    assert admin.append_daily_note("standup done")["note"]["note_type"] == "daily"
    tpl = admin.create_template("Meeting", "# {{title}}\n")["template"]
    assert admin.apply_template(tpl["id"], title="Sync")["note"]["title"] == "Sync"
    assert admin.list_templates()["templates"]

    # attachment multipart roundtrip
    att = admin.upload_attachment(note["id"], b"hello attachment", filename="hello.txt", content_type="text/plain")["attachment"]
    assert admin.list_attachments(note["id"])["attachments"][0]["id"] == att["id"]
    assert admin.download_asset(att["id"]).content == b"hello attachment"

    # import / export
    imported = admin.import_markdown("# Imported\n\nbody", title="Imported", notebook_id=nb["id"])
    assert imported["result"]
    exported = admin.export_markdown(note_id=note["id"])
    assert b"Ledger thoughts" in exported.content or exported.content.startswith(b"PK")

    # share token (+ revoke)
    share = admin.share_note(note["id"], expires_in_hours=1)["share"]
    assert share["share_token"]
    assert any(s["note_id"] == note["id"] for s in admin.list_shares()["shares"])
    assert admin.revoke_share(note["id"])["share"]["revoked"] is True

    # trash / restore
    admin.delete_note(note["id"])
    admin.restore_note(note["id"])
    with pytest.raises(NotesNotFoundError):
        admin.get_note(99999)
    with pytest.raises(NotesAuthError):
        NotesClient(server["base_url"], "nts_bogus").list_tags()


def test_inbox_policy_and_bulk_capture_only(server, admin, agent):
    bot: NotesClient = agent["client"]  # type: ignore[assignment]
    target = admin.create_note("Target", "body")["note"]

    # default policy is inbox_capture: may capture/propose, may not write directly
    check = admin.check_agent_policy("create_note", agent_user_id=agent["id"])
    assert check["policy"]["level"] == "inbox_capture" and check["decision"]["allowed"] is False
    cap1 = bot.inbox_capture("clip one", title="One", source_url="https://example.test/1")["proposal"]
    cap2 = bot.inbox_capture("clip two", title="Two")["proposal"]
    patch = bot.create_proposal("append", target_note_id=target["id"], body_md="more")["proposal"]
    assert admin.inbox_count()["pending_count"] >= 3
    assert {p["id"] for p in admin.list_proposals(status="pending")["proposals"]} >= {cap1["id"], cap2["id"], patch["id"]}
    assert admin.get_proposal(cap1["id"])["proposal"]["id"] == cap1["id"]

    # bulk dismiss must reject anything that is not a pending capture and dismiss nothing
    with pytest.raises(NotesBulkCaptureOnlyError) as ei:
        admin.bulk_dismiss_captures([cap1["id"], patch["id"]])
    assert patch["id"] in ei.value.offending_ids and ei.value.status_code == 422
    assert admin.get_proposal(cap1["id"])["proposal"]["status"] == "pending"
    # agents cannot decide the Inbox at all
    with pytest.raises(NotesPolicyDeniedError):
        bot.bulk_dismiss_captures([cap1["id"]])

    admin.bulk_dismiss_captures([cap1["id"], cap2["id"]])
    assert admin.get_proposal(cap1["id"])["proposal"]["status"] == "dismissed"
    accepted = admin.accept_proposal(patch["id"])["proposal"]
    assert accepted["status"] == "accepted"
    assert "more" in admin.get_note(target["id"])["note"]["body_md"]

    # 5-level policy: raise to append_and_create, per-notebook override beats global
    pol = admin.set_agent_policy(agent["id"], "append_and_create")["policy"]
    assert pol["level"] == "append_and_create"
    nb = admin.create_notebook("Restricted")["notebook"]
    override = admin.set_agent_policy(agent["id"], "read_full", notebook_id=nb["id"])["policy"]
    assert admin.check_agent_policy("create_note", agent_user_id=agent["id"], notebook_id=nb["id"])["decision"]["allowed"] is False
    assert admin.check_agent_policy("create_note", agent_user_id=agent["id"])["decision"]["allowed"] is True
    assert any(p["id"] == override["id"] for p in admin.list_agent_policies(agent["id"])["policies"])
    admin.delete_agent_policy(override["id"])
    admin.set_agent_policy(agent["id"], "inbox_capture")

    # the agent sees its own identity
    assert bot.me()["agent_user_id"] == agent["id"]


def test_outbox_webhooks_and_misc(server, admin):
    admin.create_note("Evented", "x")
    events = admin.list_outbox()["events"]
    assert events
    assert admin.ack_outbox(events[0]["id"])["event"]
    hook = admin.create_webhook("https://hooks.example.test/notes", ["note.created"])["webhook"]
    assert admin.list_webhooks()["webhooks"]
    assert admin.update_webhook(hook["id"], is_active=False)["webhook"]
    admin.delete_webhook(hook["id"])
    assert admin.list_tags()["tags"] is not None
    assert "graph" in admin.graph_summary()
    nb = admin.create_notebook("Tmp")["notebook"]
    assert admin.update_notebook(nb["id"], name="Tmp2")["notebook"]["name"] == "Tmp2"
    assert admin.delete_notebook(nb["id"])["notebook"]["archived_at"]
    assert admin.list_daily_notes(month="2030-01")["notes"] == []
    assert admin.get_daily_note("2030-01-02")["date"] == "2030-01-02"
    assert admin.list_users()["users"]
    assert admin.list_api_keys()["api_keys"]
    assert admin.list_notebooks()["notebooks"]
    assert admin.backlinks(admin.create_note("Linker", "see [[Evented]]")["note"]["id"]) is not None


def test_companion_bridge_poll_key(server):
    c = NotesClient(server["base_url"], None).companion(POLL_KEY)
    assert c.health()["enabled"] is True
    polled = c.poll()
    assert polled["messages"] == [] and polled["next_since_id"] == 0
    with pytest.raises(NotesApiError) as ei:
        c.ack([])
    assert ei.value.code == "companion.invalid_ids"
    with pytest.raises(NotesNotFoundError):
        c.reply("no-such-thread", "hello")
    with pytest.raises(NotesAuthError):
        NotesClient(server["base_url"], None).companion("wrong-key").poll()


def test_smcp_plugin_against_live_server(server, admin, agent, monkeypatch):
    monkeypatch.setenv("NOTES_API_BASE_URL", server["base_url"])
    monkeypatch.setenv("NOTES_TOOL_PROFILE", "notes_capture")
    monkeypatch.setenv("NOTES_SMCP_API_KEY", agent["client"].api_key)  # type: ignore[union-attr]
    out = plugin.call_tool("notes__inbox-capture", {"body_md": "from smcp", "title": "SMCP"})
    assert out["status"] == "success" and out["proposal"]["status"] == "pending"
    assert plugin.call_tool("notes__inbox-count", {})["pending_count"] >= 1
    # a tool outside the profile never reaches the server
    assert plugin.call_tool("notes__update-note", {"id": 1})["error_type"] == "tool_not_in_profile"
    # ...and the server independently enforces the policy on EVERY core endpoint:
    # an inbox_capture agent is denied direct create_note even under notes_admin profile!
    with pytest.raises(NotesPolicyDeniedError) as ei_create:
        agent["client"].create_note("Blocked note", "nope")  # type: ignore[union-attr]
    assert ei_create.value.code == "policy.requires_proposal"
    r_create = plugin.call_tool("notes__create-note", {"title": "Blocked"}, profile="notes_admin")
    assert r_create["error_type"] == "policy_denied" and r_create["code"] == "policy.requires_proposal"

    # Raising policy to append_and_create allows create_note, while update_note and share_note remain denied.
    admin.set_agent_policy(agent["id"], "append_and_create")
    try:
        own = agent["client"].create_note("Agent note", "mine")["note"]  # type: ignore[union-attr]
        with pytest.raises(NotesPolicyDeniedError) as ei_upd:
            agent["client"].update_note(own["id"], title="Overwrite")  # type: ignore[union-attr]
        assert ei_upd.value.code == "policy.requires_proposal"
        with pytest.raises(NotesPolicyDeniedError) as ei:
            agent["client"].share_note(own["id"])  # type: ignore[union-attr]
        assert ei.value.code.startswith("policy.")
        r = plugin.call_tool("notes__share-note", {"note_id": own["id"]}, profile="notes_admin")
        assert r["error_type"] == "policy_denied" and r["code"].startswith("policy.")
    finally:
        admin.set_agent_policy(agent["id"], "inbox_capture")


def test_php_server_is_cleaned_up():
    with php_server() as s:
        port = s["base_url"].rsplit(":", 1)[1]
        pgrep = subprocess.run(["pgrep", "-f", f"php -S 127.0.0.1:{port}"], capture_output=True, text=True)
        assert pgrep.stdout.strip()
    time.sleep(0.2)
    gone = subprocess.run(["pgrep", "-f", f"php -S 127.0.0.1:{port}"], capture_output=True, text=True)
    assert gone.stdout.strip() == ""
