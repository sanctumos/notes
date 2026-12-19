"""Unit tests for smcp_plugin.notes: profiles, privilege boundaries, dispatch, env configuration."""

from __future__ import annotations

import base64
import json
import os
from pathlib import Path

import pytest

from notes_sdk import NotesClient
from notes_sdk.models import POLICY_ACTION_MIN_LEVEL, POLICY_LEVELS
from smcp_plugin.notes import plugin, tool_profiles as tp

ROOT = Path(__file__).resolve().parents[2]
ALL = {t.full_name for t in plugin.TOOLS}


@pytest.fixture(autouse=True)
def _clean_env(monkeypatch):
    for n in (*plugin.API_KEY_ENV_VARS, *plugin.BASE_URL_ENV_VARS, tp.PROFILE_ENV_VAR):
        monkeypatch.delenv(n, raising=False)


# ------------------------------------------------------------------ profiles


def test_exactly_six_profiles():
    assert set(tp.PROFILES) == {"notes_search", "notes_reader", "notes_capture", "notes_writer", "notes_admin", "companion_notes"}


def test_profile_contents_match_spec():
    assert tp.PROFILES["notes_search"] == {"notes__search", "notes__list-tags", "notes__graph-summary"}
    assert tp.READER_EXTRA == {f"notes__{n}" for n in (
        "list-notebooks", "list-notes", "get-note", "backlinks", "list-revisions", "get-revision",
        "get-daily-note", "list-daily-notes", "list-templates")}
    assert tp.CAPTURE_EXTRA == {f"notes__{n}" for n in ("inbox-capture", "create-proposal", "list-proposals", "inbox-count")}
    assert tp.WRITER_EXTRA == {f"notes__{n}" for n in (
        "create-note", "append-note", "append-daily-note", "apply-template", "upload-attachment")}
    assert tp.COMPANION_EXTRA == {"notes__check-agent-policy", "notes__diff-revisions"}
    for n in ("update-note", "delete-note", "restore-note", "accept-proposal", "dismiss-proposal", "bulk-dismiss-captures",
              "set-agent-policy", "share-note", "revoke-share", "list-outbox", "ack-outbox"):
        assert f"notes__{n}" in tp.PROFILES["notes_admin"]
    assert tp.PROFILES["companion_notes"] == tp.PROFILES["notes_capture"] | tp.COMPANION_EXTRA


def test_profile_monotonicity():
    chain = [tp.PROFILES[p] for p in tp.PRIVILEGE_CHAIN]
    for lower, higher in zip(chain, chain[1:]):
        assert lower < higher  # strict subset
    assert tp.PROFILES["notes_admin"] == ALL


def test_privilege_boundaries():
    write_tools = {f"notes__{n}" for n in (
        "create-note", "append-note", "append-daily-note", "apply-template", "upload-attachment", "update-note",
        "delete-note", "restore-note", "restore-revision", "share-note", "set-agent-policy")}
    decide = {f"notes__{n}" for n in ("accept-proposal", "dismiss-proposal", "bulk-dismiss-captures")}
    # Nothing below the writer profile can mutate notes directly.
    for p in ("notes_search", "notes_reader", "notes_capture", "companion_notes"):
        assert not (tp.PROFILES[p] & write_tools), p
    # Only the admin profile decides Inbox items - the companion proposes, never accepts.
    for p in tp.PROFILES:
        if p != "notes_admin":
            assert not (tp.PROFILES[p] & decide), p
    # Writer must not overwrite/delete/share/administer.
    assert not (tp.PROFILES["notes_writer"] & {f"notes__{n}" for n in (
        "update-note", "delete-note", "share-note", "set-agent-policy", "accept-proposal")})
    # Search profile never exposes body-returning tools.
    assert not (tp.PROFILES["notes_search"] & {"notes__get-note", "notes__get-revision", "notes__download-asset",
                                                "notes__export-markdown", "notes__list-notes"})
    # Companion never silently overwrites.
    assert "notes__update-note" not in tp.PROFILES["companion_notes"]
    assert "notes__create-proposal" in tp.PROFILES["companion_notes"]


def test_profiles_align_with_policy_levels():
    assert tuple(tp.POLICY_LEVEL_PROFILE) == POLICY_LEVELS
    assert tuple(tp.POLICY_LEVEL_PROFILE.values()) == tp.PRIVILEGE_CHAIN
    assert tp.DEFAULT_PROFILE == tp.POLICY_LEVEL_PROFILE["inbox_capture"]
    # Server action ranks line up with the profile that unlocks the matching tool.
    unlock = {"search": "notes_search", "read_note": "notes_reader", "submit_proposal": "notes_capture",
              "create_note": "notes_writer", "update_note": "notes_admin"}
    tool_for = {"search": "notes__search", "read_note": "notes__get-note", "submit_proposal": "notes__create-proposal",
                "create_note": "notes__create-note", "update_note": "notes__update-note"}
    for action, profile in unlock.items():
        assert tp.POLICY_LEVEL_PROFILE[POLICY_ACTION_MIN_LEVEL[action]] == profile
        assert tool_for[action] in tp.PROFILES[profile]
        lower = tp.PRIVILEGE_CHAIN[: tp.PRIVILEGE_CHAIN.index(profile)]
        assert all(tool_for[action] not in tp.PROFILES[p] for p in lower)


def test_normalize_and_allowed():
    assert tp.normalize_profile(None) == "notes_capture"
    assert tp.normalize_profile("  NOTES_READER ") == "notes_reader"
    with pytest.raises(ValueError):
        tp.normalize_profile("root")
    assert tp.tool_allowed("notes__search", "notes_search")
    assert not tp.tool_allowed("notes__get-note", "notes_search")


def test_manifest_in_sync():
    m = json.loads((ROOT / "smcp_plugin/notes/manifest.json").read_text())
    assert m["name"] == "notes" and m["tool_prefix"] == "notes__" and m["default_profile"] == tp.DEFAULT_PROFILE
    assert m["profiles"] == {k: sorted(v) for k, v in tp.PROFILES.items()}
    assert m["policy_level_profiles"] == tp.POLICY_LEVEL_PROFILE
    assert m["requires"]["packages"] == []


# ------------------------------------------------------------------ get_tools / env


def test_get_tools_per_profile():
    for name, names in tp.PROFILES.items():
        tools = plugin.get_tools(name)
        assert {t["name"] for t in tools} == set(names)
        for t in tools:
            assert t["inputSchema"]["type"] == "object" and t["description"]


def test_get_tools_default_and_env(monkeypatch):
    assert {t["name"] for t in plugin.get_tools()} == set(tp.PROFILES["notes_capture"])
    monkeypatch.setenv("NOTES_TOOL_PROFILE", "notes_search")
    assert {t["name"] for t in plugin.get_tools()} == set(tp.PROFILES["notes_search"])
    assert {t["name"] for t in plugin.get_tools("notes_admin")} == ALL  # explicit beats env
    d = plugin.describe()
    assert d["profile"] == "notes_search" and d["tool_count"] == 3


def test_invalid_profile(monkeypatch):
    with pytest.raises(plugin.ToolError) as ei:
        plugin.get_tools("nope")
    assert ei.value.error_type == "invalid_profile"
    monkeypatch.setenv("NOTES_TOOL_PROFILE", "bogus")
    r = plugin.call_tool("notes__search", {"q": "x"})
    assert r["status"] == "error" and r["error_type"] == "invalid_profile" and "notes_search" in r["error"]


def test_schema_shapes():
    by = {t["name"]: t["inputSchema"] for t in plugin.get_tools("notes_admin")}
    assert by["notes__search"]["required"] == ["q"]
    assert by["notes__bulk-dismiss-captures"]["properties"]["ids"] == {"type": "array", "items": {"type": "integer"}, "description": "Proposal ids, all pending captures"}
    assert by["notes__create-proposal"]["properties"]["kind"]["enum"] == ["capture", "append", "patch", "summarize"]
    assert "required" not in by["notes__list-tags"]
    assert by["notes__set-agent-policy"]["properties"]["level"]["enum"] == list(POLICY_LEVELS)


# ------------------------------------------------------------------ dispatch of every tool

ARGS = {
    "search": {"q": "x"},
    "get-note": {"note_id": 1},
    "backlinks": {"note_id": 1},
    "list-revisions": {"note_id": 1},
    "get-revision": {"note_id": 1, "version": 1},
    "inbox-capture": {"body_md": "c"},
    "create-proposal": {"kind": "patch", "target_note_id": 1, "body_md": "b"},
    "create-note": {"title": "T"},
    "append-note": {"note_id": 1, "text": "t"},
    "append-daily-note": {"content": "c"},
    "apply-template": {"template_id": 1},
    "upload-attachment": {"note_id": 1, "content_base64": base64.b64encode(b"x").decode(), "filename": "a.txt"},
    "check-agent-policy": {},
    "diff-revisions": {"note_id": 1},
    "update-note": {"id": 1, "expected_version": 2, "body_md": "b"},
    "delete-note": {"note_id": 1},
    "restore-note": {"note_id": 1},
    "restore-revision": {"note_id": 1, "version": 1},
    "get-proposal": {"id": 1},
    "accept-proposal": {"id": 1, "title": "t"},
    "dismiss-proposal": {"id": 1},
    "bulk-dismiss-captures": {"ids": [1]},
    "set-agent-policy": {"agent_user_id": 2, "level": "read_full"},
    "delete-agent-policy": {"policy_id": 1},
    "share-note": {"note_id": 1},
    "revoke-share": {"note_id": 1},
    "ack-outbox": {"event_id": 1},
    "create-notebook": {"name": "N"},
    "update-notebook": {"id": 1, "name": "M"},
    "delete-notebook": {"notebook_id": 1},
    "create-template": {"name": "T", "body_md": "b"},
    "update-template": {"id": 1, "name": "U"},
    "delete-template": {"template_id": 1},
    "list-attachments": {"note_id": 1},
    "download-asset": {"id": 1},
    "delete-attachment": {"attachment_id": 1},
    "import-markdown": {"markdown": "# x"},
    "export-markdown": {"note_id": 1},
    "create-webhook": {"url": "https://h.test", "events": ["note.created"]},
    "update-webhook": {"id": 1, "is_active": False},
    "delete-webhook": {"webhook_id": 1},
}

# tool -> (client method that must be hit, HTTP path fragment)
PATHS = {
    "search": "search.php", "list-tags": "list-tags.php", "graph-summary": "graph-summary.php",
    "list-notebooks": "list-notebooks.php", "list-notes": "list-notes.php", "get-note": "get-note.php",
    "backlinks": "backlinks.php", "list-revisions": "list-note-revisions.php", "get-revision": "list-note-revisions.php",
    "get-daily-note": "daily-note.php", "list-daily-notes": "list-daily-notes.php", "list-templates": "list-templates.php",
    "inbox-capture": "inbox-capture.php", "create-proposal": "create-proposal.php", "list-proposals": "list-proposals.php",
    "inbox-count": "inbox-count.php", "create-note": "create-note.php", "append-note": "update-note.php",
    "append-daily-note": "daily-append.php", "apply-template": "apply-template.php",
    "upload-attachment": "upload-attachment.php", "check-agent-policy": "check-agent-policy.php",
    "diff-revisions": "diff-note-revisions.php", "update-note": "update-note.php", "delete-note": "delete-note.php",
    "restore-note": "restore-note.php", "restore-revision": "restore-note-revision.php", "get-proposal": "get-proposal.php",
    "accept-proposal": "accept-proposal.php", "dismiss-proposal": "dismiss-proposal.php",
    "bulk-dismiss-captures": "bulk-dismiss-captures.php", "set-agent-policy": "set-agent-policy.php",
    "list-agent-policies": "list-agent-policies.php", "delete-agent-policy": "delete-agent-policy.php",
    "share-note": "share-note.php", "revoke-share": "revoke-share.php", "list-shares": "list-shares.php",
    "list-outbox": "list-outbox.php", "ack-outbox": "ack-outbox.php", "create-notebook": "create-notebook.php",
    "update-notebook": "update-notebook.php", "delete-notebook": "archive-notebook.php",
    "create-template": "create-template.php", "update-template": "update-template.php",
    "delete-template": "delete-template.php", "list-attachments": "list-attachments.php",
    "download-asset": "get-asset.php", "delete-attachment": "delete-attachment.php",
    "import-markdown": "import-markdown.php", "export-markdown": "export-markdown.php",
    "list-webhooks": "list-webhooks.php", "create-webhook": "create-webhook.php",
    "update-webhook": "update-webhook.php", "delete-webhook": "delete-webhook.php",
    "health": "health.php", "whoami": "check-agent-policy.php",
}


def test_every_tool_has_dispatch_case():
    assert {t.name for t in plugin.TOOLS} == set(PATHS)


@pytest.mark.parametrize("tool", [t.name for t in plugin.TOOLS])
def test_dispatch_every_tool(tool, client, fake):
    fake.push(200, {"success": True, "note": {"id": 1, "body_md": "b", "version": 3}, "revisions": [{"version": 1}]})
    out = plugin.call_tool(f"notes__{tool}", ARGS.get(tool, {}), profile="notes_admin", client=client)
    assert out["status"] == "success", out
    assert any(PATHS[tool] in c["url"] for c in fake.calls), (tool, [c["url"] for c in fake.calls])
    json.dumps(out)  # structured + serialisable


def test_dispatch_binary_tools(client, fake):
    fake.push(200, b"# hello", headers={"Content-Type": "text/markdown; charset=utf-8", "Content-Disposition": 'attachment; filename="n.md"'})
    out = plugin.call_tool("notes__export-markdown", {"note_id": 1}, "notes_admin", client)
    assert out["content_text"] == "# hello" and out["filename"] == "n.md" and out["size"] == 7
    fake.push(200, b"PK\x03\x04\xff", headers={"Content-Type": "application/zip", "X-Export-Count": "2"})
    out = plugin.call_tool("notes__export-markdown", {"all": True}, "notes_admin", client)
    assert base64.b64decode(out["content_base64"]) == b"PK\x03\x04\xff" and out["count"] == 2
    fake.push(200, b"\xff\xfe", headers={"Content-Type": "text/plain"})
    out = plugin.call_tool("notes__download-asset", {"id": 4, "token": "t"}, "notes_admin", client)
    assert "content_base64" in out and "content_text" not in out


def test_upload_attachment_variants(client, fake, tmp_path):
    f = tmp_path / "f.txt"
    f.write_text("data")
    ok = plugin.call_tool("notes__upload-attachment", {"note_id": 1, "path": str(f)}, "notes_writer", client)
    assert ok["status"] == "success" and b'filename="f.txt"' in fake.last["body"]
    r = plugin.call_tool("notes__upload-attachment", {"note_id": 1}, "notes_writer", client)
    assert r["status"] == "error" and "path or content_base64" in r["error"]
    r = plugin.call_tool("notes__upload-attachment", {"note_id": 1, "content_base64": "eA=="}, "notes_writer", client)
    assert "filename is required" in r["error"]
    r = plugin.call_tool("notes__upload-attachment", {"note_id": 1, "content_base64": "!!", "filename": "a"}, "notes_writer", client)
    assert "not valid base64" in r["error"]
    r = plugin.call_tool("notes__upload-attachment", {"note_id": 1, "path": str(tmp_path / "missing")}, "notes_writer", client)
    assert r["status"] == "error" and r["error_type"] == "invalid_arguments"


def test_status_key_in_payload_is_renamed(client, fake):
    fake.push(200, {"status": "ok", "app": "sanctum-notes"})
    out = plugin.call_tool("notes__health", {}, "notes_admin", client)
    assert out == {"status": "success", "response_status": "ok", "app": "sanctum-notes"}


# ------------------------------------------------------------------ argument validation & errors


def test_unknown_tool_and_prefix_optional(client, fake):
    r = plugin.call_tool("notes__nope", {}, "notes_admin", client)
    assert r["error_type"] == "unknown_tool" and "nope" in r["error"]
    assert plugin.call_tool("search", {"q": "x"}, "notes_search", client)["status"] == "success"


@pytest.mark.parametrize("profile,tool", [
    ("notes_search", "notes__get-note"), ("notes_reader", "notes__create-note"), ("notes_capture", "notes__update-note"),
    ("notes_writer", "notes__delete-note"), ("companion_notes", "notes__append-note"), ("notes_writer", "notes__accept-proposal"),
])
def test_tool_not_in_profile(profile, tool, client, fake):
    r = plugin.call_tool(tool, {"id": 1, "note_id": 1}, profile, client)
    assert r["status"] == "error" and r["error_type"] == "tool_not_in_profile" and profile in r["error"]
    assert fake.calls == []  # blocked before any HTTP


def test_argument_validation(client):
    c = lambda name, args, prof="notes_admin": plugin.call_tool(name, args, prof, client)  # noqa: E731
    assert "Missing required" in c("notes__search", {})["error"]
    assert "Unknown argument" in c("notes__search", {"q": "x", "evil": 1})["error"]
    assert "must be of type string" in c("notes__search", {"q": 5})["error"]
    assert "must be of type integer" in c("notes__get-note", {"note_id": True})["error"]
    assert "must be of type array" in c("notes__bulk-dismiss-captures", {"ids": 3})["error"]
    assert "must be one of" in c("notes__create-proposal", {"kind": "delete"})["error"]
    assert "must be of type boolean" in c("notes__search", {"q": "x", "pinned": "maybe"})["error"]
    assert "must be a JSON object" in c("notes__apply-template", {"template_id": 1, "vars": "{bad"})["error"]
    assert c("notes__apply-template", {"template_id": "x"})["error_type"] == "invalid_arguments"


def test_value_coercion(client, fake):
    plugin.call_tool("notes__get-note", {"note_id": "12"}, "notes_reader", client)
    assert "id=12" in fake.last["url"]
    plugin.call_tool("notes__search", {"q": "x", "pinned": "yes", "limit": "5"}, "notes_search", client)
    assert "pinned=true" in fake.last["url"] and "limit=5" in fake.last["url"]
    plugin.call_tool("notes__search", {"q": "x", "pinned": "0"}, "notes_search", client)
    assert "pinned=false" in fake.last["url"]
    plugin.call_tool("notes__bulk-dismiss-captures", {"ids": "1, 2"}, "notes_admin", client)
    assert json.loads(fake.last["body"]) == {"ids": [1, 2]}
    plugin.call_tool("notes__apply-template", {"template_id": 1, "vars": '{"a": "b"}'}, "notes_writer", client)
    assert json.loads(fake.last["body"])["vars"] == {"a": "b"}
    plugin.call_tool("notes__create-note", {"title": "t", "tags": "a, b"}, "notes_writer", client)
    assert json.loads(fake.last["body"])["tags"] == ["a", "b"]
    plugin.call_tool("notes__get-note", {"note-id": 3}, "notes_reader", client)
    assert "id=3" in fake.last["url"]
    plugin.call_tool("notes__search", {"q": "x", "tag": None}, "notes_search", client)
    assert "tag" not in fake.last["url"]


def err(status, code, msg, details=None, **extra):
    return {"success": False, "error": msg, "error_object": {"code": code, "message": msg, "details": details or {}}, **extra}


def test_api_errors_are_human_readable_and_structured(client, fake):
    fake.push(409, err(409, "note.version_conflict", "Note was modified", current_note={"id": 1, "version": 5}))
    r = plugin.call_tool("notes__update-note", {"id": 1, "expected_version": 2, "body_md": "x"}, "notes_admin", client)
    assert r["error_type"] == "version_conflict" and r["live_note"]["version"] == 5 and r["http_status"] == 409
    assert r["error"] == "Note was modified" and "expected_version" in r["hint"]

    fake.push(422, err(422, "bulk_capture_only", "Bulk dismiss accepts pending captures only.", {"offending_ids": [2]}))
    r = plugin.call_tool("notes__bulk-dismiss-captures", {"ids": [1, 2]}, "notes_admin", client)
    assert r["error_type"] == "bulk_capture_only" and r["offending_ids"] == [2]

    fake.push(429, err(429, "rate_limited", "Slow down"), headers={"Retry-After": "30"})
    r = plugin.call_tool("notes__search", {"q": "x"}, "notes_search", client)
    assert r["error_type"] == "rate_limited" and r["retry_after"] == 30

    fake.push(403, err(403, "policy.read_only", "This agent is read-only."))
    r = plugin.call_tool("notes__create-proposal", {"kind": "capture"}, "notes_capture", client)
    assert r["error_type"] == "policy_denied" and "inbox-capture" in r["hint"]

    fake.push(401, err(401, "auth.invalid_api_key", "Invalid or revoked API key."))
    assert plugin.call_tool("notes__search", {"q": "x"}, "notes_search", client)["error_type"] == "authentication_error"
    fake.push(404, err(404, "note.not_found", "Note not found."))
    assert plugin.call_tool("notes__get-note", {"note_id": 9}, "notes_reader", client)["error_type"] == "not_found"
    fake.push(500, err(500, "server.error", "Internal server error."))
    r = plugin.call_tool("notes__get-note", {"note_id": 9}, "notes_reader", client)
    assert r["error_type"] == "api_error" and r["http_status"] == 500


# ------------------------------------------------------------------ env configuration / client creation


def test_missing_api_key_is_configuration_error():
    r = plugin.call_tool("notes__search", {"q": "x"}, "notes_search")
    assert r["error_type"] == "configuration_error" and "NOTES_SMCP_API_KEY" in r["error"]


def test_env_builds_client(monkeypatch):
    monkeypatch.setenv("NOTES_API_KEY", "fallback")
    monkeypatch.setenv("NOTES_BASE_URL", "http://alias.test")
    c = plugin.make_client()
    assert c.api_key == "fallback" and c.base_url == "http://alias.test"
    monkeypatch.setenv("NOTES_SMCP_API_KEY", "primary")
    monkeypatch.setenv("NOTES_API_BASE_URL", "http://primary.test/")
    c = plugin.make_client()
    assert c.api_key == "primary" and c.base_url == "http://primary.test"
    assert plugin.make_client("k", "http://x").base_url == "http://x"


def test_call_uses_env_client(monkeypatch, fake):
    monkeypatch.setenv("NOTES_SMCP_API_KEY", "envkey")
    monkeypatch.setenv("NOTES_API_BASE_URL", "http://env.test")
    monkeypatch.setattr(plugin, "make_client", lambda: NotesClient("http://env.test", "envkey", transport=fake))
    assert plugin.call_tool("notes__list-tags", {}, "notes_search")["status"] == "success"
    assert fake.last["headers"]["X-API-Key"] == "envkey"


def test_health_needs_no_key(monkeypatch, fake):
    monkeypatch.setattr(plugin, "make_client", lambda: NotesClient("http://env.test", None, transport=fake))
    assert plugin.call_tool("notes__health", {}, "notes_admin")["status"] == "success"


# ------------------------------------------------------------------ CLI


def test_cli_describe(capsys, monkeypatch):
    assert plugin.main(["--describe", "--profile", "notes_search"]) == 0
    d = json.loads(capsys.readouterr().out)
    assert d["profile"] == "notes_search" and d["tool_count"] == 3
    assert plugin.main([]) == 0
    assert json.loads(capsys.readouterr().out)["profile"] == "notes_capture"
    assert plugin.main(["--describe", "--profile", "zzz"]) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "invalid_profile"


def test_cli_call(capsys, monkeypatch, fake):
    monkeypatch.setattr(plugin, "make_client", lambda: NotesClient("http://env.test", "k", transport=fake))
    monkeypatch.setenv("NOTES_SMCP_API_KEY", "k")
    assert plugin.main(["call", "notes__search", '{"q": "x"}', "--profile", "notes_search"]) == 0
    assert json.loads(capsys.readouterr().out)["status"] == "success"
    assert plugin.main(["call", "notes__list-tags", "--profile", "notes_search"]) == 0
    capsys.readouterr()
    assert plugin.main(["call", "notes__update-note", "{}", "--profile", "notes_search"]) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "tool_not_in_profile"
    assert plugin.main(["call", "notes__search", "{oops"]) == 1
    assert "JSON object" in json.loads(capsys.readouterr().out)["error"]
    with pytest.raises(SystemExit):
        plugin.main(["call"])
