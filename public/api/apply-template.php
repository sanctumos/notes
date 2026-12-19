<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/daily.php';
require_once __DIR__ . '/../includes/templates.php';
require_once __DIR__ . '/../includes/links_tags.php';
require_once __DIR__ . '/../includes/outbox.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $db = notesGetDb();
    $t = notesRequireTemplate((int)($in['template_id'] ?? 0), $db);
    $vars = isset($in['vars']) && is_array($in['vars']) ? $in['vars'] : [];
    $title = notesCleanText($in['title'] ?? null, 'title', 300);
    $title = $title !== '' ? $title : $t['name'];
    $data = [
        'title' => $title,
        'body_md' => notesRenderTemplate($t['body_md'], $vars + ['title' => $title]),
        'source_type' => notesResolveSourceType($user, $in['source_type'] ?? null),
    ];
    if (isset($in['notebook_id']) && $in['notebook_id'] !== '' && $in['notebook_id'] !== null) {
        notesRequireNotebookAccess($user, (int)$in['notebook_id']);
        $data['notebook_id'] = (int)$in['notebook_id'];
    } elseif ($t['default_notebook_id'] !== null) {
        $nb = notesGetNotebook($t['default_notebook_id'], $db);
        if ($nb !== null && $nb['archived_at'] === null && $nb['owner_user_id'] === (int)$user['id']) {
            $data['notebook_id'] = $nb['id'];
        }
    }
    notesRequireAgentAction($db, $user, 'create_note', $data['notebook_id'] ?? null);
    notesApiSuccess(['note' => notesCreateNote($data, $user['id'], $db), 'template_id' => $t['id']], [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
