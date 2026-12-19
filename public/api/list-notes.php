<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $db = notesGetDb();
    $filters = array_intersect_key($_GET, array_flip([
        'notebook_id', 'note_type', 'pinned', 'archived', 'trashed', 'source_type', 'limit', 'offset',
    ]));
    if (isset($filters['notebook_id']) && $filters['notebook_id'] !== '') {
        notesRequireNotebookAccess($user, (int)$filters['notebook_id']);
    } elseif (!notesUserIsAdmin($user)) {
        $filters['owner_user_id'] = $user['id'];
    }
    $notes = notesListNotes($filters);
    if (($user['account_type'] ?? 'human') === 'agent') {
        $notes = array_map(static function (array $n) use ($db, $user): array {
            $pol = notesResolveAgentPolicy($db, (int)$user['id'], isset($n['notebook_id']) ? (int)$n['notebook_id'] : null);
            return notesRedactNoteForPolicy($n, (string)$pol['level']);
        }, $notes);
    }
    notesApiSuccess(['notes' => $notes], [
        'count' => count($notes),
        'limit' => isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 50,
        'offset' => isset($filters['offset']) && is_numeric($filters['offset']) ? max(0, (int)$filters['offset']) : 0,
    ]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
