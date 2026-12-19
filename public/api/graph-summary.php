<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/links_tags.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    notesApiSuccess(['graph' => notesGraphSummary(notesGetDb(), $user)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
