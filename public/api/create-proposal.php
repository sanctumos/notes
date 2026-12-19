<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    notesApiSuccess(['proposal' => notesSubmitProposal(notesGetDb(), $actor, $in)], [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
