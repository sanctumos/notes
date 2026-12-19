<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/outbox.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $actor = notesRequireApiAuth();
    notesApiSuccess(['webhooks' => notesListWebhooks(notesGetDb(), $actor)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
