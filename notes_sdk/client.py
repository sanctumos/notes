"""Standard-library HTTP client for the Sanctum Notes API (``public/api/*.php``).

Every JSON method returns the decoded envelope (``{"success": true, <payload keys>, "data": {...}}``).
Binary endpoints (:meth:`NotesClient.download_asset`, :meth:`NotesClient.export_markdown`) return a
:class:`~notes_sdk.models.Download`. No third-party packages are required.
"""

from __future__ import annotations

import json
import mimetypes
import os
import urllib.error
import urllib.parse
import urllib.request
import uuid
from typing import Any, Callable, Dict, Iterable, List, Mapping, Optional, Sequence, Tuple, Union

from .exceptions import (
    NotesApiError,
    NotesAuthError,
    NotesBulkCaptureOnlyError,
    NotesNotFoundError,
    NotesPolicyDeniedError,
    NotesRateLimitError,
    NotesVersionConflictError,
)
from .models import JSON, Download

#: transport(method, url, headers, body, timeout) -> (status, response_headers, response_body)
Transport = Callable[[str, str, Dict[str, str], Optional[bytes], float], Tuple[int, Dict[str, str], bytes]]


def _default_transport(method: str, url: str, headers: Dict[str, str], body: Optional[bytes], timeout: float):
    req = urllib.request.Request(url, data=body, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:  # noqa: S310 - caller-provided http(s) base_url
            return resp.status, dict(resp.headers.items()), resp.read()
    except urllib.error.HTTPError as exc:
        return exc.code, dict(exc.headers.items()), exc.read()
    except (urllib.error.URLError, OSError, ValueError) as exc:
        raise NotesApiError(f"Request failed: {exc}", code="http.transport") from exc


def _compact(**fields: Any) -> JSON:
    """Drop ``None`` values so the server applies its own defaults."""
    return {k: v for k, v in fields.items() if v is not None}


def _query_value(value: Any) -> str:
    if isinstance(value, bool):
        return "true" if value else "false"
    if isinstance(value, (list, tuple, set)):
        return ",".join(str(v) for v in value)
    return str(value)


def _header(headers: Mapping[str, str], name: str) -> Optional[str]:
    lname = name.lower()
    for key, value in headers.items():
        if key.lower() == lname:
            return value
    return None


def raise_for_error(status: int, headers: Mapping[str, str], raw: bytes) -> None:
    """Map an error response onto the SDK exception hierarchy."""
    try:
        body = json.loads(raw.decode("utf-8")) if raw else None
    except (ValueError, UnicodeDecodeError):
        body = None
    if not isinstance(body, dict):
        text = raw.decode("utf-8", "replace").strip()[:200] if raw else ""
        raise NotesApiError(text or f"HTTP {status}", status_code=status, code="http.error")
    obj = body.get("error_object") if isinstance(body.get("error_object"), dict) else {}
    message = str(body.get("error") or obj.get("message") or f"HTTP {status}")
    code = obj.get("code")
    details = obj.get("details") if isinstance(obj.get("details"), dict) else {}
    common: Dict[str, Any] = dict(status_code=status, code=code, details=details, response=body)
    if status == 401:
        raise NotesAuthError(message, **common)
    if status == 403:
        raise NotesPolicyDeniedError(message, **common)
    if status == 404:
        raise NotesNotFoundError(message, **common)
    if status == 409 and (code == "note.version_conflict" or "current_note" in body):
        live = body.get("current_note")
        raise NotesVersionConflictError(message, live_note=live if isinstance(live, dict) else None, **common)
    if status == 422 and code == "bulk_capture_only":
        raise NotesBulkCaptureOnlyError(message, **common)
    if status == 429:
        retry = _header(headers, "Retry-After")
        if retry is None:
            retry = details.get("retry_after")
        try:
            retry_after: Optional[int] = int(retry) if retry is not None else None
        except (TypeError, ValueError):
            retry_after = None
        raise NotesRateLimitError(message, retry_after=retry_after, **common)
    raise NotesApiError(message, **common)


def encode_multipart(
    fields: Mapping[str, Any], files: Mapping[str, Tuple[str, bytes, str]]
) -> Tuple[bytes, str]:
    """Build a ``multipart/form-data`` body. ``files`` maps field -> (filename, bytes, content_type)."""
    boundary = "notes-sdk-" + uuid.uuid4().hex
    out: List[bytes] = []
    for name, value in fields.items():
        out.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode("utf-8")
        )
    for name, (filename, content, ctype) in files.items():
        safe = filename.replace('"', "_").replace("\r", "").replace("\n", "")
        out.append(
            (
                f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{safe}"\r\n'
                f"Content-Type: {ctype}\r\n\r\n"
            ).encode("utf-8")
            + content
            + b"\r\n"
        )
    out.append(f"--{boundary}--\r\n".encode("utf-8"))
    return b"".join(out), f"multipart/form-data; boundary={boundary}"


class _Base:
    """Shared transport plumbing."""

    def __init__(
        self,
        base_url: str,
        api_key: Optional[str] = None,
        timeout: float = 30.0,
        transport: Optional[Transport] = None,
    ) -> None:
        self.base_url = base_url.rstrip("/")
        self.api_key = api_key
        self.timeout = timeout
        self._transport: Transport = transport or _default_transport

    def _auth_headers(self) -> Dict[str, str]:
        return {"X-API-Key": self.api_key} if self.api_key else {}

    def _url(self, path: str, params: Optional[Mapping[str, Any]] = None) -> str:
        url = f"{self.base_url}/{path.lstrip('/')}"
        query = [(k, _query_value(v)) for k, v in (params or {}).items() if v is not None]
        return url + ("?" + urllib.parse.urlencode(query) if query else "")

    def _send(
        self,
        method: str,
        path: str,
        params: Optional[Mapping[str, Any]] = None,
        data: Optional[Mapping[str, Any]] = None,
        raw_body: Optional[bytes] = None,
        content_type: Optional[str] = None,
    ) -> Tuple[int, Dict[str, str], bytes]:
        headers = {"Accept": "application/json", **self._auth_headers()}
        body = raw_body
        if data is not None:
            body = json.dumps(data).encode("utf-8")
            content_type = "application/json"
        if content_type:
            headers["Content-Type"] = content_type
        status, resp_headers, payload = self._transport(method, self._url(path, params), headers, body, self.timeout)
        if status >= 400:
            raise_for_error(status, resp_headers, payload)
        return status, resp_headers, payload

    def _request(self, method: str, path: str, params=None, data=None, **kw: Any) -> JSON:
        status, _headers, payload = self._send(method, path, params, data, **kw)
        try:
            body = json.loads(payload.decode("utf-8"))
        except (ValueError, UnicodeDecodeError):
            raise NotesApiError("Response was not valid JSON", status_code=status, code="http.invalid_json") from None
        if not isinstance(body, dict):
            raise NotesApiError("Unexpected JSON response shape", status_code=status, code="http.invalid_json")
        return body

    def _get(self, path: str, **params: Any) -> JSON:
        return self._request("GET", path, params=params)

    def _post(self, path: str, **fields: Any) -> JSON:
        return self._request("POST", path, data=_compact(**fields))


class NotesClient(_Base):
    """Client for a Sanctum Notes server.

    Args:
        base_url: Server root, e.g. ``https://notes.example.com`` (the SDK appends ``/api/<endpoint>.php``).
        api_key: Sent as ``X-API-Key``.
        timeout: Per-request timeout in seconds.
        transport: Optional callable replacing the urllib transport (used by tests).
    """

    def __init__(
        self,
        base_url: str,
        api_key: Optional[str] = None,
        timeout: float = 30.0,
        transport: Optional[Transport] = None,
    ) -> None:
        super().__init__(base_url, api_key, timeout, transport)

    def _api(self, endpoint: str) -> str:
        return f"api/{endpoint}"

    def _aget(self, endpoint: str, **params: Any) -> JSON:
        return self._get(self._api(endpoint), **params)

    def _apost(self, endpoint: str, **fields: Any) -> JSON:
        return self._post(self._api(endpoint), **fields)

    # ------------------------------------------------------------------ health & auth

    def health(self) -> JSON:
        """GET health.php (no auth needed). Not enveloped: ``{"status": "ok", "db_ok": true, ...}``."""
        return self._aget("health.php")

    def me(self) -> JSON:
        """Identity of the calling key: ``{"agent_user_id", "policy", "checks", ...}`` via check-agent-policy.php.

        ``session-me.php`` only serves browser sessions, so the SDK resolves API-key identity from the policy check.
        """
        return self._aget("check-agent-policy.php")

    # ------------------------------------------------------------------ users & keys (admin helpers)

    def list_users(self, account_type: Optional[str] = None, include_disabled: Optional[bool] = None) -> JSON:
        return self._aget("list-users.php", account_type=account_type, include_disabled=include_disabled)

    def create_user(
        self,
        username: str,
        email: str,
        password: Optional[str] = None,
        role: Optional[str] = None,
        account_type: Optional[str] = None,
        **extra: Any,
    ) -> JSON:
        return self._apost(
            "create-user.php", username=username, email=email, password=password, role=role,
            account_type=account_type, **extra,
        )

    def create_api_key(self, name: str, user_id: Optional[int] = None, scopes: Optional[List[str]] = None) -> JSON:
        """The plaintext key is returned once in ``api_key.api_key``."""
        return self._apost("create-api-key.php", name=name, user_id=user_id, scopes=scopes)

    def list_api_keys(self, user_id: Optional[int] = None) -> JSON:
        return self._aget("list-api-keys.php", user_id=user_id)

    # ------------------------------------------------------------------ notebooks

    def list_notebooks(self, include_archived: Optional[bool] = None, owner_user_id: Optional[int] = None,
                       all_users: bool = False) -> JSON:
        return self._aget("list-notebooks.php", include_archived=include_archived,
                          owner_user_id=owner_user_id, all=1 if all_users else None)

    def create_notebook(self, name: str, **fields: Any) -> JSON:
        """Extra fields (``color``, ``description`` ...) are passed through."""
        return self._apost("create-notebook.php", name=name, **fields)

    def update_notebook(self, notebook_id: int, **fields: Any) -> JSON:
        return self._apost("update-notebook.php", id=notebook_id, **fields)

    def archive_notebook(self, notebook_id: int, archived: bool = True) -> JSON:
        return self._apost("archive-notebook.php", id=notebook_id, archived=archived)

    def delete_notebook(self, notebook_id: int) -> JSON:
        """Notes has no hard-delete for notebooks: this archives it (reversible via ``archive_notebook(id, False)``)."""
        return self.archive_notebook(notebook_id, True)

    # ------------------------------------------------------------------ notes & revisions

    def list_notes(self, notebook_id: Optional[int] = None, note_type: Optional[str] = None,
                   pinned: Optional[bool] = None, archived: Optional[Union[bool, str]] = None,
                   trashed: Optional[Union[bool, str]] = None, source_type: Optional[str] = None,
                   limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        return self._aget("list-notes.php", notebook_id=notebook_id, note_type=note_type, pinned=pinned,
                          archived=archived, trashed=trashed, source_type=source_type, limit=limit, offset=offset)

    def get_note(self, note_id: int) -> JSON:
        return self._aget("get-note.php", id=note_id)

    def create_note(self, title: str, body_md: str = "", notebook_id: Optional[int] = None,
                    tags: Optional[List[str]] = None, **fields: Any) -> JSON:
        return self._apost("create-note.php", title=title, body_md=body_md, notebook_id=notebook_id,
                           tags=tags, **fields)

    def update_note(self, note_id: int, expected_version: Optional[int] = None, **fields: Any) -> JSON:
        """Pass ``expected_version`` for optimistic locking; a mismatch raises :class:`NotesVersionConflictError`."""
        return self._apost("update-note.php", id=note_id, expected_version=expected_version, **fields)

    def append_note(self, note_id: int, text: str, expected_version: Optional[int] = None,
                    change_summary: Optional[str] = "Appended text") -> JSON:
        """Append ``text`` (blank-line separated) as a new version.

        There is no dedicated endpoint, so this reads the note and writes back with ``expected_version``
        (defaulting to the version just read) - a concurrent edit raises :class:`NotesVersionConflictError`.
        """
        if not text or not text.strip():
            raise ValueError("text is required")
        note = self.get_note(note_id)["note"]
        body = note.get("body_md") or ""
        new_body = text if body == "" else body.rstrip("\n") + "\n\n" + text
        version = expected_version if expected_version is not None else note.get("version")
        return self.update_note(note_id, expected_version=version, body_md=new_body, change_summary=change_summary)

    def delete_note(self, note_id: int, forever: bool = False) -> JSON:
        """Moves to trash (reversible with :meth:`restore_note`); ``forever=True`` hard-deletes."""
        return self._apost("delete-note.php", id=note_id, forever=True if forever else None)

    def restore_note(self, note_id: int) -> JSON:
        return self._apost("restore-note.php", id=note_id)

    def list_revisions(self, note_id: int, include_body: Optional[bool] = None, limit: Optional[int] = None,
                       offset: Optional[int] = None) -> JSON:
        return self._aget("list-note-revisions.php", note_id=note_id, include_body=include_body,
                          limit=limit, offset=offset)

    def get_revision(self, note_id: int, version: int) -> JSON:
        """One revision (with body). Resolved from the revision list - there is no single-revision endpoint."""
        for rev in self.list_revisions(note_id, include_body=True, limit=200).get("revisions", []):
            if int(rev.get("version", -1)) == int(version):
                return {"success": True, "revision": rev, "data": {"revision": rev}}
        raise NotesNotFoundError(f"Revision {version} not found.", status_code=404, code="revision.not_found")

    def restore_revision(self, note_id: int, version: int, expected_version: Optional[int] = None) -> JSON:
        return self._apost("restore-note-revision.php", note_id=note_id, version=version,
                           expected_version=expected_version)

    def diff_revisions(self, note_id: int, from_version: Optional[int] = None,
                       to_version: Optional[int] = None) -> JSON:
        return self._aget("diff-note-revisions.php", note_id=note_id, from_version=from_version,
                          to_version=to_version)

    # ------------------------------------------------------------------ daily notes & templates

    def get_daily_note(self, date: Optional[str] = None, create: bool = False, tz: Optional[str] = None) -> JSON:
        return self._aget("daily-note.php", date=date, create=True if create else None, tz=tz)

    def append_daily_note(self, content: str, date: Optional[str] = None, with_timestamp: Optional[bool] = None,
                          source_type: Optional[str] = None, source_ref: Optional[str] = None,
                          source_url: Optional[str] = None) -> JSON:
        return self._apost("daily-append.php", content=content, date=date, with_timestamp=with_timestamp,
                           source_type=source_type, source_ref=source_ref, source_url=source_url)

    def list_daily_notes(self, month: Optional[str] = None, date_from: Optional[str] = None,
                         date_to: Optional[str] = None, limit: Optional[int] = None) -> JSON:
        return self._aget("list-daily-notes.php", month=month, **{"from": date_from, "to": date_to}, limit=limit)

    def list_templates(self) -> JSON:
        return self._aget("list-templates.php")

    def create_template(self, name: str, body_md: str, **fields: Any) -> JSON:
        return self._apost("create-template.php", name=name, body_md=body_md, **fields)

    def update_template(self, template_id: int, **fields: Any) -> JSON:
        return self._apost("update-template.php", id=template_id, **fields)

    def delete_template(self, template_id: int) -> JSON:
        return self._apost("delete-template.php", id=template_id)

    def apply_template(self, template_id: int, title: Optional[str] = None, notebook_id: Optional[int] = None,
                       vars: Optional[Dict[str, Any]] = None) -> JSON:
        return self._apost("apply-template.php", template_id=template_id, title=title, notebook_id=notebook_id,
                           vars=vars)

    # ------------------------------------------------------------------ search, links & tags

    def search(self, q: str, notebook: Optional[Union[int, str]] = None, tag: Optional[str] = None,
               type: Optional[str] = None, source: Optional[str] = None, pinned: Optional[bool] = None,
               limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        return self._aget("search.php", q=q, notebook=notebook, tag=tag, type=type, source=source,
                          pinned=pinned, limit=limit, offset=offset)

    def backlinks(self, note_id: int) -> JSON:
        return self._aget("backlinks.php", note_id=note_id)

    def list_tags(self) -> JSON:
        return self._aget("list-tags.php")

    def graph_summary(self) -> JSON:
        return self._aget("graph-summary.php")

    # ------------------------------------------------------------------ agent policies

    def list_agent_policies(self, agent_user_id: Optional[int] = None) -> JSON:
        return self._aget("list-agent-policies.php", agent_user_id=agent_user_id)

    def set_agent_policy(self, agent_user_id: int, level: str, notebook_id: Optional[int] = None,
                         max_captures_per_hour: Optional[int] = None,
                         allow_public_share: Optional[bool] = None) -> JSON:
        """Admin only. ``notebook_id`` creates a per-notebook override; omit for the global row."""
        return self._apost("set-agent-policy.php", agent_user_id=agent_user_id, level=level,
                           notebook_id=notebook_id, max_captures_per_hour=max_captures_per_hour,
                           allow_public_share=allow_public_share)

    def delete_agent_policy(self, policy_id: int) -> JSON:
        return self._apost("delete-agent-policy.php", id=policy_id)

    def check_agent_policy(self, action: Optional[str] = None, agent_user_id: Optional[int] = None,
                           notebook_id: Optional[int] = None) -> JSON:
        return self._aget("check-agent-policy.php", action=action, agent_user_id=agent_user_id,
                          notebook_id=notebook_id)

    # ------------------------------------------------------------------ inbox & proposals

    def inbox_count(self) -> JSON:
        return self._aget("inbox-count.php")

    def inbox_capture(self, body_md: str, title: Optional[str] = None, tags: Optional[List[str]] = None,
                      source_url: Optional[str] = None, source_label: Optional[str] = None,
                      rationale: Optional[str] = None, target_notebook_id: Optional[int] = None) -> JSON:
        return self._apost("inbox-capture.php", title=title, body_md=body_md, tags=tags, source_url=source_url,
                           source_label=source_label, rationale=rationale, target_notebook_id=target_notebook_id)

    def create_proposal(self, kind: str, target_note_id: Optional[int] = None, **fields: Any) -> JSON:
        """``kind``: ``capture`` | ``append`` | ``patch`` | ``summarize``."""
        return self._apost("create-proposal.php", kind=kind, target_note_id=target_note_id, **fields)

    def list_proposals(self, status: Optional[str] = None, kind: Optional[str] = None,
                       agent_user_id: Optional[int] = None, target_note_id: Optional[int] = None,
                       limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        return self._aget("list-proposals.php", status=status, kind=kind, agent_user_id=agent_user_id,
                          target_note_id=target_note_id, limit=limit, offset=offset)

    def get_proposal(self, proposal_id: int) -> JSON:
        return self._aget("get-proposal.php", id=proposal_id)

    def accept_proposal(self, proposal_id: int, **overrides: Any) -> JSON:
        """Human only. Overrides: ``title``, ``body_md``, ``notebook_id``, ``review_note``, ``expected_version``, ``force``."""
        return self._apost("accept-proposal.php", id=proposal_id, **overrides)

    def dismiss_proposal(self, proposal_id: int, note: Optional[str] = None) -> JSON:
        return self._apost("dismiss-proposal.php", id=proposal_id, note=note)

    def bulk_dismiss_captures(self, ids: Sequence[int]) -> JSON:
        """Human only. Pending ``capture`` proposals only; anything else raises :class:`NotesBulkCaptureOnlyError`
        and nothing is dismissed."""
        return self._request("POST", self._api("bulk-dismiss-captures.php"), data={"ids": list(ids)})

    # ------------------------------------------------------------------ outbox & webhooks

    def list_outbox(self, since_id: Optional[int] = None, status: Optional[str] = None,
                    event_type: Optional[str] = None, limit: Optional[int] = None) -> JSON:
        return self._aget("list-outbox.php", since_id=since_id, status=status, event_type=event_type, limit=limit)

    def ack_outbox(self, event_id: int) -> JSON:
        return self._apost("ack-outbox.php", id=event_id)

    def list_webhooks(self) -> JSON:
        return self._aget("list-webhooks.php")

    def create_webhook(self, url: str, events: Optional[List[str]] = None, **fields: Any) -> JSON:
        """The signing secret is returned once."""
        return self._apost("create-webhook.php", url=url, events=events, **fields)

    def update_webhook(self, webhook_id: int, **fields: Any) -> JSON:
        return self._apost("update-webhook.php", id=webhook_id, **fields)

    def delete_webhook(self, webhook_id: int) -> JSON:
        return self._apost("delete-webhook.php", id=webhook_id)

    # ------------------------------------------------------------------ attachments, import/export, sharing

    def upload_attachment(self, note_id: int, file: Union[str, "os.PathLike[str]", bytes],
                          filename: Optional[str] = None, content_type: Optional[str] = None) -> JSON:
        """Multipart upload. ``file`` is a path or raw bytes (then ``filename`` is required)."""
        if isinstance(file, (bytes, bytearray)):
            if not filename:
                raise ValueError("filename is required when uploading raw bytes")
            content = bytes(file)
        else:
            path = os.fspath(file)
            with open(path, "rb") as fh:
                content = fh.read()
            filename = filename or os.path.basename(path)
        ctype = content_type or mimetypes.guess_type(filename)[0] or "application/octet-stream"
        body, header = encode_multipart({"note_id": note_id}, {"file": (filename, content, ctype)})
        return self._request("POST", self._api("upload-attachment.php"), raw_body=body, content_type=header)

    def list_attachments(self, note_id: int) -> JSON:
        return self._aget("list-attachments.php", note_id=note_id)

    def _binary(self, endpoint: str, **params: Any) -> Download:
        _status, headers, payload = self._send("GET", self._api(endpoint), params=params)
        disp = _header(headers, "Content-Disposition") or ""
        name = None
        if "filename*=UTF-8''" in disp:
            name = urllib.parse.unquote(disp.split("filename*=UTF-8''", 1)[1].split(";")[0])
        elif 'filename="' in disp:
            name = disp.split('filename="', 1)[1].split('"', 1)[0]
        count = _header(headers, "X-Export-Count")
        return Download(
            content=payload,
            content_type=_header(headers, "Content-Type") or "application/octet-stream",
            filename=name,
            count=int(count) if count and count.isdigit() else None,
        )

    def download_asset(self, attachment_id: int, token: Optional[str] = None) -> Download:
        """``token`` is a share token (lets an unauthenticated caller fetch assets of a shared note)."""
        return self._binary("get-asset.php", id=attachment_id, token=token)

    def delete_attachment(self, attachment_id: int) -> JSON:
        return self._apost("delete-attachment.php", id=attachment_id)

    def import_markdown(self, markdown: Optional[str] = None, title: Optional[str] = None,
                        notebook_id: Optional[int] = None, path: Optional[Union[str, "os.PathLike[str]"]] = None,
                        map_folders_to_notebooks: Optional[bool] = None) -> JSON:
        """Import a Markdown string (JSON) or a ``.md`` / ``.zip`` file at ``path`` (multipart)."""
        if (markdown is None) == (path is None):
            raise ValueError("provide exactly one of markdown= or path=")
        if path is not None:
            p = os.fspath(path)
            with open(p, "rb") as fh:
                content = fh.read()
            fields: Dict[str, Any] = {}
            if notebook_id is not None:
                fields["notebook_id"] = notebook_id
            if map_folders_to_notebooks is not None:
                fields["map_folders_to_notebooks"] = "1" if map_folders_to_notebooks else "0"
            ctype = mimetypes.guess_type(p)[0] or "application/octet-stream"
            body, header = encode_multipart(fields, {"file": (os.path.basename(p), content, ctype)})
            return self._request("POST", self._api("import-markdown.php"), raw_body=body, content_type=header)
        return self._apost("import-markdown.php", markdown=markdown, title=title, notebook_id=notebook_id,
                           map_folders_to_notebooks=map_folders_to_notebooks)

    def export_markdown(self, note_id: Optional[int] = None, notebook_id: Optional[int] = None,
                        all_notes: bool = False, format: Optional[str] = None,
                        include_attachments: Optional[bool] = None) -> Download:
        """Markdown (single note) or ``.zip`` (notebook / all) export."""
        return self._binary("export-markdown.php", note_id=note_id, notebook_id=notebook_id,
                            all=1 if all_notes else None, format=format, include_attachments=include_attachments)

    def share_note(self, note_id: int, expires_in_hours: Optional[int] = None, expires_at: Optional[str] = None,
                   allow_md: Optional[bool] = None) -> JSON:
        return self._apost("share-note.php", note_id=note_id, expires_in_hours=expires_in_hours,
                           expires_at=expires_at, allow_md=allow_md)

    def revoke_share(self, note_id: int) -> JSON:
        return self._apost("revoke-share.php", note_id=note_id)

    def list_shares(self) -> JSON:
        return self._aget("list-shares.php")

    # ------------------------------------------------------------------ companion bridge

    def companion(self, poll_key: Optional[str] = None) -> "CompanionBridgeClient":
        """A :class:`CompanionBridgeClient` on the same server, using ``poll_key`` (default: this client's key)."""
        return CompanionBridgeClient(self.base_url, poll_key or self.api_key, self.timeout, self._transport)

    def companion_poll(self, since_id: int = 0, limit: Optional[int] = None,
                       poll_key: Optional[str] = None) -> JSON:
        return self.companion(poll_key).poll(since_id, limit)

    def companion_ack(self, ids: Sequence[int], poll_key: Optional[str] = None) -> JSON:
        return self.companion(poll_key).ack(ids)

    def companion_reply(self, thread_id: str, body: str, in_reply_to_id: Optional[int] = None,
                        metadata: Optional[Dict[str, Any]] = None, poll_key: Optional[str] = None) -> JSON:
        return self.companion(poll_key).reply(thread_id, body, in_reply_to_id, metadata)


class CompanionBridgeClient(_Base):
    """Client for ``/companion-bridge/api/v1`` (the "Ask Archivist" pull bridge).

    Authenticates with ``Authorization: Bearer <poll key>`` (``NOTES_COMPANION_POLL_KEY`` or a hidden
    companion-bridge agent key). The bridge never calls out: the companion polls, acks and replies.
    """

    PREFIX = "companion-bridge/api/v1"

    def _auth_headers(self) -> Dict[str, str]:
        return {"Authorization": f"Bearer {self.api_key}"} if self.api_key else {}

    def _v1(self, name: str) -> str:
        return f"{self.PREFIX}/{name}.php"

    def health(self) -> JSON:
        return self._get(self._v1("health"))

    def poll(self, since_id: int = 0, limit: Optional[int] = None) -> JSON:
        """Pending inbound messages: ``{"messages": [...], "next_since_id": n}``."""
        return self._get(self._v1("poll"), since_id=since_id, limit=limit)

    def ack(self, ids: Sequence[int]) -> JSON:
        return self._request("POST", self._v1("ack"), data={"ids": list(ids)})

    def reply(self, thread_id: str, body: str, in_reply_to_id: Optional[int] = None,
              metadata: Optional[Dict[str, Any]] = None) -> JSON:
        return self._post(self._v1("reply"), thread_id=thread_id, body=body, in_reply_to_id=in_reply_to_id,
                          metadata=metadata)
