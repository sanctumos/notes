<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    notesRequireHuman($actor);
    $in = notesRequestInput();
    $overrides = array_intersect_key($in, array_flip(['title', 'body_md', 'notebook_id', 'review_note', 'expected_version', 'force']));
    notesApiSuccess(['proposal' => notesAcceptProposal(notesGetDb(), $actor, (int)($in['id'] ?? 0), $overrides)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
