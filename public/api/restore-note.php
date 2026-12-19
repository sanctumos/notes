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
    $id = (int)($in['id'] ?? 0);
    $existing = notesRequireNoteAccess($user, $id);
    notesRequireAgentAction(notesGetDb(), $user, 'update_note', $existing['notebook_id'] ?? null);
    notesApiSuccess(['note' => notesRestoreNote($id, $user['id'])]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
