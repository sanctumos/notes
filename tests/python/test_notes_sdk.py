"""Unit tests for notes_sdk with a mocked HTTP transport."""

from __future__ import annotations

import json
import urllib.error
from urllib.parse import parse_qs, urlparse

import pytest

import notes_sdk
from notes_sdk import (
    CompanionBridgeClient,
    Download,
    NotesApiError,
    NotesAuthError,
    NotesBulkCaptureOnlyError,
    NotesClient,
    NotesNotFoundError,
    NotesPolicyDeniedError,
    NotesRateLimitError,
    NotesVersionConflictError,
    policy_rank,
)
from notes_sdk import client as client_mod

B = "https://notes.test"


def q(url):
    return {k: v[0] for k, v in parse_qs(urlparse(url).query).items()}


def path(url):
    return urlparse(url).path


# (callable, HTTP method, path, query-or-body dict)
CASES = [
    (lambda c: c.health(), "GET", "/api/health.php", {}),
    (lambda c: c.me(), "GET", "/api/check-agent-policy.php", {}),
    (lambda c: c.list_users("agent", True), "GET", "/api/list-users.php", {"account_type": "agent", "include_disabled": "true"}),
    (lambda c: c.create_user("bot", "b@x.test", role="member", account_type="agent"), "POST", "/api/create-user.php",
     {"username": "bot", "email": "b@x.test", "role": "member", "account_type": "agent"}),
    (lambda c: c.create_api_key("k", user_id=3, scopes=["a"]), "POST", "/api/create-api-key.php",
     {"name": "k", "user_id": 3, "scopes": ["a"]}),
    (lambda c: c.list_api_keys(2), "GET", "/api/list-api-keys.php", {"user_id": "2"}),
    (lambda c: c.list_notebooks(include_archived=False, all_users=True), "GET", "/api/list-notebooks.php",
     {"include_archived": "false", "all": "1"}),
    (lambda c: c.create_notebook("Work", color="#fff"), "POST", "/api/create-notebook.php", {"name": "Work", "color": "#fff"}),
    (lambda c: c.update_notebook(4, name="W2"), "POST", "/api/update-notebook.php", {"id": 4, "name": "W2"}),
    (lambda c: c.archive_notebook(4, False), "POST", "/api/archive-notebook.php", {"id": 4, "archived": False}),
    (lambda c: c.delete_notebook(4), "POST", "/api/archive-notebook.php", {"id": 4, "archived": True}),
    (lambda c: c.list_notes(notebook_id=1, pinned=True, limit=5, offset=10), "GET", "/api/list-notes.php",
     {"notebook_id": "1", "pinned": "true", "limit": "5", "offset": "10"}),
    (lambda c: c.get_note(9), "GET", "/api/get-note.php", {"id": "9"}),
    (lambda c: c.create_note("T", "body", notebook_id=2, tags=["a"]), "POST", "/api/create-note.php",
     {"title": "T", "body_md": "body", "notebook_id": 2, "tags": ["a"]}),
    (lambda c: c.update_note(9, expected_version=3, title="N"), "POST", "/api/update-note.php",
     {"id": 9, "expected_version": 3, "title": "N"}),
    (lambda c: c.delete_note(9), "POST", "/api/delete-note.php", {"id": 9}),
    (lambda c: c.delete_note(9, forever=True), "POST", "/api/delete-note.php", {"id": 9, "forever": True}),
    (lambda c: c.restore_note(9), "POST", "/api/restore-note.php", {"id": 9}),
    (lambda c: c.list_revisions(9, include_body=True, limit=2), "GET", "/api/list-note-revisions.php",
     {"note_id": "9", "include_body": "true", "limit": "2"}),
    (lambda c: c.restore_revision(9, 2, expected_version=5), "POST", "/api/restore-note-revision.php",
     {"note_id": 9, "version": 2, "expected_version": 5}),
    (lambda c: c.diff_revisions(9, 1, 2), "GET", "/api/diff-note-revisions.php",
     {"note_id": "9", "from_version": "1", "to_version": "2"}),
    (lambda c: c.get_daily_note("2030-01-02", create=True, tz="UTC"), "GET", "/api/daily-note.php",
     {"date": "2030-01-02", "create": "true", "tz": "UTC"}),
    (lambda c: c.append_daily_note("hi", with_timestamp=False), "POST", "/api/daily-append.php",
     {"content": "hi", "with_timestamp": False}),
    (lambda c: c.list_daily_notes(month="2030-01", limit=3), "GET", "/api/list-daily-notes.php",
     {"month": "2030-01", "limit": "3"}),
    (lambda c: c.list_daily_notes(date_from="2030-01-01", date_to="2030-01-09"), "GET", "/api/list-daily-notes.php",
     {"from": "2030-01-01", "to": "2030-01-09"}),
    (lambda c: c.list_templates(), "GET", "/api/list-templates.php", {}),
    (lambda c: c.create_template("T", "# {{title}}"), "POST", "/api/create-template.php", {"name": "T", "body_md": "# {{title}}"}),
    (lambda c: c.update_template(1, name="X"), "POST", "/api/update-template.php", {"id": 1, "name": "X"}),
    (lambda c: c.delete_template(1), "POST", "/api/delete-template.php", {"id": 1}),
    (lambda c: c.apply_template(1, title="Mtg", vars={"a": "b"}), "POST", "/api/apply-template.php",
     {"template_id": 1, "title": "Mtg", "vars": {"a": "b"}}),
    (lambda c: c.search("ledger", tag="x", type="note", limit=3), "GET", "/api/search.php",
     {"q": "ledger", "tag": "x", "type": "note", "limit": "3"}),
    (lambda c: c.backlinks(9), "GET", "/api/backlinks.php", {"note_id": "9"}),
    (lambda c: c.list_tags(), "GET", "/api/list-tags.php", {}),
    (lambda c: c.graph_summary(), "GET", "/api/graph-summary.php", {}),
    (lambda c: c.list_agent_policies(7), "GET", "/api/list-agent-policies.php", {"agent_user_id": "7"}),
    (lambda c: c.set_agent_policy(7, "read_full", notebook_id=2, max_captures_per_hour=10, allow_public_share=False),
     "POST", "/api/set-agent-policy.php",
     {"agent_user_id": 7, "level": "read_full", "notebook_id": 2, "max_captures_per_hour": 10, "allow_public_share": False}),
    (lambda c: c.delete_agent_policy(3), "POST", "/api/delete-agent-policy.php", {"id": 3}),
    (lambda c: c.check_agent_policy("create_note", agent_user_id=7, notebook_id=1), "GET", "/api/check-agent-policy.php",
     {"action": "create_note", "agent_user_id": "7", "notebook_id": "1"}),
    (lambda c: c.inbox_count(), "GET", "/api/inbox-count.php", {}),
    (lambda c: c.inbox_capture("clip", title="T", tags=["a"], source_url="http://x"), "POST", "/api/inbox-capture.php",
     {"body_md": "clip", "title": "T", "tags": ["a"], "source_url": "http://x"}),
    (lambda c: c.create_proposal("patch", target_note_id=4, body_md="new"), "POST", "/api/create-proposal.php",
     {"kind": "patch", "target_note_id": 4, "body_md": "new"}),
    (lambda c: c.list_proposals(status="pending", kind="capture", limit=4), "GET", "/api/list-proposals.php",
     {"status": "pending", "kind": "capture", "limit": "4"}),
    (lambda c: c.get_proposal(5), "GET", "/api/get-proposal.php", {"id": "5"}),
    (lambda c: c.accept_proposal(5, title="Edited", force=True), "POST", "/api/accept-proposal.php",
     {"id": 5, "title": "Edited", "force": True}),
    (lambda c: c.dismiss_proposal(5, note="no"), "POST", "/api/dismiss-proposal.php", {"id": 5, "note": "no"}),
    (lambda c: c.bulk_dismiss_captures([1, 2]), "POST", "/api/bulk-dismiss-captures.php", {"ids": [1, 2]}),
    (lambda c: c.list_outbox(since_id=3, event_type="note.created"), "GET", "/api/list-outbox.php",
     {"since_id": "3", "event_type": "note.created"}),
    (lambda c: c.ack_outbox(3), "POST", "/api/ack-outbox.php", {"id": 3}),
    (lambda c: c.list_webhooks(), "GET", "/api/list-webhooks.php", {}),
    (lambda c: c.create_webhook("https://h.test", ["note.created"]), "POST", "/api/create-webhook.php",
     {"url": "https://h.test", "events": ["note.created"]}),
    (lambda c: c.update_webhook(2, is_active=False), "POST", "/api/update-webhook.php", {"id": 2, "is_active": False}),
    (lambda c: c.delete_webhook(2), "POST", "/api/delete-webhook.php", {"id": 2}),
    (lambda c: c.list_attachments(9), "GET", "/api/list-attachments.php", {"note_id": "9"}),
    (lambda c: c.delete_attachment(6), "POST", "/api/delete-attachment.php", {"id": 6}),
    (lambda c: c.import_markdown(markdown="# Hi", title="Hi", notebook_id=1), "POST", "/api/import-markdown.php",
     {"markdown": "# Hi", "title": "Hi", "notebook_id": 1}),
    (lambda c: c.share_note(9, expires_in_hours=24, allow_md=False), "POST", "/api/share-note.php",
     {"note_id": 9, "expires_in_hours": 24, "allow_md": False}),
    (lambda c: c.revoke_share(9), "POST", "/api/revoke-share.php", {"note_id": 9}),
    (lambda c: c.list_shares(), "GET", "/api/list-shares.php", {}),
]


@pytest.mark.parametrize("call,method,endpoint,expected", CASES, ids=[c[2].split("/")[-1] + str(i) for i, c in enumerate(CASES)])
def test_request_shape(client, fake, call, method, endpoint, expected):
    fake.push(200, {"success": True, "marker": 1})
    out = call(client)
    assert out["marker"] == 1
    last = fake.last
    assert last["method"] == method
    assert path(last["url"]) == endpoint
    assert last["headers"]["X-API-Key"] == "nts_key"
    assert last["timeout"] == 30.0
    if method == "GET":
        assert q(last["url"]) == expected
        assert last["body"] is None
    else:
        assert json.loads(last["body"]) == expected
        assert last["headers"]["Content-Type"] == "application/json"


def test_base_url_and_defaults(fake):
    c = NotesClient("https://x.test///", "k", timeout=5, transport=fake)
    c.health()
    assert fake.last["url"] == "https://x.test/api/health.php"
    assert fake.last["timeout"] == 5
    anon = NotesClient("https://x.test", transport=fake)
    anon.health()
    assert "X-API-Key" not in fake.last["headers"]


def test_none_params_are_dropped_and_lists_joined(client, fake):
    assert client_mod._query_value(["a", "b"]) == "a,b"
    client.search("x", tag=None)
    assert q(fake.last["url"]) == {"q": "x"}
    client.update_note(1, title="t")
    assert "expected_version" not in json.loads(fake.last["body"])


# ------------------------------------------------------------------ append / revisions helpers


def test_append_note_reads_then_writes_with_version(client, fake):
    fake.push(200, {"success": True, "note": {"id": 1, "body_md": "one\n\n", "version": 4}})
    client.append_note(1, "two")
    assert [c["method"] for c in fake.calls] == ["GET", "POST"]
    body = json.loads(fake.last["body"])
    assert body["body_md"] == "one\n\ntwo" and body["expected_version"] == 4 and body["id"] == 1
    assert body["change_summary"] == "Appended text"


def test_append_note_empty_body_explicit_version_and_validation(client, fake):
    fake.push(200, {"success": True, "note": {"id": 1, "body_md": "", "version": 4}})
    client.append_note(1, "first", expected_version=2)
    body = json.loads(fake.last["body"])
    assert body["body_md"] == "first" and body["expected_version"] == 2
    with pytest.raises(ValueError):
        client.append_note(1, "  ")


def test_get_revision_found_and_missing(client, fake):
    fake.push(200, {"success": True, "revisions": [{"version": 1, "body_md": "a"}, {"version": 2, "body_md": "b"}]})
    assert client.get_revision(1, 2)["revision"]["body_md"] == "b"
    assert q(fake.last["url"])["include_body"] == "true"
    fake.push(200, {"success": True, "revisions": []})
    with pytest.raises(NotesNotFoundError) as ei:
        client.get_revision(1, 9)
    assert ei.value.status_code == 404


# ------------------------------------------------------------------ errors


def err(status, code, message="boom", details=None, **extra):
    return {"success": False, "error": message, "error_object": {"code": code, "message": message, "details": details or {}}, **extra}


@pytest.mark.parametrize("status,code,exc", [
    (401, "auth.invalid_api_key", NotesAuthError),
    (403, "policy.read_only", NotesPolicyDeniedError),
    (403, "auth.forbidden", NotesPolicyDeniedError),
    (404, "note.not_found", NotesNotFoundError),
    (400, "validation.invalid_title", NotesApiError),
    (422, "validation.other", NotesApiError),
    (409, "user.exists", NotesApiError),
    (500, "server.error", NotesApiError),
])
def test_error_mapping(client, fake, status, code, exc):
    fake.push(status, err(status, code, "msg"))
    with pytest.raises(exc) as ei:
        client.get_note(1)
    assert type(ei.value) is exc
    assert ei.value.status_code == status and ei.value.code == code
    assert str(ei.value) == "msg" and ei.value.response["success"] is False


def test_policy_denied_is_auth_error_subclass():
    assert issubclass(NotesPolicyDeniedError, NotesAuthError)
    assert issubclass(NotesAuthError, NotesApiError)


def test_version_conflict_carries_live_note(client, fake):
    live = {"id": 1, "version": 7, "body_md": "theirs"}
    fake.push(409, err(409, "note.version_conflict", details={"expected_version": 3}, current_version=7, current_note=live))
    with pytest.raises(NotesVersionConflictError) as ei:
        client.update_note(1, expected_version=3, body_md="mine")
    assert ei.value.live_note == live
    assert ei.value.current_version == 7


def test_version_conflict_without_note(client, fake):
    fake.push(409, err(409, "note.version_conflict"))
    with pytest.raises(NotesVersionConflictError) as ei:
        client.update_note(1, expected_version=3)
    assert ei.value.live_note is None and ei.value.current_version is None


def test_bulk_capture_only(client, fake):
    fake.push(422, err(422, "bulk_capture_only", details={"offending_ids": [3, "4"]}))
    with pytest.raises(NotesBulkCaptureOnlyError) as ei:
        client.bulk_dismiss_captures([1, 3, 4])
    assert ei.value.offending_ids == [3, 4]
    e = NotesBulkCaptureOnlyError("x", details={"offending_ids": "bad"})
    assert e.offending_ids == []


def test_rate_limit_header_and_details(client, fake):
    fake.push(429, err(429, "rate_limited", details={"retry_after": 9}), headers={"retry-after": "12"})
    with pytest.raises(NotesRateLimitError) as ei:
        client.search("x")
    assert ei.value.retry_after == 12
    fake.push(429, err(429, "rate_limited", details={"retry_after": 9}))
    with pytest.raises(NotesRateLimitError) as ei:
        client.search("x")
    assert ei.value.retry_after == 9
    fake.push(429, err(429, "rate_limited"), headers={"Retry-After": "soon"})
    with pytest.raises(NotesRateLimitError) as ei:
        client.search("x")
    assert ei.value.retry_after is None
    fake.push(429, err(429, "rate_limited"))
    with pytest.raises(NotesRateLimitError) as ei:
        client.search("x")
    assert ei.value.retry_after is None


def test_non_json_and_malformed_errors(client, fake):
    fake.push(502, b"<html>Bad gateway</html>")
    with pytest.raises(NotesApiError) as ei:
        client.health()
    assert ei.value.status_code == 502 and "Bad gateway" in str(ei.value)
    fake.push(500, b"")
    with pytest.raises(NotesApiError) as ei:
        client.health()
    assert str(ei.value) == "HTTP 500"
    fake.push(400, {"success": False})
    with pytest.raises(NotesApiError) as ei:
        client.health()
    assert str(ei.value) == "HTTP 400"
    fake.push(400, b"\xff\xfe")
    with pytest.raises(NotesApiError):
        client.health()


def test_invalid_success_bodies(client, fake):
    fake.push(200, b"not json")
    with pytest.raises(NotesApiError) as ei:
        client.health()
    assert ei.value.code == "http.invalid_json"
    fake.push(200, b"[1, 2]")
    with pytest.raises(NotesApiError):
        client.health()


# ------------------------------------------------------------------ binary + multipart


def test_upload_attachment_bytes_multipart(client, fake):
    fake.push(201, {"success": True, "attachment": {"id": 1}})
    out = client.upload_attachment(7, b"PNGDATA", filename="a.png")
    assert out["attachment"]["id"] == 1
    ctype = fake.last["headers"]["Content-Type"]
    assert ctype.startswith("multipart/form-data; boundary=")
    boundary = ctype.split("boundary=")[1]
    body = fake.last["body"]
    assert f"--{boundary}--".encode() in body
    assert b'name="note_id"\r\n\r\n7\r\n' in body
    assert b'name="file"; filename="a.png"' in body and b"Content-Type: image/png" in body and b"PNGDATA" in body


def test_upload_attachment_path_and_validation(client, fake, tmp_path):
    f = tmp_path / "n.txt"
    f.write_text("hello")
    client.upload_attachment(7, f, content_type="text/x-custom")
    assert b'filename="n.txt"' in fake.last["body"] and b"text/x-custom" in fake.last["body"]
    client.upload_attachment(7, str(f))
    assert b"Content-Type: text/plain" in fake.last["body"]
    with pytest.raises(ValueError):
        client.upload_attachment(7, b"x")


def test_multipart_sanitises_filename():
    body, _ = client_mod.encode_multipart({}, {"file": ('a"\r\nb.txt', b"x", "text/plain")})
    assert b'filename="a_b.txt"' in body


def test_download_asset(client, fake):
    fake.push(200, b"\x89PNG", headers={"Content-Type": "image/png",
                                         "Content-Disposition": "inline; filename=\"a.png\"; filename*=UTF-8''a%20b.png"})
    dl = client.download_asset(5, token="tok")
    assert isinstance(dl, Download)
    assert dl.content == b"\x89PNG" and dl.content_type == "image/png" and dl.filename == "a b.png" and dl.count is None
    assert q(fake.last["url"]) == {"id": "5", "token": "tok"}


def test_export_markdown(client, fake):
    fake.push(200, b"PK..", headers={"content-type": "application/zip", "content-disposition": 'attachment; filename="x.zip"',
                                      "X-Export-Count": "3"})
    dl = client.export_markdown(all_notes=True, include_attachments=True)
    assert dl.filename == "x.zip" and dl.count == 3 and dl.content_type == "application/zip"
    assert q(fake.last["url"]) == {"all": "1", "include_attachments": "true"}
    fake.push(200, b"# md")
    dl = client.export_markdown(note_id=2)
    assert dl.content_type == "application/octet-stream" and dl.filename is None and dl.count is None
    assert q(fake.last["url"]) == {"note_id": "2"}


def test_binary_error_raises(client, fake):
    fake.push(404, err(404, "attachment.not_found"))
    with pytest.raises(NotesNotFoundError):
        client.download_asset(1)


def test_import_markdown_file_multipart(client, fake, tmp_path):
    f = tmp_path / "vault.zip"
    f.write_bytes(b"PK")
    client.import_markdown(path=f, notebook_id=3, map_folders_to_notebooks=True)
    body = fake.last["body"]
    assert b'name="notebook_id"\r\n\r\n3' in body and b'name="map_folders_to_notebooks"\r\n\r\n1' in body
    assert b'filename="vault.zip"' in body
    client.import_markdown(path=f, map_folders_to_notebooks=False)
    assert b'name="map_folders_to_notebooks"\r\n\r\n0' in fake.last["body"]
    with pytest.raises(ValueError):
        client.import_markdown()
    with pytest.raises(ValueError):
        client.import_markdown(markdown="x", path=f)


# ------------------------------------------------------------------ companion bridge


def test_companion_poll_ack_reply_use_bearer(client, fake):
    fake.push(200, {"success": True, "messages": [], "next_since_id": 0})
    client.companion_poll(since_id=4, limit=10, poll_key="poll-secret")
    assert path(fake.last["url"]) == "/companion-bridge/api/v1/poll.php"
    assert q(fake.last["url"]) == {"since_id": "4", "limit": "10"}
    assert fake.last["headers"]["Authorization"] == "Bearer poll-secret"
    assert "X-API-Key" not in fake.last["headers"]

    client.companion_ack([1, 2])
    assert path(fake.last["url"]).endswith("/ack.php")
    assert json.loads(fake.last["body"]) == {"ids": [1, 2]}
    assert fake.last["headers"]["Authorization"] == "Bearer nts_key"  # defaults to the client's key

    client.companion_reply("thr", "hello", in_reply_to_id=3, metadata={"k": 1})
    assert path(fake.last["url"]).endswith("/reply.php")
    assert json.loads(fake.last["body"]) == {"thread_id": "thr", "body": "hello", "in_reply_to_id": 3, "metadata": {"k": 1}}


def test_companion_client_direct(fake):
    c = CompanionBridgeClient("https://notes.test", "pk", transport=fake)
    c.health()
    assert path(fake.last["url"]) == "/companion-bridge/api/v1/health.php"
    c.poll()
    assert q(fake.last["url"]) == {"since_id": "0"}
    fake.push(401, err(401, "auth.required"))
    with pytest.raises(NotesAuthError):
        c.poll()
    anon = CompanionBridgeClient("https://notes.test", None, transport=fake)
    anon.health()
    assert "Authorization" not in fake.last["headers"]


# ------------------------------------------------------------------ default transport


class _Resp:
    def __init__(self, status=200, body=b'{"ok": 1}', headers=None):
        self.status, self._body = status, body
        self.headers = headers or {"X-A": "b"}

    def read(self):
        return self._body

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


def test_default_transport_success(monkeypatch):
    seen = {}

    def fake_open(req, timeout):
        seen.update(url=req.full_url, method=req.get_method(), data=req.data, timeout=timeout, hdr=dict(req.header_items()))
        return _Resp()

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", fake_open)
    status, headers, body = client_mod._default_transport("POST", "http://h/x", {"A": "1"}, b"d", 3.0)
    assert (status, headers, body) == (200, {"X-A": "b"}, b'{"ok": 1}')
    assert seen["method"] == "POST" and seen["data"] == b"d" and seen["timeout"] == 3.0


def test_default_transport_http_error_and_failure(monkeypatch):
    import io
    import email.message

    def raise_http(req, timeout):
        hdrs = email.message.Message()
        hdrs["Retry-After"] = "5"
        raise urllib.error.HTTPError(req.full_url, 429, "Too Many", hdrs, io.BytesIO(b"{}"))

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", raise_http)
    status, headers, body = client_mod._default_transport("GET", "http://h/x", {}, None, 1.0)
    assert status == 429 and headers["Retry-After"] == "5" and body == b"{}"

    def raise_url(req, timeout):
        raise urllib.error.URLError("refused")

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", raise_url)
    c = NotesClient("http://h", "k")
    with pytest.raises(NotesApiError) as ei:
        c.health()
    assert ei.value.code == "http.transport" and "refused" in str(ei.value)


# ------------------------------------------------------------------ models / package


def test_models_and_exports():
    assert policy_rank("search_snippets_only") == 1 and policy_rank("full_manage") == 5
    assert policy_rank("nope") == 0
    assert notes_sdk.DEFAULT_POLICY_LEVEL == "inbox_capture"
    assert notes_sdk.POLICY_LEVELS[2] == notes_sdk.DEFAULT_POLICY_LEVEL
    assert "capture" in notes_sdk.PROPOSAL_KINDS
    for name in notes_sdk.__all__:
        assert hasattr(notes_sdk, name)
    from notes_sdk.models import POLICY_ACTION_MIN_LEVEL, POLICY_LEVELS
    assert set(POLICY_ACTION_MIN_LEVEL.values()) <= set(POLICY_LEVELS)


def test_exception_defaults():
    e = NotesApiError()
    assert str(e) == "" and e.details == {} and e.response == {}
    e = NotesApiError("m", details="x", response=[1])
    assert e.details == {} and e.response == {}
