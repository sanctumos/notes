<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $note = notesRequireNoteAccess($user, (int)($_GET['id'] ?? 0));
    notesRequireAgentAction(notesGetDb(), $user, 'read_note', $note['notebook_id'] ?? null);
    notesApiSuccess(['note' => $note]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
