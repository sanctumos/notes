<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    if (isset($in['notebook_id']) && $in['notebook_id'] !== '' && $in['notebook_id'] !== null) {
        notesRequireNotebookAccess($user, (int)$in['notebook_id']);
    } else {
        unset($in['notebook_id']);
    }
    $in['source_type'] = notesResolveSourceType($user, $in['source_type'] ?? null);
    notesApiSuccess(['note' => notesCreateNote($in, $user['id'])], [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
