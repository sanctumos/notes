<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $actor = notesRequireApiAuth();
    notesApiSuccess(['proposal' => notesGetProposal(notesGetDb(), $actor, (int)($_GET['id'] ?? 0))]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
