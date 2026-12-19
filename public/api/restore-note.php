<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? 0);
    notesRequireNoteAccess($user, $id);
    notesApiSuccess(['note' => notesRestoreNote($id, $user['id'])]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
