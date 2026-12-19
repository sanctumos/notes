<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $notebook = notesCreateNotebook($in, $user['id']);
    notesApiSuccess(['notebook' => $notebook], [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
