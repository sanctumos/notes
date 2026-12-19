<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET', 'POST');
    $user = notesRequireApiAuth();
    $in = strtoupper((string)$_SERVER['REQUEST_METHOD']) === 'POST' ? notesRequestInput() : $_GET;
    $pdo = notesGetDb();
    $targetId = isset($in['agent_user_id']) && $in['agent_user_id'] !== '' ? (int)$in['agent_user_id'] : (int)$user['id'];
    if ($targetId !== (int)$user['id']) {
        notesRequireAdmin($user);
    }
    $target = $targetId === (int)$user['id'] ? $user : notesGetUserById($targetId, $pdo);
    if ($target === null) {
        throw new NotesNotFoundException('user.not_found', 'User not found.');
    }
    $notebookId = isset($in['notebook_id']) && $in['notebook_id'] !== '' ? (int)$in['notebook_id'] : null;
    $action = isset($in['action']) && $in['action'] !== '' ? (string)$in['action'] : null;
    $actions = $action === null ? NOTES_POLICY_ACTIONS : [$action];
    $checks = [];
    foreach ($actions as $a) {
        $checks[$a] = notesCheckAgentAction($pdo, $target, $a, $notebookId);
    }
    $policy = ($target['account_type'] ?? '') === 'agent' ? notesResolveAgentPolicy($pdo, (int)$target['id'], $notebookId) : null;
    $payload = ['agent_user_id' => (int)$target['id'], 'notebook_id' => $notebookId, 'policy' => $policy, 'checks' => $checks];
    if ($action !== null) {
        $payload['decision'] = $checks[$action];
    }
    notesApiSuccess($payload);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
