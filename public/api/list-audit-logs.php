<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    notesRequireAdmin($user);
    $logs = notesListAuditLogs([
        'actor_user_id' => $_GET['actor_user_id'] ?? null,
        'action' => $_GET['action'] ?? null,
        'entity_type' => $_GET['entity_type'] ?? null,
        'entity_id' => $_GET['entity_id'] ?? null,
        'limit' => $_GET['limit'] ?? null,
        'offset' => $_GET['offset'] ?? null,
    ]);
    notesApiSuccess(['audit_logs' => $logs], ['count' => count($logs)]);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
