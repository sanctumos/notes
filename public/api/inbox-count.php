<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $actor = notesRequireApiAuth();
    $b = notesGetPendingInboxBreakdown(notesGetDb(), $actor);
    notesApiSuccess(['pending_count' => $b['pending'], 'pending' => $b['pending'], 'captures' => $b['captures'], 'edits' => $b['edits']]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
