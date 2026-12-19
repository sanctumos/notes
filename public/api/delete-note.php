<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/links_tags.php';
require_once __DIR__ . '/../includes/outbox.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST', 'DELETE');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $existing = notesRequireNoteAccess($user, $id);
    notesRequireAgentAction(notesGetDb(), $user, 'delete_note', $existing['notebook_id'] ?? null);
    $forever = isset($in['forever']) ? notesParseBool($in['forever'], 'forever') : false;
    if ($forever) {
        notesDeleteNoteForever($id, $user['id'], true);
        notesApiSuccess(['deleted' => true, 'id' => $id]);
    }
    notesApiSuccess(['note' => notesTrashNote($id, $user['id'])]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
