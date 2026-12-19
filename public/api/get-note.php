<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    notesApiSuccess(['note' => notesRequireNoteAccess($user, (int)($_GET['id'] ?? 0))]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
