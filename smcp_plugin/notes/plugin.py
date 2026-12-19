#!/usr/bin/env python3
"""Notes SMCP plugin: MCP tools (``notes__<command>``) on top of :class:`notes_sdk.NotesClient`.

* :func:`get_tools` lists tool definitions (MCP ``name`` / ``description`` / ``inputSchema``) for a profile.
* :func:`call_tool` dispatches one tool and *always* returns a JSON-serialisable dict:
  ``{"status": "success", ...API payload}`` or ``{"status": "error", "error": "<human readable>", "error_type": ...}``.
* The active profile comes from ``profile=``, else the ``NOTES_TOOL_PROFILE`` env var, else ``notes_capture``.

Configuration (env): ``NOTES_API_BASE_URL`` (or ``NOTES_BASE_URL``), ``NOTES_SMCP_API_KEY`` (or ``NOTES_API_KEY``),
``NOTES_TOOL_PROFILE``.

CLI::

    python -m smcp_plugin.notes.plugin --describe [--profile notes_reader]
    python -m smcp_plugin.notes.plugin call notes__search '{"q": "ledger"}'
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import sys
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Tuple

_ROOT = Path(__file__).resolve().parents[2]
if str(_ROOT) not in sys.path:  # allow running the file directly
    sys.path.insert(0, str(_ROOT))

from notes_sdk import (  # noqa: E402
    NotesApiError,
    NotesAuthError,
    NotesBulkCaptureOnlyError,
    NotesClient,
    NotesNotFoundError,
    NotesPolicyDeniedError,
    NotesRateLimitError,
    NotesVersionConflictError,
)

from . import __version__ as PLUGIN_VERSION  # noqa: E402
from . import tool_profiles  # noqa: E402

DEFAULT_BASE_URL = "http://127.0.0.1:8080"
API_KEY_ENV_VARS = ("NOTES_SMCP_API_KEY", "NOTES_API_KEY")
BASE_URL_ENV_VARS = ("NOTES_API_BASE_URL", "NOTES_BASE_URL")
PREFIX = tool_profiles.PREFIX

Json = Dict[str, Any]


class ToolError(Exception):
    """Bad tool call (unknown tool, hidden by profile, bad arguments, missing configuration)."""

    def __init__(self, message: str, error_type: str = "invalid_arguments") -> None:
        super().__init__(message)
        self.error_type = error_type


# --------------------------------------------------------------------------- tool table


@dataclass(frozen=True)
class Param:
    name: str
    type: str = "string"  # string | integer | boolean | array | object
    required: bool = False
    description: str = ""
    enum: Optional[Tuple[str, ...]] = None


@dataclass(frozen=True)
class Tool:
    name: str  # without prefix
    description: str
    params: Tuple[Param, ...] = ()
    method: Optional[str] = None  # NotesClient method; default = name with '-' -> '_'
    handler: Optional[Callable[[NotesClient, Json], Json]] = field(default=None, compare=False)

    @property
    def full_name(self) -> str:
        return PREFIX + self.name

    def schema(self) -> Json:
        props: Json = {}
        for p in self.params:
            prop: Json = {"type": p.type}
            if p.type == "array":
                prop["items"] = {"type": "integer" if p.name == "ids" else "string"}
            if p.description:
                prop["description"] = p.description
            if p.enum:
                prop["enum"] = list(p.enum)
            props[p.name] = prop
        schema: Json = {"type": "object", "properties": props, "additionalProperties": False}
        required = [p.name for p in self.params if p.required]
        if required:
            schema["required"] = required
        return schema


def _p(name: str, type: str = "string", required: bool = False, description: str = "", enum=None) -> Param:
    return Param(name, type, required, description, tuple(enum) if enum else None)


NOTE_ID = _p("note_id", "integer", True, "Note id")
ID = _p("id", "integer", True)
LIMIT = _p("limit", "integer", description="Max rows")
OFFSET = _p("offset", "integer", description="Rows to skip")
KINDS = ("capture", "append", "patch", "summarize")


def _b64(data: bytes) -> str:
    return base64.b64encode(data).decode("ascii")


def _upload_attachment(c: NotesClient, a: Json) -> Json:
    if a.get("path"):
        return c.upload_attachment(a["note_id"], a["path"], filename=a.get("filename"))
    if a.get("content_base64"):
        if not a.get("filename"):
            raise ToolError("filename is required with content_base64")
        try:
            raw = base64.b64decode(a["content_base64"], validate=True)
        except ValueError:
            raise ToolError("content_base64 is not valid base64") from None
        return c.upload_attachment(a["note_id"], raw, filename=a["filename"])
    raise ToolError("provide path or content_base64 (+ filename)")


def _download(dl: Any) -> Json:
    out: Json = {"success": True, "content_type": dl.content_type, "filename": dl.filename,
                 "count": dl.count, "size": len(dl.content)}
    if dl.content_type.startswith("text/"):
        try:
            out["content_text"] = dl.content.decode("utf-8")
            return out
        except UnicodeDecodeError:
            pass
    out["content_base64"] = _b64(dl.content)
    return out


def _download_asset(c: NotesClient, a: Json) -> Json:
    return _download(c.download_asset(a["id"], token=a.get("token")))


def _export_markdown(c: NotesClient, a: Json) -> Json:
    return _download(c.export_markdown(
        note_id=a.get("note_id"), notebook_id=a.get("notebook_id"), all_notes=bool(a.get("all")),
        format=a.get("format"), include_attachments=a.get("include_attachments")))


def _whoami(c: NotesClient, a: Json) -> Json:
    return c.me()


def _update_note(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    note_id = a.pop("id")
    return c.update_note(note_id, expected_version=a.pop("expected_version", None), **a)


def _update_notebook(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.update_notebook(a.pop("id"), **a)


def _update_template(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.update_template(a.pop("id"), **a)


def _update_webhook(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.update_webhook(a.pop("id"), **a)


def _accept_proposal(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.accept_proposal(a.pop("id"), **a)


def _create_proposal(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.create_proposal(a.pop("kind"), a.pop("target_note_id", None), **a)


def _create_notebook(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.create_notebook(a.pop("name"), **a)


def _create_template(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.create_template(a.pop("name"), a.pop("body_md"), **a)


def _create_webhook(c: NotesClient, a: Json) -> Json:
    a = dict(a)
    return c.create_webhook(a.pop("url"), a.pop("events", None), **a)


def _list_daily(c: NotesClient, a: Json) -> Json:
    return c.list_daily_notes(month=a.get("month"), date_from=a.get("from"), date_to=a.get("to"), limit=a.get("limit"))


TOOLS: Tuple[Tool, ...] = (
    # ---- search profile
    Tool("search", "Full-text search; returns titles, tags and short snippets (never full bodies under search_snippets_only).",
         (_p("q", required=True, description="Query"), _p("notebook"), _p("tag"), _p("type"), _p("source"),
          _p("pinned", "boolean"), LIMIT, OFFSET)),
    Tool("list-tags", "List all tags with counts."),
    Tool("graph-summary", "Link graph summary: node/edge counts, hubs, orphans."),
    # ---- reader
    Tool("list-notebooks", "List notebooks.", (_p("include_archived", "boolean"),)),
    Tool("list-notes", "List notes (metadata, pinned first).",
         (_p("notebook_id", "integer"), _p("note_type"), _p("pinned", "boolean"), _p("source_type"), LIMIT, OFFSET)),
    Tool("get-note", "Read one note in full (body_md, version, tags).", (NOTE_ID,)),
    Tool("backlinks", "Notes that link to a note, plus its outgoing links.", (NOTE_ID,)),
    Tool("list-revisions", "Revision history of a note.", (NOTE_ID, _p("include_body", "boolean"), LIMIT, OFFSET)),
    Tool("get-revision", "One revision of a note, with body.", (NOTE_ID, _p("version", "integer", True))),
    Tool("get-daily-note", "The daily note for a date (default today).",
         (_p("date", description="YYYY-MM-DD"), _p("create", "boolean", description="Create it when missing"))),
    Tool("list-daily-notes", "Daily notes in a month or range.",
         (_p("month", description="YYYY-MM"), _p("from"), _p("to"), LIMIT), handler=_list_daily),
    Tool("list-templates", "List note templates."),
    # ---- capture
    Tool("inbox-capture", "Send a clipping to the human's Inbox for triage (never edits a note).",
         (_p("body_md", required=True), _p("title"), _p("tags", "array"), _p("source_url"), _p("source_label"),
          _p("rationale"), _p("target_notebook_id", "integer"))),
    Tool("create-proposal", "Propose a change to the Inbox (capture | append | patch | summarize); a human accepts or dismisses.",
         (_p("kind", required=True, enum=KINDS), _p("target_note_id", "integer"), _p("title"), _p("body_md"),
          _p("rationale"), _p("expected_version", "integer")), handler=_create_proposal),
    Tool("list-proposals", "List Inbox proposals.",
         (_p("status", enum=("pending", "accepted", "dismissed", "withdrawn")), _p("kind", enum=KINDS),
          _p("target_note_id", "integer"), LIMIT, OFFSET)),
    Tool("inbox-count", "Pending Inbox count, split into captures and edits."),
    # ---- writer
    Tool("create-note", "Create a note.",
         (_p("title", required=True), _p("body_md"), _p("notebook_id", "integer"), _p("tags", "array"))),
    Tool("append-note", "Append text to a note (new version; optimistic lock via expected_version).",
         (NOTE_ID, _p("text", required=True), _p("expected_version", "integer"))),
    Tool("append-daily-note", "Quick-append to today's (or a date's) daily note.",
         (_p("content", required=True), _p("date"), _p("with_timestamp", "boolean"))),
    Tool("apply-template", "Create a note from a template.",
         (_p("template_id", "integer", True), _p("title"), _p("notebook_id", "integer"), _p("vars", "object"))),
    Tool("upload-attachment", "Attach a file (local path, or content_base64 + filename) to a note.",
         (NOTE_ID, _p("path"), _p("content_base64"), _p("filename")), handler=_upload_attachment),
    # ---- companion lane
    Tool("check-agent-policy", "Ask whether an action is allowed under the effective agent policy.",
         (_p("action"), _p("agent_user_id", "integer"), _p("notebook_id", "integer"))),
    Tool("diff-revisions", "Unified diff between two revisions of a note.",
         (NOTE_ID, _p("from_version", "integer"), _p("to_version", "integer"))),
    # ---- admin
    Tool("update-note", "Edit a note in place (versioned; pass expected_version to avoid lost updates).",
         (ID, _p("expected_version", "integer"), _p("title"), _p("body_md"), _p("notebook_id", "integer"),
          _p("tags", "array"), _p("pinned", "boolean"), _p("change_summary")), handler=_update_note),
    Tool("delete-note", "Move a note to the trash (forever=true hard-deletes).", (NOTE_ID, _p("forever", "boolean")),
         handler=lambda c, a: c.delete_note(a["note_id"], forever=bool(a.get("forever")))),
    Tool("restore-note", "Restore a trashed note.", (NOTE_ID,)),
    Tool("restore-revision", "Restore a note to an earlier revision (creates a new version).",
         (NOTE_ID, _p("version", "integer", True), _p("expected_version", "integer"))),
    Tool("get-proposal", "One Inbox proposal.", (ID,),
         handler=lambda c, a: c.get_proposal(a["id"])),
    Tool("accept-proposal", "Accept a proposal (human accounts only).",
         (ID, _p("title"), _p("body_md"), _p("notebook_id", "integer"), _p("review_note"),
          _p("expected_version", "integer"), _p("force", "boolean")), handler=_accept_proposal),
    Tool("dismiss-proposal", "Dismiss a proposal (human accounts only).", (ID, _p("note")),
         handler=lambda c, a: c.dismiss_proposal(a["id"], note=a.get("note"))),
    Tool("bulk-dismiss-captures", "Dismiss many *pending captures* at once (human only; 422 bulk_capture_only otherwise).",
         (_p("ids", "array", True, "Proposal ids, all pending captures"),)),
    Tool("set-agent-policy", "Set an agent's policy level (admin only; notebook_id = per-notebook override).",
         (_p("agent_user_id", "integer", True), _p("level", required=True, enum=tuple(
             ("search_snippets_only", "read_full", "inbox_capture", "append_and_create", "full_manage"))),
          _p("notebook_id", "integer"), _p("max_captures_per_hour", "integer"), _p("allow_public_share", "boolean"))),
    Tool("list-agent-policies", "List agent policies and the 5 level definitions.", (_p("agent_user_id", "integer"),)),
    Tool("delete-agent-policy", "Delete a policy row (falls back to global, then inbox_capture).",
         (_p("policy_id", "integer", True),)),
    Tool("share-note", "Create a public share link.",
         (NOTE_ID, _p("expires_in_hours", "integer"), _p("expires_at"), _p("allow_md", "boolean"))),
    Tool("revoke-share", "Revoke a note's share link.", (NOTE_ID,)),
    Tool("list-shares", "List active share links."),
    Tool("list-outbox", "Poll the change-event outbox.",
         (_p("since_id", "integer"), _p("status"), _p("event_type"), LIMIT)),
    Tool("ack-outbox", "Acknowledge an outbox event.", (_p("event_id", "integer", True),)),
    Tool("create-notebook", "Create a notebook.", (_p("name", required=True), _p("color"), _p("description")),
         handler=_create_notebook),
    Tool("update-notebook", "Update a notebook.", (ID, _p("name"), _p("color"), _p("description")),
         handler=_update_notebook),
    Tool("delete-notebook", "Archive a notebook (reversible).", (_p("notebook_id", "integer", True),)),
    Tool("create-template", "Create a template.", (_p("name", required=True), _p("body_md", required=True)),
         handler=_create_template),
    Tool("update-template", "Update a template.", (ID, _p("name"), _p("body_md")), handler=_update_template),
    Tool("delete-template", "Delete a template.", (_p("template_id", "integer", True),)),
    Tool("list-attachments", "List a note's attachments.", (NOTE_ID,)),
    Tool("download-asset", "Download an attachment (text inline, binary as base64).", (ID, _p("token")),
         handler=_download_asset),
    Tool("delete-attachment", "Delete an attachment.", (_p("attachment_id", "integer", True),)),
    Tool("import-markdown", "Import Markdown (string, or a .md/.zip path).",
         (_p("markdown"), _p("title"), _p("notebook_id", "integer"), _p("path"),
          _p("map_folders_to_notebooks", "boolean"))),
    Tool("export-markdown", "Export a note (.md) or notebook / everything (.zip, base64).",
         (_p("note_id", "integer"), _p("notebook_id", "integer"), _p("all", "boolean"), _p("format"),
          _p("include_attachments", "boolean")), handler=_export_markdown),
    Tool("list-webhooks", "List webhooks."),
    Tool("create-webhook", "Create a webhook (secret shown once).",
         (_p("url", required=True), _p("events", "array")), handler=_create_webhook),
    Tool("update-webhook", "Update a webhook.", (ID, _p("url"), _p("events", "array"), _p("is_active", "boolean")),
         handler=_update_webhook),
    Tool("delete-webhook", "Delete a webhook.", (_p("webhook_id", "integer", True),)),
    Tool("health", "Server health (no auth)."),
    Tool("whoami", "Who am I? Identity and effective policy of the configured key.", handler=_whoami),
)

TOOLS_BY_NAME: Dict[str, Tool] = {t.full_name: t for t in TOOLS}

# --------------------------------------------------------------------------- config


def resolve_profile(profile: Optional[str] = None) -> str:
    try:
        return tool_profiles.normalize_profile(profile or os.environ.get(tool_profiles.PROFILE_ENV_VAR))
    except ValueError as exc:
        raise ToolError(str(exc), "invalid_profile") from None


def _env(names: Tuple[str, ...]) -> Optional[str]:
    for n in names:
        v = os.environ.get(n, "").strip()
        if v:
            return v
    return None


def make_client(api_key: Optional[str] = None, base_url: Optional[str] = None, **kw: Any) -> NotesClient:
    key = api_key or _env(API_KEY_ENV_VARS)
    return NotesClient(base_url or _env(BASE_URL_ENV_VARS) or DEFAULT_BASE_URL, key, **kw)


# --------------------------------------------------------------------------- public API


def get_tools(profile: Optional[str] = None) -> List[Json]:
    """MCP tool definitions visible under ``profile`` (default: ``NOTES_TOOL_PROFILE`` or ``notes_capture``)."""
    allowed = tool_profiles.PROFILES[resolve_profile(profile)]
    return [
        {"name": t.full_name, "description": t.description, "inputSchema": t.schema()}
        for t in TOOLS if t.full_name in allowed
    ]


def describe(profile: Optional[str] = None) -> Json:
    prof = resolve_profile(profile)
    tools = get_tools(prof)
    return {"plugin": "notes", "version": PLUGIN_VERSION, "profile": prof, "tool_count": len(tools), "tools": tools}


def _coerce(param: Param, value: Any) -> Any:
    t = param.type
    if t == "integer" and isinstance(value, str) and value.strip().lstrip("-").isdigit():
        return int(value)
    if t == "boolean" and isinstance(value, str):
        s = value.strip().lower()
        if s in ("true", "1", "yes"):
            return True
        if s in ("false", "0", "no"):
            return False
    if t == "array" and isinstance(value, str):
        value = [v.strip() for v in value.split(",") if v.strip()]
        return [int(v) for v in value] if param.name == "ids" else value
    if t == "object" and isinstance(value, str):
        try:
            return json.loads(value)
        except ValueError:
            raise ToolError(f"{param.name} must be a JSON object") from None
    ok = {
        "string": isinstance(value, str),
        "integer": isinstance(value, int) and not isinstance(value, bool),
        "boolean": isinstance(value, bool),
        "array": isinstance(value, list),
        "object": isinstance(value, dict),
    }[t]
    if not ok:
        raise ToolError(f"{param.name} must be of type {t}")
    if param.enum and value not in param.enum:
        raise ToolError(f"{param.name} must be one of: {', '.join(param.enum)}")
    return value


def _validate(tool: Tool, arguments: Json) -> Json:
    known = {p.name: p for p in tool.params}
    clean: Json = {}
    for key, value in arguments.items():
        key = key.replace("-", "_")
        if key not in known:
            raise ToolError(f"Unknown argument {key!r} for {tool.full_name}. Allowed: {', '.join(known) or 'none'}")
        if value is None:
            continue
        clean[key] = _coerce(known[key], value)
    missing = [p.name for p in tool.params if p.required and p.name not in clean]
    if missing:
        raise ToolError(f"Missing required argument(s) for {tool.full_name}: {', '.join(missing)}")
    return clean


def _default_call(client: NotesClient, tool: Tool, args: Json) -> Json:
    method = getattr(client, tool.method or tool.name.replace("-", "_"))
    return method(**args)


def _api_error(exc: NotesApiError) -> Json:
    out: Json = {"status": "error", "error": str(exc), "error_type": "api_error",
                 "http_status": exc.status_code, "code": exc.code}
    if isinstance(exc, NotesVersionConflictError):
        out.update(error_type="version_conflict", live_note=exc.live_note,
                   hint="Re-read the note (live_note), merge, and retry with the new expected_version.")
    elif isinstance(exc, NotesBulkCaptureOnlyError):
        out.update(error_type="bulk_capture_only", offending_ids=exc.offending_ids,
                   hint="Bulk dismiss accepts pending captures only; handle edit proposals one by one.")
    elif isinstance(exc, NotesRateLimitError):
        out.update(error_type="rate_limited", retry_after=exc.retry_after)
    elif isinstance(exc, NotesPolicyDeniedError):
        out.update(error_type="policy_denied",
                   hint="Your agent policy does not allow this. Use inbox-capture / create-proposal instead.")
    elif isinstance(exc, NotesAuthError):
        out.update(error_type="authentication_error")
    elif isinstance(exc, NotesNotFoundError):
        out.update(error_type="not_found")
    return out


def call_tool(name: str, arguments: Optional[Json] = None, profile: Optional[str] = None,
              client: Optional[NotesClient] = None) -> Json:
    """Dispatch one tool call. Never raises: failures come back as ``{"status": "error", ...}``."""
    try:
        prof = resolve_profile(profile)
        if not name.startswith(PREFIX):
            name = PREFIX + name
        tool = TOOLS_BY_NAME.get(name)
        if tool is None:
            raise ToolError(f"Unknown tool {name!r}.", "unknown_tool")
        if name not in tool_profiles.PROFILES[prof]:
            raise ToolError(f"Tool {name} is not available in profile {prof}.", "tool_not_in_profile")
        args = _validate(tool, arguments or {})
        if client is None:
            if tool.name != "health" and not _env(API_KEY_ENV_VARS):
                raise ToolError("No API key configured: set NOTES_SMCP_API_KEY (or NOTES_API_KEY).", "configuration_error")
            client = make_client()
        body = tool.handler(client, args) if tool.handler else _default_call(client, tool, args)
        out: Json = {"status": "success"}
        for k, v in body.items():
            out["response_status" if k == "status" else k] = v
        return out
    except ToolError as exc:
        return {"status": "error", "error": str(exc), "error_type": exc.error_type}
    except NotesApiError as exc:
        return _api_error(exc)
    except (OSError, ValueError) as exc:
        return {"status": "error", "error": f"{type(exc).__name__}: {exc}", "error_type": "invalid_arguments"}


# --------------------------------------------------------------------------- CLI


def main(argv: Optional[List[str]] = None) -> int:
    ap = argparse.ArgumentParser(description="Sanctum Notes SMCP plugin")
    ap.add_argument("--profile", help=f"Tool profile (default: ${tool_profiles.PROFILE_ENV_VAR} or notes_capture)")
    ap.add_argument("--describe", action="store_true", help="Print the tool schema for the profile")
    ap.add_argument("command", nargs="?", choices=["call"], help="call <tool> [json-args]")
    ap.add_argument("rest", nargs="*")
    ns = ap.parse_args(argv)
    if ns.describe or not ns.command:
        try:
            print(json.dumps(describe(ns.profile), indent=2))
        except ToolError as exc:
            print(json.dumps({"status": "error", "error": str(exc), "error_type": exc.error_type}))
            return 1
        return 0
    if not ns.rest:
        ap.error("call requires a tool name")
    try:
        arguments = json.loads(ns.rest[1]) if len(ns.rest) > 1 else {}
    except ValueError:
        print(json.dumps({"status": "error", "error": "arguments must be a JSON object", "error_type": "invalid_arguments"}))
        return 1
    result = call_tool(ns.rest[0], arguments, ns.profile)
    print(json.dumps(result))
    return 0 if result.get("status") == "success" else 1


if __name__ == "__main__":  # pragma: no cover
    sys.exit(main())
