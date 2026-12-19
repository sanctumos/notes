<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/outbox.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    notesDeleteWebhook(notesGetDb(), $actor, (int)($in['id'] ?? 0));
    notesApiSuccess(['deleted' => true]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
