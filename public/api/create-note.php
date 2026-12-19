<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/links_tags.php';
require_once __DIR__ . '/../includes/outbox.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $nbId = null;
    if (isset($in['notebook_id']) && $in['notebook_id'] !== '' && $in['notebook_id'] !== null) {
        notesRequireNotebookAccess($user, (int)$in['notebook_id']);
        $nbId = (int)$in['notebook_id'];
    } else {
        unset($in['notebook_id']);
    }
    notesRequireAgentAction(notesGetDb(), $user, 'create_note', $nbId);
    $in['source_type'] = notesResolveSourceType($user, $in['source_type'] ?? null);
    notesApiSuccess(['note' => notesCreateNote($in, $user['id'])], [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
