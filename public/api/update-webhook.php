<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/outbox.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    notesApiSuccess(['webhook' => notesUpdateWebhook(notesGetDb(), $actor, (int)($in['id'] ?? 0), $in)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
