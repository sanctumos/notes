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
    $includeBody = isset($_GET['include_body']) && $_GET['include_body'] !== '' && notesParseBool($_GET['include_body'], 'include_body');
    $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) ? (int)$_GET['limit'] : 50;
    $offset = isset($_GET['offset']) && is_numeric($_GET['offset']) ? (int)$_GET['offset'] : 0;
    $revisions = notesListRevisions($noteId, $limit, $offset, $includeBody);
    notesApiSuccess(['revisions' => $revisions], ['count' => count($revisions)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
