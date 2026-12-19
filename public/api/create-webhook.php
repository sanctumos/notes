<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/outbox.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    notesApiSuccess(['webhook' => notesCreateWebhook(notesGetDb(), $actor, notesRequestInput())], [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
