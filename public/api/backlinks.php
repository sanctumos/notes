<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/links_tags.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $noteId = (int)($_GET['note_id'] ?? 0);
    if ($noteId <= 0) {
        notesApiError('validation.note_id_required', 'note_id is required.', 400);
    }
    notesApiSuccess(notesGetBacklinks(notesGetDb(), $user, $noteId));
} catch (Throwable $e) {
    notesApiHandleException($e);
}
