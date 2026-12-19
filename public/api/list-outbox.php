<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/outbox.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $actor = notesRequireApiAuth();
    $opts = array_intersect_key($_GET, array_flip(['since_id', 'status', 'event_type', 'limit']));
    $events = notesListOutboxEvents(notesGetDb(), $actor, $opts);
    notesApiSuccess(['events' => $events], ['count' => count($events)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
