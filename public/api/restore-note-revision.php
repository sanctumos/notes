<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $noteId = (int)($in['note_id'] ?? 0);
    notesRequireNoteAccess($user, $noteId);
    $version = (int)($in['version'] ?? $in['to_version'] ?? 0);
    $expected = isset($in['expected_version']) && $in['expected_version'] !== '' ? (int)$in['expected_version'] : null;
    notesApiSuccess(['note' => notesRestoreRevision($noteId, $version, $user['id'], $expected)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
