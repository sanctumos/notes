<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    notesRequireAdmin($actor);
    $in = notesRequestInput();
    $opts = array_intersect_key($in, ['max_captures_per_hour' => 1, 'allow_public_share' => 1]);
    $notebookId = isset($in['notebook_id']) && $in['notebook_id'] !== '' ? (int)$in['notebook_id'] : null;
    $policy = notesSetAgentPolicy(notesGetDb(), $actor, (int)($in['agent_user_id'] ?? 0), (string)($in['level'] ?? ''), $notebookId, $opts);
    notesApiSuccess(['policy' => $policy]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
