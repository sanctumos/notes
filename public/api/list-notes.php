<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $filters = array_intersect_key($_GET, array_flip([
        'notebook_id', 'note_type', 'pinned', 'archived', 'trashed', 'source_type', 'limit', 'offset',
    ]));
    if (isset($filters['notebook_id']) && $filters['notebook_id'] !== '') {
        notesRequireNotebookAccess($user, (int)$filters['notebook_id']);
    } elseif (!notesUserIsAdmin($user)) {
        $filters['owner_user_id'] = $user['id'];
    }
    $notes = notesListNotes($filters);
    notesApiSuccess(['notes' => $notes], [
        'count' => count($notes),
        'limit' => isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 50,
        'offset' => isset($filters['offset']) && is_numeric($filters['offset']) ? max(0, (int)$filters['offset']) : 0,
    ]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
