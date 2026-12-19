"""Python SDK for the Sanctum Notes API (standard library only)."""

from .client import CompanionBridgeClient, NotesClient
from .exceptions import (
    NotesApiError,
    NotesAuthError,
    NotesBulkCaptureOnlyError,
    NotesNotFoundError,
    NotesPolicyDeniedError,
    NotesRateLimitError,
    NotesVersionConflictError,
)
from .models import (
    DEFAULT_POLICY_LEVEL,
    POLICY_LEVELS,
    PROPOSAL_KINDS,
    Download,
    policy_rank,
)

__version__ = "0.1.0"

__all__ = [
    "NotesClient", "CompanionBridgeClient", "Download",
    "NotesApiError", "NotesAuthError", "NotesPolicyDeniedError", "NotesNotFoundError",
    "NotesVersionConflictError", "NotesBulkCaptureOnlyError", "NotesRateLimitError",
    "POLICY_LEVELS", "DEFAULT_POLICY_LEVEL", "PROPOSAL_KINDS", "policy_rank", "__version__",
]
