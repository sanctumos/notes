<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $noteId = (int)($_GET['note_id'] ?? 0);
    notesRequireNoteAccess($user, $noteId);
    $from = isset($_GET['from_version']) && $_GET['from_version'] !== '' ? (int)$_GET['from_version'] : null;
    $to = isset($_GET['to_version']) && $_GET['to_version'] !== '' ? (int)$_GET['to_version'] : null;
    notesApiSuccess(['diff' => notesDiffRevisions($noteId, $from, $to)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
