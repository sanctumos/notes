<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST', 'DELETE');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    notesRequireNoteAccess($user, $id);
    $forever = isset($in['forever']) ? notesParseBool($in['forever'], 'forever') : false;
    if ($forever) {
        notesDeleteNoteForever($id, $user['id'], true);
        notesApiSuccess(['deleted' => true, 'id' => $id]);
    }
    notesApiSuccess(['note' => notesTrashNote($id, $user['id'])]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
