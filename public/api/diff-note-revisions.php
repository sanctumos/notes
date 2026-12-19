<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $noteId = (int)($_GET['note_id'] ?? 0);
    $existing = notesRequireNoteAccess($user, $noteId);
    notesRequireAgentAction(notesGetDb(), $user, 'read_revisions', $existing['notebook_id'] ?? null);
    $from = isset($_GET['from_version']) && $_GET['from_version'] !== '' ? (int)$_GET['from_version'] : null;
    $to = isset($_GET['to_version']) && $_GET['to_version'] !== '' ? (int)$_GET['to_version'] : null;
    notesApiSuccess(['diff' => notesDiffRevisions($noteId, $from, $to)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
