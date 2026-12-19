<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST', 'PUT', 'PATCH');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? 0);
    notesRequireNotebookAccess($user, $id);
    unset($in['id']);
    notesApiSuccess(['notebook' => notesUpdateNotebook($id, $in, $user['id'])]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
