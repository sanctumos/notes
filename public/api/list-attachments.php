<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/attachments.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    notesApiSuccess(['attachments' => notesListAttachments(notesGetDb(), $user, (int)($_GET['note_id'] ?? 0))]);
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
