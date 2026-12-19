"""Notes SMCP tool exposure profiles.

Profiles decide which tools an agent is *shown*. They are aligned 1:1 with the five ``agent_policies`` levels
(``docs/agent-policies.md``) plus the companion Archivist lane, and are a convenience/safety layer only:
the Notes server still enforces API-key identity and the agent policy on every request.

    notes_search   <- search_snippets_only   (never sees note bodies)
    notes_reader   <- read_full
    notes_capture  <- inbox_capture          (default: proposes, never edits)
    notes_writer   <- append_and_create
    notes_admin    <- full_manage / human admin
    companion_notes  capture + policy introspection + diffs (Archivist: proposes edits, never overwrites)
"""

from __future__ import annotations

from typing import Dict, FrozenSet

PREFIX = "notes__"


def _t(*names: str) -> FrozenSet[str]:
    return frozenset(PREFIX + n for n in names)


SEARCH_TOOLS: FrozenSet[str] = _t("search", "list-tags", "graph-summary")

READER_EXTRA: FrozenSet[str] = _t(
    "list-notebooks", "list-notes", "get-note", "backlinks", "list-revisions", "get-revision",
    "get-daily-note", "list-daily-notes", "list-templates",
)

CAPTURE_EXTRA: FrozenSet[str] = _t("inbox-capture", "create-proposal", "list-proposals", "inbox-count")

WRITER_EXTRA: FrozenSet[str] = _t(
    "create-note", "append-note", "append-daily-note", "apply-template", "upload-attachment",
)

COMPANION_EXTRA: FrozenSet[str] = _t("check-agent-policy", "diff-revisions")

ADMIN_EXTRA: FrozenSet[str] = _t(
    # note mutation & lifecycle
    "update-note", "delete-note", "restore-note", "restore-revision",
    # inbox decisions (the server additionally requires a human account)
    "get-proposal", "accept-proposal", "dismiss-proposal", "bulk-dismiss-captures",
    # policies
    "set-agent-policy", "list-agent-policies", "delete-agent-policy",
    # sharing, outbox
    "share-note", "revoke-share", "list-shares", "list-outbox", "ack-outbox",
    # structure & content management
    "create-notebook", "update-notebook", "delete-notebook",
    "create-template", "update-template", "delete-template",
    "list-attachments", "download-asset", "delete-attachment",
    "import-markdown", "export-markdown",
    "list-webhooks", "create-webhook", "update-webhook", "delete-webhook",
    "health", "whoami",
)

_READER = SEARCH_TOOLS | READER_EXTRA
_CAPTURE = _READER | CAPTURE_EXTRA
_WRITER = _CAPTURE | WRITER_EXTRA
_ADMIN = _WRITER | COMPANION_EXTRA | ADMIN_EXTRA

PROFILES: Dict[str, FrozenSet[str]] = {
    "notes_search": SEARCH_TOOLS,
    "notes_reader": _READER,
    "notes_capture": _CAPTURE,
    "notes_writer": _WRITER,
    "notes_admin": _ADMIN,
    "companion_notes": _CAPTURE | COMPANION_EXTRA,
}

#: ``agent_policies.level`` -> the profile that matches it.
POLICY_LEVEL_PROFILE: Dict[str, str] = {
    "search_snippets_only": "notes_search",
    "read_full": "notes_reader",
    "inbox_capture": "notes_capture",
    "append_and_create": "notes_writer",
    "full_manage": "notes_admin",
}

#: Ordered least -> most privileged (the companion lane sits beside, not inside, this chain).
PRIVILEGE_CHAIN = ("notes_search", "notes_reader", "notes_capture", "notes_writer", "notes_admin")

DEFAULT_PROFILE = "notes_capture"
PROFILE_ENV_VAR = "NOTES_TOOL_PROFILE"


def normalize_profile(name: str | None) -> str:
    key = (name or DEFAULT_PROFILE).strip().lower()
    if key not in PROFILES:
        raise ValueError(f"Unknown profile {name!r}; use one of: {', '.join(PROFILES)}")
    return key


def tool_allowed(tool_name: str, profile: str | None) -> bool:
    return tool_name in PROFILES[normalize_profile(profile)]
