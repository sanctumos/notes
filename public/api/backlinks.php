<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/links_tags.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $db = notesGetDb();
    $noteId = (int)($_GET['note_id'] ?? 0);
    if ($noteId <= 0) {
        notesApiError('validation.note_id_required', 'note_id is required.', 400);
    }
    $note = notesRequireNoteAccess($user, $noteId, $db);
    notesRequireAgentAction($db, $user, 'read_note', $note['notebook_id'] ?? null);
    notesApiSuccess(notesGetBacklinks($db, $user, $noteId));
} catch (Throwable $e) {
    notesApiHandleException($e);
}
