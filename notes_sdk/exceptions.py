"""Exceptions raised by the Sanctum Notes SDK.

The Notes API answers errors with::

    {"success": false, "error": "<message>",
     "error_object": {"code": "note.not_found", "message": "...", "details": {...}}}

The 409 envelope additionally carries ``current_version`` / ``current_note`` at the top level.
"""

from __future__ import annotations

from typing import Any, Dict, List, Optional


class NotesApiError(Exception):
    """Base class for every SDK error (also raised for transport failures and 5xx / 4xx without a dedicated type)."""

    def __init__(
        self,
        message: str = "",
        status_code: Optional[int] = None,
        code: Optional[str] = None,
        details: Optional[Dict[str, Any]] = None,
        response: Optional[Dict[str, Any]] = None,
    ) -> None:
        super().__init__(message)
        self.message = message
        self.status_code = status_code
        self.code = code
        self.details: Dict[str, Any] = details if isinstance(details, dict) else {}
        #: Full decoded JSON error body (``{}`` when the body was not JSON).
        self.response: Dict[str, Any] = response if isinstance(response, dict) else {}

    def __str__(self) -> str:
        return self.message or super().__str__()


class NotesAuthError(NotesApiError):
    """401: missing, invalid or revoked API key."""


class NotesPolicyDeniedError(NotesAuthError):
    """403: forbidden (agent policy ``policy.*`` codes, or admin/human-only endpoints)."""


class NotesNotFoundError(NotesApiError):
    """404."""


class NotesVersionConflictError(NotesApiError):
    """409 ``note.version_conflict``: optimistic lock failed. ``live_note`` is the current server copy."""

    def __init__(self, *args: Any, live_note: Optional[Dict[str, Any]] = None, **kwargs: Any) -> None:
        super().__init__(*args, **kwargs)
        self.live_note: Optional[Dict[str, Any]] = live_note

    @property
    def current_version(self) -> Optional[int]:
        version = (self.live_note or {}).get("version", self.response.get("current_version"))
        return int(version) if version is not None else None


class NotesBulkCaptureOnlyError(NotesApiError):
    """422 ``bulk_capture_only``: a bulk dismiss contained something other than a pending capture."""

    @property
    def offending_ids(self) -> List[int]:
        ids = self.details.get("offending_ids", [])
        return [int(i) for i in ids] if isinstance(ids, list) else []


class NotesRateLimitError(NotesApiError):
    """429: ``retry_after`` is the number of seconds to wait (from ``Retry-After``), when known."""

    def __init__(self, *args: Any, retry_after: Optional[int] = None, **kwargs: Any) -> None:
        super().__init__(*args, **kwargs)
        self.retry_after: Optional[int] = retry_after
