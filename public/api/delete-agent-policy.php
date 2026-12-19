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
    $id = (int)($in['id'] ?? $in['policy_id'] ?? 0);
    notesDeleteAgentPolicy(notesGetDb(), $actor, $id);
    notesApiSuccess(['deleted' => true, 'id' => $id]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
