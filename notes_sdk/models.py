"""Constants and light typed shapes for Sanctum Notes payloads (responses stay plain ``dict``s)."""

from __future__ import annotations

from typing import Any, Dict, List, Optional, Tuple, TypedDict

JSON = Dict[str, Any]

#: The 5 agent policy levels, least -> most permissive. ``inbox_capture`` is the default for every new agent.
POLICY_LEVELS: Tuple[str, ...] = (
    "search_snippets_only",
    "read_full",
    "inbox_capture",
    "append_and_create",
    "full_manage",
)
DEFAULT_POLICY_LEVEL = "inbox_capture"

#: Actions understood by ``check-agent-policy.php`` and their minimum level.
POLICY_ACTION_MIN_LEVEL: Dict[str, str] = {
    "search": "search_snippets_only",
    "read_note": "read_full",
    "read_revisions": "read_full",
    "submit_proposal": "inbox_capture",
    "capture_rate_limit": "inbox_capture",
    "create_note": "append_and_create",
    "append_note": "append_and_create",
    "update_note": "full_manage",
    "delete_note": "full_manage",
    "share_note": "full_manage",
}

PROPOSAL_KINDS: Tuple[str, ...] = ("capture", "append", "patch", "summarize")
PROPOSAL_STATUSES: Tuple[str, ...] = ("pending", "accepted", "dismissed", "withdrawn")
WEBHOOK_EVENTS: Tuple[str, ...] = (
    "note.created",
    "note.updated",
    "note.deleted",
    "inbox.proposal.created",
    "inbox.proposal.decided",
)


def policy_rank(level: str) -> int:
    """1..5 for a valid level, 0 otherwise."""
    return POLICY_LEVELS.index(level) + 1 if level in POLICY_LEVELS else 0


class Note(TypedDict, total=False):
    id: int
    notebook_id: Optional[int]
    title: str
    body_md: str
    version: int
    note_type: str
    pinned: bool
    source_type: str
    tags: List[str]
    created_at: str
    updated_at: str


class Proposal(TypedDict, total=False):
    id: int
    kind: str
    status: str
    title: str
    body_md: str
    target_note_id: Optional[int]
    created_at: str


class Share(TypedDict, total=False):
    note_id: int
    share_url: str
    revoked: bool
    title: str
    share_token: str
    share_expires_at: Optional[str]
    share_allow_md: bool


from dataclasses import dataclass  # noqa: E402


@dataclass
class Download:
    """A binary response (asset download or Markdown export)."""

    content: bytes
    content_type: str = "application/octet-stream"
    filename: Optional[str] = None
    count: Optional[int] = None  # X-Export-Count for exports
