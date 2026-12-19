<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/sharing.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    notesApiSuccess(['share' => notesRevokeNoteShare(notesGetDb(), $user, (int)($in['note_id'] ?? $in['id'] ?? 0))]);
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
