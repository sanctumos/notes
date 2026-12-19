<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    $in = array_intersect_key($in, array_flip(['title', 'body_md', 'tags', 'source_url', 'source_label', 'rationale', 'target_notebook_id'])) + ['kind' => 'capture'];
    $in['kind'] = 'capture';
    notesApiSuccess(['proposal' => notesSubmitProposal(notesGetDb(), $actor, $in)], [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
