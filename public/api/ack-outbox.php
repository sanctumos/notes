<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/outbox.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    notesApiSuccess(['event' => notesAckOutboxEvent(notesGetDb(), $actor, (int)($in['id'] ?? $in['event_id'] ?? 0))]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
