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
    $noteId = (int)($in['note_id'] ?? 0);
    $existing = notesRequireNoteAccess($user, $noteId);
    notesRequireAgentAction(notesGetDb(), $user, 'update_note', $existing['notebook_id'] ?? null);
    $version = (int)($in['version'] ?? $in['to_version'] ?? 0);
    $expected = isset($in['expected_version']) && $in['expected_version'] !== '' ? (int)$in['expected_version'] : null;
    notesApiSuccess(['note' => notesRestoreRevision($noteId, $version, $user['id'], $expected)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
