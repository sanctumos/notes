<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? 0);
    notesRequireNotebookAccess($user, $id);
    $archive = array_key_exists('archived', $in) ? notesParseBool($in['archived'], 'archived') : true;
    notesApiSuccess(['notebook' => notesArchiveNotebook($id, $archive, $user['id'])]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
