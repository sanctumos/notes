<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    notesRequireHuman($actor);
    $in = notesRequestInput();
    $note = isset($in['note']) && is_string($in['note']) ? $in['note'] : null;
    notesApiSuccess(['proposal' => notesDismissProposal(notesGetDb(), $actor, (int)($in['id'] ?? 0), $note)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
